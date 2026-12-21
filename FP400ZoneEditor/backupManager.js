/* File operations stay separate from the editor's MQTT command and draft state. */
function createBackupManager(element, text, scope, redraw, zoneSummary) {
    'use strict';

    const dialog = element('backupDialog');
    const list = element('backupList');
    const notice = element('backupFileStatus');
    const file = element('backupFile');
    const comparison = createZoneComparison(element, text, redraw);
    const restore = createZoneRestore(element, text, redraw);
    const messages = {
        backup_invalid: 'Invalid FP400 backup. Check the format, zone data and checksum.',
        backup_expired: 'The import preview expired. Select the file again.',
        backup_failed: 'Could not save or verify the backup. Check the storage location and try again.',
        backup_access_failed: 'Cannot access the backup directory.',
        backup_changed: 'The selected backup has changed or is missing. Refresh the list.',
        restore_expired: 'This selection is no longer valid. Compare the backup again.',
        restore_interrupted: 'The restore was interrupted. Check the sensor before trying again.',
        labels_changed: 'Local names changed or could not be read. Check the names and compare again.',
        label_failed: 'The local name could not be verified. Check the sensor and editor before retrying.',
        refresh: 'The sensor or placement changed. Compare the backup again.',
        backup_duplicate: 'This backup already exists. No copy was created.',
        backup_deleted: 'Backup deleted.',
        backup_imported: 'Backup imported. The sensor is unchanged.',
        busy: 'Another zone command is in progress.',
        unconfirmed: 'No direct response. Check the FP400 and Symcon Extension 6.14 or later.',
        read_failed: 'Direct read failed. Check the sensor and Symcon Extension 6.14 or later.',
        invalid_zones: 'The FP400 returned an invalid zone list.',
        invalid_areas: 'Could not read all masks. Check Symcon Extension 6.19 or later.',
        area_changed: 'The area masks changed. Compare the backup again.',
        offline: 'The MQTT connection is offline.',
        send_failed: 'The MQTT command could not be sent.',
        unavailable: 'The configured FP400 is unavailable.'
    };
    let page = 1;
    let pages = 1;
    let selection = null;
    let review = null;
    let pending = null;
    let timer = 0;

    function comparisonFailure(status) {
        if (selection?.version === 2 && ['unconfirmed', 'read_failed', 'unavailable'].includes(status)) {
            return messages.invalid_areas;
        }
        return messages[status] || messages.backup_invalid;
    }

    function send(action, fields = {}) {
        if (pending || !dialog.open) return;
        // Symcon pushes replies to all open tiles. Only the requesting tile may download a file.
        const requestId = Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
        pending = {action, requestId, id: fields.id};
        if (action === 'RestoreNativeZones') {
            notice.textContent = text('Checking the sensor again…');
        } else if (action === 'CompareNativeZoneBackup') {
            notice.textContent = text('Reading zones directly from the FP400…');
        } else if (action !== 'ListNativeZoneBackups') {
            notice.textContent = text(action === 'PreviewNativeZoneImport' ? 'Checking file…' : 'Processing request…');
        }
        timer = window.setTimeout(action === 'RestoreNativeZones' ? recoverProgress : failed, 20000);
        redraw();
        try {
            requestAction(action, JSON.stringify({scope, requestId, ...fields}));
        } catch {
            failed();
        }
    }

    function recoverProgress() {
        if (pending?.action !== 'RestoreNativeZones') return;
        // Never repeat the original restore on a timeout. Only query its status.
        timer = window.setTimeout(failed, 5000);
        try {
            requestAction('GetNativeRestoreStatus', JSON.stringify({scope, requestId: pending.requestId}));
        } catch {
            failed();
        }
    }

    function failed() {
        window.clearTimeout(timer);
        const comparing = pending?.action === 'CompareNativeZoneBackup';
        const restoring = pending?.action === 'RestoreNativeZones';
        pending = null;
        review = null;
        notice.textContent = text(restoring ? 'Progress updates stopped. The restore may still be running. Compare again before retrying.'
            : comparing ? comparisonFailure('unconfirmed') : 'No confirmation received. Refresh the list before trying again.');
        redraw();
    }

    function refresh(number = 1) {
        send('ListNativeZoneBackups', {page: number});
    }

    function summary(row) {
        if (row.valid === false) return text('Unreadable or damaged backup') + ' · ' + row.id;
        const date = new Date(row.created).toLocaleString(document.documentElement.lang);
        const count = text('Zones') + ' ' + (row.count ?? row.zones.length);
        const name = row.foreign ? text('Other FP400') : '';
        const areas = row.version === 2 ? text('Includes three area masks') : '';
        return [date, count, areas, name].filter(Boolean).join(' · ') + (row.comment ? '\n' + row.comment : '');
    }

    function summaryItems(data) {
        const items = data.zones.map(zoneSummary);
        for (const [id, mask] of Object.entries(data.areas ?? {})) {
            const row = document.createElement('li');
            row.textContent = text(fp400AreaLabel(id)) + ' · ' + text('{count} cells').replace('{count}', FP400Grid.decode(mask).size);
            items.push(row);
        }
        return items;
    }

    function showList(data) {
        page = data.page;
        pages = data.pages;
        selection = null;
        list.replaceChildren(...data.items.map(row => {
            const label = document.createElement('label');
            const radio = document.createElement('input');
            radio.type = 'radio';
            radio.name = 'backupSelection';
            radio.addEventListener('change', () => {
                if (radio.checked) {
                    selection = row;
                    notice.textContent = '';
                    redraw();
                }
            });
            const caption = document.createElement('span');
            caption.textContent = summary(row);
            label.append(radio, caption);
            return label;
        }));
        if (!data.items.length) list.textContent = text('No backups saved for this sensor.');
        list.scrollTop = 0;
        element('backupPage').textContent = page + ' / ' + pages;
    }

    function render(locked, creating, dirty) {
        const busy = locked || Boolean(pending);
        const comparing = review?.kind === 'compare';
        element('compareBackup').disabled = busy || !selection?.valid || dirty;
        element('comparison').hidden = !comparing;
        element('reviewRestore').disabled = busy || dirty || !comparing || !comparison.selected().length;
        element('restoreReview').hidden = review?.kind !== 'restore';
        element('restoreReport').hidden = review?.kind !== 'report';
        element('closeBackup').disabled = pending?.action === 'RestoreNativeZones';
        element('compareAfterRestore').disabled = busy || dirty;
        element('compareAfterRestore').hidden = Boolean(pending);
        if (review?.kind === 'restore') restore.render(busy || dirty);
        element('repeatComparison').disabled = busy || dirty;
        dialog.dataset.comparing = String(comparing);
        const importing = review?.kind === 'import';
        const deleting = review?.kind === 'delete';
        element('backupLibrary').hidden = creating || Boolean(review);
        list.inert = busy;
        element('backupPages').hidden = pages <= 1;
        element('previousBackups').disabled = busy || page <= 1;
        element('nextBackups').disabled = busy || page >= pages;
        element('refreshBackups').disabled = busy;
        element('exportBackup').disabled = busy || !selection?.valid;
        element('deleteBackup').disabled = busy || !selection?.digest;
        element('importBackup').hidden = creating || Boolean(review);
        element('importBackup').disabled = busy;
        element('backupReview').hidden = !importing && !deleting;
        element('importReview').hidden = !importing;
        element('deleteReview').hidden = !deleting;
        element('cancelBackupReview').disabled = busy;
        element('confirmDeleteBackup').hidden = !deleting;
        element('confirmDeleteBackup').disabled = busy || !deleting;
        element('confirmImportBackup').hidden = !importing;
        element('confirmImportBackup').disabled = busy || !importing
            || (review.foreign && !element('confirmForeign').checked)
            || (!review.zones.length && !element('confirmEmptyImport').checked);
        return Boolean(review);
    }

    function download(id, content) {
        const url = URL.createObjectURL(new Blob([content], {type: 'application/json'}));
        try {
            const link = document.createElement('a');
            link.href = url;
            link.download = 'FP400-' + id + '.json';
            document.body.append(link);
            link.click();
            link.remove();
        } finally {
            window.setTimeout(() => URL.revokeObjectURL(url), 30000);
        }
    }

    function receive(data) {
        if (!dialog.open || !pending || data.requestId !== pending.requestId) return;
        const {action, id} = pending;
        if (action === 'RestoreNativeZones' && data.status === 'restore_unknown') {
            failed();
            return;
        }
        if (data.status === 'comparison_pending' && action === 'CompareNativeZoneBackup') return;
        window.clearTimeout(timer);
        if (action === 'RestoreNativeZones' && ['restore_progress', 'restore_finished'].includes(data.status)) {
            const first = review?.kind !== 'report';
            review = {kind: 'report'};
            notice.textContent = '';
            if (data.status === 'restore_progress') timer = window.setTimeout(recoverProgress, 20000);
            else pending = null;
            restore.progress(data, messages);
            redraw();
            if (first) {
                dialog.scrollTop = 0;
                element('restoreReportHeading').focus();
            }
            return;
        }
        pending = null;
        if (data.status === 'comparison_ready' && action === 'CompareNativeZoneBackup') {
            review = {kind: 'compare', data: data.comparison};
            notice.textContent = '';
            comparison.show(data.comparison);
        } else if (data.status === 'backup_list') {
            showList(data);
        } else if (data.status === 'export_ready' && action === 'ExportNativeZoneBackup') {
            try {
                download(id, data.content);
                notice.textContent = text('Download requested. Check your downloads.');
            } catch {
                notice.textContent = text('Download unavailable in this view.');
            }
        } else if (data.status === 'import_ready' && action === 'PreviewNativeZoneImport') {
            review = {...data.preview, kind: 'import'};
            element('importSummary').textContent = [review.device.name, review.device.ieee, summary(review)].join('\n');
            element('importZones').replaceChildren(...summaryItems(review));
            element('foreignField').hidden = !review.foreign;
            element('emptyImportField').hidden = review.zones.length > 0;
            element('confirmForeign').checked = false;
            element('confirmEmptyImport').checked = false;
            notice.textContent = text('Review the file before importing. No zones will be sent to the sensor.');
        } else {
            review = null;
            notice.textContent = text(action === 'CompareNativeZoneBackup' ? comparisonFailure(data.status)
                : messages[data.status] || messages.backup_invalid);
            if (['backup_imported', 'backup_deleted', 'backup_duplicate', 'backup_changed'].includes(data.status)) {
                refresh(data.status === 'backup_imported' ? 1 : page);
            }
        }
        redraw();
        if (review?.kind === 'compare') {
            dialog.scrollTop = 0;
            element('comparisonHeading').focus();
        }
    }

    const target = row => ({id: row.id, digest: row.digest});
    function compare() {
        review = null;
        send('CompareNativeZoneBackup', target(selection));
    }
    element('compareBackup').addEventListener('click', compare);
    element('repeatComparison').addEventListener('click', compare);
    element('compareAfterRestore').addEventListener('click', compare);
    element('reviewRestore').addEventListener('click', () => {
        restore.show(review.data, comparison.selected());
        review.kind = 'restore';
        redraw();
        dialog.scrollTop = 0;
        element('restoreHeading').focus();
    });
    element('cancelRestore').addEventListener('click', () => {
        review.kind = 'compare';
        redraw();
        element('reviewRestore').focus();
    });
    element('confirmRestore').addEventListener('click', () => {
        if (review?.kind === 'restore') send('RestoreNativeZones', restore.request());
    });
    dialog.addEventListener('cancel', event => {
        if (pending?.action === 'RestoreNativeZones') event.preventDefault();
    });
    element('backToBackups').addEventListener('click', () => {
        review = null;
        redraw();
        element('compareBackup').focus();
    });
    element('previousBackups').addEventListener('click', () => refresh(page - 1));
    element('nextBackups').addEventListener('click', () => refresh(page + 1));
    element('refreshBackups').addEventListener('click', () => {
        notice.textContent = '';
        refresh(page);
    });
    element('exportBackup').addEventListener('click', () => send('ExportNativeZoneBackup', target(selection)));
    element('deleteBackup').addEventListener('click', () => {
        review = {kind: 'delete', ...target(selection)};
        element('deleteSummary').textContent = summary(selection);
        notice.textContent = '';
        redraw();
        element('cancelBackupReview').focus();
    });
    element('confirmDeleteBackup').addEventListener('click', () => send('DeleteNativeZoneBackup', {...target(review), confirmed: true}));
    element('cancelBackupReview').addEventListener('click', () => {
        review = null;
        notice.textContent = '';
        redraw();
    });
    element('importBackup').addEventListener('click', () => file.click());
    file.addEventListener('change', async () => {
        const chosen = file.files[0];
        file.value = '';
        if (!chosen || pending || !dialog.open) return;
        if (chosen.size > 32768) {
            notice.textContent = text('Choose a JSON file of up to 32 KiB.');
            return;
        }
        const reading = {};
        pending = reading;
        redraw();
        try {
            const content = new TextDecoder('utf-8', {fatal: true}).decode(await chosen.arrayBuffer());
            if (pending !== reading) return;
            pending = null;
            send('PreviewNativeZoneImport', {content});
        } catch {
            if (pending !== reading) return;
            pending = null;
            notice.textContent = text(messages.backup_invalid);
            redraw();
        }
    });
    for (const id of ['confirmForeign', 'confirmEmptyImport']) element(id).addEventListener('change', redraw);
    element('confirmImportBackup').addEventListener('click', () => send('ImportNativeZoneBackup', {
        token: review.token, confirmForeign: element('confirmForeign').checked, confirmEmpty: element('confirmEmptyImport').checked
    }));
    dialog.addEventListener('close', () => {
        window.clearTimeout(timer);
        pending = null;
        review = null;
    });
    return {
        open() {
            notice.textContent = '';
            list.textContent = text('Loading backups…');
            selection = null;
            pages = 1;
            refresh();
        },
        busy: () => Boolean(pending),
        clearNotice() { notice.textContent = ''; },
        refresh, render, receive, summaryItems
    };
}

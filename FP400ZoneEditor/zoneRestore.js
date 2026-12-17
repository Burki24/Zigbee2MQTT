function createZoneRestore(element, text, redraw) {
    'use strict';

    const labels = element('restoreLabels');
    const foreign = element('restoreForeign');
    const mounting = element('restoreMounting');
    const steps = {
        waiting: 'Not started', writing: 'Waiting for the sensor', checking: 'Checking the full zone list',
        restored: 'Restored', unverified: 'Not confirmed', label_failed: 'Name not verified'
    };
    let comparison;
    let selected;

    function show(data, rows) {
        comparison = data;
        selected = rows;
        labels.checked = true;
        foreign.checked = mounting.checked = false;
        element('restoreDetails').textContent = [
            text('Sensor') + ' · ' + data.targetIEEE,
            text('Backup') + ' · ' + new Date(data.created).toLocaleString(document.documentElement.lang),
            data.comment
        ].filter(Boolean).join('\n');
        element('restoreForeignField').hidden = !data.foreign;
        element('restoreMountingField').hidden = !data.mountingChanges.length;
        const warnings = [element('comparisonWarning').textContent];
        if (data.foreign) warnings.push(data.sourceIEEE + ' → ' + data.targetIEEE);
        if (data.mountingUnknown.length) warnings.push(element('comparisonUnknown').textContent);
        element('restoreWarning').textContent = warnings.filter(Boolean).join('\n');
        element('restoreWarning').hidden = !element('restoreWarning').textContent;
    }

    function included() {
        return selected.filter(row => labels.checked || row.changes.some(change => change !== 'label'));
    }

    function render(busy) {
        const rows = included();
        const count = key => rows.filter(row => row.changes.includes(key)).length;
        const changes = labels.checked ? rows.flatMap(row => {
            const previous = row.localLabel ?? row.current?.label ?? '';
            if (previous === row.saved.label) return [];
            return [text('Zone') + ' ' + row.zone_id + ' · ' + (previous || '—') + ' → ' + (row.saved.label || '—')];
        }) : [];
        element('restoreSummary').textContent = rows.length ? [
            text('Zones') + ' ' + rows.map(row => row.zone_id).join(', '),
            text('New zones') + ' · ' + count('missing'),
            text('Masks to overwrite') + ' · ' + count('mask'),
            text('Enabled states to change') + ' · ' + count('enabled'),
            text('Names to change') + ' · ' + changes.length,
            ...changes
        ].join('\n') : text('Only names differ. Enable name restoration or change the selection.');
        for (const control of [labels, foreign, mounting, element('cancelRestore')]) control.disabled = busy;
        element('confirmRestore').disabled = busy || !rows.length || (comparison.foreign && !foreign.checked)
            || (comparison.mountingChanges.length > 0 && !mounting.checked);
    }

    function request() {
        return {
            token: comparison.token, zones: included().map(row => row.zone_id), labels: labels.checked,
            confirmed: true, confirmForeign: foreign.checked, confirmMounting: mounting.checked
        };
    }

    function progress(data, messages) {
        const zones = Object.entries(data.zones);
        const done = zones.filter(([, step]) => step === 'restored').length;
        const stopped = data.phase === 'stopped';
        const current = zones.find(([, step]) => ['writing', 'checking'].includes(step));
        const message = [];
        if (stopped) {
            message.push(text('Restore stopped. Previous changes are kept. Compare again before retrying.'));
            message.push(text(data.error === 'unconfirmed' ? 'No confirmation within 15 seconds.'
                : messages[data.error] || 'The zone list could not be verified.'));
            if (zones.some(([, step]) => step === 'unverified')) {
                message.push(text('An unconfirmed write may already have reached the sensor.'));
            }
        } else if (data.phase === 'done') {
            message.push(text('Restore complete. The full zone list was verified.'));
        } else if (current) {
            message.push(text('Zone') + ' ' + current[0] + ' · ' + text(steps[current[1]]));
        } else {
            message.push(text('Checking the sensor again…'));
        }
        element('restoreProgress').max = zones.length;
        element('restoreProgress').value = done;
        element('restoreCount').textContent = text('Restored zones: {done} of {total}').replace('{done}', done).replace('{total}', zones.length);
        element('restoreResult').dataset.stopped = String(stopped);
        element('restoreResult').textContent = message.join('\n');
        element('restoreSteps').replaceChildren(...zones.map(([id, step]) => {
            const item = document.createElement('li');
            if (current?.[0] === id) item.setAttribute('aria-current', 'step');
            item.textContent = text('Zone') + ' ' + id + ' · ' + text(steps[step]);
            return item;
        }));
    }

    for (const box of [labels, foreign, mounting]) box.addEventListener('change', redraw);
    return {show, render, request, progress};
}

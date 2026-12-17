const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {runInNewContext} = require('node:vm');

const source = ['grid.js', 'zoneComparison.js', 'zoneRestore.js', 'backupManager.js', 'editor.js'].map(file =>
    readFileSync(join(__dirname, '../FP400ZoneEditor', file), 'utf8')).join('\n');

function openEditor(software = null) {
    const zone = {zone_id: 1, mask_hex: '80' + '00'.repeat(39), enabled: true};
    const state = {
        scope: 'device', media: 0, native: software === null, software, revision: 'r1',
        pending: false, labels: {}, mounting: {}, zones: [zone]
    };
    const elements = new Map();
    const commands = [];
    let responseTimeout;
    const canvasContext = new Proxy({
        getTransform: () => ({transformPoint: point => point}),
        measureText: text => ({width: text.length})
    }, {get: (target, key) => target[key] ?? (() => {})});
    const makeElement = () => ({
        handlers: {}, dataset: {}, style: {setProperty() {}}, value: '', textContent: '',
        disabled: false, checked: false, width: 480, height: 600, clientWidth: 480, clientHeight: 600,
        append(...children) { this.children = (this.children ?? []).concat(children); },
        replaceChildren(...children) { this.children = children; },
        setAttribute() {}, focus() {}, closest() { return this; },
        showModal() { this.open = true; },
        close() { this.open = false; this.handlers.close?.(); },
        querySelector() { return element('canvas'); },
        getContext() { return canvasContext; },
        addEventListener(name, callback) { this.handlers[name] = callback; },
        click() { if (!this.disabled) this.handlers.click?.(); }
    });
    function element(id) {
        if (!elements.has(id)) elements.set(id, makeElement());
        return elements.get(id);
    }
    element('status').parentElement = makeElement();
    element('initialState').textContent = JSON.stringify(state);
    const sandbox = {
        document: {body: makeElement(), documentElement: {}, getElementById: element,
            querySelectorAll: () => [], createElement: makeElement},
        getComputedStyle: () => ({color: '#fff'}),
        requestAction: (action, data) => commands.push([action, JSON.parse(data)]),
        setTimeout: callback => { responseTimeout = callback; return 1; },
        clearTimeout: () => { responseTimeout = undefined; },
        setInterval() {}, TextDecoder
    };
    sandbox.window = sandbox;
    runInNewContext(source, sandbox);

    function openBackups(items = []) {
        element('backups').click();
        const [action, request] = commands.pop();
        assert.equal(action, 'ListNativeZoneBackups');
        sandbox.handleMessage({...state, statusMode: 'backups', status: 'backup_list',
            requestId: request.requestId, page: 1, pages: 1, items});
    }

    return {
        element, commands, zone, openBackups,
        reply: fields => sandbox.handleMessage({...state, ...fields}),
        expire: () => responseTimeout()
    };
}

function reviewRestore(nameOnly = false) {
    const editor = openEditor();
    const {openBackups, element, commands, reply, zone} = editor;
    openBackups([{valid: true, id: 'one', digest: 'exact', created: '2026-01-01T10:00:00Z', count: 2}]);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('compareBackup').click();
    const saved = {...zone, label: 'Desk'};
    const rows = [{zone_id: 1, saved, current: zone, changes: ['label']}];
    if (!nameOnly) rows.push({zone_id: 2, saved: {...saved, zone_id: 2, label: ''}, localLabel: 'Keep', current: null, changes: ['missing']});
    reply({requestId: commands.pop()[1].requestId, statusMode: 'backups', status: 'comparison_ready', comparison: {
        token: 'selection', rows, mountingChanges: nameOnly ? [] : ['direction'], mountingUnknown: [], foreign: !nameOnly,
        sourceIEEE: 'abc', targetIEEE: 'def', created: '2026-01-01T10:00:00Z', checked: '2026-01-02T10:00:00Z'
    }});
    assert.equal(element('reviewRestore').disabled, true);
    element('selectChanged').click();
    element('reviewRestore').click();
    assert.equal(element('restoreReview').hidden, false);
    return editor;
}

test('restore requires separate confirmations, supports cancellation and excludes deselected labels', () => {
    const {element, commands, reply} = reviewRestore();
    assert.match(element('restoreWarning').textContent, /abc → def/);
    assert.match(element('restoreSummary').textContent, /Zones 1, 2/);
    assert.match(element('restoreSummary').textContent, /Names to change · 2/);
    assert.match(element('restoreSummary').textContent, /Zone 2 · Keep → —/);
    element('cancelRestore').click();
    assert.equal(element('comparison').hidden, false);
    assert.equal(commands.length, 0);
    element('reviewRestore').click();
    const confirm = element('confirmRestore');
    assert.equal(confirm.disabled, true);
    element('restoreForeign').checked = true;
    element('restoreForeign').handlers.change();
    assert.equal(confirm.disabled, true);
    element('restoreMounting').checked = true;
    element('restoreMounting').handlers.change();
    assert.equal(confirm.disabled, false);
    element('restoreLabels').checked = false;
    element('restoreLabels').handlers.change();
    assert.match(element('restoreSummary').textContent, /^Zones 2\n/);
    assert.doesNotMatch(element('restoreSummary').textContent, /Keep/);
    confirm.click();
    confirm.click();
    assert.equal(commands.length, 1);
    const [action, fields] = commands.pop();
    assert.equal(action, 'RestoreNativeZones');
    assert.deepEqual(fields, {scope: 'device', requestId: fields.requestId, token: 'selection', zones: [2],
        labels: false, confirmed: true, confirmForeign: true, confirmMounting: true});
    const packet = {statusMode: 'backups', requestId: fields.requestId, status: 'restore_progress'};
    reply({...packet, requestId: 'old', phase: 'preflight', zones: {2: 'waiting'}});
    assert.equal(element('restoreReport').hidden, true);
    reply({...packet, phase: 'preflight', zones: {2: 'waiting'}});
    assert.equal(element('restoreReport').hidden, false);
    assert.equal(element('closeBackup').disabled, true);
    reply({...packet, phase: 'checking', zones: {2: 'checking'}});
    assert.equal(element('restoreProgress').value, 0);
    assert.match(element('restoreResult').textContent, /Checking the full zone list/);
    reply({...packet, status: 'restore_finished', phase: 'done', zones: {2: 'restored'}});
    assert.equal(element('closeBackup').disabled, false);
    assert.equal(element('restoreProgress').value, 1);
    element('compareAfterRestore').click();
    assert.equal(commands[0][0], 'CompareNativeZoneBackup');
});

test('restore reports partial success and never retries after a missing confirmation', () => {
    const {element, commands, reply} = reviewRestore();
    for (const id of ['restoreForeign', 'restoreMounting']) {
        element(id).checked = true;
        element(id).handlers.change();
    }
    element('confirmRestore').click();
    const requestId = commands.pop()[1].requestId;
    reply({requestId, statusMode: 'backups', status: 'restore_finished', phase: 'stopped',
        error: 'unconfirmed', zones: {1: 'restored', 2: 'unverified'}});
    assert.equal(element('restoreProgress').value, 1);
    assert.equal(element('restoreProgress').max, 2);
    assert.match(element('restoreResult').textContent, /15 seconds/);
    assert.match(element('restoreSteps').children[1].textContent, /Not confirmed/);
    assert.equal(commands.length, 0);
});

test('restore blocks empty name-only selections and handles lost progress updates', () => {
    const {element, commands, expire} = reviewRestore(true);
    element('restoreLabels').checked = false;
    element('restoreLabels').handlers.change();
    assert.equal(element('confirmRestore').disabled, true);
    element('restoreLabels').checked = true;
    element('restoreLabels').handlers.change();
    element('confirmRestore').click();
    assert.equal(commands.length, 1);
    expire();
    assert.deepEqual(commands[1], ['GetNativeRestoreStatus', {scope: 'device', requestId: commands[0][1].requestId}]);
    expire();
    assert.match(element('backupFileStatus').textContent, /may still be running/);
    assert.equal(element('closeBackup').disabled, false);
    assert.equal(element('restoreReview').hidden, true);
});


test('restore recovers the last report without repeating a write after losing progress updates', () => {
    const {element, commands, reply, expire} = reviewRestore(true);
    element('confirmRestore').click();
    const requestId = commands[0][1].requestId;
    const packet = {requestId, statusMode: 'backups'};
    reply({...packet, status: 'restore_progress', phase: 'preflight', zones: {1: 'waiting'}});
    expire();
    assert.deepEqual(commands.map(([action]) => action), ['RestoreNativeZones', 'GetNativeRestoreStatus']);
    reply({...packet, status: 'restore_finished', phase: 'stopped', error: 'label_failed', zones: {1: 'label_failed'}});
    assert.match(element('restoreSteps').children[0].textContent, /Name not verified/);
    assert.match(element('restoreResult').textContent, /local name/);
    assert.equal(element('restoreProgress').value, 0);
    assert.equal(element('closeBackup').disabled, false);
    reply({...packet, status: 'restore_progress', phase: 'preflight', zones: {1: 'waiting'}});
    assert.equal(element('closeBackup').disabled, false);
});

test('comparison shows only the requested mask and never selects sensor-only or identical rows', () => {
    const {openBackups, element, commands, reply, zone} = openEditor();
    const saved = {...zone, label: '<b>Desk</b>'};
    openBackups([{valid: true, id: 'one', digest: 'exact', created: '2026-01-01T10:00:00Z', count: 3}]);
    assert.equal(element('compareBackup').disabled, true);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('compareBackup').click();
    const [action, fields] = commands[0];
    assert.equal(action, 'CompareNativeZoneBackup');
    assert.deepEqual(fields, {scope: 'device', id: 'one', digest: 'exact', requestId: fields.requestId});
    const data = {requestId: fields.requestId, statusMode: 'backups'};
    reply({...data, status: 'comparison_pending'});
    assert.equal(element('compareBackup').disabled, true);
    const ready = {...data, status: 'comparison_ready', comparison: {
        rows: [
            {zone_id: 1, saved, current: {...zone, mask_hex: '40' + '00'.repeat(39)}, changes: ['mask', 'label']},
            {zone_id: 2, saved, current: null, changes: ['missing']},
            {zone_id: 3, saved: null, current: zone, changes: ['sensor_only']},
            {zone_id: 4, saved, current: saved, changes: []}
        ],
        mountingChanges: ['direction'], mountingUnknown: ['height'], foreign: true,
        created: '2026-01-01T10:00:00Z', checked: '2026-01-02T10:00:00Z'
    }};
    reply({...ready, requestId: 'other'});
    assert.equal(element('comparison').hidden, true);
    reply(ready);
    assert.equal(element('comparison').hidden, false);
    assert.match(element('comparisonWarning').textContent, /another FP400[\s\S]*Direction/);
    assert.match(element('comparisonZone').textContent, /<b>Desk<\/b>/);
    const rows = element('comparisonRows').children;
    const flags = () => Array.from(rows, tr => tr.children[0].children[0].children[0].checked);
    const cells = () => element('comparisonGrid').children;
    assert.equal(cells().length, 320);
    assert.equal(cells()[319].dataset.cell, 'added');
    assert.equal(cells()[318].dataset.cell, 'removed');
    assert.deepEqual(flags(), [false, false, false, false]);
    element('selectMissing').click();
    assert.deepEqual(flags(), [false, true, false, false]);
    element('selectChanged').click();
    assert.deepEqual(flags(), [true, true, false, false]);
    rows[2].children[3].children[0].click();
    assert.equal(cells()[319].dataset.cell, 'kept');
    element('clearComparison').click();
    assert.deepEqual(flags(), [false, false, false, false]);
    assert.equal(commands.length, 1);
    element('selectChanged').click();
    element('repeatComparison').click();
    assert.equal(element('comparison').hidden, true);
    reply(ready);
    assert.equal(element('comparison').hidden, true);
    reply({...ready, requestId: commands[1][1].requestId});
    assert.match(element('comparisonCount').textContent, /0$/);
    element('backToBackups').click();
    assert.equal(element('backupLibrary').hidden, false);
    assert.equal(commands.length, 2);
});

test('comparison timeout, changed file and empty comparisons never show old rows', () => {
    const {openBackups, element, commands, reply, expire} = openEditor();
    openBackups([{valid: true, id: 'one', digest: 'a', created: '2026-01-01T10:00:00Z', count: 0}]);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('compareBackup').click();
    expire();
    assert.match(element('backupFileStatus').textContent, /No direct response/);
    element('compareBackup').click();
    reply({statusMode: 'backups', status: 'comparison_ready', requestId: commands.at(-1)[1].requestId,
        comparison: {rows: [], mountingChanges: [], mountingUnknown: []}});
    assert.equal(element('comparisonLayout').hidden, true);
    assert.match(element('comparisonSummary').textContent, /empty/);
    element('repeatComparison').click();
    reply({statusMode: 'backups', status: 'backup_changed', requestId: commands.at(-1)[1].requestId});
    assert.equal(element('comparison').hidden, true);
    assert.equal(commands.at(-1)[0], 'ListNativeZoneBackups');
});

test('backup selection, cancellation and deletion bind confirmation to one unchanged file', () => {
    const {openBackups, element, commands, reply} = openEditor();
    const row = {valid: true, id: 'one', digest: 'exact', created: '2026-01-01T10:00:00Z', comment: '<b>Item</b>', count: 2};
    openBackups([row]);
    assert.equal(element('deleteBackup').disabled, true);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('deleteBackup').click();
    assert.match(element('deleteSummary').textContent, /<b>Item<\/b>/);
    element('cancelBackupReview').click();
    assert.equal(commands.length, 0);
    element('deleteBackup').click();
    element('confirmDeleteBackup').click();
    element('confirmDeleteBackup').click();
    assert.equal(commands.length, 1);
    const [action, fields] = commands[0];
    assert.equal(action, 'DeleteNativeZoneBackup');
    assert.deepEqual(fields, {scope: 'device', id: 'one', digest: 'exact', requestId: fields.requestId, confirmed: true});
    reply({statusMode: 'backups', status: 'backup_deleted', requestId: 'another-tile'});
    assert.equal(commands.length, 1);
    reply({statusMode: 'backups', status: 'backup_deleted', requestId: fields.requestId});
    assert.equal(commands[1][0], 'ListNativeZoneBackups');
});

test('backup import previews a bounded file and needs separate approvals for a different device and an empty list', async () => {
    const {openBackups, element, commands, reply} = openEditor();
    openBackups();
    const file = element('backupFile');
    file.files = [{size: 32769}];
    await file.handlers.change();
    assert.equal(commands.length, 0);
    assert.match(element('backupFileStatus').textContent, /32 KiB/);
    file.files = [{size: 2, arrayBuffer: async () => Buffer.from('{}')}];
    await file.handlers.change();
    assert.equal(commands[0][0], 'PreviewNativeZoneImport');
    assert.equal(commands[0][1].content, '{}');
    reply({statusMode: 'backups', status: 'import_ready', requestId: commands[0][1].requestId,
        preview: {token: 't', device: {name: 'Old', ieee: 'other'}, zones: [], foreign: true, created: '2026-01-01T10:00:00Z'}});
    assert.equal(element('confirmImportBackup').disabled, true);
    element('confirmForeign').checked = true;
    element('confirmForeign').handlers.change();
    assert.equal(element('confirmImportBackup').disabled, true);
    element('confirmEmptyImport').checked = true;
    element('confirmEmptyImport').handlers.change();
    element('confirmImportBackup').click();
    assert.equal(commands[1][0], 'ImportNativeZoneBackup');
    assert.deepEqual(commands[1][1], {scope: 'device', requestId: commands[1][1].requestId,
        token: 't', confirmForeign: true, confirmEmpty: true});
});

test('backup export ignores responses for another request and releases the dialog on timeout', () => {
    const {openBackups, element, commands, reply, expire} = openEditor();
    openBackups([{id: 'one', valid: true, digest: 'abc', count: 0, created: '2026-01-01T10:00:00Z'}]);
    const radio = element('backupList').children[0].children[0];
    radio.checked = true;
    radio.handlers.change();
    element('exportBackup').click();
    assert.equal(commands[0][0], 'ExportNativeZoneBackup');
    reply({statusMode: 'backups', requestId: 'foreign', status: 'export_ready', content: '{}'});
    assert.equal(element('exportBackup').disabled, true);
    expire();
    assert.equal(element('exportBackup').disabled, false);
    assert.match(element('backupFileStatus').textContent, /Refresh the list/);
});

test('native backups require a direct preview and send only the confirmation and comment', () => {
    const {element, commands, reply, zone, openBackups} = openEditor();
    openBackups();
    assert.equal(element('backupDialog').open, true);
    assert.equal(commands.length, 0);
    element('startBackup').click();
    assert.equal(commands[0][0], 'PreviewNativeZoneBackup');
    reply({pending: true});
    assert.equal(element('saveBackup').disabled, true);
    reply({status: 'backup_ready', zones: [], backup: {token: 'a', zones: [{...zone, label: '<b>Desk</b>'}]}});
    assert.match(element('backupZones').children[0].textContent, /<b>Desk<\/b>.*Active/);
    element('backupComment').value = 'Before update';
    element('saveBackup').click();
    element('saveBackup').click();
    assert.deepEqual(commands.slice(1), [['SaveNativeZoneBackup', {scope: 'device', token: 'a', comment: 'Before update', confirmEmpty: false}]]);
    reply({status: 'backup_saved'});
    assert.match(element('backupStatus').textContent, /saved/);
    assert.equal(element('saveBackup').disabled, true);
    assert.equal(openEditor({zones: []}).element('backups').hidden, true);
});

test('backup dialog protects drafts, handles timeouts and requires explicit approval for no zones', () => {
    const {element, commands, reply, expire, openBackups} = openEditor();
    element('label').value = 'Draft';
    element('label').handlers.input();
    openBackups();
    assert.equal(element('startBackup').disabled, true);
    assert.match(element('backupStatus').textContent, /draft/);
    element('closeBackup').click();
    assert.equal(element('label').value, 'Draft');
    element('discard').click();
    openBackups();
    element('startBackup').click();
    reply({pending: true});
    expire();
    assert.match(element('backupStatus').textContent, /Extension/);
    element('startBackup').click();
    reply({status: 'backup_ready', backup: {token: 'b', zones: []}});
    assert.equal(element('confirmEmptyField').hidden, false);
    assert.equal(element('saveBackup').disabled, true);
    element('confirmEmpty').checked = true;
    element('confirmEmpty').handlers.change();
    element('saveBackup').click();
    assert.equal(commands.at(-1)[1].confirmEmpty, true);
    reply({status: 'backup_failed'});
    assert.equal(element('saveBackup').disabled, false);
    element('closeBackup').click();
    openBackups();
    assert.equal(element('saveBackup').disabled, true);
});

for (const missingReply of [true, false]) {
    test(missingReply ? 'a missing final reply releases the native editor at its timeout'
        : 'a server timeout allows reading despite the unsaved native draft', () => {
        const editor = openEditor();
        const {element, commands, zone} = editor;
        element('enabled').checked = false;
        element('enabled').handlers.change();
        element('write').click();
        assert.deepEqual(commands.map(([action]) => action), ['WriteNativeZone']);
        assert.equal(commands[0][1].enabled, false);

        editor.reply({pending: true});
        assert.equal(element('read').disabled, true, 'Protect the write while confirmation is pending');
        if (missingReply) {
            editor.expire();
            editor.reply({pending: true});
        } else {
            editor.reply({status: 'unconfirmed', revision: null});
        }
        assert.match(element('status').textContent, /Read the zones again/);
        assert.equal(element('read').disabled, false);
        assert.equal(element('write').disabled, true);

        element('read').click();
        assert.deepEqual(commands.map(([action]) => action), ['WriteNativeZone', 'ReadNativeZones']);
        editor.reply({status: 'reported', revision: 'r2', zones: [{...zone, enabled: false}]});
        assert.equal(element('enabled').disabled, false);
        assert.equal(element('enabled').checked, false);
        assert.equal(element('discard').disabled, true, 'A matching report resolves the draft');
    });
}

test('a free native zone offers activation only after drawing an area', () => {
    const {element, commands} = openEditor();
    const zoneButtons = element('zones').children;
    zoneButtons[1].click();
    assert.equal(element('enabled').disabled, true);
    assert.equal(element('zoneEnabledField').hidden, true);
    assert.equal(element('discard').disabled, true);
    assert.equal(zoneButtons[0].disabled, false);

    element('plan').handlers.click({detail: 0});
    assert.equal(element('zoneEnabledField').hidden, false);
    assert.equal(element('enabled').disabled, false);
    element('enabled').checked = false;
    element('enabled').handlers.change();
    element('undo').click();
    assert.equal(element('enabled').checked, true);
    assert.equal(element('discard').disabled, true);
    assert.equal(zoneButtons[0].disabled, false);

    element('plan').handlers.click({detail: 0});
    element('label').value = 'Dusche';
    element('label').handlers.input();
    element('enabled').checked = false;
    element('enabled').handlers.change();
    element('undo').click();
    assert.equal(element('label').value, 'Dusche');
    assert.equal(element('write').disabled, true);

    element('plan').handlers.click({detail: 0});
    element('enabled').checked = false;
    element('enabled').handlers.change();
    element('write').click();
    assert.equal(commands[0][0], 'WriteNativeZone');
    assert.equal(commands[0][1].zone_id, 2);
    assert.equal(commands[0][1].enabled, false);
    assert.equal(commands[0][1].label, 'Dusche');
});

test('rereading an old native zone after a timeout preserves the draft for a retry', () => {
    const {element, commands, reply, zone} = openEditor();
    element('label').value = 'Dusche';
    element('enabled').checked = false;
    element('plan').handlers.click({detail: 0});
    element('write').click();
    const originalWrite = commands[0][1];
    assert.notEqual(originalWrite.mask_hex, zone.mask_hex);
    assert.equal(originalWrite.enabled, false);
    assert.equal(originalWrite.label, 'Dusche');

    reply({status: 'unconfirmed', revision: null});
    element('read').click();
    reply({status: 'unconfirmed', revision: null});
    assert.equal(element('read').disabled, false);
    assert.equal(element('write').disabled, true);
    assert.equal(element('label').value, 'Dusche');

    element('read').click();
    reply({status: 'reported', revision: 'r2', zones: [zone, {...zone, zone_id: 2}]});
    assert.deepEqual(commands.map(([action]) => action), ['WriteNativeZone', 'ReadNativeZones', 'ReadNativeZones']);
    assert.equal(element('label').value, 'Dusche');
    assert.equal(element('enabled').checked, false);
    assert.equal(element('undo').disabled, false);
    assert.equal(element('write').disabled, false);

    element('write').click();
    assert.deepEqual(commands[3], ['WriteNativeZone', {...originalWrite, revision: 'r2'}]);
    reply({status: 'reported', revision: 'r3', labels: {1: 'Dusche'},
        zones: [{...zone, mask_hex: originalWrite.mask_hex, enabled: false}]});
    assert.equal(element('discard').disabled, true);
});

test('software polls redraw for occupancy and count changes even with the same revision', () => {
    const software = {revision: 's1', zones: [{
        zone_id: 1, rectangle: {x_min: 0, x_max: 50, y_min: 100, y_max: 150}, occupancy: false, count: 0
    }]};
    const {element, reply} = openEditor(software);
    let renders = 0;
    Object.defineProperty(element('device'), 'textContent', {set() { ++renders; }});
    const poll = fields => reply({statusMode: 'software_poll', software: {
        ...software, zones: [{...software.zones[0], ...fields}]
    }});
    poll({});
    assert.equal(renders, 0);
    poll({occupancy: true});
    poll({occupancy: true, count: 2});
    poll({occupancy: true, count: 2});
    assert.equal(renders, 2);
});

test('software-zone removal lists references in the tile before confirmation', () => {
    const software = {revision: 's1', zones: [1, 2].map(zone_id => ({
        zone_id, rectangle: {x_min: 0, x_max: 50, y_min: 100, y_max: 150}
    }))};
    const {element, commands, reply} = openEditor(software);
    const target = {scope: 'device', zone_id: 1, revision: 's1'};
    const report = {statusMode: 'software_removal_preview', softwareRemoval: {zone: 1, last: 2, references: [
        {zone: 2, field: 'count', id: 43210, path: 'Bathroom\\Light', type: 'flow', use: 'condition', line: null}
    ]}};

    element('remove').click();
    assert.deepEqual(commands, [['PreviewSoftwareZoneRemoval', target]]);
    assert.equal(element('remove').disabled, true);
    reply(report);
    assert.equal(element('softwareRemoval').open, true);
    assert.equal(element('removalMove').textContent, 'Zone 2 becomes zone 1.');
    assert.equal(element('removalSummary').textContent, 'One reference found.');
    assert.equal(element('removalReferences').children[0].children[0].textContent, 'Bathroom\\Light');
    assert.equal(element('removalReferences').children[0].children[1].textContent, 'Flow script · #43210 · Condition · Zone 2 · Target count');
    element('cancelSoftwareRemoval').click();
    assert.equal(element('softwareRemoval').open, false);
    assert.equal(commands.length, 1);

    element('remove').click();
    reply(report);
    element('confirmSoftwareRemoval').click();
    assert.deepEqual(commands.slice(1), [
        ['PreviewSoftwareZoneRemoval', target],
        ['RemoveSoftwareZone', {...target, confirm_shift: true}]
    ]);
});

test('preview of the last software zone shows an empty search without a renumbering notice', () => {
    const software = {revision: 's1', zones: [{zone_id: 1, rectangle: {x_min: 0, x_max: 50, y_min: 100, y_max: 150}}]};
    const {element, reply} = openEditor(software);
    element('remove').click();
    reply({statusMode: 'software_removal_preview', softwareRemoval: {zone: 1, last: 1, references: []}});
    assert.equal(element('softwareRemoval').open, true);
    assert.equal(element('removalMove').hidden, true);
    assert.equal(element('removalSummary').textContent, 'No direct references found.');
});

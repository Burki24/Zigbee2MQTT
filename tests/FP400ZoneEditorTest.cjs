const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {runInNewContext} = require('node:vm');

const source = ['grid.js', 'editor.js'].map(file =>
    readFileSync(join(__dirname, '../FP400ZoneEditor', file), 'utf8')).join('\n');

function openEditor() {
    const zone = {zone_id: 1, mask_hex: '80' + '00'.repeat(39), enabled: true};
    const state = {
        scope: 'device', media: 0, native: true, software: null, revision: 'r1',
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
        append() {}, setAttribute() {}, closest() { return this; },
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
        setInterval() {}
    };
    sandbox.window = sandbox;
    runInNewContext(source, sandbox);

    return {
        element, commands, zone,
        reply: fields => sandbox.handleMessage({...state, ...fields}),
        expire: () => responseTimeout()
    };
}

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

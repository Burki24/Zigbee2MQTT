const assert = require('node:assert/strict');
const {EventEmitter} = require('node:events');
const {test} = require('node:test');
const fs = require('node:fs');
const path = require('node:path');

function createHarness(filename, baseTopic, devices = [], adapter = {}) {
    const Extension = require(path.join(__dirname, '..', 'libs', filename));
    const published = [], errors = [], resolved = [];
    const mqtt = {
        subscribe() { throw new Error('No additional MQTT subscriptions allowed'); },
        async publish(topic, payload, options) {
            published.push({topic, payload: JSON.parse(payload), ...(options?.clientOptions ? {options} : {})});
        }
    };
    const group = {friendly_name: 'Floor/Lights', ID: 3, devices: [], options: {friendly_name: 'Floor/Lights'}, zh: {groupID: 3, members: []}};
    group.devices = devices.map(device => `${device.ieeeAddr}/1`);
    group.zh.members = devices.map(device => ({deviceIeeeAddress: device.ieeeAddr, ID: 1}));
    const zigbee = {
        zhController: {adapter},
        deviceByNetworkAddress(address) { return devices.find(device => device.zh.networkAddress === address); },
        devicesIterator() { return devices; },
        groupsIterator() { return []; },
        resolveEntity(name) {
            resolved.push(name);
            return name === 'Floor/Lights' ? group : devices.find(device => device.name === name || device.ieeeAddr === name);
        }
    };
    const settings = {get() { return {mqtt: {base_topic: baseTopic}}; }, getGroups() { return [group]; }};
    const logger = {info() {}, error(message) { errors.push(message); }};
    const events = {on() {}, onMQTTMessage() {}, removeListeners() {}};
    const extension = filename === 'IPSymconExtension.js'
        ? new Extension(zigbee, mqtt, {}, () => {}, events, settings, logger)
        : new Extension(zigbee, mqtt, {}, () => {}, events, null, null, null, settings, logger);
    return {extension, mqtt, published, errors, resolved, group};
}

const fp400Address = '0x00158d0000000012';
const fp400Request = 'house/z2m/SymconExtension/request/getFP400Zones/' + fp400Address;
const fp400Transaction = '0123456789abcdef01234567';

function zoneRecord(id, enabled = 1) {
    return [
        {elmType: 0x20, elmVal: id}, {elmType: 0x30, elmVal: 0},
        {elmType: 0x41, elmVal: Buffer.alloc(40, id)}, {elmType: 0x10, elmVal: enabled}
    ];
}

function fp400Harness(read, model = 'FP400') {
    const calls = [];
    const device = {
        ieeeAddr: fp400Address, definition: {model},
        zh: {getEndpoint(id) {
            assert.equal(id, 1);
            return {async read(...args) { calls.push(args); return read(); }};
        }}
    };
    const h = createHarness('IPSymconExtension2.js', 'house/z2m', [device]);
    h.extension.state = {get() { throw new Error('must not read the cache'); }};
    const request = (transaction = fp400Transaction, topic = fp400Request) =>
        h.extension.onMQTTMessage({topic, message: JSON.stringify({transaction})});
    return {...h, request, calls};
}

test('FP400 direct read uses endpoint 1 and publishes only the returned records for this transaction', async () => {
    const h = fp400Harness(() => ({zones: [zoneRecord(8, 0), zoneRecord(1)]}));
    await h.request();
    assert.deepEqual(h.calls, [['aqaraFp400Config', ['zones'], {manufacturerCode: 0x115f}]]);
    assert.deepEqual(h.published, [{
        topic: 'SymconExtension/response/getFP400Zones/' + fp400Address,
        payload: {
            transaction: fp400Transaction, ieee_address: fp400Address, status: 'ok',
            native_zones: [
                {zone_id: 8, mask_hex: '08'.repeat(40), enabled: false},
                {zone_id: 1, mask_hex: '01'.repeat(40), enabled: true}
            ]
        },
        options: {clientOptions: {retain: false}}
    }]);
    const empty = fp400Harness(() => ({zones: []}));
    await empty.request();
    assert.deepEqual(empty.published[0].payload.native_zones, []);
});

test('FP400 direct read rejects incomplete or ambiguous results without publishing a partial list', async () => {
    const badMask = zoneRecord(2);
    badMask[2].elmVal = Buffer.alloc(39);
    const badType = zoneRecord(2);
    badType[3].elmType = 0x20;
    const emptyMask = zoneRecord(1);
    emptyMask[2].elmVal.fill(0);
    for (const zones of [undefined, {}, [zoneRecord(1), badMask], [emptyMask], [badType], [zoneRecord(2, 255)],
        [zoneRecord(1), zoneRecord(1)], [zoneRecord(9)], [zoneRecord(0)], [[]]]) {
        const h = fp400Harness(() => ({zones}));
        await h.request();
        assert.deepEqual(h.published[0].payload, {
            transaction: fp400Transaction, ieee_address: fp400Address, status: 'error', error: 'invalid_zones'
        });
    }
    const failed = fp400Harness(() => { throw new Error('radio timeout'); });
    await failed.request();
    assert.equal(failed.published[0].payload.error, 'read_failed');
    assert.equal(failed.published[0].payload.native_zones, undefined);
});

test('extended FP400 read retrieves all three masks separately and preserves excluded bits', async () => {
    const replies = [{zones: []}, {entryExitRegion: Buffer.from([0x80])},
        {interferenceRegion: Buffer.alloc(40)}, {monitoringRegion: Buffer.from('00'.repeat(39) + '01', 'hex')}];
    const h = fp400Harness(() => replies.shift());
    await h.extension.onMQTTMessage({topic: fp400Request, message: JSON.stringify({transaction: fp400Transaction, areas: true})});
    assert.deepEqual(h.calls, ['zones', 'entryExitRegion', 'interferenceRegion', 'monitoringRegion']
        .map(name => ['aqaraFp400Config', [name], {manufacturerCode: 0x115f}]));
    assert.deepEqual(h.published[0].payload.areas, {
        entry_exit_mask_hex: '80' + '00'.repeat(39), interference_mask_hex: '00'.repeat(40),
        edge_mask_hex: '00'.repeat(39) + '01'
    });
    assert.equal(h.published[0].options.clientOptions.retain, false);
});

test('extended FP400 read never returns partial data or assumes missing fields mean empty', async () => {
    for (const bad of [null, undefined, '00', [], Buffer.alloc(41)]) {
        const replies = [{zones: []}, {entryExitRegion: Buffer.alloc(40)}, {interferenceRegion: bad}];
        const h = fp400Harness(() => replies.shift());
        await h.extension.onMQTTMessage({topic: fp400Request, message: JSON.stringify({transaction: fp400Transaction, areas: true})});
        assert.equal(h.published[0].payload.error, 'invalid_areas');
        assert.equal(h.published[0].payload.areas, undefined);
        assert.equal(h.published[0].payload.native_zones, undefined);
    }
});

test('FP400 direct read requires a known FP400, exact route and valid command ID', async () => {
    const h = fp400Harness(() => ({zones: []}), 'FP1E');
    for (const tx of [null, 123, [], 'invalid']) await h.request(tx);
    await h.request(fp400Transaction, fp400Request + '/other');
    await h.request(fp400Transaction, fp400Request.replace('house/', 'wrong/'));
    assert.equal(h.resolved.length, 0);
    assert.equal(h.published.length, 0);
    await h.request();
    assert.equal(h.published[0].payload.error, 'unavailable');
    assert.equal(h.calls.length, 0);
});

test('IPSymconExtension2.js publishes Z-Stack paths in device-to-coordinator order', async () => {
    const znp = new EventEmitter();
    const ieee = '0x00124b0000000123';
    const h = createHarness('IPSymconExtension2.js', 'house/z2m', [
        {ieeeAddr: ieee, name: 'Kitchen/Sensor', zh: {networkAddress: 0x1111}},
        {name: 'Kitchen/Plug', zh: {networkAddress: 0x2222}}
    ], {znp});
    const notify = (relaylist, fields = {}, command = 'srcRtgInd') => znp.emit('received', {
        command: {name: command},
        payload: {dstaddr: 0x1111, relaycount: relaylist.length, relaylist, ...fields}
    });

    await h.extension.start();
    await h.extension.start();
    notify([0x2222], {}, 'other');
    notify([0x2222], {dstaddr: 0xDEAD});
    notify([0x2222], {relaycount: 2});
    notify([0x2222, 0x2222]);
    notify([0x0000]);
    assert.equal(h.published.length, 0);

    const since = Date.now();
    notify([0x2222, 0x3333]);
    assert.equal(h.published.length, 1);
    assert.equal(h.published[0].topic, `SymconExtension/route/${ieee}`);
    assert.equal(h.published[0].payload.ieee_address, ieee);
    assert.ok(h.published[0].payload.observed_at >= since);
    assert.deepEqual(h.published[0].payload.hops, [
        {network_address: 0x2222, name: 'Kitchen/Plug'},
        {network_address: 0x3333, name: ''}
    ]);
    assert.equal(h.published[0].options.clientOptions.retain, true);
    notify([]);
    assert.deepEqual(h.published[1].payload.hops, []);

    await h.extension.stop();
    assert.equal(znp.listenerCount('received'), 0);
    notify([0x2222]);
    assert.equal(h.published.length, 2);
});

test('IPSymconExtension2.js observes Ember route records and restores the original handler', async () => {
    const handled = [];
    const ieee = '0x00124B0000000123';
    const original = function (...args) {
        handled.push({receiver: this, args});
        return 'original';
    };
    const ezsp = Object.create({ezspIncomingRouteRecordHandler: original});
    const h = createHarness('IPSymconExtension2.js', 'house/z2m', [
        {name: 'Router closer to coordinator', zh: {networkAddress: 0x2222}},
        {name: 'Router closer to device', zh: {networkAddress: 0x3333}}
    ], {ezsp});
    const notify = (relays, sourceIeee = ieee, count = relays.length) =>
        ezsp.ezspIncomingRouteRecordHandler(0x1111, sourceIeee, 240, -63, count, relays);

    await h.extension.start();
    await h.extension.start();

    notify([0x3333], '0x0000000000000000');
    notify([0x3333], ieee, 2);
    assert.equal(h.published.length, 0);
    assert.equal(notify([0x3333, 0x2222]), 'original');
    assert.equal(handled[2].receiver, ezsp);
    assert.deepEqual(handled[2].args, [0x1111, ieee, 240, -63, 2, [0x3333, 0x2222]]);
    assert.equal(h.published.length, 1);
    assert.equal(h.published[0].topic, `SymconExtension/route/${ieee.toLowerCase()}`);
    assert.equal(h.published[0].payload.ieee_address, ieee.toLowerCase());
    assert.deepEqual(h.published[0].payload.hops, [
        {network_address: 0x3333, name: 'Router closer to device'},
        {network_address: 0x2222, name: 'Router closer to coordinator'}
    ]);
    assert.equal(h.published[0].options.clientOptions.retain, true);
    notify([]);
    assert.deepEqual(h.published[1].payload.hops, []);

    await h.extension.stop();
    assert.equal(ezsp.ezspIncomingRouteRecordHandler, original);
    assert.equal(Object.hasOwn(ezsp, 'ezspIncomingRouteRecordHandler'), false);
    notify([0x3333]);
    assert.equal(handled.length, 5);
    assert.equal(h.published.length, 2);
});

test('IPSymconExtension2.js rate-limits unchanged routes independently for each device', async (t) => {
    let elapsed = 0;
    const epoch = 1795767600000;
    t.mock.method(performance, 'now', () => elapsed);
    t.mock.method(Date, 'now', () => epoch + elapsed);
    const ezsp = {ezspIncomingRouteRecordHandler() {}};
    const h = createHarness('IPSymconExtension2.js', 'house/z2m', [], {ezsp});
    const first = '0x00124b0000000123';
    const second = '0x00124b0000000456';
    const record = (ieee, address, relays) => ezsp.ezspIncomingRouteRecordHandler(address, ieee, 240, -63, relays.length, relays);

    await h.extension.start();
    record(first, 0x1111, [0x2222, 0x3333]);
    elapsed = 100;
    record(first, 0x1111, [0x2222, 0x3333]);
    record(second, 0x4444, [0x2222, 0x3333]);
    elapsed = 200;
    record(first, 0x1111, [0x3333, 0x2222]);
    elapsed = 60199;
    record(first, 0x1111, [0x3333, 0x2222]);
    elapsed = 60200;
    record(first, 0x1111, [0x3333, 0x2222]);
    record(first, 0x1111, [0x3333, 0x2222]);
    record(second, 0x4444, [0x2222, 0x3333]);
    record(first, 0x1111, [0x2222, 0x3333]);

    assert.deepEqual(h.published.map(({payload}) => [
        payload.ieee_address, payload.observed_at - epoch, payload.hops.map(hop => hop.network_address)
    ]), [
        [first, 0, [0x2222, 0x3333]],
        [second, 100, [0x2222, 0x3333]],
        [first, 200, [0x3333, 0x2222]],
        [first, 60200, [0x3333, 0x2222]],
        [second, 60200, [0x2222, 0x3333]],
        [first, 60201, [0x2222, 0x3333]]
    ]);
    await h.extension.stop();
});

test('IPSymconExtension2.js retries an observed route after MQTT publication fails', async (t) => {
    const ezsp = {ezspIncomingRouteRecordHandler() {}};
    const h = createHarness('IPSymconExtension2.js', 'house/z2m', [], {ezsp});
    t.mock.method(h.mqtt, 'publish', async () => { throw new Error('MQTT disconnected'); }, {times: 1});
    const record = () => ezsp.ezspIncomingRouteRecordHandler(0x1111, '0x00124b0000000123', 240, -63, 0, []);

    await h.extension.start();
    record();
    await new Promise(setImmediate);
    assert.equal(h.errors.length, 1);
    record();
    assert.equal(h.published.length, 1);
    await h.extension.stop();
});

test('a circular device still contributes all group features', async () => {
    const state = {property: 'state', type: 'binary', access: 7};
    const device = createGroupDevice('0x01', {exposes: [{type: 'switch', features: [state]}]});
    device.zh.owner = device;
    const h = createHarness('IPSymconExtension2.js', 'house/z2m', [device]);
    await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":55}'});
    assert.deepEqual(h.published[0].payload.switch.features, [state]);
    assert.deepEqual(h.resolved, ['Floor/Lights', '0x01']);
    assert.equal(h.published[0].payload.members.length, 1);
});

function createGroupDevice(ieeeAddr, definition) {
    return {
        ieeeAddr, name: `Floor/Device${ieeeAddr}`, zh: {}, options: {}, definition,
        exposes() {
            assert.ok(this.definition, 'Cannot retrieve exposes before definition is resolved');
            return typeof this.definition.exposes === 'function'
                ? this.definition.exposes(this.zh, this.options)
                : this.definition.exposes;
        }
    };
}

async function readReportingFixture(endpoint, list = false) {
    const device = createGroupDevice('0x01', {model: 'Meter', exposes: [{type: 'numeric', property: 'power'}]});
    device.zh = {type: 'Router', interviewState: 'SUCCESSFUL', endpoints: [endpoint]};
    const h = createHarness('IPSymconExtension2.js', 'demo', [device]);
    const path = list ? 'lists/request/getDevices' : 'request/getDeviceInfo/' + device.name;
    await h.extension.onMQTTMessage({topic: 'demo/SymconExtension/' + path, message: '{"transaction":17}'});
    assert.deepEqual(h.errors, []);
    const reply = h.published[0].payload;
    assert.equal(reply.transaction, 17);
    return list ? reply.list[0] : reply;
}

test('reporting: shared cluster attributes survive individual and list responses without definition tables', async () => {
    const activePower = {name: 'activePower', ID: 1291, type: 41};
    const rmsVoltage = {name: 'rmsVoltage', ID: 1285, type: 33};
    const cluster = {name: 'haElectricalMeasurement', ID: 2820, manufacturerCode: 0,
        attributes: {activePower, rmsVoltage}, commands: {large: 'x'.repeat(8000)}, commandsResponse: {}};
    const rows = Array.from({length: 10}, (_, i) => ({
        cluster, attribute: i % 2 ? rmsVoltage : activePower,
        minimumReportInterval: 10, maximumReportInterval: 65000, reportableChange: 5,
    }));
    const target = {deviceIeeeAddress: '0x02', ID: 1, clusters: {history: 'x'.repeat(8000)}};
    const endpoint = {ID: 1, configuredReportings: rows, binds: [{cluster, target}, {cluster, target: {groupID: 5}}]};
    for (const list of [false, true]) {
        const reply = await readReportingFixture(endpoint, list);
        const ep = reply.endpoints['1'];
        assert.equal(ep.configured_reportings.length, 10);
        assert.deepEqual(ep.configured_reportings.map(row => row.attribute), rows.map(row => row.attribute));
        assert.deepEqual(ep.configured_reportings[0].cluster, {name: cluster.name, ID: 2820, manufacturerCode: 0});
        assert.deepEqual(ep.bindings[0], {cluster: ep.configured_reportings[0].cluster, target: {deviceIeeeAddress: '0x02', ID: 1}});
        assert.deepEqual(ep.bindings[1].target, {groupID: 5});
        assert.ok(Buffer.byteLength(JSON.stringify(reply)) < 5000);
    }
    assert.equal(cluster.attributes.activePower, activePower);
    assert.equal(target.clusters.history.length, 8000);
});

test('reporting: repeated references survive while cyclic references are omitted', async () => {
    const part = {value: 0};
    const change = [part, part];
    part.parent = change;
    const row = {cluster: 'seMetering', attribute: 0, manufacturer_code: 0, reportable_change: change};
    const ep = (await readReportingFixture({ID: 1, configured_reportings: new Map([[1, row]])})).endpoints['1'];
    assert.deepEqual(ep.configured_reportings, [{...row, reportable_change: [{value: 0}, {value: 0}]}]);
});

test('reporting: legacy identifiers, interval aliases and manufacturer codes stay distinct', async () => {
    const row = {cluster: 0, attribute: {ID: 0, manufacturerCode: 0}, minimum_report_interval: 0,
        maximum_report_interval: 60, reportable_change: [0, 10]};
    const rows = [row, {...row, manufacturerCode: 23}, {...row, attribute: 'other', manufacturerCode: null}];
    const ep = (await readReportingFixture({ID: 1, zh: {reportings: rows}})).endpoints['1'];
    assert.deepEqual(ep.configured_reportings, rows);
});

test('interview: device refresh skips transient definitions and uses only rebuilt endpoints', async () => {
    const device = createGroupDevice('0x01', {model: 'Demo', exposes: [{type: 'binary', property: 'state'}]});
    device.endpoints = [{ID: 1, binds: [{cluster: 'stale'}]}];
    device.endpointName = endpoint => endpoint.ID === 2 ? 'left' : 'right';
    device.zh.endpoints = [{ID: 2, binds: []}];
    const h = createHarness('IPSymconExtension2.js', 'house/z2m', [device]);
    const read = async () => {
        await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getDeviceInfo/' + device.name, message: '{"transaction":17}'});
        return h.published.at(-1).payload;
    };
    for (const state of ['PENDING', 'IN_PROGRESS', 'FAILED']) {
        device.zh.interviewState = state;
        const reply = await read();
        assert.equal(reply.transaction, 17);
        assert.equal(reply.interview_state, state);
        assert.equal(reply.exposes, undefined);
        assert.equal(reply.endpoints, undefined);
    }
    device.zh.interviewState = 'SUCCESSFUL';
    const reply = await read();
    assert.equal(reply.interview_state, 'SUCCESSFUL');
    assert.deepEqual(Object.keys(reply.endpoints), ['2']);
    assert.deepEqual(reply.endpoints['2'].bindings, []);
    assert.equal(reply.endpoints['2'].name, 'left');
    assert.deepEqual(reply.exposes, device.definition.exposes);
});

test('interview: incomplete group members and retired endpoints cannot confirm a capability loss', async () => {
    const device = createGroupDevice('0x01', {exposes: [{type: 'light', features: [{property: 'brightness', name: 'brightness', access: 7}]}]});
    const h = createHarness('IPSymconExtension2.js', 'house/z2m', [device]);
    const read = async () => {
        await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":22}'});
        return h.published.at(-1).payload;
    };
    device.zh.endpoints = [{ID: 1}];
    for (const state of ['IN_PROGRESS', 'FAILED', 'SUCCESSFUL']) {
        device.zh.interviewState = state;
        if (state === 'SUCCESSFUL') device.zh.endpoints = [{ID: 2}];
        const reply = await read();
        assert.equal(reply.interview_incomplete, true);
        assert.equal(reply.light.group_capabilities, null);
    }
    h.group.zh.members[0].ID = 2;
    const complete = await read();
    assert.equal(complete.interview_incomplete, undefined);
    assert.deepEqual(complete.light.group_capabilities, ['brightness']);
});

for (const filename of ['IPSymconExtension.js', 'IPSymconExtension2.js']) {
    test(`${filename}: transaction IDs retain exact JSON integer precision`, async () => {
        for (const transaction of [1794785036000001, Number.MAX_SAFE_INTEGER]) {
            const h = createHarness(filename, 'house/z2m');
            await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: JSON.stringify({transaction})});
            assert.equal(h.published.length, 1);
            assert.equal(h.published[0].payload.transaction, transaction);
        }
    });

    test(`${filename}: distinguish partial, empty and endpoint-specific group lighting capabilities`, async () => {
        const dimmer = {type: 'light', features: [{property: 'brightness', name: 'brightness', access: 7}]};
        const rgb = {type: 'light', endpoint: 'left', features: [
            {name: 'color_xy', property: 'color', access: 7}, {name: 'color_hs', property: 'color', access: 7}
        ]};
        const device = createGroupDevice('0x01', {exposes: [dimmer, rgb]});
        device.endpoint = name => name === 'left' ? {ID: 2} : undefined;
        const h = createHarness(filename, 'house/z2m', [device]);
        const read = async () => {
            await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":49}'});
            return h.published.at(-1).payload.light;
        };
        assert.deepEqual((await read()).group_capabilities, ['brightness']);
        assert.deepEqual((await read()).features.map(f => f.property), ['brightness']);
        h.group.zh.members[0].ID = 2;
        h.group.devices[0] = '0x01/2';
        assert.deepEqual((await read()).group_capabilities, ['brightness', 'color_xy', 'color_hs']);
        delete device.endpoint;
        assert.equal((await read()).group_capabilities, null);
        h.group.zh.members = [{deviceIeeeAddress: '0x02', ID: 1}];
        h.group.devices = ['0x02/1'];
        assert.equal((await read()).group_capabilities, null);
        h.group.zh.members = [null];
        h.group.devices = [null];
        assert.equal((await read()).group_capabilities, null);
        h.group.zh.members = [];
        h.group.devices = [];
        assert.deepEqual((await read()).group_capabilities, []);
        delete h.group.zh.members;
        delete h.group.devices;
        assert.equal((await read()).group_capabilities, null);
    });

    test(`${filename}: unresolved members do not interrupt other group members in any position`, async () => {
        const state = {type: 'binary', property: 'state', access: 7};
        const position = {type: 'numeric', property: 'position', access: 7, value_min: 0, value_max: 100};
        for (const unresolvedIndex of [0, 1, 2]) {
            const devices = [
                createGroupDevice('0x01', {exposes: [{type: 'light', features: [state]}]}),
                createGroupDevice('0x02', {exposes: [{type: 'cover', features: [position]}]})
            ];
            devices.splice(unresolvedIndex, 0, createGroupDevice('0x03', undefined));
            const h = createHarness(filename, 'house/z2m', devices);
            await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":51}'});
            assert.equal(h.published.length, 1);
            const payload = h.published[0].payload;
            assert.equal(payload.foundGroup, true);
            assert.equal(payload.transaction, 51);
            assert.equal(payload.ID, 3);
            assert.equal(payload.members.length, 3);
            assert.equal(payload.light.group_capabilities, null);
            assert.deepEqual(payload.light.features, [state]);
            assert.deepEqual(payload.cover.features, [position]);
            assert.equal(h.errors.length, 1);
            assert.match(h.errors[0], /0x03.*Cannot retrieve exposes before definition is resolved/);
        }
    });

    test(`${filename}: groups with only unresolved definitions still return their metadata`, async () => {
        const h = createHarness(filename, 'house/z2m', [createGroupDevice('0x01', undefined), createGroupDevice('0x02', null)]);
        await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":52}'});
        assert.equal(h.published.length, 1);
        const payload = h.published[0].payload;
        assert.equal(payload.foundGroup, true);
        assert.equal(payload.friendly_name, 'Floor/Lights');
        assert.equal(payload.ID, 3);
        assert.equal(payload.transaction, 52);
        assert.equal(payload.members.length, 2);
        for (const type of ['light', 'switch', 'lock', 'cover']) {
            assert.deepEqual(payload[type].features, []);
        }
        assert.equal(h.errors.length, 2);
    });

    test(`${filename}: failing dynamic exposes are isolated for public and legacy device APIs`, async () => {
        const expected = {type: 'binary', property: 'state', access: 7};
        for (const api of ['public', 'definition', '_definition']) {
            const broken = createGroupDevice('0x01', {exposes() { throw new Error('Dynamic exposes failed'); }});
            if (api !== 'public') {
                broken[api] = broken.definition;
                if (api === '_definition') {
                    delete broken.definition;
                }
                delete broken.exposes;
            }
            const h = createHarness(filename, 'house/z2m', [broken, createGroupDevice('0x02', {exposes: [{type: 'switch', features: [expected]}]})]);
            await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":53}'});
            assert.equal(h.published.length, 1);
            assert.equal(h.published[0].payload.foundGroup, true);
            assert.equal(h.published[0].payload.transaction, 53);
            assert.deepEqual(h.published[0].payload.switch.features, [expected]);
            assert.equal(h.errors.length, 1);
            assert.match(h.errors[0], /0x01.*Dynamic exposes failed/);
        }
    });

    test(`${filename}: a resolved member contributes exposes on the next group request`, async () => {
        const expected = {type: 'binary', property: 'state', access: 7};
        const device = createGroupDevice('0x01', undefined);
        const h = createHarness(filename, 'house/z2m', [device]);
        await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":54}'});
        assert.equal(h.published.length, 1);
        assert.equal(h.published[0].payload.foundGroup, true);
        assert.deepEqual(h.published[0].payload.light.features, []);
        device.definition = {exposes: [{type: 'light', features: [expected]}]};
        await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":55}'});
        assert.equal(h.published.length, 2);
        assert.equal(h.published[1].payload.transaction, 55);
        assert.deepEqual(h.published[1].payload.light.features, [expected]);
        assert.equal(h.errors.length, 1);
    });

    for (const type of ['light', 'switch', 'lock', 'cover']) {
        test(`${filename}: group ${type} exposes use the device API and current options`, async () => {
            const device = {ieeeAddr: '0x00124b0000000001', name: 'Floor/Device', zh: {}, options: {tilt: true}};
            const expected = {type: 'binary', property: 'state', name: 'state', access: 7, value_on: 'ON', value_off: 'OFF'};
            let calls = 0;
            device.definition = {
                exposes(zh, options) {
                    assert.equal(zh, device.zh);
                    assert.equal(options, device.options);
                    return [{type, features: options.tilt ? [expected] : []}];
                }
            };
            device._definition = {exposes: [{type, features: [{...expected, property: 'stale_state'}]}]};
            device.exposes = function () {
                calls++;
                return this.definition.exposes(this.zh, this.options);
            };
            const h = createHarness(filename, 'house/z2m', [device]);
            await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":41}'});
            assert.equal(calls, 1);
            assert.deepEqual(h.published[0].payload[type].features, [expected]);
            assert.equal(h.published[0].payload.transaction, 41);
            assert.equal(h.published[0].payload.foundGroup, true);
            device.options.tilt = false;
            await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":42}'});
            assert.equal(calls, 2);
            assert.deepEqual(h.published[1].payload[type].features, []);
            assert.equal(h.published[1].payload.transaction, 42);
            assert.deepEqual(h.errors, []);
        });
    }

    test(`${filename}: group exposes retain static legacy definitions without the device API`, async () => {
        const state = {type: 'binary', property: 'state', access: 7};
        const position = {type: 'numeric', property: 'position', access: 7, value_min: 0, value_max: 100};
        const device = {
            ieeeAddr: '0x00124b0000000001', name: 'Floor/Device',
            definition: {exposes: [{type: 'switch', features: [state]}]},
            _definition: {exposes: [{type: 'cover', features: [position]}]}
        };
        const h = createHarness(filename, 'house/z2m', [device]);
        await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":42}'});
        assert.deepEqual(h.published[0].payload.switch.features, [state]);
        assert.deepEqual(h.published[0].payload.cover.features, [position]);
        assert.deepEqual(h.errors, []);
    });

    test(`${filename}: dynamic legacy definitions receive the device and options`, async () => {
        const expected = {type: 'numeric', property: 'tilt', access: 7, value_min: 0, value_max: 100};
        const device = {ieeeAddr: '0x00124b0000000001', name: 'Floor/Device', zh: {manufacturerName: 'test'}, options: {tilt: true}};
        device._definition = {
            exposes(zh, options) {
                assert.equal(zh, device.zh);
                assert.equal(options, device.options);
                return [{type: 'cover', features: [expected]}];
            }
        };
        const h = createHarness(filename, 'house/z2m', [device]);
        await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":43}'});
        assert.deepEqual(h.published[0].payload.cover.features, [expected]);
        assert.deepEqual(h.errors, []);
    });

    test(`${filename}: dynamic group features retain common ranges and write access`, async () => {
        const feature = (access, min, max) => ({type: 'numeric', property: 'color_temp', access, value_min: min, value_max: max});
        const first = feature(7, 150, 500);
        const second = feature(5, 200, 450);
        const devices = [first, second].map((entry, index) => ({
            ieeeAddr: `0x00124b000000000${index + 1}`, name: `Floor/Device${index + 1}`,
            exposes() { return [{type: 'light', features: [entry]}]; }
        }));
        const h = createHarness(filename, 'house/z2m', devices);
        await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getGroupInfo/Floor/Lights', message: '{"transaction":44}'});
        assert.deepEqual(h.published[0].payload.light.features, [feature(5, 200, 450)]);
        assert.deepEqual(first, feature(7, 150, 500));
        assert.deepEqual(second, feature(5, 200, 450));
        assert.deepEqual(h.errors, []);
    });

    test(`${filename}: device details preserve supplied firmware without inventing a version`, async () => {
        for (const version of ['2.1.3', '2.1.4', 'unknown', undefined]) {
            const device = {
                name: 'Desk', ieeeAddr: '0x00124b0000000001', definition: {model: 'S60ZBTPF'},
                zh: {softwareBuildID: version, endpoints: []}, exposes() { return []; }
            };
            const h = createHarness(filename, 'house/z2m', [device]);
            await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/request/getDeviceInfo/Desk', message: '{"transaction":55}'});
            assert.equal(h.published[0].payload.softwareBuildID, version);
            assert.deepEqual(h.errors, []);
        }
    });

    test(`${filename}: device details and lists report modern and legacy OTA capabilities`, async () => {
        const cases = [
            [{ota: true}, true],
            [{ota: {}}, true],
            [{ota: {url: 'https://example.test/firmware.json'}}, true],
            [{ota: false}, false],
            [{ota: true, supports_ota: false}, true],
            [{ota: false, supports_ota: true}, false],
            [{ota: null, supports_ota: true}, false],
            [{supports_ota: true}, true],
            [{supports_ota: false}, false],
            [{}, false]
        ];
        for (const legacyDefinition of [false, true]) {
            const devices = cases.map(([definition], index) => ({
                ieeeAddr: `0x00124b00000000${index.toString(16).padStart(2, '0')}`, name: `Floor/Device${index}`,
                zh: {type: 'Router', endpoints: []}, exposes() { return []; },
                [legacyDefinition ? '_definition' : 'definition']: definition
            }));
            const h = createHarness(filename, 'house/z2m', devices);
            for (const device of devices) {
                await h.extension.onMQTTMessage({topic: `house/z2m/SymconExtension/request/getDeviceInfo/${device.name}`, message: '{"transaction":45}'});
            }
            await h.extension.onMQTTMessage({topic: 'house/z2m/SymconExtension/lists/request/getDevices', message: '{"transaction":46}'});
            const expected = cases.map(([, supported]) => supported);
            assert.deepEqual(h.published.slice(0, devices.length).map(result => result.payload.supports_ota), expected);
            assert.deepEqual(h.published[devices.length].payload.list.map(device => device.supports_ota), expected);
            assert.equal(h.published[devices.length].payload.transaction, 46);
            assert.deepEqual(h.errors, []);
        }
    });

    test(`${filename}: malformed and non-object JSON are ignored and subsequent requests work`, async () => {
        const h = createHarness(filename, 'house/z2m');
        const topic = 'house/z2m/SymconExtension/lists/request/getDevicesLight';
        for (const suffix of ['lists/request/getDevicesLight', 'lists/request/getGroups', 'request/getDeviceInfo/Floor/Lamp', 'request/getGroupInfo/Floor/Lights']) {
            for (const message of ['{broken', 'null', '[]', '42', 'false', '"text"', null]) {
                await h.extension.onMQTTMessage({topic: `house/z2m/SymconExtension/${suffix}`, message});
            }
        }
        assert.equal(h.published.length, 0);
        assert.equal(h.errors.length, 28);
        await h.extension.onMQTTMessage({topic, message: '{"transaction":42}'});
        assert.deepEqual(h.published, [{topic: 'SymconExtension/lists/response/getDevicesLight', payload: {list: [], transaction: 42}}]);
    });

    for (const base of ['zigbee2mqtt', 'house/floor/zigbee2mqtt']) {
        test(`${filename}: device and group names retain their path with base ${base}`, async () => {
            const h = createHarness(filename, base);
            await h.extension.onMQTTMessage({topic: `${base}/SymconExtension/request/getDeviceInfo/Floor/Lamp`, message: '{"transaction":7}'});
            assert.deepEqual(h.resolved, ['Floor/Lamp']);
            assert.equal(h.published[0].topic, 'SymconExtension/response/getDeviceInfo/Floor/Lamp');
            assert.equal(h.published[0].payload.transaction, 7);
            await h.extension.onMQTTMessage({topic: `${base}/SymconExtension/request/getGroupInfo/Floor/Lights`, message: '{"transaction":8}'});
            assert.equal(h.published[1].topic, 'SymconExtension/response/getGroupInfo/Floor/Lights');
            assert.equal(h.published[1].payload.friendly_name, 'Floor/Lights');
            assert.equal(h.published[1].payload.foundGroup, true);
            assert.equal(h.published[1].payload.ID, 3);
            assert.equal(h.published[1].payload.transaction, 8);
            assert.equal(h.errors.length, 0);
        });
    }

    test(`${filename}: response and unrelated topics are ignored`, async () => {
        const h = createHarness(filename, 'house/z2m');
        for (const topic of ['house/z2m-other/SymconExtension/lists/request/getDevicesLight', 'house/z2m/SymconExtension/lists/response/getDevicesLight', 'house/z2m/SymconExtension/request/getGroupInfoOther/Lights']) {
            await h.extension.onMQTTMessage({topic, message: '{broken'});
        }
        assert.deepEqual(h.published, []);
        assert.deepEqual(h.errors, []);
    });
    test(`${filename}: requests work without adding MQTT subscriptions`, async () => {
        const Extension = require(path.join(__dirname, '..', 'libs', filename));
        let handler;
        const published = [];
        const mqtt = {
            subscribe() { throw new Error('Extension must use the existing Z2M base-topic subscription'); },
            async publish(topic, payload) { published.push({topic, payload: JSON.parse(payload)}); }
        };
        const zigbee = {devicesIterator() { return []; }};
        const settings = {get() { return {mqtt: {base_topic: 'test-z2m'}}; }};
        const logger = {info() {}, error(message) { throw new Error(message); }};
        const eventBus = {
            on(event, callback) { handler = callback; },
            onMQTTMessage(owner, callback) { handler = callback; }
        };
        const extension = filename === 'IPSymconExtension.js'
            ? new Extension(zigbee, mqtt, {}, () => {}, eventBus, settings, logger)
            : new Extension(zigbee, mqtt, {}, () => {}, eventBus, null, null, null, settings, logger);
        await extension.start();
        await handler({topic: 'test-z2m/SymconExtension/lists/request/getDevicesLight', message: '{"transaction":42}'});
        assert.deepEqual(published, [{
            topic: 'SymconExtension/lists/response/getDevicesLight',
            payload: {list: [], transaction: 42}
        }]);
        const expectedVersion = filename === 'IPSymconExtension2.js' ? /Version: 6\.19\r?\n/ : /Version: 6\.12\r?\n/;
        assert.match(fs.readFileSync(path.join(__dirname, '..', 'libs', filename), 'utf8'), expectedVersion);
    });
}

test('legacy extension retains plain-text device requests under bridge/symcon', async () => {
    const h = createHarness('IPSymconExtension.js', 'house/z2m');
    await h.extension.onMQTTMessage({topic: 'house/z2m/bridge/symcon/getDevice', message: 'Floor/Lamp'});
    assert.deepEqual(h.resolved, ['Floor/Lamp']);
    assert.deepEqual(h.errors, []);
});

test('legacy group requests also tolerate unresolved group members', async () => {
    const expected = {type: 'binary', property: 'state', access: 7};
    const h = createHarness('IPSymconExtension.js', 'house/z2m', [
        createGroupDevice('0x01', undefined),
        createGroupDevice('0x02', {exposes: [{type: 'light', features: [expected]}]})
    ]);
    await h.extension.onMQTTMessage({topic: 'house/z2m/bridge/symcon/getGroup', message: 'Floor/Lights'});
    assert.equal(h.published.length, 1);
    assert.equal(h.published[0].payload.foundGroup, true);
    assert.deepEqual(h.published[0].payload.light.features, [expected]);
    assert.equal(h.errors.length, 1);
});

'use strict';

const {createHmac, timingSafeEqual} = require('node:crypto');
const {closeSync, openSync, readFileSync} = require('node:fs');
const {createRequire} = require('node:module');
const net = require('node:net');
const path = require('node:path');

const app = '/opt/zigbee2mqtt/app';
const releaseURL = 'https://api.github.com/repos/Koenkk/zigbee2mqtt/releases/latest';
const socketPath = '/run/zigbee2mqtt-symcon-update.sock';
const versionPattern = /^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}(?![\s\S])/;
const finalStatuses = new Set(['updated', 'rolled-back', 'rollback-failed', 'busy', 'failed']);

function sign(key, fields) {
    return createHmac('sha256', key).update(fields.join('\n')).digest('hex');
}

function authenticate(key, base, action, request, now = Math.floor(Date.now() / 1000)) {
    if (!['check', 'apply'].includes(action) || !request
        || typeof request.id !== 'string' || request.id.length !== 32 || !/^[a-f0-9]{32}$/.test(request.id)
        || !Number.isSafeInteger(request.expires) || request.expires < now || request.expires > now + 120
        || typeof request.target !== 'string' || (action === 'check' ? request.target !== '' : !versionPattern.test(request.target))
        || typeof request.signature !== 'string' || request.signature.length !== 64 || !/^[a-f0-9]{64}$/.test(request.signature)) {
        return false;
    }
    const expected = sign(key, ['request', base, action, request.id, request.expires, request.target]);
    return timingSafeEqual(Buffer.from(expected, 'hex'), Buffer.from(request.signature, 'hex'));
}

function compareVersions(left, right) {
    const first = left.split('.').map(Number);
    const second = right.split('.').map(Number);
    for (let index = 0; index < 3; index++) {
        if (first[index] !== second[index]) {
            return first[index] - second[index];
        }
    }
    return 0;
}

async function latestStable() {
    const response = await fetch(releaseURL, {
        headers: {Accept: 'application/vnd.github+json', 'User-Agent': 'Symcon-Zigbee2MQTT-Maintenance'},
        redirect: 'error',
        signal: AbortSignal.timeout(5000)
    });
    if (!response.ok) {
        throw new Error('Stable release lookup failed');
    }
    const release = await response.json();
    if (release.draft !== false || release.prerelease !== false
        || typeof release.tag_name !== 'string' || !versionPattern.test(release.tag_name)) {
        throw new Error('Invalid stable release');
    }
    return release.tag_name;
}

function applyStable(version) {
    return new Promise((resolve) => {
        const socket = net.connect(socketPath);
        let result = '';
        socket.setEncoding('utf8');
        socket.on('connect', () => socket.write(version + '\n'));
        socket.on('data', (data) => {
            result += data;
            if (result.length > 64 || result.includes('\n')) {
                socket.destroy();
                const status = result.trim();
                resolve(finalStatuses.has(status) ? status : 'failed');
            }
        });
        socket.on('error', () => resolve('failed'));
        socket.on('close', () => resolve('failed'));
    });
}

function installedVersion() {
    const version = JSON.parse(readFileSync(path.join(app, 'package.json'), 'utf8')).version;
    if (typeof version !== 'string' || !versionPattern.test(version)) {
        throw new Error('The installed Zigbee2MQTT version is not stable');
    }
    return version;
}

function main() {
    const key = readFileSync(path.join(__dirname, 'key'), 'utf8').trim();
    const stateDirectory = process.env.STATE_DIRECTORY;
    if (!/^[a-f0-9]{64}$/.test(key) || !stateDirectory) {
        throw new Error('Missing native maintenance configuration');
    }
    const appRequire = createRequire(path.join(app, 'package.json'));
    const mqtt = appRequire('mqtt');
    const settings = appRequire('./dist/util/settings.js').get().mqtt;
    const base = settings.base_topic;
    if (typeof base !== 'string' || !base || /[\/+#\r\n]/.test(base) || base.startsWith('$')
        || !/^mqtts?:\/\//.test(settings.server)) {
        throw new Error('Unsupported MQTT settings for native maintenance');
    }
    const topic = base + '/bridge/symcon-native-update';
    const options = {
        username: settings.user,
        password: settings.password,
        rejectUnauthorized: settings.reject_unauthorized !== false,
        servername: settings.server_name,
        clean: true
    };
    for (const option of ['ca', 'key', 'cert']) {
        if (settings[option]) {
            options[option] = readFileSync(path.resolve(process.env.ZIGBEE2MQTT_DATA, settings[option]));
        }
    }
    const client = mqtt.connect(settings.server, options);
    let updating = false;
    client.on('connect', () => client.subscribe([topic + '/request/check', topic + '/request/apply']));
    client.on('error', () => process.stderr.write('The native maintenance listener could not connect to MQTT.\n'));

    function reply(action, request, status, installed = '', target = request.target) {
        const response = {id: request.id, status, installed, target};
        response.signature = sign(key, ['response', base, action, response.id, status, installed, target]);
        if (action === 'check') {
            response.transaction = request.transaction;
        }
        client.publish(topic + '/response/' + action, JSON.stringify(response), {qos: 1, retain: false});
    }

    client.on('message', async (receivedTopic, payload, packet) => {
        if (packet.retain || payload.length > 1024) {
            return;
        }
        const action = receivedTopic === topic + '/request/check' ? 'check' : 'apply';
        let request;
        try {
            request = JSON.parse(payload.toString());
        } catch {
            return;
        }
        if (receivedTopic !== topic + '/request/' + action || !authenticate(key, base, action, request)
            || (action === 'check' && !Number.isSafeInteger(request.transaction))) {
            return;
        }

        if (action === 'check') {
            if (updating) {
                reply(action, request, 'busy');
                return;
            }
            try {
                const current = installedVersion();
                const latest = await latestStable();
                reply(action, request, compareVersions(latest, current) > 0 ? 'available' : 'current', current, latest);
            } catch {
                reply(action, request, 'failed');
            }
            return;
        }
        try {
            closeSync(openSync(path.join(stateDirectory, request.id), 'wx', 0o600));
        } catch (error) {
            if (error.code !== 'EEXIST') {
                reply(action, request, 'failed');
            }
            return;
        }
        if (updating) {
            reply(action, request, 'busy');
            return;
        }
        updating = true;
        try {
            reply(action, request, 'running');
            const status = await applyStable(request.target);
            let current = '';
            try {
                current = installedVersion();
            } catch {
                // A failed rollback may leave the active app directory missing.
            }
            reply(action, request, status, current);
        } finally {
            updating = false;
        }
    });
}

if (require.main === module) {
    main();
}

module.exports = {authenticate, compareVersions, sign};

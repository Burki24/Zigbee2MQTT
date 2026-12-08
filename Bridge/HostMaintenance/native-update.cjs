'use strict';

const {createHmac, timingSafeEqual} = require('node:crypto');
const {closeSync, existsSync, openSync, readFileSync, realpathSync, readdirSync, renameSync, unlinkSync, writeFileSync} = require('node:fs');
const net = require('node:net');
const path = require('node:path');

const releaseURL = 'https://api.github.com/repos/Koenkk/zigbee2mqtt/releases/latest';
const devURL = 'https://api.github.com/repos/Koenkk/zigbee2mqtt/branches/dev';
const socketPath = '/run/symcon-z2m-worker.sock';
const serviceUpdateDirectory = '/var/lib/symcon-z2m-service-update';
const versionPattern = /^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}(?![\s\S])/;
const devVersionPattern = /^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}-dev(?![\s\S])/;
const commitPattern = /^[a-f0-9]{40}(?![\s\S])/;
const buildCommitPattern = /^[a-f0-9]{7,40}(?![\s\S])/;
const restorePattern = /^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}@[a-f0-9]{32}(?![\s\S])/;
const checkActions = new Set(['status', 'status-compose', 'check', 'check-dev', 'check-restore', 'check-service']);
const applyTargets = new Map([
    ['apply', versionPattern], ['apply-dev', commitPattern], ['apply-restore', restorePattern], ['apply-service', commitPattern]
]);
const finalStatuses = new Set(['updated', 'current', 'rolled-back', 'rollback-failed', 'busy', 'failed']);
const baseTopicPattern = /^[^$\r\n/+#\x00][^\r\n/+#\x00]*(?:\/[^\r\n/+#\x00]+)*(?![\s\S])/;

function sign(key, fields) {
    return createHmac('sha256', key).update(fields.join('\n')).digest('hex');
}

function authenticate(key, base, action, request, now = Math.floor(Date.now() / 1000)) {
    if (!request
        || typeof request.id !== 'string' || request.id.length !== 32 || !/^[a-f0-9]{32}$/.test(request.id)
        || !Number.isSafeInteger(request.expires) || request.expires < now || request.expires > now + 120
        || typeof request.target !== 'string'
        || !(checkActions.has(action) ? request.target === '' : applyTargets.get(action)?.test(request.target))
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

async function fetchUpstream(url) {
    const response = await fetch(url, {
        headers: {Accept: 'application/vnd.github+json', 'User-Agent': 'Symcon-Zigbee2MQTT-Maintenance'},
        redirect: 'error',
        signal: AbortSignal.timeout(5000)
    });
    if (!response.ok) {
        throw new Error('Zigbee2MQTT upstream lookup failed');
    }
    return response.json();
}

async function latestStable() {
    const release = await fetchUpstream(releaseURL);
    if (release.draft !== false || release.prerelease !== false
        || typeof release.tag_name !== 'string' || !versionPattern.test(release.tag_name)) {
        throw new Error('Invalid stable release');
    }
    return release.tag_name;
}

async function checkTarget(action, {installed, commit, stableBackup, running}) {
    if (action === 'status') return [running ? 'running' : 'stopped', ''];
    if (action === 'check-restore') {
        return restorePattern.test(stableBackup) ? ['available', stableBackup] : ['no-restore', ''];
    }
    if (action === 'check-dev') {
        const dev = devVersionPattern.test(installed);
        if (!dev && !versionPattern.test(installed)) return ['wrong-channel', ''];
        if (!running) return ['not-running', ''];
        const branch = await fetchUpstream(devURL);
        if (branch.name !== 'dev' || typeof branch.commit?.sha !== 'string' || !commitPattern.test(branch.commit.sha)) {
            throw new Error('Invalid Zigbee2MQTT Dev branch');
        }
        const target = branch.commit.sha;
        const current = dev && typeof commit === 'string' && buildCommitPattern.test(commit) && target.startsWith(commit);
        return [current ? 'current' : 'available', target];
    }
    if (!versionPattern.test(installed)) return ['wrong-channel', ''];
    const latest = await latestStable();
    return [compareVersions(latest, installed) > 0 ? 'available' : 'current', latest];
}

function callWorker(action, target = '', id) {
    return new Promise((resolve, reject) => {
        const socket = net.connect(socketPath);
        let result = '';
        socket.setEncoding('utf8');
        const timeout = ['inspect', 'service-ready'].includes(action) ? 2500 : action === 'inspect-service' ? 15_000 : 1_680_000;
        socket.setTimeout(timeout, () => socket.destroy(new Error('Host worker timed out')));
        socket.on('connect', () => socket.write(JSON.stringify({action, target, id}) + '\n'));
        socket.on('data', chunk => {
            result += chunk;
            if (result.length > 1024) socket.destroy(new Error('Invalid host worker response'));
            if (!result.includes('\n')) return;
            try {
                resolve(JSON.parse(result));
            } catch (error) {
                reject(error);
            }
            socket.destroy();
        });
        socket.on('error', reject);
        socket.on('close', () => reject(new Error('Host worker disconnected')));
    });
}

function readMqttConfig(config, configDirectory = '/etc/symcon-z2m-maintenance') {
    if (typeof config?.baseTopic !== 'string' || !baseTopicPattern.test(config.baseTopic)) {
        throw new Error('Invalid maintenance MQTT base topic');
    }
    const mqtt = config.mqtt ?? {};
    const server = new URL(mqtt.server);
    if (!['mqtt:', 'mqtts:'].includes(server.protocol) || server.username || server.password
        || !server.hostname || (server.pathname && server.pathname !== '/') || server.search || server.hash
        || ![3, 5].includes(mqtt.version ?? 3)) {
        throw new Error('Invalid maintenance MQTT server or protocol');
    }
    const options = {clean: true, resubscribe: false, username: mqtt.username, password: mqtt.password, protocolVersion: mqtt.version === 5 ? 5 : 4};
    if (server.protocol === 'mqtts:' && typeof mqtt.serverName === 'string') options.servername = mqtt.serverName;
    for (const option of ['ca', 'key', 'cert']) {
        if (mqtt[option]) options[option] = readFileSync(path.resolve(configDirectory, mqtt[option]));
    }
    return {base: config.baseTopic, server: mqtt.server, options};
}

function rememberRequest(stateDirectory, request) {
    const now = Math.floor(Date.now() / 1000);
    for (const name of readdirSync(stateDirectory)) {
        const expiry = /^request-(\d{10})-[a-f0-9]{32}$/.exec(name);
        if (expiry && Number(expiry[1]) < now) unlinkSync(path.join(stateDirectory, name));
    }
    try {
        closeSync(openSync(path.join(stateDirectory, 'request-' + request.expires + '-' + request.id), 'wx', 0o600));
        return true;
    } catch (error) {
        if (error.code !== 'EEXIST') throw error;
        return false;
    }
}

function main() {
    const configDirectory = process.argv[2] ?? '/etc/symcon-z2m-maintenance';
    const key = readFileSync(path.join(configDirectory, 'key'), 'utf8').trim();
    const stateDirectory = process.env.STATE_DIRECTORY;
    if (!/^[a-f0-9]{64}$/.test(key) || !stateDirectory) {
        throw new Error('Missing native maintenance configuration');
    }
    const config = JSON.parse(readFileSync(path.join(configDirectory, 'config.json'), 'utf8'));
    const {base, server, options} = readMqttConfig(config, configDirectory);
    const compose = config.mode === 'compose';
    const client = require('mqtt').connect(server, options);
    const topic = base + '/bridge/symcon-native-update';
    const infoTopic = base + '/bridge/info';
    const stateTopic = base + '/bridge/state';
    const actions = compose ? ['status-compose'] : [...checkActions, ...applyTargets.keys()].filter(action => action !== 'status-compose');
    const requestTopics = actions.map(action => topic + '/request/' + action);
    const subscriptions = [...requestTopics, infoTopic, stateTopic];
    const serviceRelease = path.basename(realpathSync(__dirname));
    let updating = false;
    let subscribed = false;
    let publishedResult;
    let publishingResult = false;
    const health = {};
    client.on('connect', () => {
        if (compose) {
            delete health.info;
            delete health.state;
        }
        client.subscribe(subscriptions, async (error, granted) => {
            if (error || granted?.length !== subscriptions.length || granted.some(({qos}) => qos > 2)) {
                process.stderr.write('The native maintenance listener could not subscribe to its MQTT topics.\n');
                return;
            }
            try {
                if (compose) {
                    subscribed = true;
                    return;
                }
                const worker = await callWorker('service-ready');
                if (worker.release !== serviceRelease) throw new Error('The active worker differs from the listener release.');
                if (!client.connected) return;
                const ready = path.join(stateDirectory, 'service-ready.json');
                writeFileSync(ready + '.tmp', JSON.stringify({pid: process.pid, release: serviceRelease, at: Date.now()}), {mode: 0o600});
                renameSync(ready + '.tmp', ready);
                subscribed = true;
                publishServiceResult();
            } catch {
                process.stderr.write('The native maintenance listener could not verify its local worker.\n');
            }
        });
    });
    client.on('close', () => {
        subscribed = false;
        publishingResult = false;
    });
    client.on('error', () => process.stderr.write('The native maintenance listener could not connect to MQTT.\n'));

    function reply(action, request, status, installed = '', target = request.target, callback, retain = false) {
        const response = {id: request.id, status, installed, target};
        const secret = checkActions.has(action) ? key : sign(key, ['reply', base, action, request.id]);
        response.signature = sign(secret, ['response', base, action, response.id, status, installed, target]);
        if (checkActions.has(action)) response.transaction = request.transaction;
        client.publish(topic + '/response/' + action, JSON.stringify(response), {qos: 1, retain}, callback);
    }

    function publishServiceResult() {
        if (compose || !subscribed || !client.connected || publishingResult) return;
        try {
            const result = JSON.parse(readFileSync(path.join(serviceUpdateDirectory, 'result.json'), 'utf8'));
            if (!/^[a-f0-9]{32}$/.test(result.id) || !commitPattern.test(result.target)
                || !finalStatuses.has(result.status) || result.id === publishedResult) return;
            if (result.status !== 'rollback-failed' && existsSync(path.join(serviceUpdateDirectory, 'pending.json'))) return;
            publishingResult = true;
            const delivered = error => {
                publishingResult = false;
                if (!error) publishedResult = result.id;
            };
            reply('apply-service', result, result.status, result.installed, result.target, error => {
                if (error && client.connected) {
                    reply('apply-service', result, result.status, result.installed, result.target, delivered);
                } else {
                    delivered(error);
                }
            }, true);
        } catch (error) {
            if (error.code !== 'ENOENT') process.stderr.write('The maintenance service result could not be read.\n');
        }
    }

    setInterval(publishServiceResult, 1000).unref();

    client.on('message', async (receivedTopic, payload, packet) => {
        if (packet.retain && !(compose && (receivedTopic === infoTopic || receivedTopic === stateTopic))) return;
        try {
            if (receivedTopic === infoTopic || receivedTopic === stateTopic) {
                const state = JSON.parse(payload);
                const now = Date.now();
                if (receivedTopic === infoTopic && typeof state.version === 'string') {
                    const commit = typeof state.commit === 'string' && buildCommitPattern.test(state.commit) ? state.commit : '';
                    health.info = {version: state.version, commit, at: now};
                } else if (receivedTopic === stateTopic && ['online', 'offline'].includes(state.state)) {
                    health.state = {value: state.state, at: now};
                }
                if (compose) return;
                const file = path.join(stateDirectory, 'health.json');
                writeFileSync(file + '.tmp', JSON.stringify(health), {mode: 0o600});
                renameSync(file + '.tmp', file);
                return;
            }
            if (payload.length > 1024 || !receivedTopic.startsWith(topic + '/request/')) return;
            const action = receivedTopic.slice((topic + '/request/').length);
            if (!actions.includes(action)) return;
            const request = JSON.parse(payload);
            if (!authenticate(key, base, action, request) || (checkActions.has(action) && !Number.isSafeInteger(request.transaction))) return;

            if (compose) {
                if (!subscribed) return;
                const version = health.info?.version ?? '';
                const state = health.state?.value;
                if ((versionPattern.test(version) || devVersionPattern.test(version)) && state) {
                    reply(action, request, state === 'online' ? 'running' : 'stopped', version);
                } else {
                    reply(action, request, 'failed');
                }
                return;
            }

            if (checkActions.has(action)) {
                if (updating && action !== 'status') {
                    reply(action, request, 'busy');
                    return;
                }
                try {
                    if (action === 'check-service') {
                        const service = await callWorker('inspect-service');
                        reply(action, request, service.status, service.installed, service.target);
                    } else {
                        const host = await callWorker('inspect');
                        const [status, target] = await checkTarget(action, host);
                        reply(action, request, status, host.installed, target);
                    }
                } catch {
                    reply(action, request, 'failed');
                }
                return;
            }
            if (!rememberRequest(stateDirectory, request)) return;
            if (updating) {
                reply(action, request, 'busy');
                return;
            }

            updating = true;
            try {
                reply(action, request, 'running');
                const result = await callWorker(action, request.target, request.id);
                reply(action, request, finalStatuses.has(result.status) ? result.status : 'failed', result.installed);
            } catch {
                reply(action, request, 'failed');
            } finally {
                updating = false;
            }
        } catch {
            // Invalid or stale input has no effect on the managed installation.
        }
    });
}

if (require.main === module) {
    main();
}

module.exports = {authenticate, checkTarget, compareVersions, readMqttConfig, sign};

/*
 IPSymconExtension
 Version: 6.19
*/

const OBSERVED_ROUTE_REFRESH_MS = 60_000;

// FP400 cluster 0xfc0a, attribute 0x0010. A missing or truncated record invalidates the entire read.
function decodeFP400Zones(records) {
    if (!Array.isArray(records) || records.length > 8) return null;
    const zones = [];
    for (const record of records) {
        if (!Array.isArray(record) || record.length < 4) return null;
        const [id, type, mask, enabled] = record;
        // ZCL UINT8, ENUM8, OCTET_STR, BOOLEAN. Herdsman decodes BOOLEAN as 0 or 1.
        if (id?.elmType !== 0x20 || type?.elmType !== 0x30 || mask?.elmType !== 0x41 || enabled?.elmType !== 0x10
            || !Number.isInteger(id.elmVal) || id.elmVal < 1 || id.elmVal > 8
            || zones.some(zone => zone.zone_id === id.elmVal)
            || !Buffer.isBuffer(mask.elmVal) || mask.elmVal.length !== 40 || !mask.elmVal.some(byte => byte !== 0)
            || ![0, 1, false, true].includes(enabled.elmVal)) return null;
        zones.push({zone_id: id.elmVal, mask_hex: mask.elmVal.toString('hex'), enabled: Boolean(enabled.elmVal)});
    }
    return zones;
}

class MyLogger {
    constructor(logger) {
        // Das von Zigbee2MQTT übergebene logger-Objekt (ggf. leer)
        this.logger = logger || {};
    }

    info(...args) {
        if (typeof this.logger.info === 'function') {
            // Logger von Z2M nutzen
            this.logger.info(...args);
        } else {
            // Fallback: auf die Zigbee2MQTT-Konsole
            console.log('[IPSymconExtension][info]', ...args);
        }
    }

    error(...args) {
        if (typeof this.logger.error === 'function') {
            this.logger.error(...args);
        } else {
            console.error('[IPSymconExtension][error]', ...args);
        }
    }

    debug(...args) {
        if (typeof this.logger.debug === 'function') {
            this.logger.debug(...args);
        } else {
            console.log('[IPSymconExtension][debug]', ...args);
        }
    }
}

class IPSymconExtension {
    #znp;
    #detachEmberRouteHandler;
    #publishedRoutes = new Map();
    #onZnpMessage = (message) => {
        if (message?.command?.name === 'srcRtgInd' && message.payload) {
            const {dstaddr, relaycount, relaylist} = message.payload;
            this.#reportObservedRoute(dstaddr, relaycount, relaylist);
        }
    };

    constructor(zigbee, mqtt, state, publishEntityState, eventBus, enableDisableExtension, restartCallback, addExtension, settings, baseLogger) {
        this.zigbee = zigbee;
        this.mqtt = mqtt;
        this.state = state;
        this.publishEntityState = publishEntityState;
        this.eventBus = eventBus;
        this.settings = settings;
        this.logger = new MyLogger(baseLogger);
        this.baseTopic = this.settings.get().mqtt.base_topic;
        this.symconExtensionTopic = 'SymconExtension';
        this.eventBus.onMQTTMessage(this, this.onMQTTMessage.bind(this));
        this.logger.info('Loaded IP-Symcon Extension');
    }

    async start() {
        // Zigbee2MQTT already subscribes to <base_topic>/#, including SymconExtension requests.
        // Extra subscriptions are combined on reconnect and can trigger invalid broker SUBACKs.
        if (typeof this.zigbee.deviceByNetworkAddress !== 'function') {
            return;
        }
        const adapter = this.zigbee.zhController?.adapter;
        const znp = adapter?.znp;
        if (!this.#znp && typeof znp?.on === 'function' && typeof znp?.off === 'function') {
            this.#znp = znp;
            this.#znp.on('received', this.#onZnpMessage);
        }
        this.#attachEmberRouteHandler(adapter?.ezsp);
    }

    #attachEmberRouteHandler(ezsp) {
        const property = 'ezspIncomingRouteRecordHandler';
        const original = ezsp?.[property];
        if (this.#detachEmberRouteHandler || typeof original !== 'function') {
            return;
        }
        const previous = Object.getOwnPropertyDescriptor(ezsp, property);
        const observe = (address, ieee, _lastHopLqi, _lastHopRssi, count, relays) =>
            this.#reportObservedRoute(address, count, relays, ieee ?? '');
        let active = true;

        // Herdsman handles the callback internally, so preserve its original receiver and return value.
        function handler(...args) {
            const result = original.apply(this, args);
            if (active) {
                observe(...args);
            }
            return result;
        }
        if (!Reflect.set(ezsp, property, handler)) {
            return;
        }
        this.#detachEmberRouteHandler = () => {
            active = false;
            if (ezsp[property] === handler) {
                if (previous) {
                    Object.defineProperty(ezsp, property, previous);
                } else {
                    Reflect.deleteProperty(ezsp, property);
                }
            }
        };
    }

    #reportObservedRoute(sourceAddress, relayCount, relays, sourceIeee) {
        this.#publishObservedRoute(sourceAddress, relayCount, relays, sourceIeee).catch((error) => {
            this.logger.error('Symcon: could not publish observed route', error.message);
        });
    }

    async #publishObservedRoute(sourceAddress, relayCount, relays, sourceIeee) {
        const validAddress = (address) => Number.isInteger(address) && address > 0 && address <= 0xfff7;
        if (!validAddress(sourceAddress) || !Array.isArray(relays) || relayCount !== relays.length
            || relays.length > 32 || new Set(relays).size !== relays.length
            || relays.some((address) => !validAddress(address) || address === sourceAddress)) {
            return;
        }

        const ieee = sourceIeee ?? this.zigbee.deviceByNetworkAddress(sourceAddress)?.ieeeAddr;
        if (typeof ieee !== 'string' || !/^0x(?!0{16}$)[a-f0-9]{16}$/i.test(ieee)) {
            return;
        }
        const device = ieee.toLowerCase();
        const path = relays.join(',');
        const now = performance.now();
        const previous = this.#publishedRoutes.get(device);
        if (previous?.path === path && now - previous.sentAt < OBSERVED_ROUTE_REFRESH_MS) {
            return;
        }

        // Symcon ignores equal timestamps, so preserve the order of changes within one millisecond.
        const observedAt = Math.max(Date.now(), (previous?.observedAt ?? 0) + 1);
        // Both callbacks carry the incoming relay order, from the device toward the coordinator.
        const route = {
            ieee_address: device,
            observed_at: observedAt,
            hops: relays.map((address) => ({
                network_address: address,
                name: this.zigbee.deviceByNetworkAddress(address)?.name ?? ''
            }))
        };
        const publication = {path, sentAt: now, observedAt};
        this.#publishedRoutes.set(device, publication);
        try {
            await this.mqtt.publish(
                `${this.symconExtensionTopic}/route/${device}`,
                JSON.stringify(route),
                {clientOptions: {retain: true}, skipLog: true}
            );
        } catch (error) {
            if (this.#publishedRoutes.get(device) === publication) {
                this.#publishedRoutes.delete(device);
            }
            throw error;
        }
    }

    async #readFP400Zones(ieee, includeAreas) {
        const device = this.zigbee.resolveEntity(ieee);
        if (device?.ieeeAddr?.toLowerCase() !== ieee || (device.definition ?? device._definition)?.model !== 'FP400') {
            return {status: 'error', error: 'unavailable'};
        }
        const endpoint = device.zh.getEndpoint(1);
        if (!endpoint) return {status: 'error', error: 'unavailable'};
        const reply = await endpoint.read('aqaraFp400Config', ['zones'], {manufacturerCode: 0x115f});
        const zones = decodeFP400Zones(reply?.zones);
        if (zones === null) return {status: 'error', error: 'invalid_zones'};
        const result = {status: 'ok', native_zones: zones};
        if (includeAreas) {
            // Read separately to keep each attribute reply below the fragmentation threshold.
            const areas = {};
            for (const [key, attribute] of [
                ['entry_exit_mask_hex', 'entryExitRegion'],
                ['interference_mask_hex', 'interferenceRegion'],
                ['edge_mask_hex', 'monitoringRegion']
            ]) {
                const data = await endpoint.read('aqaraFp400Config', [attribute], {manufacturerCode: 0x115f});
                const mask = data?.[attribute];
                if (!Buffer.isBuffer(mask) || mask.length > 40) return {status: 'error', error: 'invalid_areas'};
                // As in fp400Areas in the converter, omitted trailing bytes represent zero bits.
                areas[key] = mask.toString('hex').padEnd(80, '0');
            }
            result.areas = areas;
        }
        return result;
    }

    async onMQTTMessage(data) {
        if (!data || typeof data.topic !== 'string') {
            return;
        }
        const extensionPrefix = `${this.baseTopic}/SymconExtension/`;
        const deviceRequestPrefix = `${extensionPrefix}request/getDeviceInfo/`;
        const groupRequestPrefix = `${extensionPrefix}request/getGroupInfo/`;
        const zonesPrefix = `${extensionPrefix}request/getFP400Zones/`;
        const zoneDevice = data.topic.startsWith(zonesPrefix) ? data.topic.slice(zonesPrefix.length) : '';
        const isExtensionRequest = (data.topic.startsWith(deviceRequestPrefix) && data.topic.length > deviceRequestPrefix.length)
            || /^0x(?!0{16}$)[a-f0-9]{16}$/.test(zoneDevice)
            || (data.topic.startsWith(groupRequestPrefix) && data.topic.length > groupRequestPrefix.length)
            || ['getDevices', 'getDevicesLight', 'getGroups'].some(name => data.topic === `${extensionPrefix}lists/request/${name}`);
        if (!isExtensionRequest) {
            return;
        }
        let request;
        try {
            request = JSON.parse(data.message);
            if (request === null || typeof request !== 'object' || Array.isArray(request)) {
                throw new Error('Expected a JSON object');
            }
        } catch (error) {
            this.logger.error(`Symcon: invalid JSON request at Topic ${data.topic}`);
            return;
        }
        let message = {};
        const transaction = request.transaction;
        const topic = (data.topic.slice(this.baseTopic.length + 1)).replace('request', 'response');
        if (zoneDevice) {
            if (typeof transaction !== 'string' || !/^[a-f0-9]{24}$/.test(transaction)) return;
            try {
                message = await this.#readFP400Zones(zoneDevice, request.areas === true);
            } catch {
                message = {status: 'error', error: 'read_failed'};
            }
            await this.mqtt.publish(topic, JSON.stringify({...message, transaction, ieee_address: zoneDevice}), {
                clientOptions: {retain: false}
            });
            return;
        }
        try {
            if (data.topic.startsWith(deviceRequestPrefix)) {
                this.logger.info('Symcon: request/getDeviceInfo');
                const devicename = data.topic.slice(deviceRequestPrefix.length);
                const device = this.zigbee.resolveEntity(devicename);
                if (typeof device !== "undefined") {
                    message = this.#createDevicePayload(device, true);
                }
            }
            if (data.topic.startsWith(groupRequestPrefix)) {
                this.logger.info('Symcon: request/getGroupInfo');
                const groupname = data.topic.slice(groupRequestPrefix.length);
                message = this.#createGroupExposes(groupname);
            }
            if (data.topic == `${this.baseTopic}/${this.symconExtensionTopic}/lists/request/getGroups`) {
                this.logger.info('Symcon: lists/request/getGroups');
                message.list = [];
                for (const group of this.zigbee.groupsIterator()) {
                    const listEntry = {
                        devices: [],
                        members: this.#createGroupMemberPayload(group),
                        scenes: this.#createGroupScenePayload(group),
                        options: group.options ?? {},
                        friendly_name: group.options?.friendly_name,
                        ID: group.zh?.groupID ?? group.ID ?? group.id ?? null
                    }
                    for (const member of listEntry.members) {
                        listEntry.devices.push(member.ieee_address || member.device);
                    }
                    if (typeof listEntry.friendly_name !== "undefined") {
                        message.list.push(listEntry);
                    }
                }
            }
            if (data.topic == `${this.baseTopic}/${this.symconExtensionTopic}/lists/request/getDevices`
                || data.topic == `${this.baseTopic}/${this.symconExtensionTopic}/lists/request/getDevicesLight`) {
                const lightweight = data.topic.endsWith('/getDevicesLight');
                this.logger.info(lightweight ? 'Symcon: lists/request/getDevicesLight' : 'Symcon: lists/request/getDevices');
                message.list = [];
                for (const device of this.zigbee.devicesIterator()) {
                    message.list.push(this.#createDevicePayload(device, false, lightweight));
                }
            }
            message.transaction = transaction;
            await this.mqtt.publish(topic, JSON.stringify(message));
            return;
        } catch (error) {
            message.transaction = transaction;
            await this.mqtt.publish(topic, JSON.stringify(message));
            let errormessage = 'Unknown Error'
            if (error instanceof Error) errormessage = error.message
            this.logger.error(`Symcon error (${errormessage}) at Topic ${data.topic}`);
        }

    }

    async stop() {
        this.#znp?.off('received', this.#onZnpMessage);
        this.#znp = undefined;
        this.#detachEmberRouteHandler?.();
        this.#detachEmberRouteHandler = undefined;
        this.#publishedRoutes.clear();
        this.eventBus.removeListeners(this);
    }

    #createDevicePayload(device, boolExposes, lightweight = false) {
        const definition = device.definition ?? device._definition ?? {};
        const options = device.options ?? {};
        const payload = {
            ieeeAddr: device.ieeeAddr,
            type: device.zh.type,
            networkAddress: device.zh.networkAddress,
            model: definition.model ?? 'Unknown Model',
            vendor: definition.vendor ?? 'Unknown Vendor',
            description: definition.description ?? 'No description',
            friendly_name: device.name,
            manufacturerName: device.zh.manufacturerName,
            powerSource: device.zh.powerSource,
            modelID: device.zh.modelID,
        };

        if (lightweight) {
            return payload;
        }

        // Do not export transient exposes while herdsman is rebuilding endpoint objects.
        if (device.zh.interviewState != null) {
            payload.interview_state = device.zh.interviewState;
            if (boolExposes && payload.interview_state !== 'SUCCESSFUL') return payload;
        }

        if (device.zh.softwareBuildID != null) {
            payload.softwareBuildID = device.zh.softwareBuildID;
        }
        payload.endpoints = this.#createEndpointPayload(device);
        payload.options = options;
        payload.definition_options = definition.options ?? [];
        payload.filtered_attributes = options.filtered_attributes ?? [];
        payload.supports_ota = definition.ota === undefined ? Boolean(definition.supports_ota) : Boolean(definition.ota);

        if (boolExposes) {
            payload.exposes = device.exposes();
        }

        return payload;
    }

    #createGroupExposes(groupname) {
        const groupSupportedTypes = ['light', 'switch', 'lock', 'cover'];
        const groupExposes = {
            foundGroup: false,
            options: {},
            members: [],
            scenes: [],
            ID: null,
            friendly_name: groupname
        };
        groupSupportedTypes.forEach(type => groupExposes[type] = {
            type,
            features: []
        });

        const group = this.zigbee.resolveEntity(groupname);
        if (typeof group !== "undefined") {
            groupExposes.foundGroup = true;
            groupExposes.options = group.options ?? {};
            const devices = [];
            groupExposes.members = this.#createGroupMemberPayload(group, devices);
            groupExposes.scenes = this.#createGroupScenePayload(group);
            groupExposes.ID = group.zh?.groupID ?? group.ID ?? group.id ?? null;
            groupExposes.friendly_name = group.options?.friendly_name ?? groupname;
            this.#processGroupDevices(groupExposes, Array.isArray(group.zh?.members ?? group.members), devices);
        }
        return groupExposes;
    }

    #processGroupDevices(groupExposes, complete, devices) {
        const indexes = new Map();
        const capabilities = new Set();
        groupExposes.members.forEach((member, index) => {
            try {
                const device = devices[index];
                if (!device) {
                    complete = false;
                    return;
                }
                const state = device.zh?.interviewState;
                const endpoints = device.zh?.endpoints;
                if (state != null && (state !== 'SUCCESSFUL' || (endpoints != null &&
                    !this.#matchingEndpoint(endpoints, member.endpoint)))) {
                    groupExposes.interview_incomplete = true;
                    complete = false;
                    return;
                }
                if (!this.#addDeviceExposesToGroup(device, groupExposes, indexes, member, capabilities)) complete = false;
            } catch (error) {
                complete = false;
                const reason = error instanceof Error ? error.message : String(error);
                this.logger.error(`Symcon: skipping group exposes for member ${member.ieee_address || member.device}: ${reason}`);
            }
        });
        // null means incomplete. Only an explicit empty array confirms no lighting capability.
        groupExposes.light.group_capabilities = complete ? [...capabilities] : null;
    }

    #createGroupMemberPayload(group, resolvedDevices) {
        const members = group.zh?.members ?? group.members ?? [];
        if (!Array.isArray(members)) {
            return [];
        }

        return members.map(member => {
            if (!member) {
                resolvedDevices?.push(undefined);
                return {device: '', ieee_address: '', endpoint: ''};
            }
            const ieeeAddress = member.deviceIeeeAddress ?? member.device?.ieeeAddr ?? member.ieeeAddr ?? member.ieee_address ?? '';
            const fallbackDevice = typeof member.device === 'string' ? member.device : member.device?.name ?? '';
            let device;
            try {
                device = this.zigbee.resolveEntity(ieeeAddress || fallbackDevice);
            } catch (error) {
                this.logger.error(`Symcon: cannot resolve group member: ${error.message}`);
            }
            resolvedDevices?.push(device);
            return {
                device: device?.name ?? String(ieeeAddress || fallbackDevice),
                ieee_address: String(ieeeAddress || ''),
                endpoint: this.#groupMemberEndpoint(member)
            };
        });
    }

    #groupMemberEndpoint(member) {
        return String(member.endpoint?.ID ?? member.endpoint?.id ?? member.ID ?? member.id ?? member.endpointID ?? member.endpoint_id ?? '');
    }

    #createGroupScenePayload(group) {
        return this.#plainArray(group.zh?.meta?.scenes ?? group.zh?.scenes ?? group.scenes ?? group.meta?.scenes ?? []);
    }

    #addDeviceExposesToGroup(device, groupExposes, indexes, member, capabilities) {
        let exposes = [];
        this.logger.info(`Symcon addDeviceExposesToGroup: ${device.ieeeAddr ?? device.name ?? 'unknown'}`);
        // Z2M resolves dynamic exposes with the current device and options.
        if (typeof device.exposes === 'function') {
            exposes = device.exposes();
        } else {
            // Older device wrappers may only expose their definitions.
            for (const definition of [device.definition, device._definition]) {
                if (typeof definition?.exposes === 'function') {
                    exposes = exposes.concat(definition.exposes(device.zh, device.options ?? {}));
                } else if (Array.isArray(definition?.exposes)) {
                    exposes = exposes.concat(definition.exposes);
                }
            }
        }

        let complete = Array.isArray(exposes) && exposes.length > 0;
        for (const expose of exposes) {
            const type = expose.type;
            if (!type) complete = false;
            if (!['light', 'switch', 'cover', 'lock'].includes(type)) continue;
            if (!indexes.has(type)) indexes.set(type, new Map());
            if (type === 'light') {
                if (expose.endpoint != null) {
                    const id = device.endpoint?.(expose.endpoint)?.ID;
                    if (id == null || !member.endpoint) complete = false;
                    else if (String(id) !== member.endpoint) continue;
                }
                if (!expose.features?.length) complete = false;
                for (const feature of expose.features) {
                    const name = feature.name ?? feature.property;
                    if (['brightness', 'color_temp', 'color_xy', 'color_hs', 'color'].includes(name)) {
                        capabilities.add(name);
                    } else if (!name || ['color', 'color_temp', 'brightness'].includes(feature.property)) {
                        complete = false;
                    }
                }
            }
            this.#processExposeFeatures(expose, groupExposes[type], indexes.get(type));
        }
        return complete;
    }
    #processExposeFeatures(expose, groupExposeType, index) {
        expose.features.forEach(feature => {
            const existingIndex = index.get(feature.property);
            if (existingIndex === undefined) {
                index.set(feature.property, groupExposeType.features.length);
                groupExposeType.features.push(feature);
                return;
            }

            groupExposeType.features[existingIndex] = this.#mergeGroupExposeFeature(
                groupExposeType.features[existingIndex],
                feature
            );
        });
    }

    #mergeGroupExposeFeature(existing, incoming) {
        const merged = {...existing};
        if (Number.isFinite(existing.access) && Number.isFinite(incoming.access)) {
            merged.access = existing.access & incoming.access;
        }

        if (existing.type !== 'numeric' || incoming.type !== 'numeric') {
            return merged;
        }

        const minimumValues = [existing.value_min, incoming.value_min].filter(Number.isFinite);
        const maximumValues = [existing.value_max, incoming.value_max].filter(Number.isFinite);
        if (minimumValues.length > 0) {
            merged.value_min = Math.max(...minimumValues);
        }
        if (maximumValues.length > 0) {
            merged.value_max = Math.min(...maximumValues);
        }

        if (Number.isFinite(merged.value_min)
            && Number.isFinite(merged.value_max)
            && merged.value_max <= merged.value_min
        ) {
            // Ohne gemeinsamen Wertebereich darf die Gruppe keinen Slider-Befehl anbieten.
            merged.access = Number.isFinite(merged.access) ? merged.access & ~2 : 1;
            delete merged.presets;
        }

        return merged;
    }

    #createEndpointPayload(device) {
        const endpoints = device.zh?.interviewState === 'SUCCESSFUL' && device.zh.endpoints != null
            ? device.zh.endpoints : device.endpoints ?? device.zh?.endpoints ?? {};
        const entries = this.#endpointEntries(endpoints);

        const result = {};
        for (const [key, endpoint] of entries) {
            const id = this.#endpointId(endpoint, key);
            const zhEndpoint = this.#matchingEndpoint(device.zh?.endpoints, id);
            result[id] = {
                id,
                name: endpoint.name ?? endpoint.endpoint_name ?? zhEndpoint?.name ?? zhEndpoint?.endpoint_name ?? device.endpointName?.(endpoint) ?? '',
                bindings: this.#endpointBindings(endpoint, zhEndpoint),
                configured_reportings: this.#endpointConfiguredReportings(endpoint, zhEndpoint),
                clusters: this.#endpointClusters(endpoint, zhEndpoint),
            };
        }

        return result;
    }

    #endpointEntries(endpoints) {
        if (!endpoints) {
            return [];
        }
        if (Array.isArray(endpoints)) {
            return endpoints.map(endpoint => [this.#endpointId(endpoint), endpoint]);
        }
        if (typeof endpoints.entries === 'function') {
            return Array.from(endpoints.entries());
        }
        if (typeof endpoints[Symbol.iterator] === 'function') {
            return Array.from(endpoints).map((endpoint, index) => {
                if (Array.isArray(endpoint) && endpoint.length >= 2) {
                    return endpoint;
                }
                return [this.#endpointId(endpoint, String(index)), endpoint];
            });
        }
        return Object.entries(endpoints);
    }

    #endpointId(endpoint, fallback = '') {
        return String(endpoint.ID ?? endpoint.id ?? endpoint.endpointID ?? endpoint.endpoint_id ?? fallback);
    }

    #matchingEndpoint(endpoints, id) {
        for (const [key, endpoint] of this.#endpointEntries(endpoints)) {
            if (this.#endpointId(endpoint, key) === id) {
                return endpoint;
            }
        }

        return undefined;
    }

    #endpointClusters(...endpoints) {
        const endpoint = endpoints.find(candidate => candidate?.clusters || candidate?.inputClusters || candidate?.outputClusters)
            ?? endpoints.find(candidate => candidate)
            ?? {};
        const clusters = endpoint.clusters ?? {};
        return {
            input: this.#clusterNames(clusters.input ?? endpoint.inputClusters ?? []),
            output: this.#clusterNames(clusters.output ?? endpoint.outputClusters ?? []),
            scenes: this.#plainCollection(clusters.scenes ?? endpoint.scenes ?? []),
        };
    }

    #endpointBindings(...endpoints) {
        const candidates = [];
        for (const endpoint of endpoints) {
            if (!endpoint) {
                continue;
            }
            candidates.push(
                endpoint.bindings,
                endpoint.binds,
                endpoint.bind,
                endpoint.zh?.bindings,
                endpoint.zh?.binds,
                endpoint.zh?.bind,
            );
        }

        return this.#firstPlainCollection(candidates);
    }

    #endpointConfiguredReportings(...endpoints) {
        const candidates = [];
        for (const endpoint of endpoints) {
            if (!endpoint) {
                continue;
            }
            candidates.push(
                endpoint.configured_reportings,
                endpoint.configuredReportings,
                endpoint.configuredReporting,
                endpoint.reportings,
                endpoint.reports,
                endpoint.zh?.configured_reportings,
                endpoint.zh?.configuredReportings,
                endpoint.zh?.configuredReporting,
                endpoint.zh?.reportings,
                endpoint.zh?.reports,
            );
        }

        return this.#firstPlainCollection(candidates);
    }

    #clusterNames(clusters) {
        return this.#plainCollection(clusters).map(cluster => {
            if (typeof cluster === 'string') {
                return cluster;
            }
            return String(cluster.name ?? cluster.ID ?? cluster.id ?? cluster.clusterID ?? cluster);
        });
    }

    // Reporting and binding rows need ZCL identifiers, not the cluster's full
    // attribute/command tables or the target endpoint's live device graph.
    #compactEndpointRow(row) {
        if (!row || typeof row !== 'object' || Array.isArray(row)) return row;
        const result = {...row};
        const {cluster, target} = row;
        if (cluster && typeof cluster === 'object') {
            const {attributes, commands, commandsResponse, ...identity} = cluster;
            result.cluster = identity;
        }
        if (target && typeof target === 'object' && (target.deviceIeeeAddress != null || target.groupID != null)) {
            const fields = ['type', 'groupID', 'group_id', 'ID', 'id', 'endpoint', 'endpointID', 'endpoint_id',
                'deviceIeeeAddress', 'ieeeAddr', 'ieee_address', 'friendly_name', 'name'];
            result.target = Object.fromEntries(fields.filter(key => target[key] != null).map(key => [key, target[key]]));
        }
        return result;
    }

    #firstPlainCollection(candidates) {
        for (const candidate of candidates) {
            const values = this.#plainCollection(candidate, entry => this.#compactEndpointRow(entry));
            if (values.length > 0) {
                return values;
            }
        }

        return [];
    }

    #plainCollection(value, prepare = entry => entry) {
        if (!value) return [];
        if (typeof value === 'string') return [value];
        if (typeof value !== 'object') return [];
        const entries = typeof value.values === 'function' ? value.values()
            : typeof value[Symbol.iterator] === 'function' ? value : Object.values(value);
        return Array.from(entries, entry => this.#plainValue(prepare(entry), new WeakSet(), 0));
    }

    #plainArray(value) {
        if (!Array.isArray(value)) {
            return [];
        }

        return value.map(entry => this.#plainValue(entry, new WeakSet(), 0));
    }

    #plainValue(value, seen, depth) {
        if (value === null || typeof value !== 'object') {
            return value;
        }
        if (seen.has(value)) {
            return undefined;
        }
        if (depth > 3) {
            return String(value);
        }

        // Only ancestors are cycles. Sibling fields can share the same Herdsman object.
        seen.add(value);
        try {
            if (Array.isArray(value)) {
                return value.map(entry => this.#plainValue(entry, seen, depth + 1));
            }

            const result = {};
            for (const [key, entry] of Object.entries(value)) {
                if (typeof entry === 'function') {
                    continue;
                }
                const normalized = this.#plainValue(entry, seen, depth + 1);
                if (typeof normalized !== 'undefined') {
                    result[key] = normalized;
                }
            }

            return result;
        } finally {
            seen.delete(value);
        }
    }
}

module.exports = IPSymconExtension;

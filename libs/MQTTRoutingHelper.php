<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Z2M löst zunächst den vollständigen Namen oder die ID auf, dann höchstens einen Endpunkt. */
trait MQTTRoutingHelper
{
    protected static function IsMQTTIEEEAddress(string $topic): bool
    {
        return preg_match('~^0x[0-9a-f]{16}\z~i', $topic) === 1;
    }

    /** Nur für den aktuellen Vorgang. Eine fehlende Liste ist keine bestätigte leere Liste. */
    protected function ReadMQTTRoutes(): array
    {
        $snapshot = $this->ReadMQTTInventory();
        if ($snapshot === null) {
            // Ein Lesefehler darf keine zuvor gesperrte Zuordnung freigeben.
            return ['targets' => [], 'unavailable' => true];
        }
        $routes = ['targets' => []];
        if (!empty($snapshot['devices']['retained'])) {
            $routes['devices_retained'] = true;
        }
        foreach (['devices', 'groups'] as $kind) {
            if (!\is_array($snapshot[$kind]['list'] ?? null)) {
                continue;
            }
            $routes[$kind] = true;
            foreach ($snapshot[$kind]['list'] as $entry) {
                $name = $entry['friendly_name'] ?? '';
                $id = $kind === 'devices' ? ($entry['ieee_address'] ?? $entry['ieeeAddr'] ?? '') : ($entry['id'] ?? $entry['ID'] ?? '');
                if (!\is_string($name) || $name === '') {
                    continue;
                }
                $id = \is_int($id) || \is_string($id) ? strtolower((string) $id) : '';
                $target = compact('kind', 'id', 'name') + array_intersect_key($entry, ['interview_state' => true, 'endpoint_ids' => true]);
                // Doppelte Namen oder IDs dürfen nicht von der Listenreihenfolge abhängen.
                foreach (array_unique([$name, $id]) as $alias) {
                    if ($alias !== '') {
                        $routes['targets'][$alias] = isset($routes['targets'][$alias]) ? false : $target;
                    }
                }
            }
        }
        return $routes;
    }

    /** Die Instanz bleibt an ihre Konfiguration gebunden, auch nach einer Umbenennung. */
    protected function ConfiguredMQTTRecipient(string $topic, array $routes): ?array
    {
        if ($this instanceof \Zigbee2MQTTDevice) {
            $kind = 'devices';
            $id = strtolower(trim($this->ReadPropertyString('IEEE')));
            if ($id === '' && self::IsMQTTIEEEAddress($topic)) {
                $id = strtolower($topic);
            }
        } elseif ($this instanceof \Zigbee2MQTTGroup) {
            $kind = 'groups';
            $id = (string) ($this->ReadPropertyInteger('GroupId') ?: '');
        } else {
            return ['name' => $topic, 'id' => ''];
        }
        if (!self::MatchesMQTTRecipient($routes, $topic, $kind, $id)) {
            return null;
        }
        return $routes['targets'][$topic] ?? ['name' => $topic, 'id' => $id];
    }

    /** Erwartetes Ziel bei relativen Befehlen, bewusst frei gewähltes Ziel bei CommandExt und Szenen. */
    protected function ValidateMQTTRoute(string $target, ?string $configured = null): bool
    {
        $routes = $this->ReadMQTTRoutes();
        if (str_ends_with($target, '/response') && isset($routes['targets'][substr($target, 0, -\strlen('/response'))]) && !$this->HasLegacyCommandBridge()) {
            return false;
        }
        if ($configured === null) {
            return $this->MatchesExplicitMQTTRecipient($target, $routes);
        }
        if ($this->ConfiguredMQTTRecipient($configured, $routes) === null) {
            return false;
        }
        if ($target === $configured) {
            return true;
        }
        // Ein exakter Name hat Vorrang vor einem gleichnamigen Endpunkt.
        $slash = strrpos($target, '/');
        return $this instanceof \Zigbee2MQTTDevice && $slash !== false && substr($target, 0, $slash) === $configured
            && !isset($routes['targets'][$target]);
    }

    protected function AcceptMQTTReport(string $topic, bool $availability, ?array $payload = null): bool
    {
        $routes = $this->ReadMQTTRoutes();
        if ($this->ConfiguredMQTTRecipient($topic, $routes) === null) {
            return false;
        }
        $suffix = '/' . self::AVAILABILITY_TOPIC;
        if ($availability) {
            return !isset($routes['targets'][$topic . $suffix]);
        }
        // Ein Status des Eltern-Topics ist kein Schaltwert des gleichnamigen Kindes.
        return !str_ends_with($topic, $suffix) || !isset($routes['targets'][substr($topic, 0, -\strlen($suffix))])
            || !\in_array($payload['state'] ?? null, ['online', 'offline'], true);
    }

    /** Auch freie Bridge-Aufträge können Endpunkte getrennt oder als Teil des Gerätenamens adressieren. */
    private function ValidateBridgeEndpoints(string $operation, array $payload): bool
    {
        $pairs = match ($operation) {
            'device/bind', 'device/unbind'                              => ['from' => 'from_endpoint', 'to' => 'to_endpoint'],
            'device/reporting/configure', 'device/reporting/read'       => ['id' => 'endpoint'],
            'group/members/add', 'group/members/remove'                 => ['device' => 'endpoint'],
            'device/binds/clear'                                        => ['target' => 'endpoint'],
            default                                                     => []
        };
        if (!$pairs) {
            return true;
        }
        $routes = $this->ReadMQTTRoutes();
        foreach ($pairs as $field => $selector) {
            $name = $payload[$field] ?? '';
            $endpoint = $payload[$selector] ?? '';
            if (!is_scalar($name) || !is_scalar($endpoint)) {
                return false;
            }
            $name = (string) $name;
            $endpoint = trim((string) $endpoint);
            if ($name === '' || $name === 'coordinator') {
                continue;
            }
            if (!isset($routes['targets'][$name]) && ($slash = strrpos($name, '/')) !== false
                && isset($routes['targets'][substr($name, 0, $slash)])) {
                $suffix = substr($name, $slash + 1);
                if ($endpoint !== '' && $endpoint !== $suffix) {
                    return false;
                }
                $endpoint = $suffix;
                $name = substr($name, 0, $slash);
            }
            if (self::IsMQTTIEEEAddress($name)) {
                $name = strtolower($name);
            }
            if (!$this->MatchesExplicitMQTTRecipient($name, $routes)
                || !DeviceInterview::AllowsEndpoint($routes['targets'][$name] ?? [], $endpoint)) {
                return false;
            }
        }
        return true;
    }
    /** Vergleicht den tatsächlichen Empfänger einschließlich freier Topics und IEEE-Aliase. */
    private function CheckCompatibilityRoute(string $topic, array $payload): bool
    {
        $topic = trim($topic, '/');
        if (str_starts_with($topic, 'bridge/') || str_starts_with($topic, 'SymconExtension/')
            || !preg_match('~^(.+?)/(get|set)(?:/(.+))?$~D', $topic, $parts)) {
            return true;
        }
        [, $target, $operation] = $parts;
        if (isset($parts[3])) {
            $payload = [$parts[3] => $payload];
        }
        if (str_ends_with($target, '/request') && !$this->HasLegacyCommandBridge()) {
            $target = substr($target, 0, -8);
        }
        $local = $this instanceof \Zigbee2MQTTDevice ? trim($this->ReadPropertyString(self::MQTT_TOPIC), '/') : '';
        if ($local === $target) {
            $policy = $this->DevicePolicy();
            if ($policy && ($policy['scope']['ieee'] ?? '') !== '') {
                $recipient = $this->ConfiguredMQTTRecipient($local, $this->ReadMQTTRoutes());
                if (!$recipient || ($recipient['id'] !== '' && $recipient['id'] !== $policy['scope']['ieee'])) {
                    return false;
                }
            }
            return $this->CheckDevicePolicy($policy, $operation, $payload, '');
        }
        $routes = $this->ReadMQTTRoutes();
        $endpoint = '';
        if (!isset($routes['targets'][$target]) && ($slash = strrpos($target, '/')) !== false) {
            $parent = substr($target, 0, $slash);
            if ($parent === $local || isset($routes['targets'][$parent]) || self::IsMQTTIEEEAddress($parent)) {
                $endpoint = substr($target, $slash + 1);
                $target = $parent;
            }
        }
        $recipient = $routes['targets'][$target] ?? null;
        if ($recipient === false || ($endpoint !== '' && !DeviceInterview::AllowsEndpoint($recipient ?? [], $endpoint))) {
            return false;
        }
        if ($operation === 'set' && $this instanceof \Zigbee2MQTTGroup) {
            $topicName = trim($this->ReadPropertyString(self::MQTT_TOPIC), '/');
            $groupID = $this->ReadPropertyInteger('GroupId');
            $ownGroup = $target === $topicName || ($groupID > 0 && $target === (string) $groupID)
                || (($recipient['kind'] ?? '') === 'groups' && ($routes['targets'][$topicName] ?? null) === $recipient);
            if ($ownGroup && !$this->AllowsGroupLightWrite($payload)) {
                return false;
            }
        }
        if (($recipient['kind'] ?? '') === 'groups') {
            return true;
        }
        $ieee = $recipient['id'] ?? (self::IsMQTTIEEEAddress($target) ? strtolower($target) : '');
        $name = $recipient['name'] ?? $target;
        if ($local !== '' && $ieee !== '') {
            $own = $this->DevicePolicy();
            if (($own['scope']['ieee'] ?? '') === $ieee) {
                return $this->CheckDevicePolicy($own, $operation, $payload, $endpoint);
            }
        }
        foreach ($this->LocalMQTTRecipients(self::GUID_MODULE_DEVICE) as [, $id, $configured, $owner]) {
            $selectedEndpoint = $endpoint;
            $resolveDetectedIEEE = $ieee !== '' && $id === '' && self::IsMQTTIEEEAddress($target) && $name !== $configured;
            if (!$resolveDetectedIEEE && $name !== $configured && !($ieee !== '' && strtolower($id) === $ieee)) {
                if ($recipient !== null || $endpoint !== '' || !str_starts_with($target, $configured . '/')) {
                    continue;
                }
                $selectedEndpoint = substr($target, \strlen($configured) + 1);
                if (str_contains($selectedEndpoint, '/')) {
                    continue;
                }
            }
            try {
                $policy = $owner === $this->InstanceID ? $this->DevicePolicy() : (Z2M_GetVariableMaintenanceInputs($owner)['DeviceCompatibility'] ?? []);
            } catch (\Throwable) {
                return false;
            }
            if ($resolveDetectedIEEE && ($policy['scope']['ieee'] ?? '') !== $ieee) {
                continue;
            }
            if (!$this->CheckDevicePolicy($policy, $operation, $payload, $selectedEndpoint)) {
                return false;
            }
        }
        return true;
    }

    private function CheckDevicePolicy(array $policy, string $operation, array $payload, string $endpoint): bool
    {
        $reason = DeviceCompatibility::RejectReason($policy, $operation, $payload, $endpoint);
        if ($reason === null) {
            return true;
        }
        $this->SendDebug(__FUNCTION__, $reason, 0);
        return false;
    }

    private static function MatchesMQTTRecipient(array $routes, string $topic, string $kind, string $id): bool
    {
        if (isset($routes['unavailable'])) {
            return false;
        }
        $target = $routes['targets'][$topic] ?? null;
        if ($target === null) {
            // Ältere Installationen ohne Bridge bleiben benutzbar. Ein bekannter Elternpfad
            // ist aber kein Ersatz für ein fehlendes Gerät oder eine fehlende Gruppe.
            $slash = strrpos($topic, '/');
            return !isset($routes[$kind]) && ($slash === false || !isset($routes['targets'][substr($topic, 0, $slash)]));
        }
        if ($target === false || $target['kind'] !== $kind || ($id !== '' && $target['id'] !== strtolower($id))) {
            return false;
        }
        return ($target['id'] === '' || $routes['targets'][$target['id']] === $target)
            && $routes['targets'][$target['name']] === $target;
    }

    /** Ein freier Befehl darf bewusst ein anderes Ziel ansprechen, aber keine lokale Bindung umgehen. */
    private function MatchesExplicitMQTTRecipient(string $topic, array $routes): bool
    {
        if (isset($routes['unavailable'])) {
            return false;
        }
        $targets = $routes['targets'];
        $recipient = $topic;
        if (!isset($targets[$topic]) && ($slash = strrpos($topic, '/')) !== false) {
            $parent = substr($topic, 0, $slash);
            if (isset($targets[$parent])) {
                // Z2M würde bei einer Gruppe den vermeintlichen Endpunkt ignorieren.
                if (($targets[$parent]['kind'] ?? '') !== 'devices') {
                    return false;
                }
                $recipient = $parent;
            }
        }
        $target = $targets[$recipient] ?? null;
        if ($target === false || ($target !== null && !self::MatchesMQTTRecipient($routes, $recipient, $target['kind'], $target['id']))) {
            return false;
        }
        if (self::IsMQTTIEEEAddress($recipient)
            && !self::MatchesMQTTRecipient($routes, $recipient, 'devices', $recipient)) {
            return false;
        }
        if (!isset($routes['devices']) && !isset($routes['groups'])) {
            return true;
        }
        foreach ([self::GUID_MODULE_DEVICE, self::GUID_MODULE_GROUP] as $module) {
            foreach ($this->LocalMQTTRecipients($module) as [$device, $id, $name]) {
                if (($name === $topic || $name === $recipient)
                    && !self::MatchesMQTTRecipient($routes, $name, $device ? 'devices' : 'groups', $id)) {
                    return false;
                }
            }
        }
        return true;
    }
}

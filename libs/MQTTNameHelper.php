<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Gemeinsame Namensregeln für Bridge, freie Befehle und Konfigurator. */
trait MQTTNameHelper
{
    // Bestandsbefehle behalten ihre versionsabhängigen Regeln.
    protected static function IsAmbiguousFriendlyName(string $name, bool $allowRequestSuffix = false): bool
    {
        $name = trim($name, '/');
        return (!$allowRequestSuffix && str_ends_with($name, '/request'))
            || preg_match('~/(?:get|set)(?:/|\z)~', $name) === 1;
    }

    protected function ValidateBridgeNameChange(string $topic, array $payload): bool
    {
        $topic = trim($topic, '/');
        $prefix = 'bridge/request/';
        if (!str_starts_with($topic, $prefix)) {
            if (!str_contains($topic, '/' . $prefix)) {
                return true;
            }
            // Auch ein nochmals im freien Topic enthaltenes Basistopic trifft den Z2M-Parser.
            $prefix = $this->MQTTBaseTopic() . '/' . $prefix;
            $offset = strpos($topic, $prefix);
            if ($offset === false) {
                return true;
            }
            $topic = substr($topic, $offset);
        }
        $operation = strtolower(substr($topic, \strlen($prefix)));
        if (!\in_array($operation, ['device/rename', 'group/rename', 'group/add'], true)) {
            return $this->ValidateBridgeEndpoints($operation, $payload);
        }
        $adding = $operation === 'group/add';
        $names = self::CheckedNameVariants($payload[$adding ? 'friendly_name' : 'to'] ?? null);
        if ($names === []) {
            trigger_error($this->Translate('Invalid or reserved MQTT name. Choose a different friendly name.'), E_USER_NOTICE);
            return false;
        }
        $device = $operation === 'device/rename';
        $from = $adding || ($device && ($payload['last'] ?? false) === true) ? null : ($payload['from'] ?? null);
        $source = \is_string($from) || \is_int($from) ? (string) $from : '';
        $neighbors = [];
        foreach ($names as $name) {
            $neighbors = array_merge($neighbors, self::CollidingMQTTNames($name));
        }
        if ($this->HasMQTTNameConflict($names, $neighbors, $device, $source)) {
            trigger_error($this->Translate('MQTT name conflicts with an existing device or group. Choose a different friendly name.'), E_USER_NOTICE);
            return false;
        }
        return true;
    }

    protected static function MQTTNameWarnings(array $devices, array $groups, array $localDevices, array $localGroups): array
    {
        $names = [];
        $warnings = [];
        $ids = [];
        foreach ([[$devices, $localDevices], [$groups, $localGroups]] as [$list, $local]) {
            $current = [];
            foreach ($list as $entry) {
                $name = $entry['friendly_name'];
                if ($name === '' || ($entry['type'] ?? '') === 'Coordinator') {
                    continue;
                }
                if (isset($current[$name])) {
                    $warnings[$name] = $name;
                }
                $id = (string) ($entry['ieeeAddr'] ?? $entry['ID'] ?? '');
                if ($id !== '' && $id !== $name) {
                    $ids[$id] = true;
                }
                $current[$name] = $name;
            }
            // Nur innerhalb derselben Art können Instanz und Listeneintrag dasselbe Ziel darstellen.
            foreach ($local as $name) {
                if (\is_string($name) && $name !== '') {
                    $current[$name] = $name;
                }
            }
            $warnings += array_intersect_key($current, $names);
            $names += $current;
        }
        foreach ($names as $name) {
            if (isset($ids[$name]) || self::CheckedNameVariants($name) === []) {
                $warnings[$name] = $name;
            }
            foreach (self::CollidingMQTTNames($name) as $other) {
                if (isset($names[$other])) {
                    $warnings[$name] = $name;
                    $warnings[$other] = $other;
                }
            }
        }
        return array_values($warnings);
    }

    /** Nur bereits empfangene Listen der passenden Bridge, ohne zusätzliche MQTT-Abfrage. */
    protected function ReadMQTTInventory(?string &$reason = null): ?array
    {
        $reason = null;
        if (!isset($this->InstanceID) || !IPS_InstanceExists($this->InstanceID)) {
            return [];
        }
        $bridge = $this->ResolveMQTTBridge();
        if ($bridge === null) {
            $reason = 'Mehrere Bridges passen zum MQTT-Gateway und Basistopic.';
            return null;
        }
        if ($bridge !== false) {
            try {
                $json = $bridge === $this->InstanceID ? $this->GetConfiguratorSnapshot() : \Z2M_GetConfiguratorSnapshot($bridge);
                $snapshot = \is_string($json) ? json_decode($json, true) : null;
                if (!\is_array($snapshot)) {
                    $reason = 'Die Bridge hat ungültige Geräte- und Gruppendaten geliefert.';
                    return null;
                }
                return $snapshot;
            } catch (\Throwable $error) {
                $reason = 'Die Geräte- und Gruppendaten der Bridge konnten nicht gelesen werden.';
                $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
                return null;
            }
        }
        return [];
    }

    private static function IsUnsafeNewName(string $name): bool
    {
        if ($name === '' || str_starts_with($name, '/') || str_ends_with($name, '/')
            || preg_match('~[+#\p{Cc}\x{2028}\x{2029}\x{FDD0}-\x{FDEF}\x{FFFE}\x{FFFF}]|/[0-9]+\z~u', $name) !== 0
            || strcasecmp($name, 'coordinator') === 0 || $name === 'bridge' || str_starts_with($name, 'bridge/')
            || self::IsAmbiguousFriendlyName($name)) {
            return true;
        }
        foreach ([self::SYMCON_EXTENSION_REQUEST, self::SYMCON_EXTENSION_RESPONSE, self::SYMCON_EXTENSION_LIST_REQUEST, self::SYMCON_EXTENSION_LIST_RESPONSE] as $prefix) {
            if (str_starts_with('/' . $name . '/', $prefix)) {
                return true;
            }
        }
        return false;
    }

    // Zigbee2MQTT nutzt String.trim() bei rename, aber nicht bei group/add.
    // Beide Schreibweisen prüfen, den übertragenen Payload nie ändern.
    private static function CheckedNameVariants(mixed $name): array
    {
        if (!\is_string($name) || self::IsUnsafeNewName($name)) {
            return [];
        }
        $trimmed = preg_replace('~\A[\p{Zs}\x{FEFF}]+|[\p{Zs}\x{FEFF}]+\z~u', '', $name);
        if ($trimmed === $name) {
            return [$name];
        }
        return $trimmed === null || self::IsUnsafeNewName($trimmed) ? [] : [$name, $trimmed];
    }

    /** Direkte Nachbarn in beiden Richtungen, keine pauschale Sperre von Unterpfaden. */
    private static function CollidingMQTTNames(string $name): array
    {
        $names = [];
        foreach (['/request', '/response', '/' . self::AVAILABILITY_TOPIC] as $suffix) {
            $names[] = $name . $suffix;
            if (str_ends_with($name, $suffix)) {
                $names[] = substr($name, 0, -\strlen($suffix));
            }
        }
        return $names;
    }

    private function HasMQTTNameConflict(array $names, array $neighbors, bool $device, string $source): bool
    {
        $sourceMatches = 0;
        $replacingNeighbor = false;
        $snapshot = $this->ReadMQTTInventory();
        if ($snapshot === null) {
            return true;
        }
        foreach ($this->MQTTNameInventory($snapshot) as [$isDevice, $id, $existing]) {
            if (\in_array($existing, $names, true) || \in_array($id, $names, true)) {
                return true;
            }
            $own = $device === $isDevice && $source !== '' && ($source === $id || $source === $existing);
            if ($own) {
                ++$sourceMatches;
            }
            if (\in_array($existing, $neighbors, true)) {
                if (!$own) {
                    return true;
                }
                $replacingNeighbor = true;
            }
        }
        // Nur eine eindeutig identifizierte Quelle darf ihren bisherigen Namen ablösen.
        return $replacingNeighbor && $sourceMatches !== 1;
    }

    /** Bei fehlender Liste nur lokale Instanzen desselben Netzes berücksichtigen. */
    private function MQTTNameInventory(array $snapshot): iterable
    {
        foreach (['devices' => self::GUID_MODULE_DEVICE, 'groups' => self::GUID_MODULE_GROUP] as $kind => $module) {
            $device = $kind === 'devices';
            if (\is_array($snapshot[$kind]['list'] ?? null)) {
                foreach ($snapshot[$kind]['list'] as $entry) {
                    $id = $device ? ($entry['ieee_address'] ?? $entry['ieeeAddr'] ?? '') : ($entry['id'] ?? $entry['ID'] ?? '');
                    yield [$device, \is_string($id) || \is_int($id) ? (string) $id : '', $entry['friendly_name'] ?? ''];
                }
                continue;
            }
            yield from $this->LocalMQTTRecipients($module);
        }
    }

    private function LocalMQTTRecipients(string $module): iterable
    {
        if (!isset($this->InstanceID) || !IPS_InstanceExists($this->InstanceID)) {
            return;
        }
        $connection = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $base = $this->MQTTBaseTopic();
        $device = $module === self::GUID_MODULE_DEVICE;
        foreach (IPS_GetInstanceListByModuleID($module) as $instance) {
            if (!IPS_InstanceExists($instance) || IPS_GetInstance($instance)['ConnectionID'] !== $connection
                || $this->MQTTBaseTopic($instance) !== $base) {
                continue;
            }
            $id = @IPS_GetProperty($instance, $device ? 'IEEE' : 'GroupId');
            yield [$device, $id ? (string) $id : '', @IPS_GetProperty($instance, self::MQTT_TOPIC), $instance];
        }
    }
}

<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

trait FP400SoftwareZones
{
    private const FP400_SOFTWARE_BUFFER = 'FP400SoftwareZones';
    private const FP400_SOFTWARE_FIELDS = ['x_min', 'x_max', 'y_min', 'y_max'];

    public function RequestFP400SoftwareZoneCommand(string $action, array $request): string
    {
        if (!\in_array($action, ['read', 'write', 'remove'], true)) {
            return 'invalid';
        }
        $lock = 'Z2M_FP400_SoftwareZones_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 0)) {
            return 'busy';
        }
        try {
            return $this->ApplyFP400SoftwareZoneCommand($action, $request);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    protected function WriteFP400SoftwareZones(int $bridge, string $device, array $zones): bool
    {
        return \Z2M_SetDeviceOptions($bridge, $device, json_encode(['software_zones' => $zones], JSON_THROW_ON_ERROR));
    }

    protected function LoadFP400SoftwareOptions(): array|bool
    {
        return $this->SendDataQuiet(
            self::SYMCON_EXTENSION_REQUEST . static::$ExtensionTopic . $this->ReadPropertyString(self::MQTT_TOPIC),
            [],
            5000
        );
    }

    protected function GetDynamicPayloadFeature(string $ident): ?array
    {
        if (preg_match('/\Asoftware_zone_[1-9]\d*_(occupancy|count)\z/', $ident, $matches) !== 1
            || $this->ReadAttributeString('Model') !== 'FP400') {
            return null;
        }
        $feature = ['property' => $ident, 'name' => $ident, 'type' => 'numeric', 'access' => 1];
        if ($matches[1] === 'occupancy') {
            $feature['type'] = 'binary';
            $feature['value_on'] = true;
            $feature['value_off'] = false;
        }
        return $feature;
    }

    private function ApplyFP400SoftwareZoneCommand(string $action, array $request): string
    {
        $scope = $this->GetFP400ZoneContext()['scope'] ?? null;
        if ($scope === null || ($request['scope'] ?? null) !== $scope
            || !$this->SupportsFP400SoftwareZones($this->ReadAttributeArray(self::ATTRIBUTE_DEVICE_OPTION_DEFINITIONS))) {
            return 'unavailable';
        }
        if (!$this->HasActiveParent()) {
            return 'offline';
        }
        $current = $this->FetchFP400SoftwareZones($scope);
        if ($current === null) {
            return 'unconfirmed';
        }
        $revision = $this->StoreFP400SoftwareZones($scope, $current);
        if ($action === 'read') {
            return 'reported';
        }
        if (($request['revision'] ?? null) !== $revision) {
            return 'refresh';
        }

        $index = $request['zone_id'] ?? null;
        $count = \count($current);
        if (!\is_int($index) || $index < 1 || $index > $count + 1) {
            return 'invalid';
        }
        $next = $current;
        if ($action === 'write') {
            $rectangle = $this->NormalizeFP400SoftwareRectangle($request['rectangle'] ?? null);
            if ($rectangle === null) {
                return 'invalid';
            }
            $next[$index - 1] = $rectangle;
        } else {
            if ($index > $count || ($index < $count && ($request['confirm_shift'] ?? null) !== true)) {
                return 'invalid';
            }
            array_splice($next, $index - 1, 1);
        }
        if ($next === $current) {
            return 'unchanged';
        }
        $bridge = $this->FindMatchingBridgeInstanceID();
        if ($bridge === false || !\function_exists('Z2M_SetDeviceOptions')) {
            return 'software_bridge_required';
        }
        $name = $this->ReadPropertyString('IEEE') ?: $this->ReadPropertyString(self::MQTT_TOPIC);
        if (!$this->WriteFP400SoftwareZones($bridge, $name, $next)) {
            return 'send_failed';
        }
        $confirmed = $this->FetchFP400SoftwareZones($scope);
        if ($confirmed === null) {
            $this->SetBuffer(self::FP400_SOFTWARE_BUFFER, json_encode([
                'scope' => $scope, 'zones' => [], 'revision' => null, 'since' => time()
            ], JSON_THROW_ON_ERROR));
            return 'unconfirmed';
        }
        $this->StoreFP400SoftwareZones($scope, $confirmed);
        return $confirmed === $next ? 'reported' : 'unconfirmed';
    }

    private function FetchFP400SoftwareZones(string $scope): ?array
    {
        $info = $this->LoadFP400SoftwareOptions();
        if (($this->GetFP400ZoneContext()['scope'] ?? null) !== $scope || ($info['model'] ?? null) !== 'FP400'
            || !\is_array($info['options'] ?? null) || !\is_array($info['definition_options'] ?? null)
            || !$this->SupportsFP400SoftwareZones($info['definition_options'])) {
            return null;
        }
        $ieee = $this->ReadPropertyString('IEEE') ?: $this->ReadAttributeString('IEEE');
        if ($ieee !== '' && strcasecmp($ieee, (string) ($info['ieeeAddr'] ?? '')) !== 0) {
            return null;
        }
        $raw = $info['options']['software_zones'] ?? [];
        if (!\is_array($raw) || !array_is_list($raw)) {
            return null;
        }
        $zones = [];
        foreach ($raw as $entry) {
            $zone = $this->NormalizeFP400SoftwareRectangle($entry);
            if ($zone === null) {
                return null;
            }
            $zones[] = $zone;
        }
        return $zones;
    }

    private function SupportsFP400SoftwareZones(array $options): bool
    {
        foreach ($options as $option) {
            if (($option['property'] ?? null) === 'software_zones' && ($option['type'] ?? null) === 'list') {
                return true;
            }
        }
        return false;
    }

    private function NormalizeFP400SoftwareRectangle(mixed $entry): ?array
    {
        if (!\is_array($entry) || \count($entry) !== 4) {
            return null;
        }
        $zone = [];
        foreach (self::FP400_SOFTWARE_FIELDS as $field) {
            $value = $entry[$field] ?? null;
            if ((!\is_int($value) && !\is_float($value)) || !is_finite((float) $value)) {
                return null;
            }
            $zone[$field] = (float) $value;
        }
        return $zone['x_min'] < $zone['x_max'] && $zone['y_min'] < $zone['y_max'] ? $zone : null;
    }

    private function StoreFP400SoftwareZones(string $scope, array $zones): string
    {
        $revision = hash('sha256', json_encode($zones, JSON_THROW_ON_ERROR));
        $old = json_decode($this->GetBuffer(self::FP400_SOFTWARE_BUFFER), true);
        $changed = ($old['scope'] ?? null) === $scope && $old['revision'] !== $revision;
        $since = $changed ? time() : (($old['scope'] ?? null) === $scope ? $old['since'] : 0);
        $this->SetBuffer(self::FP400_SOFTWARE_BUFFER, json_encode([
            'scope' => $scope, 'zones' => $zones, 'revision' => $revision, 'since' => $since
        ], JSON_THROW_ON_ERROR));
        $options = $this->ReadAttributeArray(self::ATTRIBUTE_DEVICE_OPTIONS);
        if (($options['software_zones'] ?? []) !== $zones) {
            $options['software_zones'] = $zones;
            $this->WriteAttributeArray(self::ATTRIBUTE_DEVICE_OPTIONS, $options);
        }
        $this->EnsureFP400SoftwareZoneVariables($zones, $since === 0);
        return $revision;
    }

    private function EnsureFP400SoftwareZoneVariables(array $zones, bool $useLastPayload): void
    {
        $lastPayload = $useLastPayload ? $this->lastPayload : [];
        $this->BeginVariableCatalogBatch();
        try {
            foreach (array_keys($zones) as $index) {
                foreach (['occupancy', 'count'] as $field) {
                    $ident = 'software_zone_' . ($index + 1) . '_' . $field;
                    if (@IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false) {
                        continue;
                    }
                    $feature = $this->GetDynamicPayloadFeature($ident);
                    $variable = $feature === null ? null : $this->getOrRegisterVariable($ident, $feature);
                    if ($variable && isset($lastPayload[$ident])) {
                        $this->SetValue($ident, $lastPayload[$ident]);
                    }
                }
            }
        } finally {
            $this->EndVariableCatalogBatch();
        }
    }

    private function ReadFP400SoftwareZoneState(string $scope): ?array
    {
        if (!$this->SupportsFP400SoftwareZones($this->ReadAttributeArray(self::ATTRIBUTE_DEVICE_OPTION_DEFINITIONS))) {
            return null;
        }
        $cached = json_decode($this->GetBuffer(self::FP400_SOFTWARE_BUFFER), true);
        if (($cached['scope'] ?? null) !== $scope) {
            return ['zones' => null, 'revision' => null];
        }
        $zones = [];
        $online = $this->HasActiveParent();
        foreach ($cached['zones'] as $index => $rectangle) {
            $id = $index + 1;
            $zone = ['zone_id' => $id, 'rectangle' => $rectangle, 'enabled' => true];
            foreach (['occupancy', 'count'] as $field) {
                $variable = @IPS_GetObjectIDByIdent('software_zone_' . $id . '_' . $field, $this->InstanceID);
                $zone[$field] = $online && $variable !== false && IPS_VariableExists($variable)
                    && IPS_GetVariable($variable)['VariableUpdated'] > $cached['since'] ? GetValue($variable) : null;
            }
            $zones[] = $zone;
        }
        return ['zones' => $zones, 'revision' => $cached['revision']];
    }
}

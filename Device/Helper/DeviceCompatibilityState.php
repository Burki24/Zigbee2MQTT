<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Hält den Automationsvertrag getrennt von den jeweils aktuellen MQTT-Exposes. */
trait DeviceCompatibilityState
{
    private const COMPATIBILITY_ATTRIBUTE = 'DeviceCompatibility';
    private const COMPATIBILITY_VERSION = 1;

    /** Bei unvollständiger Migration keine neue Berechtigung aus der Variablenliste ableiten. */
    protected function DevicePolicy(): array
    {
        $record = $this->ReadCompatibilityRecord();
        $model = $record['model'] ?? $this->ReadAttributeString('Model');
        if (!DeviceCompatibility::Supports($model) || ($model === 'TS011F_with_threshold' && $record === [])) {
            return [];
        }
        if (!$record || $record['pending'] || !self::SameCompatibilityDevice($record['scope'], $this->CompatibilityScope())) {
            return ['model' => $model, 'fields' => [], 'blocked' => true, 'scope' => $record['scope'] ?? []];
        }
        // Ältere Datensätze belegen den Schlossendpunkt noch nicht.
        if ($model === 'ZYA-C4-MOD-S' && empty($record['fields']['state']['verified'])) {
            $record['fields']['state']['access'] &= 1;
            $record['fields']['state']['conflict'] = true;
        }
        foreach ($record['original'] as $ident => $entry) {
            if ($entry['id'] !== false && @IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== $entry['id']) {
                // Keine alte Freigabe auf eine ersetzte Variable übertragen.
                unset($record['original'][$ident]);
            }
        }
        return $record;
    }

    /** Für reine Messwerte ist keine Migration erforderlich. Die Empfangslogik bleibt unverändert. */
    protected function DeviceCommandPolicy(): array
    {
        $policy = $this->DevicePolicy();
        if ($policy) {
            return $policy;
        }
        $model = $this->ReadAttributeString('Model');
        return DeviceCompatibility::HasReadOnlyFields($model)
            ? ['model' => $model, 'fields' => [], 'scope' => ['ieee' => $this->GetConfiguredIEEE()]]
            : [];
    }

    /** Keine Sperre während des Geräteabrufs oder beim Warten auf eine MQTT-Antwort. */
    protected function WithCompatibilityLock(\Closure $operation): mixed
    {
        $name = 'Z2M_DeviceDefinition_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($name, 5000)) {
            throw new \RuntimeException('Device definition is busy');
        }
        try {
            return $operation();
        } finally {
            IPS_SemaphoreLeave($name);
        }
    }

    /** Übersetzung ausschließlich für den typisierten Variablenweg. */
    protected function HandleCompatibilityAction(string $ident, mixed $value): ?bool
    {
        $policy = $this->DevicePolicy();
        if (!$policy || !DeviceCompatibility::Applies($policy['model'], $ident)) {
            return null;
        }
        $field = $policy['fields'][explode('__', $ident, 2)[0]] ?? null;
        if (!$field || !($field['access'] & 2)) {
            $this->SendDebug(__FUNCTION__, 'No write access: ' . $ident, 0);
            return false;
        }
        if ($field['type'] !== 'binary') {
            return null;
        }
        $entry = $policy['original'][$ident] ?? null;
        if ($policy['model'] === 'ZYA-C4-MOD-S' && (empty($entry['id']) || $value === 'TOGGLE'
            || ($entry['existing'] && empty($entry['approved'])))) {
            $this->SendDebug(__FUNCTION__, 'Existing lock action requires activation', 0);
            return false;
        }
        if (\is_bool($value)) {
            $tokens = $ident === 'child_lock' && str_starts_with($policy['model'], 'SR-')
                ? ($entry['tokens'] ?? []) : $field['tokens'];
            if (count($tokens) < 2) {
                $this->SendDebug(__FUNCTION__, 'Unknown Boolean mapping: ' . $ident, 0);
                return false;
            }
            $value = $tokens[$value ? 0 : 1];
        }
        if (!\in_array($value, $field['tokens'], true)) {
            $this->SendDebug(__FUNCTION__, 'Invalid binary value: ' . $ident, 0);
            return false;
        }
        return $this->SendSetCommand([$ident => $value]);
    }

    protected function CompatibleReport(array $payload, bool $retained, array $policy): array
    {
        if ($policy['model'] === 'ZYA-C4-MOD-S') {
            unset($payload['code'], $payload['pin'], $payload['pin_code'], $payload['pincode'], $payload['action_code']);
        }
        foreach ($payload as $key => $value) {
            if (!\is_string($key) || !DeviceCompatibility::Applies($policy['model'], $key)) {
                continue;
            }
            $field = $policy['fields'][$key] ?? null;
            if (!empty($policy['blocked']) || isset($policy['retired'][$key]) || ($retained && $key === 'action')) {
                unset($payload[$key]);
                continue;
            }
            if (!$field) {
                if (!DeviceCompatibility::IsEcho($policy, $key) || !@IPS_GetObjectIDByIdent($key, $this->InstanceID)) {
                    unset($payload[$key]);
                }
                continue;
            }
            if (!($field['access'] & 1)) {
                unset($payload[$key]);
            } elseif ($field['type'] === 'composite') {
                $parts = [];
                foreach (\is_array($value) ? $value : [] as $name => $part) {
                    if ((($field['children'][$name] ?? 0) & 1) && (\is_int($part) || \is_float($part))) {
                        $parts[$name] = $part;
                    }
                }
                if ($parts) {
                    $payload[$key] = $parts;
                } else {
                    unset($payload[$key]);
                }
            } elseif ($field['type'] === 'numeric' && !\is_int($value) && !\is_float($value)) {
                unset($payload[$key]);
            } elseif ($field['type'] === 'binary') {
                $tokens = $key === 'child_lock' && str_starts_with($policy['model'], 'SR-')
                    ? ($policy['original'][$key]['tokens'] ?? []) : $field['tokens'];
                $index = array_search($value, $tokens, true);
                if ($index === false || $index > 1) {
                    unset($payload[$key]);
                }
            } elseif ($field['type'] === 'enum' && !\in_array($value, $field['values'], true)
                && !($key === 'action' && $policy['model'] === 'ZYA-C4-MOD-S' && \in_array($value, self::YALE_ALARM_ACTIONS, true))) {
                unset($payload[$key]);
            }
        }
        // Detailzustand vor Sammelwert, einmalige Handlung erst nach den Statuswerten.
        if (isset($policy['fields']['lock_state'])) {
            $lock = [];
            foreach (['lock_state', 'state'] as $name) {
                if (isset($payload[$name])) {
                    $lock[$name] = $payload[$name];
                }
            }
            $action = array_intersect_key($payload, ['action' => true]);
            unset($payload['action']);
            return $lock + $payload + $action;
        }
        return $payload;
    }

    protected function CompatibilityScope(): array
    {
        return [
            'gateway' => (int) IPS_GetInstance($this->InstanceID)['ConnectionID'],
            'base'    => $this->MQTTBaseTopic(),
            'bridge'  => $this->FindMatchingBridgeInstanceID(),
            'topic'   => trim($this->ReadPropertyString(self::MQTT_TOPIC), '/'),
            'ieee'    => $this->GetConfiguredIEEE()
        ];
    }

    private function ReadCompatibilityRecord(): ?array
    {
        $raw = $this->ReadAttributeString(self::COMPATIBILITY_ATTRIBUTE);
        if ($raw === '') {
            return [];
        }
        $record = json_decode($raw, true);
        if (($record['version'] ?? null) !== self::COMPATIBILITY_VERSION || !isset($record['revision'])) {
            return null;
        }
        $revision = $record['revision'];
        unset($record['revision']);
        if ($revision !== hash('sha256', json_encode($record, JSON_THROW_ON_ERROR))) {
            return null;
        }
        return $record + ['revision' => $revision];
    }

    private function StoreCompatibilityRecord(array $record): void
    {
        $record['revision'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
        $value = json_encode($record, JSON_THROW_ON_ERROR);
        $this->WriteAttributeString(self::COMPATIBILITY_ATTRIBUTE, $value);
        if ($this->ReadAttributeString(self::COMPATIBILITY_ATTRIBUTE) !== $value) {
            throw new \RuntimeException('Device compatibility metadata could not be saved');
        }
    }

    private static function SameCompatibilityDevice(array $previous, array $current): bool
    {
        if ($previous['gateway'] !== $current['gateway'] || $previous['base'] !== $current['base']
            || $previous['bridge'] !== $current['bridge']) {
            return false;
        }
        if ($current['ieee'] !== '' && $previous['ieee'] !== '') {
            return $current['ieee'] === $previous['ieee'];
        }
        return $previous['topic'] === $current['topic'];
    }

    /** Beim Modulupdate nur bereits gespeicherte Exposes übernehmen. Keine Neuanlage und kein MQTT. */
    private function InitializeDeviceCompatibility(): void
    {
        $model = $this->ReadAttributeString('Model');
        if (!DeviceCompatibility::Supports($model) || $this->ReadAttributeString(self::COMPATIBILITY_ATTRIBUTE) !== ''
            || $this->ReadPropertyString(self::MQTT_TOPIC) === '' || !IPS_InstanceExists($this->InstanceID)
            || !IPS_GetInstance($this->InstanceID)['ConnectionID']) {
            return;
        }
        $exposes = $this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES);
        if ($model === 'TS011F_with_threshold' && !DeviceCompatibility::HasTongouBacklight(['exposes' => $exposes])) {
            return;
        }
        if (DeviceCompatibility::Features($model, $exposes) !== null) {
            $this->ApplyDeviceVariableDefinitions(['model' => $model, 'exposes' => $exposes], false, true);
        }
    }

    private function ApplyDeviceVariableDefinitions(array $Result, bool $refreshEndpoints, bool $bootstrap = false): void
    {
        $model = $Result['model'] ?? $this->ReadAttributeString('Model');
        // Nach Wegfall einer zuvor bestätigten Diagnose darf ein alter Befehl nicht den LED-Modus ändern.
        $otherVariant = false;
        if ($model === 'TS011F_with_threshold' && !DeviceCompatibility::HasTongouBacklight($Result)) {
            $record = $this->ReadCompatibilityRecord();
            $otherVariant = ($record['model'] ?? '') !== $model
                || !self::SameCompatibilityDevice($record['scope'], $this->CompatibilityScope());
        }
        if (!\is_string($model) || !DeviceCompatibility::Supports($model) || $otherVariant) {
            $this->ApplyCurrentExposes($Result, $refreshEndpoints);
            if ($this->ReadAttributeString(self::COMPATIBILITY_ATTRIBUTE) !== '' && \is_string($model)
                && $model !== '' && $model !== 'Unknown Model' && $Result['exposes'] !== []) {
                $this->WriteAttributeString(self::COMPATIBILITY_ATTRIBUTE, '');
            }
            return;
        }
        $this->WithCompatibilityLock(function () use ($model, $Result, $refreshEndpoints, $bootstrap): void
        {
            if ($bootstrap && $this->ReadAttributeString(self::COMPATIBILITY_ATTRIBUTE) !== '') {
                return;
            }
            $fields = DeviceCompatibility::Features($model, $Result['exposes']);
            $scope = $this->CompatibilityScope();
            $ieee = strtolower(trim((string) ($Result['ieeeAddr'] ?? '')));
            if ($fields === null || ($ieee !== '' && (!self::IsMQTTIEEEAddress($ieee)
                || ($scope['ieee'] !== '' && $scope['ieee'] !== $ieee)))) {
                throw new \RuntimeException('Incomplete or mismatched device definition');
            }
            if ($ieee !== '') {
                $scope['ieee'] = $ieee;
            }
            $fields = DeviceCompatibility::ReconcileAccess($model, $fields, $Result);
            if ($model === 'ZYA-C4-MOD-S') {
                $fields = self::VerifyYaleEndpoint($fields, $Result);
                $this->SetBuffer('YaleReport', '');
            }
            $previous = $this->ReadCompatibilityRecord();
            $same = $previous && $previous['model'] === $model && self::SameCompatibilityDevice($previous['scope'], $scope);
            $oldFields = $same ? $previous['fields'] : [];
            if ($previous === [] && $this->ReadAttributeString('Model') === $model) {
                $oldFields = DeviceCompatibility::Features($model, $this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES)) ?? [];
            }
            // Vor dem ersten Überschreiben sichern. Bei Wiederanlauf bleibt der Ursprung erhalten.
            $original = $same ? $previous['original'] : [];
            $legacyLock = $model === 'ZYA-C4-MOD-S' && (
                @IPS_GetObjectIDByIdent('state_1', $this->InstanceID) || @IPS_GetObjectIDByIdent('lock_state_1', $this->InstanceID)
            );
            if ($legacyLock && isset($original['state'])) {
                $original['state']['existing'] = true;
            }
            foreach (['child_lock', 'state', 'alarm'] as $key) {
                if (!DeviceCompatibility::Applies($model, $key)) {
                    continue;
                }
                $id = @IPS_GetObjectIDByIdent($key, $this->InstanceID);
                if (isset($original[$key]) && ($original[$key]['id'] === $id || $original[$key]['id'] === false)) {
                    continue;
                }
                $feature = $id ? ($oldFields[$key] ?? null) : ($fields[$key] ?? null);
                if ($id && !$previous && $key === 'child_lock' && str_starts_with($model, 'SR-')
                    && ($feature['tokens'][0] ?? null) !== 'UNLOCK') {
                    // Nach einem bereits erfolgten Update belegt das neue Expose die alte Richtung nicht.
                    $feature = null;
                }
                if ($id || $feature) {
                    $original[$key] = [
                        'id'       => $id,
                        'existing' => (bool) $id || $legacyLock,
                        'tokens'   => $feature['tokens'] ?? []
                    ];
                }
            }
            $suspended = $same ? $previous['suspended'] : [];
            foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
                if (!IPS_VariableExists($child)) {
                    continue;
                }
                $ident = IPS_GetObject($child)['ObjectIdent'];
                $root = explode('__', $ident, 2)[0];
                if (DeviceCompatibility::Applies($model, $ident) && !(($fields[$root]['access'] ?? 0) & 2)
                    && IPS_GetVariable($child)['VariableAction'] === $this->InstanceID) {
                    $suspended[$ident] = $child;
                }
            }
            $record = [
                'version'   => self::COMPATIBILITY_VERSION,
                'scope'     => $scope,
                'model'     => $model,
                'fields'    => $fields,
                'original'  => $original,
                'suspended' => $suspended,
                'retired'   => array_diff_key(($same ? $previous['retired'] : []) + $oldFields, $fields),
                'pending'   => true
            ];
            if ($model === 'ZD1-EN' && isset($oldFields['alarm'], $oldFields['contact'], $record['retired']['alarm'])) {
                $record['retired']['alarm']['independent'] = true;
            }
            if ($bootstrap) {
                $record['pending'] = false;
                $this->StoreCompatibilityRecord($record);
                return;
            }
            $this->StoreCompatibilityRecord($record);
            $this->ApplyCurrentExposes($Result, $refreshEndpoints);
            if ($this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES) !== $Result['exposes']) {
                throw new \RuntimeException('Incomplete device definition update');
            }
            foreach ($original as $key => $entry) {
                if ($entry['id'] === false) {
                    $record['original'][$key]['id'] = @IPS_GetObjectIDByIdent($key, $this->InstanceID);
                }
            }
            foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
                $ident = IPS_GetObject($child)['ObjectIdent'];
                $root = explode('__', $ident, 2)[0];
                if (!empty($fields[$root]['conflict']) && IPS_VariableExists($child)
                    && IPS_GetVariable($child)['VariableAction'] === $this->InstanceID) {
                    $suspended[$ident] = $child;
                }
            }
            $record['suspended'] = $suspended;
            foreach ($suspended as $ident => $child) {
                if (@IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== $child) {
                    unset($record['suspended'][$ident]);
                    continue;
                }
                $root = explode('__', $ident, 2)[0];
                if ((($fields[$root]['access'] ?? 0) & 2) && !$this->HasVariableTypeConflict($ident, $child)) {
                    $this->EnableAction($ident);
                    unset($record['suspended'][$ident]);
                } else {
                    $this->DisableAction($ident);
                }
            }
            $record['pending'] = false;
            $this->StoreCompatibilityRecord($record);
        });
    }
}

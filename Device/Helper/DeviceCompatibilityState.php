<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Hält den Automationsvertrag getrennt von den jeweils aktuellen MQTT-Exposes. */
trait DeviceCompatibilityState
{
    private const COMPATIBILITY_ATTRIBUTE = 'DeviceCompatibility';
    private const COMPATIBILITY_VERSION = 2;
    private const LEARNED_BUTTON_ACTIONS = 'LearnedButtonActions';

    protected function HasDevicePolicy(): bool
    {
        return $this->ReadAttributeString(self::COMPATIBILITY_ATTRIBUTE) !== '';
    }

    /** Vor der Empfangswarteschlange nur lokale Merkmale lesen, keine Zuordnung über die Bridge abfragen. */
    protected function HasAccessCodeContext(): bool
    {
        $record = $this->ReadCompatibilityRecord();
        return $record === null || !empty($record['fields']['state']['lock']) || !empty($record['fields']['action_transaction']['panel']);
    }

    /** Bei unvollständiger Migration keine neue Berechtigung aus der Variablenliste ableiten. */
    protected function DevicePolicy(): array
    {
        $record = $this->ReadCompatibilityRecord();
        if ($record === []) {
            return [];
        }
        if (!$record || $record['version'] !== self::COMPATIBILITY_VERSION || $record['pending']
            || !self::SameCompatibilityDevice($record['scope'], $this->CompatibilityScope())) {
            return ['fields' => [], 'blocked' => true, 'scope' => $record['scope'] ?? []];
        }
        $delay = DeviceCompatibility::POWER_ON_DELAY;
        if (empty($record['numericWriteRanges'])
            || (($record['fields'][$delay]['type'] ?? '') === 'numeric' && !isset($record['fields'][$delay]['delayRange']))) {
            $saved = DeviceCompatibility::Features($this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES)) ?? [];
            self::RestoreNumericRanges($record['fields'], $saved);
        }
        foreach ($record['original'] as $ident => $entry) {
            if ($entry['id'] !== false && @IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== $entry['id']) {
                // Keine alte Freigabe auf eine ersetzte Variable übertragen.
                unset($record['original'][$ident]);
            }
        }
        return $record;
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
        if (DeviceCompatibility::ProtectedIdent($policy, $ident)) {
            return $this->RejectMQTTCommand(!empty($policy['blocked'])
                ? 'Die Gerätedefinition ist nicht verfügbar oder passt nicht mehr zur Instanz.'
                : 'Die aktuelle Gerätedefinition gibt diese Variable nicht mehr zur Bedienung frei.');
        }
        $field = $policy['fields'][$ident] ?? null;
        if (!$field) {
            return null;
        }
        if (!($field['access'] & 2)) {
            return $this->RejectMQTTCommand('Die Gerätedefinition erlaubt keinen Schreibzugriff auf diese Variable.');
        }
        if ($field['type'] !== 'binary') {
            return null;
        }
        $entry = $policy['original'][$ident] ?? null;
        if (!empty($field['lock']) && (empty($entry['id']) || ($entry['existing'] && empty($entry['approved'])))) {
            return $this->RejectMQTTCommand('Die Schlossaktion ist für diese Variable nicht freigegeben.');
        }
        $localValue = $value;
        if (\is_bool($value)) {
            $tokens = $entry['tokens'] ?? $field['tokens'];
            if (count($tokens) < 2) {
                return $this->RejectMQTTCommand('Die Zuordnung der beiden Schaltwerte ist unvollständig.');
            }
            $value = $tokens[$value ? 0 : 1];
        }
        if (!\in_array($value, $field['tokens'], true)) {
            return $this->RejectMQTTCommand('Der Schaltwert ist in der aktuellen Gerätedefinition nicht vorgesehen.');
        }
        return !empty($field['lock']) ? $this->SendSetCommand([$ident => $value])
            : $this->SendSetCommandAndUpdateLocalIfNoFeedback($ident, $localValue, [$ident => $value], __FUNCTION__);
    }

    protected function CompatibleReport(array $payload, bool $retained, array $policy): array
    {
        if (!empty($policy['blocked'])) {
            $this->SendDebug('MQTT-Empfang', 'Nachricht abgelehnt. Die Gerätedefinition ist nicht verfügbar oder passt nicht mehr zur Instanz.', 0);
            return [];
        }
        $fields = $policy['fields'];
        $lock = !empty($fields['state']['lock']);
        // Unter dem Kompatibilitäts-Lock gilt die aktuelle Definition, auch nach einem parallelen Abruf.
        if ($lock || !empty($fields['action_transaction']['panel'])) {
            PayloadPrivacy::Filter($payload, true);
        }
        if ($retained) {
            unset($payload['action']);
        }
        foreach ($payload as $key => $value) {
            if (DeviceCompatibility::ProtectedIdent($policy, (string) $key)) {
                unset($payload[$key]);
                continue;
            }
            $field = $fields[$key] ?? null;
            if (!$field) {
                continue;
            }
            if ($key === 'action' && !$lock && self::IsButtonActionField($field)) {
                if (!\is_string($value) || trim($value) === '') {
                    unset($payload[$key]);
                }
                continue;
            }
            if (isset(DeviceCompatibility::VALIDITY_LABELS[$key]) && ($field['access'] & 1)
                && $field['type'] === 'numeric' && !isset($fields[$key . '_valid'])) {
                continue;
            }
            if (!($field['access'] & 1) || !DeviceCompatibility::ValidValue($field, $value, false)
                || (($policy['original'][$key]['tokens'] ?? null) === [] && $field['type'] === 'binary')) {
                unset($payload[$key]);
            } elseif (isset($field['children'])) {
                $payload[$key] = DeviceCompatibility::FilterReport($field['children'], $value);
            }
        }
        if (!empty($fields['action_transaction']['panel'])) {
            $transaction = $payload['action_transaction'] ?? null;
            if (!isset($payload['action']) || !\is_int($transaction) || $transaction < 0 || $transaction > 255) {
                unset($payload['action_transaction']);
            } else {
                // Die Aktion darf erst auslösen, wenn die Nummer derselben Live-Meldung bereitsteht.
                $payload = ['action_transaction' => $transaction] + $payload;
            }
        }
        // Auslöser auf dem Status müssen bereits die Gültigkeit aus derselben Meldung sehen.
        if (isset($payload['credential_status'])) {
            $status = $payload['credential_status'];
            unset($payload['credential_status']);
            $payload['credential_status'] = $status;
        }
        if (!$lock && !isset($fields['ephemeral_pin_code'], $fields['action_user'])) {
            return $payload;
        }
        // Detailzustand vor Sammelwert, einmalige Handlung erst nach den Statuswerten.
        $detail = array_intersect_key($payload, ['lock_state' => true]);
        $action = array_intersect_key($payload, ['action' => true]);
        unset($payload['action']);
        return $detail + $payload + $action;
    }

    /** Nur die Wertanzeige ergänzen. Exposes und Zugriffsrechte bleiben unverändert. */
    protected function WithLearnedButtonActions(array $feature): array
    {
        if (!self::IsButtonActionField($feature)) {
            return $feature;
        }
        $learned = $this->ReadAttributeArray(self::LEARNED_BUTTON_ACTIONS);
        if ($learned !== []) {
            $feature['type'] = 'enum';
            $feature['values'] = array_values(array_unique(array_merge($feature['values'] ?? [], $learned)));
        }
        return $feature;
    }

    /** Innerhalb der gesperrten Geräteverarbeitung nur neue Ereignisse dauerhaft übernehmen. */
    protected function LearnButtonAction(array $policy, int $id, string $value): void
    {
        $field = $policy['fields']['action'] ?? [];
        if (!self::IsButtonActionField($field) || !empty($policy['fields']['state']['lock'])
            || \in_array($value, $field['values'] ?? [], true)) {
            return;
        }
        $learned = $this->ReadAttributeArray(self::LEARNED_BUTTON_ACTIONS);
        if (\in_array($value, $learned, true)) {
            return;
        }
        // Auch bei unerwartet wechselnden Payloads die Größe der Darstellung begrenzen.
        if (count($learned) >= 256 || \strlen($value) > 256) {
            return;
        }
        $learned[] = $value;
        $this->WriteAttributeArray(self::LEARNED_BUTTON_ACTIONS, $learned);
        $presentation = $this->BuildFeaturePresentation(['property' => 'action'] + $field);
        if ($presentation !== null) {
            $this->RegisterVariableString('action', IPS_GetName($id), $presentation);
        }
        // Der Aufbau der Anzeige erfasst fehlende Schlüssel auch für Geräteformular und Bridge.
        $key = self::PresentationCaptionKey($value);
        if (strtolower(explode('_', IPS_GetSystemLanguage())[0]) !== 'en'
            && \in_array(['value' => $key], $this->missingTranslations, true) && $this->Translate($key) === $key) {
            $this->LogMessage(\sprintf(
                $this->Translate('No translation for button action %s. The display uses %s.'),
                json_encode($value, JSON_UNESCAPED_UNICODE),
                json_encode($key, JSON_UNESCAPED_UNICODE)
            ), KL_NOTIFY);
        }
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

    /** Vor dem ersten Abruf nur Grenzen ergänzen, keine Felder oder Zugriffsrechte übernehmen. */
    private static function RestoreNumericRanges(array &$fields, array $saved): void
    {
        foreach ($fields as $key => &$field) {
            $source = $saved[$key] ?? null;
            if (!$source || $source['type'] !== $field['type'] || ($source['endpoint'] ?? '') !== ($field['endpoint'] ?? '')) {
                continue;
            }
            if (isset($field['children'])) {
                self::RestoreNumericRanges($field['children'], $source['children']);
            } elseif ($field['type'] === 'numeric') {
                $field += array_intersect_key($source, ['writeRange' => true, 'delayRange' => true]);
            }
        }
    }

    private static function IsButtonActionField(array $field): bool
    {
        return \in_array($field['type'] ?? null, ['enum', 'text'], true)
            && (($field['access'] ?? 0) & 3) === 1 && empty($field['conflict']);
    }

    private function ReadCompatibilityRecord(): ?array
    {
        $raw = $this->ReadAttributeString(self::COMPATIBILITY_ATTRIBUTE);
        if ($raw === '') {
            return [];
        }
        $record = json_decode($raw, true);
        if (!\in_array($record['version'] ?? null, [1, self::COMPATIBILITY_VERSION], true) || !isset($record['revision'])) {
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
        $record = $this->ReadCompatibilityRecord();
        if ($record === null || ($record['version'] ?? 0) === self::COMPATIBILITY_VERSION
            || $this->ReadPropertyString(self::MQTT_TOPIC) === '' || !IPS_InstanceExists($this->InstanceID)
            || !IPS_GetInstance($this->InstanceID)['ConnectionID']) {
            return;
        }
        $exposes = $this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES);
        if ($exposes && (!$record || (!$record['pending'] && self::SameCompatibilityDevice($record['scope'], $this->CompatibilityScope())))) {
            $this->ApplyDeviceVariableDefinitions([
                'exposes'   => $exposes,
                'ieeeAddr'  => $record['scope']['ieee'] ?? $this->GetConfiguredIEEE(),
                'endpoints' => $this->ReadAttributeArray(parent::ATTRIBUTE_DEVICE_ENDPOINTS)
            ], false, true);
        }
    }

    private function ApplyDeviceVariableDefinitions(array $Result, bool $refreshEndpoints, bool $bootstrap = false): void
    {
        $this->WithCompatibilityLock(function () use ($Result, $refreshEndpoints, $bootstrap): void
        {
            $previous = $this->ReadCompatibilityRecord();
            if ($bootstrap && ($previous['version'] ?? 0) === self::COMPATIBILITY_VERSION) {
                return;
            }
            $fields = DeviceCompatibility::Features($Result['exposes']);
            if ($fields === null && $bootstrap) {
                return;
            }
            if ($Result['exposes'] === [] && !$previous) {
                $this->ApplyCurrentExposes($Result, $refreshEndpoints);
                return;
            }
            $scope = $this->CompatibilityScope();
            $ieee = strtolower(trim((string) ($Result['ieeeAddr'] ?? '')));
            if ($fields === null || ($ieee !== '' && (!self::IsMQTTIEEEAddress($ieee)
                || ($scope['ieee'] !== '' && $scope['ieee'] !== $ieee)))) {
                throw new \RuntimeException('Incomplete or mismatched device definition');
            }
            if ($ieee !== '') {
                $scope['ieee'] = $ieee;
            }
            $same = $previous && self::SameCompatibilityDevice($previous['scope'], $scope);
            $oldFields = $same ? $previous['fields'] : [];
            if ($previous === [] || ($same && $previous['version'] === 1)) {
                $oldFields += DeviceCompatibility::Features($this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES)) ?? [];
            }
            $lock = !empty($fields['state']['lock']);
            if ($lock) {
                $fields = self::VerifyLockEndpoint($fields, $Result);
            }
            $this->SetBuffer('LockReport', '');
            $this->SetBuffer('SecurityReportedValues', '');
            $original = $same ? $previous['original'] : [];
            if (($previous['version'] ?? 0) === 1) {
                // Alte, abgeleitete Alarmwerte sind keine Quelle für eine Boolean-Zuordnung.
                unset($original['alarm']);
            }
            $variables = DeviceCompatibility::VariableFields($fields);
            $retired = array_diff_key(($same ? $previous['retired'] : []) + DeviceCompatibility::VariableFields($oldFields), $variables);
            foreach ($fields as $key => $field) {
                if ($field['type'] !== 'binary') {
                    continue;
                }
                $id = @IPS_GetObjectIDByIdent((string) $key, $this->InstanceID);
                $old = $oldFields[$key] ?? ($same ? ($previous['retired'][$key] ?? null) : null);
                $door = $lock && $key === 'state';
                $changedLock = $door && ($previous['version'] ?? 0) === self::COMPATIBILITY_VERSION
                    && (empty($old['lock']) || $old['endpoint'] !== $field['endpoint']);
                if (!$changedLock && isset($original[$key]) && ($original[$key]['id'] === $id || $original[$key]['id'] === false)) {
                    continue;
                }
                $tokens = $id ? ($old['tokens'] ?? []) : $field['tokens'];
                $childLock = $key === 'child_lock' && \in_array('LOCK', $field['tokens'], true) && \in_array('UNLOCK', $field['tokens'], true);
                if (!$door && !$childLock && (!$tokens || $tokens === $field['tokens'])) {
                    unset($original[$key]);
                    continue;
                }
                $original[$key] = [
                    'id'       => $id,
                    'existing' => (bool) $id || ($door && $this->HasLegacyLockVariable()),
                    'tokens'   => $door ? $field['tokens'] : $tokens
                ];
            }
            $suspended = $same ? $previous['suspended'] : [];
            foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
                if (!IPS_VariableExists($child)) {
                    continue;
                }
                $ident = IPS_GetObject($child)['ObjectIdent'];
                $root = explode('__', $ident, 2)[0];
                if ((isset($retired[$root]) || isset($retired[$ident]))
                    && IPS_GetVariable($child)['VariableAction'] === $this->InstanceID) {
                    $suspended[$ident] = $child;
                }
            }
            $record = [
                'version'            => self::COMPATIBILITY_VERSION,
                'scope'              => $scope,
                'model'              => $Result['model'] ?? $this->ReadAttributeString('Model'),
                'fields'             => $fields,
                'numericWriteRanges' => true,
                'original'           => $original,
                'suspended'          => $suspended,
                'retired'            => $retired,
                'pending'            => true
            ];
            if ((!$same || $lock) && $this->ReadAttributeArray(self::LEARNED_BUTTON_ACTIONS) !== []) {
                $this->WriteAttributeArray(self::LEARNED_BUTTON_ACTIONS, []);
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
                if (!DeviceCompatibility::RequiresCompleteCommand($ident) && (($variables[$ident]['access'] ?? 0) & 2) && !$this->HasVariableTypeConflict($ident, $child)
                    && ($variables[$ident]['type'] !== 'list' || $this->ListCommand($ident))) {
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

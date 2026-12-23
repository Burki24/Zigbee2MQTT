<?php

declare(strict_types=1);

use Zigbee2MQTT\VariableNameCatalog;

require_once dirname(__DIR__, 2) . '/libs/Localization/VariableNameCatalog.php';

/** Lokale Prüfung der Symcon-Objekte, unabhängig von Exposes und MQTT-Verfügbarkeit. */
trait BridgeVariableNameHelper
{
    private const ATTRIBUTE_VARIABLE_NAME_SCAN = 'VariableNameScan';
    private const VARIABLE_NAME_CONFIRMATION = 'VariableNameConfirmation';

    public function UIExportVariableNameTranslations(): string
    {
        $scan = $this->CurrentVariableNameScan();
        $keys = [];
        foreach ($scan['rows'] ?? [] as $row) {
            if ($row['kind'] === 'missing') {
                $keys[$row['key']] = '';
            }
        }
        return $this->BuildTranslationDownload($keys, $this->InstanceRefreshLanguage());
    }

    private function CurrentVariableNameScan(): array
    {
        $scan = $this->ReadAttributeArray(self::ATTRIBUTE_VARIABLE_NAME_SCAN);
        return ($scan['language'] ?? '') === IPS_GetSystemLanguage() && ($scan['scope'] ?? null) === $this->GetInstanceRefreshScope() ? $scan : [];
    }

    private function HandleVariableNameAction(string $action, mixed $value): void
    {
        if (!$this->lock(self::TIMER_INSTANCE_REFRESH)) {
            return;
        }
        try {
            $this->TryUpdateFormField('VariableNameWarning', 'visible', false);
            if (!empty($this->ReadAttributeArray(self::ATTRIBUTE_INSTANCE_REFRESH)['pending'])) {
                $this->ShowVariableNameMessage('Wait for the device update to finish.');
                return;
            }
            if ($action === 'ScanVariableNames') {
                $this->RunVariableNameScan();
            } elseif ($action === 'ReviewVariableNames') {
                $this->ReviewVariableNames($this->CurrentVariableNameScan(), $value);
            } else {
                $this->ConfirmVariableNames($this->CurrentVariableNameScan(), $value);
            }
        } catch (\Throwable $error) {
            $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
            $this->ShowVariableNameMessage('Check the current names and run the name check again.');
        } finally {
            $this->unlock(self::TIMER_INSTANCE_REFRESH);
        }
    }

    private function RunVariableNameScan(string $summary = ''): void
    {
        $this->SetBuffer(self::VARIABLE_NAME_CONFIRMATION, '');
        $scope = $this->GetInstanceRefreshScope();
        $language = IPS_GetSystemLanguage();
        $catalog = VariableNameCatalog::ForDevice($language);
        if ($scope === null || $catalog === []) {
            $this->SaveVariableNameScan([]);
            $this->ShowVariableNameMessage($scope === null ? 'Check the MQTT gateway and base topic.' : 'No translation catalog is available for this language.');
            return;
        }
        $scan = [
            'run'     => bin2hex(random_bytes(12)), 'language' => $language, 'scope' => $scope,
            'devices' => [], 'rows' => [], 'checked' => 0, 'errors' => 0, 'summary' => $summary
        ];
        foreach ($this->GetStaleVariableMaintenanceInstanceIDs([self::GUID_MODULE_DEVICE]) as $instance) {
            try {
                $topic = IPS_GetProperty($instance, 'MQTTTopic');
                if ($topic === '') {
                    $scan['errors']++;
                    continue;
                }
                $scan['devices'][$instance] = [
                    'status' => 'ok', 'instance' => $instance, 'topic' => $topic,
                    'ieee'   => trim(IPS_GetProperty($instance, 'IEEE')),
                    'device' => IPS_GetLocation($instance) . ' (' . $instance . ')'
                ];
                foreach (IPS_GetChildrenIDs($instance) as $id) {
                    if (!IPS_VariableExists($id)) {
                        continue;
                    }
                    $object = IPS_GetObject($id);
                    $scan['checked']++;
                    $match = VariableNameCatalog::MatchName($catalog, $object['ObjectIdent'], $object['ObjectName']);
                    if ($match === null) {
                        continue;
                    }
                    $scan['rows'][$id] = $match + [
                        'instance' => $instance, 'id' => $id, 'type' => IPS_GetVariable($id)['VariableType'],
                        'ident'    => $object['ObjectIdent'], 'source' => $object['ObjectName']
                    ];
                }
            } catch (\Throwable $error) {
                $scan['errors']++;
                $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
            }
        }
        if ($scope !== $this->GetInstanceRefreshScope() || $language !== IPS_GetSystemLanguage()) {
            $this->SaveVariableNameScan([]);
            $this->ShowVariableNameMessage('Check the current names and run the name check again.');
            return;
        }
        $this->SaveVariableNameScan($scan);
    }

    /** Die Konsole sendet ausschließlich Zeilenkennungen. Namen und Zuordnung kommen aus dem Bericht. */
    private function ReviewVariableNames(array $scan, mixed $value): void
    {
        $this->SetBuffer(self::VARIABLE_NAME_CONFIRMATION, '');
        $tokens = \is_string($value) ? json_decode($value, true) : null;
        if (!\is_array($tokens) || !array_is_list($tokens) || $tokens === []) {
            $this->ShowVariableNameMessage('Select at least one variable to review.');
            return;
        }
        $available = [];
        foreach ($scan['rows'] ?? [] as $id => $row) {
            if ($row['kind'] !== 'missing') {
                $available[$scan['run'] . ':' . $id] = $id;
            }
        }
        $selection = [];
        foreach ($tokens as $token) {
            if (!\is_string($token) || !isset($available[$token])) {
                $this->ShowVariableNameMessage('Check the current names and run the name check again.');
                return;
            }
            $id = $available[$token];
            unset($available[$token]);
            $selection[$id] = $this->VariableNameRow($scan, $scan['rows'][$id]);
        }
        $nonce = bin2hex(random_bytes(16));
        $caption = sprintf($this->Translate('Rename these %d variables? Check scripts that look up variables by name.'), \count($selection));
        if ($this->TryUpdateFormField('VariableNamePreview', 'values', json_encode(array_values($selection), JSON_THROW_ON_ERROR))
            && $this->TryUpdateFormField('VariableNameWarningText', 'caption', $caption)
            && $this->TryUpdateFormField('VariableNameNonce', 'value', $nonce)) {
            $this->SetBuffer(self::VARIABLE_NAME_CONFIRMATION, json_encode([$nonce, $scan['run'], array_keys($selection)], JSON_THROW_ON_ERROR));
            $this->TryUpdateFormField('VariableNameWarning', 'visible', true);
        }
    }

    private function ConfirmVariableNames(array $scan, mixed $value): void
    {
        $pending = json_decode($this->GetBuffer(self::VARIABLE_NAME_CONFIRMATION), true);
        if (!$pending || $scan === [] || $value !== $pending[0] || $scan['run'] !== $pending[1]) {
            $this->ShowVariableNameMessage('Check the current names and run the name check again.');
            return;
        }
        $this->SetBuffer(self::VARIABLE_NAME_CONFIRMATION, '');
        $catalog = VariableNameCatalog::ForDevice($scan['language']);
        $devices = array_flip($this->GetStaleVariableMaintenanceInstanceIDs([self::GUID_MODULE_DEVICE]));
        $changed = [];
        foreach ($pending[2] as $id) {
            $row = $scan['rows'][$id] ?? null;
            if (!$row || $row['kind'] === 'missing') {
                continue;
            }
            try {
                $match = VariableNameCatalog::MatchName($catalog, $row['ident'], $row['source']);
                if (($match['target'] ?? '') !== $row['target'] || $scan['scope'] !== $this->GetInstanceRefreshScope()
                    || IPS_GetSystemLanguage() !== $scan['language'] || !$this->IsCurrentInstanceName($scan['devices'][$row['instance']], $row, $devices)) {
                    continue;
                }
                IPS_SetName($id, $row['target']);
                if (IPS_GetName($id) === $row['target']) {
                    $changed[$id] = true;
                }
            } catch (\Throwable $error) {
                $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
            }
        }
        $this->RemoveAppliedRefreshNames($changed);
        $this->RunVariableNameScan(sprintf($this->Translate('Renamed %d variables, skipped %d.'), \count($changed), \count($pending[2]) - \count($changed)));
    }

    /** Auch beim Einzelweg bereits übernommene Namen aus der jeweils anderen Vorschlagsliste entfernen. */
    private function RemoveAppliedRefreshNames(array $changed): void
    {
        if ($changed === []) {
            return;
        }
        $job = $this->ReadAttributeArray(self::ATTRIBUTE_INSTANCE_REFRESH);
        $dirty = false;
        foreach ($job['results'] ?? [] as $index => $result) {
            foreach ($result['names'] ?? [] as $key => $row) {
                if (isset($changed[$row['id']])) {
                    unset($job['results'][$index]['names'][$key]);
                    $dirty = true;
                }
            }
            if (isset($result['names'])) {
                $job['results'][$index]['names'] = array_values($job['results'][$index]['names']);
            }
        }
        if ($dirty) {
            $this->WriteAttributeArray(self::ATTRIBUTE_INSTANCE_REFRESH, $job);
            $this->UpdateInstanceRefreshForm($job);
        }
    }

    private function RemoveScannedName(int $id): void
    {
        $scan = $this->CurrentVariableNameScan();
        if (isset($scan['rows'][$id])) {
            unset($scan['rows'][$id]);
            $this->SetBuffer(self::VARIABLE_NAME_CONFIRMATION, '');
            $this->SaveVariableNameScan($scan);
        }
    }

    private function VariableNameRow(array $scan, array $row): array
    {
        return [
            'device' => $scan['devices'][$row['instance']]['device'], 'variableID' => (string) $row['id'],
            'ident'  => $row['ident'], 'source' => $row['source'], 'target' => $row['target']
        ];
    }

    private function BuildVariableNameFields(array $scan): array
    {
        $lists = ['exact' => [], 'legacy' => [], 'missing' => []];
        foreach ($scan['rows'] ?? [] as $row) {
            $entry = $this->VariableNameRow($scan, $row);
            if ($row['kind'] === 'missing') {
                $entry['key'] = $row['key'];
            } else {
                $entry['token'] = $scan['run'] . ':' . $row['id'];
                $entry['selected'] = false;
            }
            $lists[$row['kind']][] = $entry;
        }
        $status = $scan === [] ? $this->Translate('Check existing device variable names locally without MQTT requests.') : trim($scan['summary'] . ' ' . sprintf(
            $this->Translate('Checked %d variables. Available translations: %d. Possible translations: %d. Missing translations: %d. Skipped or incomplete devices: %d.'),
            $scan['checked'],
            \count($lists['exact']),
            \count($lists['legacy']),
            \count($lists['missing']),
            $scan['errors']
        ));
        $hasSuggestions = $lists['exact'] !== [] || $lists['legacy'] !== [];
        $fields = [
            ['VariableNameStatus', 'caption', $status],
            ['VariableNameApplyHint', 'visible', $hasSuggestions],
            ['ReviewVariableNames', 'visible', $hasSuggestions],
            ['ReviewAllExactNames', 'visible', $lists['exact'] !== []],
            ['ReviewAllLegacyNames', 'visible', $lists['legacy'] !== []],
            ['ExportVariableNameTranslations', 'visible', $lists['missing'] !== []]
        ];
        foreach ($lists as $kind => $rows) {
            $name = 'VariableName' . ucfirst($kind);
            $fields[] = [$name, 'values', $rows];
            $fields[] = [$name, 'visible', $rows !== []];
        }
        return $fields;
    }

    private function SaveVariableNameScan(array $scan): void
    {
        $this->WriteAttributeArray(self::ATTRIBUTE_VARIABLE_NAME_SCAN, $scan);
        foreach ($this->BuildVariableNameFields($scan) as [$name, $field, $value]) {
            $this->TryUpdateFormField($name, $field, \is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value);
        }
    }

    private function ShowVariableNameMessage(string $message): void
    {
        $this->TryUpdateFormField('VariableNameStatus', 'caption', $this->Translate($message));
    }
}

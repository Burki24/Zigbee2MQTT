<?php

declare(strict_types=1);

trait BridgeInstanceRefreshHelper
{
    private const ATTRIBUTE_INSTANCE_REFRESH = 'InstanceRefresh';
    private const TIMER_INSTANCE_REFRESH = 'ProcessInstanceRefresh';
    private const INSTANCE_REFRESH_DELAY = 250;
    private const NAME_CONFIRMATION = 'InstanceNameConfirmation';

    /** Nur Übersetzungsschlüssel aus dem gespeicherten Lauf, ohne Gerätepfade und Objekt-IDs. */
    public function UIExportInstanceTranslations(): string
    {
        $job = $this->ReadAttributeArray(self::ATTRIBUTE_INSTANCE_REFRESH);
        if (!empty($job['pending'])) {
            return '';
        }
        $keys = [];
        foreach ($job['results'] ?? [] as $result) {
            foreach ($result['translations'] ?? [] as $translation) {
                $keys[$translation['value']] = '';
            }
        }
        return $this->BuildTranslationDownload($keys, $job['language'] ?? $this->InstanceRefreshLanguage());
    }

    private function BuildTranslationDownload(array $keys, string $language): string
    {
        if ($keys === []) {
            return '';
        }
        ksort($keys, SORT_STRING);
        $json = json_encode(
            ['translations' => [$language => (object) $keys]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        return 'data:application/json;base64,' . base64_encode($json . "\n");
    }

    private function RegisterInstanceRefreshTimer(): void
    {
        try {
            $this->RegisterTimer(self::TIMER_INSTANCE_REFRESH, 0, "IPS_RequestAction(\$_IPS['TARGET'], 'ProcessInstanceRefresh', true);");
        } catch (\Throwable $error) {
            $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
        }
    }

    private function StartInstanceRefresh(): void
    {
        if (!$this->lock(self::TIMER_INSTANCE_REFRESH)) {
            return;
        }
        try {
            $job = $this->ReadAttributeArray(self::ATTRIBUTE_INSTANCE_REFRESH);
            if (!empty($job['pending'])) {
                return;
            }
            $scope = $this->GetInstanceRefreshScope();
            if ($scope === null || !$this->HasActiveParent()) {
                $this->TryUpdateFormField('InstanceRefreshStatus', 'caption', $this->Translate('Connect the Bridge to its MQTT gateway before updating device instances.'));
                return;
            }
            $pending = $this->GetStaleVariableMaintenanceInstanceIDs([self::GUID_MODULE_DEVICE]);
            $job = ['scope' => $scope, 'language' => $this->InstanceRefreshLanguage(), 'total' => \count($pending), 'pending' => $pending, 'results' => []];
            $this->SetBuffer(self::NAME_CONFIRMATION, '');
            $this->SetBuffer(self::VARIABLE_NAME_CONFIRMATION, '');
            $this->WriteAttributeArray(self::ATTRIBUTE_INSTANCE_REFRESH, $job);
            $this->SetTimerInterval(self::TIMER_INSTANCE_REFRESH, $pending === [] ? 0 : self::INSTANCE_REFRESH_DELAY);
            $this->UpdateInstanceRefreshForm($job);
        } finally {
            $this->unlock(self::TIMER_INSTANCE_REFRESH);
        }
    }

    private function ProcessInstanceRefresh(): void
    {
        if (!$this->lock(self::TIMER_INSTANCE_REFRESH)) {
            return;
        }
        try {
            $this->SetTimerInterval(self::TIMER_INSTANCE_REFRESH, 0);
            $job = $this->ReadAttributeArray(self::ATTRIBUTE_INSTANCE_REFRESH);
            if (empty($job['pending'])) {
                return;
            }
            if ($job['scope'] !== $this->GetInstanceRefreshScope() || !$this->HasActiveParent()) {
                $job['interrupted'] = true;
                $job['pending'] = [];
            } else {
                $instanceID = array_shift($job['pending']);
                $job['results'][] = $this->RefreshOneDeviceInstance($instanceID, $job['scope']);
            }
            $this->WriteAttributeArray(self::ATTRIBUTE_INSTANCE_REFRESH, $job);
            if ($job['pending'] !== []) {
                $this->SetTimerInterval(self::TIMER_INSTANCE_REFRESH, self::INSTANCE_REFRESH_DELAY);
                $this->TryUpdateFormField('InstanceRefreshStatus', 'caption', $this->BuildInstanceRefreshStatus($job));
            } else {
                $this->UpdateInstanceRefreshForm($job);
            }
        } finally {
            $this->unlock(self::TIMER_INSTANCE_REFRESH);
        }
    }

    private function GetInstanceRefreshScope(): ?array
    {
        $gatewayID = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $baseTopic = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        return $gatewayID > 0 && $baseTopic !== '' ? [$gatewayID, $baseTopic] : null;
    }

    private function RefreshOneDeviceInstance(int $instanceID, array $scope): array
    {
        $device = '#' . $instanceID;
        try {
            if (!IPS_InstanceExists($instanceID)) {
                return ['device' => $device, 'status' => 'skipped'];
            }
            $device = IPS_GetLocation($instanceID) . ' (' . $instanceID . ')';
            $result = ['device' => $device] + Z2M_UpdateDeviceVariables($instanceID, ...$scope);
            if (!empty($result['names'])) {
                $result['instance'] = $instanceID;
                foreach ($result['names'] as $index => $suggestion) {
                    $result['names'][$index]['token'] = bin2hex(random_bytes(16));
                }
            }
            return $result;
        } catch (\Throwable $error) {
            return ['device' => $device, 'status' => 'error', 'detail' => $error->getMessage()];
        }
    }

    /** Nur der gespeicherte Bericht bestimmt Quelle, Ziel und ID. Die Bestätigung gilt für genau eine Vorschau. */
    private function HandleInstanceName(mixed $value, bool $confirm): void
    {
        if (!$this->lock(self::TIMER_INSTANCE_REFRESH)) {
            return;
        }
        try {
            $token = \is_string($value) ? $value : '';
            $this->TryUpdateFormField('InstanceNameWarning', 'visible', false);
            if ($confirm) {
                [$nonce, $row] = explode(':', $this->GetBuffer(self::NAME_CONFIRMATION) . ':', 3);
                if ($nonce === '' || $nonce !== $token) {
                    $this->ShowInstanceNameError();
                    return;
                }
                $this->SetBuffer(self::NAME_CONFIRMATION, '');
                $token = $row;
            }
            $job = $this->ReadAttributeArray(self::ATTRIBUTE_INSTANCE_REFRESH);
            if ($token === '' || !empty($job['pending']) || !empty($job['interrupted'])
                || ($job['scope'] ?? null) !== $this->GetInstanceRefreshScope()
                || ($job['language'] ?? '') !== $this->InstanceRefreshLanguage()) {
                $this->ShowInstanceNameError();
                return;
            }
            $selection = $this->FindInstanceName($job, $token);
            if ($selection === null) {
                $this->ShowInstanceNameError();
                return;
            }
            [$index, $key] = $selection;
            $result = $job['results'][$index];
            $name = $result['names'][$key];
            if (!$this->IsCurrentInstanceName($result, $name)) {
                $this->ShowInstanceNameError();
                return;
            }
            if (!$confirm) {
                $nonce = bin2hex(random_bytes(16));
                $text = sprintf($this->Translate('Rename variable #%d from "%s" to "%s"?'), $name['id'], $name['source'], $name['target']);
                if ($this->TryUpdateFormField('InstanceNameWarningText', 'caption', $result['device'] . "\n" . $text)
                    && $this->TryUpdateFormField('InstanceNameNonce', 'value', $nonce)) {
                    $this->SetBuffer(self::NAME_CONFIRMATION, $nonce . ':' . $token);
                    $this->TryUpdateFormField('InstanceNameWarning', 'visible', true);
                }
                return;
            }
            IPS_SetName($name['id'], $name['target']);
            if (IPS_GetName($name['id']) !== $name['target']) {
                $this->ShowInstanceNameError();
                return;
            }
            array_splice($job['results'][$index]['names'], $key, 1);
            $this->WriteAttributeArray(self::ATTRIBUTE_INSTANCE_REFRESH, $job);
            $this->UpdateInstanceRefreshForm($job);
            $this->RemoveScannedName($name['id']);
        } catch (\Throwable $error) {
            $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
            $this->ShowInstanceNameError();
        } finally {
            $this->unlock(self::TIMER_INSTANCE_REFRESH);
        }
    }

    private function FindInstanceName(array $job, string $token): ?array
    {
        foreach ($job['results'] as $index => $result) {
            foreach ($result['names'] ?? [] as $key => $name) {
                if ($name['token'] === $token) {
                    return [$index, $key];
                }
            }
        }
        return null;
    }

    private function IsCurrentInstanceName(array $result, array $name, ?array $devices = null): bool
    {
        $instance = $result['instance'];
        $id = $name['id'];
        $devices ??= array_flip($this->GetStaleVariableMaintenanceInstanceIDs([self::GUID_MODULE_DEVICE]));
        return $result['status'] === 'ok'
            && isset($devices[$instance])
            && IPS_GetInstance($instance)['ConnectionID'] === IPS_GetInstance($this->InstanceID)['ConnectionID']
            && IPS_GetProperty($instance, self::MQTT_BASE_TOPIC) === $this->ReadPropertyString(self::MQTT_BASE_TOPIC)
            && IPS_GetProperty($instance, 'MQTTTopic') === $result['topic']
            && trim(IPS_GetProperty($instance, 'IEEE')) === $result['ieee']
            && IPS_VariableExists($id) && IPS_GetVariable($id)['VariableType'] === $name['type']
            && @IPS_GetObjectIDByIdent($name['ident'], $instance) === $id
            && $this->IsAvailableVariableName($instance, $id, $name['target'])
            && IPS_GetName($id) === $name['source'];
    }

    private function IsAvailableVariableName(int $instance, int $id, string $target): bool
    {
        $pattern = '/\A' . preg_quote($target, '/') . '\z/iu';
        foreach (IPS_GetChildrenIDs($instance) as $child) {
            if ($child !== $id && preg_match($pattern, IPS_GetName($child)) !== 0) {
                return false;
            }
        }
        return true;
    }

    private function ShowInstanceNameError(): void
    {
        $this->TryUpdateFormField('InstanceRefreshStatus', 'caption', $this->Translate('Cannot apply this name. Check for duplicate names and update instances again.'));
    }

    private function BuildInstanceRefreshStatus(array $job): string
    {
        $checked = \count($job['results'] ?? []);
        $total = $job['total'] ?? 0;
        if (!empty($job['pending'])) {
            return sprintf($this->Translate('Checking device instances (%d of %d completed).'), $checked, $total);
        }
        if (!empty($job['interrupted'])) {
            return sprintf($this->Translate('MQTT connection lost or configuration changed. Checked %d of %d device instances.'), $checked, $total);
        }
        if ($total === 0) {
            return $this->Translate(isset($job['total']) ? 'No matching device instances found.' : 'Device instances have not been checked.');
        }
        $variables = 0;
        $translations = 0;
        $names = 0;
        $problems = 0;
        foreach ($job['results'] as $result) {
            $variables += \count($result['variables'] ?? []);
            $translations += \count($result['translations'] ?? []);
            $names += \count($result['names'] ?? []);
            $problems += (int) ($result['status'] !== 'ok');
        }
        $status = sprintf($this->Translate('Checked %d device instances. Added %d variables, found %d missing translations. %d instances with errors or skipped.'), $checked, $variables, $translations, $problems);
        return $names === 0 ? $status : $status . ' ' . sprintf($this->Translate('Available name translations: %d.'), $names);
    }

    private function InstanceRefreshLanguage(): string
    {
        return strtolower(explode('_', IPS_GetSystemLanguage())[0]);
    }

    /** Derselbe Stand beim Öffnen und bei der letzten Timer-Aktualisierung. */
    private function BuildInstanceRefreshFields(array $job): array
    {
        $lists = [
            'InstanceRefreshAdditions'    => [],
            'InstanceRefreshTranslations' => [],
            'InstanceRefreshNames'        => [],
            'InstanceRefreshReport'       => []
        ];
        $finished = empty($job['pending']);
        foreach ($finished ? ($job['results'] ?? []) : [] as $result) {
            $device = $result['device'];
            foreach ($result['variables'] ?? [] as $variable) {
                $lists['InstanceRefreshAdditions'][] = [
                    'device'     => $device,
                    'variable'   => $variable['name'],
                    'ident'      => $variable['ident'],
                    'variableID' => (string) ($variable['id'] ?? '')
                ];
            }
            foreach (empty($job['interrupted']) ? ($result['names'] ?? []) : [] as $name) {
                $lists['InstanceRefreshNames'][] = [
                    'device'     => $device,
                    'variableID' => (string) $name['id'],
                    'ident'      => $name['ident'],
                    'source'     => $name['source'],
                    'target'     => $name['target'],
                    'token'      => $name['token'],
                    'review'     => $this->Translate('Review name')
                ];
            }
            foreach ($result['translations'] ?? [] as $translation) {
                $lists['InstanceRefreshTranslations'][] = [
                    'device' => $device,
                    'kind'   => $this->Translate($translation['type'] === 'label' ? 'Variable label' : 'Selection value'),
                    'key'    => $translation['value']
                ];
            }
            if ($result['status'] !== 'ok') {
                $detail = match ($result['status']) {
                    'skipped'          => 'Instance is not configured or is no longer assigned to this Bridge.',
                    'unavailable'      => 'No device features received. Check that the Symcon extension is active in Zigbee2MQTT.',
                    'address_mismatch' => 'The reported IEEE address differs from the configured address.',
                    default            => 'Device instance could not be updated.'
                };
                $status = $result['status'] === 'skipped' ? 'Skipped' : 'Error';
                $lists['InstanceRefreshReport'][] = ['device' => $device, 'result' => $this->Translate($status), 'detail' => $this->Translate($detail) . (isset($result['detail']) ? ' ' . $result['detail'] : '')];
            }
        }
        $fields = [
            ['UpdateDeviceInstances', 'enabled', $finished],
            ['InstanceRefreshStatus', 'caption', $this->BuildInstanceRefreshStatus($job)]
        ];
        foreach ($lists as $name => $rows) {
            $fields[] = [$name, 'values', $rows];
            $fields[] = [$name, 'visible', $rows !== []];
        }
        $fields[] = ['ExportInstanceTranslations', 'visible', $lists['InstanceRefreshTranslations'] !== []];
        return $fields;
    }

    private function UpdateInstanceRefreshForm(array $job): void
    {
        foreach ($this->BuildInstanceRefreshFields($job) as [$name, $field, $value]) {
            $this->TryUpdateFormField($name, $field, \is_array($value) ? json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE) : $value);
        }
    }
}

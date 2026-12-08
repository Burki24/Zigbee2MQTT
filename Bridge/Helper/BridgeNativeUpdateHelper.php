<?php

declare(strict_types=1);

/** @property array $NativeMaintenanceOffer
 *  @property array $NativeMaintenanceJob
 *  @property string $NativeMaintenanceStatus
 */
trait BridgeNativeUpdateHelper
{
    private const ATTRIBUTE_NATIVE_MAINTENANCE_KEY = 'NativeMaintenanceKey';
    private const ATTRIBUTE_NATIVE_SERVICE_UPDATE_STATUS = 'NativeServiceUpdateStatus';
    private const NATIVE_UPDATE_TOPIC = '/bridge/symcon-native-update';
    private const NATIVE_UPDATE_SUFFIX = ['update' => '', 'dev' => '-dev', 'restore' => '-restore', 'service' => '-service'];
    private const STABLE_VERSION_PATTERN = '/^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}$/D';
    private const DEV_VERSION_PATTERN = '/^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}-dev$/D';
    private const DEV_COMMIT_PATTERN = '/^[a-f0-9]{40}$/D';
    private const STABLE_RESTORE_PATTERN = '/^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}@[a-f0-9]{32}$/D';

    public function UICheckNativeStableUpdate(string $Key): string
    {
        return $this->UICheckNativeUpdate($Key, 'update');
    }

    public function UIGetNativeStableUpdateItems(): array
    {
        return $this->UIGetNativeUpdateItems('update');
    }

    public function UIConfirmNativeStableUpdate(string $Key, string $OfferID): string
    {
        return $this->UIConfirmNativeUpdate($Key, $OfferID, 'update');
    }

    public function UIConfirmNativeServiceUpdate(string $Key, string $OfferID): void
    {
        $error = $this->UIConfirmNativeUpdate($Key, $OfferID, 'service');
        if ($error !== '') {
            $this->SetNativeServiceUpdateStatus($error, 0xA1281C);
        }
    }

    public function UICheckNativeHostStatus(string $Key, bool $Remember = false): string
    {
        $key = $this->ResolveNativeMaintenanceKey($Key);
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        $gateway = $this->GetBridgeMqttGatewayID();
        $response = $this->CheckNativeHost($key, $base, 'status');
        $color = 0xA1281C;
        if (is_string($response)) {
            $caption = $response;
        } else {
            if ($Remember && trim($Key) !== '' && $gateway > 0
                && $gateway === $this->GetBridgeMqttGatewayID()
                && $base === $this->ReadPropertyString(self::MQTT_BASE_TOPIC)) {
                $this->WriteAttributeArray(self::ATTRIBUTE_NATIVE_MAINTENANCE_KEY, ['base' => $base, 'gateway' => $gateway, 'key' => $key]);
                $this->RefreshNativeMaintenanceKeyFields();
            }
            [$message, $color] = match ($response['installed'] === '' ? '' : $response['status']) {
                'running' => ['Zigbee2MQTT %s on %s (%s) is running.', 0x187839],
                'stopped' => ['Zigbee2MQTT %s on %s (%s) is stopped.', 0x875600],
                default   => ['', $color]
            };
            $caption = $message !== ''
                ? sprintf($this->Translate($message), $response['installed'], IPS_GetName($this->InstanceID), $base)
                : $this->Translate('The maintenance listener reached the host, but its Zigbee2MQTT installation needs attention.');
            if (($this->NativeMaintenanceJob['deadline'] ?? 0) < time()) {
                $this->SetNativeMaintenanceStatus($caption);
            }
        }

        $this->TryUpdateFormField('NativeHostStatusResult', 'color', $color);
        $this->TryUpdateFormField('NativeHostStatusResult', 'caption', $caption);
        $this->TryUpdateFormField('NativeHostStatusResult', 'visible', true);
        return $caption;
    }

    public function UIForgetNativeHostKey(): void
    {
        $this->WriteAttributeArray(self::ATTRIBUTE_NATIVE_MAINTENANCE_KEY, []);
        $this->NativeMaintenanceOffer = [];
        $this->RefreshNativeMaintenanceKeyFields();
        $this->TryUpdateFormField('NativeHostStatusResult', 'visible', false);
    }

    public function UICheckNativeUpdate(string $Key, string $Operation): string
    {
        if (!isset(self::NATIVE_UPDATE_SUFFIX[$Operation])) {
            return $this->Translate('Check the Zigbee2MQTT version again.');
        }
        $this->NativeMaintenanceOffer = [];
        $key = $this->ResolveNativeMaintenanceKey($Key);
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        if (($this->NativeMaintenanceJob['deadline'] ?? 0) >= time()) {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        $gateway = $this->GetBridgeMqttGatewayID();
        $response = $this->CheckNativeHost($key, $base, 'check' . self::NATIVE_UPDATE_SUFFIX[$Operation]);
        if (is_string($response)) {
            return $response;
        }
        if ($base !== $this->ReadPropertyString(self::MQTT_BASE_TOPIC) || $gateway !== $this->GetBridgeMqttGatewayID()) {
            return $this->NativeUpdateRetryCaption($Operation);
        }
        if ($Operation === 'update' && $response['status'] === 'current' && preg_match(self::STABLE_VERSION_PATTERN, $response['installed'])) {
            return sprintf($this->Translate('Zigbee2MQTT %s is already up to date.'), $response['installed']);
        }
        if ($Operation === 'dev' && $response['status'] === 'current'
            && ($caption = $this->NativeDevCurrentCaption($response['installed'], $response['target'])) !== '') {
            return $caption;
        }
        if ($Operation === 'service' && $response['status'] === 'current') {
            return $this->Translate('The maintenance service is already up to date.');
        }
        if ($response['status'] === 'busy') {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        if ($Operation === 'dev' && $response['status'] === 'not-running') {
            return $this->Translate('Start Zigbee2MQTT before checking for a Dev update.');
        }
        if ($response['status'] === 'wrong-channel') {
            return $this->Translate(match ($Operation) {
                'dev'     => preg_match(self::DEV_VERSION_PATTERN, $response['installed'])
                    ? 'Update the Linux host maintenance service before updating the installed Dev version.'
                    : 'The maintenance listener could not prepare the Dev update.',
                'restore' => 'Zigbee2MQTT is already on the Stable channel.',
                default   => 'Restore Stable before checking for a stable update.'
            });
        }
        if ($Operation === 'restore' && $response['status'] === 'no-restore') {
            return $this->Translate('The Linux host has no saved Stable installation to restore.');
        }
        if ($response['status'] !== 'available' || !$this->IsNativeUpdateOffer($Operation, $response['installed'], $response['target'])) {
            return $this->Translate(match ($Operation) {
                'update'  => 'The maintenance listener could not determine a stable update.',
                'service' => 'The maintenance service could not check for its own update.',
                default   => 'The maintenance listener could not prepare the channel change.'
            });
        }
        $this->NativeMaintenanceOffer = [
            'id'        => $response['id'],
            'gateway'   => $gateway,
            'keyHash'   => hash('sha256', $key),
            'base'      => $base,
            'operation' => $Operation,
            'installed' => $response['installed'],
            'target'    => $response['target'],
            'deadline'  => time() + 300
        ];
        return '';
    }

    public function UIGetNativeUpdateItems(string $Operation): array
    {
        $offer = $this->NativeMaintenanceOffer ?? [];
        if (($offer['deadline'] ?? 0) < time() || $offer['operation'] !== $Operation) {
            return [['type' => 'Label', 'caption' => $this->NativeUpdateRetryCaption($Operation)]];
        }
        $caption = match ($Operation) {
            'dev'     => sprintf($this->Translate(preg_match(self::DEV_VERSION_PATTERN, $offer['installed'])
                ? 'Update Zigbee2MQTT %s to Dev commit %s? If startup fails, the host restores the previous local Dev build and its data.'
                : 'Switch from Zigbee2MQTT Stable %s to Dev commit %s? The host saves the Stable installation and its data before restarting Zigbee2MQTT.'), $offer['installed'], $offer['target']),
            'restore' => sprintf($this->Translate('Restore Zigbee2MQTT Stable %s and its saved data? Changes such as paired devices, groups and settings made during Dev will no longer be in the active data.'), explode('@', $offer['target'], 2)[0]),
            'service' => sprintf($this->Translate('Install maintenance service commit %s? The current service remains available for rollback.'), $offer['target']),
            default   => sprintf($this->Translate('Update Zigbee2MQTT from %s to %s? The host backs up the data and restarts the service.'), $offer['installed'], $offer['target'])
        };
        return [
            [
                'type'    => 'Label',
                'caption' => sprintf($this->Translate('Host for this bridge: %s (%s).'), IPS_GetName($this->InstanceID), $offer['base']) . ' ' . $caption
            ],
            [
                'type'    => 'ValidationTextBox',
                'name'    => match ($Operation) {
                    'dev'     => 'NativeDevOfferID',
                    'restore' => 'NativeRestoreOfferID',
                    'service' => 'NativeServiceOfferID',
                    default   => 'NativeStableOfferID'
                },
                'visible' => false,
                'value'   => $offer['id']
            ]
        ];
    }

    public function UIConfirmNativeUpdate(string $Key, string $OfferID, string $Operation): string
    {
        $key = $this->ResolveNativeMaintenanceKey($Key);
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        if (!$this->lock('NativeStableUpdate')) {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        try {
            $offer = $this->NativeMaintenanceOffer ?? [];
            if (($offer['deadline'] ?? 0) < time() || $offer['id'] !== $OfferID || $offer['base'] !== $base || $offer['operation'] !== $Operation
                || $offer['gateway'] !== $this->GetBridgeMqttGatewayID()
                || !$this->IsNativeUpdateKey($key) || !hash_equals($offer['keyHash'], hash('sha256', $key))) {
                return $this->NativeUpdateRetryCaption($Operation);
            }
            if (($this->NativeMaintenanceJob['deadline'] ?? 0) >= time()) {
                return $this->Translate('A Zigbee2MQTT update is already pending.');
            }
            $action = 'apply' . self::NATIVE_UPDATE_SUFFIX[$Operation];
            $request = $this->BuildNativeUpdateRequest($key, $base, $action, $offer['target']);
            $this->NativeMaintenanceOffer = [];
            $replyKey = hash_hmac('sha256', implode("\n", ['reply', $base, $action, $request['id']]), $key);
            $this->NativeMaintenanceJob = [
                'id'       => $request['id'],
                'replyKey' => $replyKey,
                'base'     => $base,
                'gateway'  => $offer['gateway'],
                'target'   => $offer['target'],
                'previous' => $offer['installed'],
                'action'   => $action,
                'deadline' => time() + 1800
            ];
        } finally {
            $this->unlock('NativeStableUpdate');
        }

        if ($Operation === 'service') {
            $this->SetNativeServiceUpdateStatus($this->Translate('Maintenance service update requested.'), 0x875600);
            if ($this->SendSensitiveData(self::NATIVE_UPDATE_TOPIC . '/request/' . $action, $request, 0) !== true) {
                $this->NativeMaintenanceJob = [];
                $this->SetNativeServiceUpdateStatus($this->Translate('The maintenance service update request could not be sent.'), 0xA1281C);
            }
            return '';
        }

        $this->SetNativeMaintenanceStatus($this->Translate($Operation === 'update'
            ? 'Update requested. Waiting for the Linux host.'
            : 'Channel change requested. Waiting for the Linux host.'));
        if ($this->SendSensitiveData(self::NATIVE_UPDATE_TOPIC . '/request/' . $action, $request, 0) !== true) {
            $this->NativeMaintenanceJob = [];
            $this->SetNativeMaintenanceStatus($this->Translate($Operation === 'update'
                ? 'The native update request could not be sent.'
                : 'The channel change request could not be sent.'));
        }
        return $this->BuildNativeMaintenanceStatus();
    }

    private function ReadNativeMaintenanceKey(): string
    {
        $saved = $this->ReadAttributeArray(self::ATTRIBUTE_NATIVE_MAINTENANCE_KEY);
        return ($saved['base'] ?? null) === $this->ReadPropertyString(self::MQTT_BASE_TOPIC)
            && ($saved['gateway'] ?? null) === $this->GetBridgeMqttGatewayID()
            && is_string($saved['key'] ?? null) && $this->IsNativeUpdateKey($saved['key'])
            ? $saved['key']
            : '';
    }

    private function ResolveNativeMaintenanceKey(string $input): string
    {
        $input = trim($input);
        return $input !== '' ? $input : $this->ReadNativeMaintenanceKey();
    }

    private function RefreshNativeMaintenanceKeyFields(): void
    {
        $this->TryUpdateFormField('NativeMaintenanceKey', 'value', '');
        $this->TryUpdateFormField('NativeMaintenanceRememberKey', 'value', false);
        foreach ($this->BuildNativeMaintenanceKeyFormFields() as [$name, $field, $value]) {
            $this->TryUpdateFormField($name, $field, $value);
        }
    }

    private function BuildNativeMaintenanceKeyFormFields(): array
    {
        $hasSavedKey = $this->ReadNativeMaintenanceKey() !== '';
        $fields = [
            ['NativeMaintenanceSavedKeyHint', 'visible', $hasSavedKey],
            ['NativeMaintenanceForgetKey', 'visible', $this->ReadAttributeArray(self::ATTRIBUTE_NATIVE_MAINTENANCE_KEY) !== []]
        ];
        foreach (['Stable', 'Dev', 'Restore', 'Service'] as $action) {
            $keyField = 'Native' . $action . 'Key';
            $fields[] = [$keyField, 'value', ''];
            $fields[] = [$keyField, 'visible', !$hasSavedKey];
            $fields[] = ['Native' . $action . 'SavedKeyHint', 'visible', $hasSavedKey];
        }
        return $fields;
    }

    private function CheckNativeHost(string $key, string $base, string $action): array|string
    {
        if (!$this->IsNativeUpdateKey($key) || !preg_match('~^[^$\r\n/+#\x00][^\r\n/+#\x00]*(?:/[^\r\n/+#\x00]+)*$~D', $base)) {
            return $this->Translate('Enter the 64-character maintenance key from the Linux host.');
        }

        $request = $this->BuildNativeUpdateRequest($key, $base, $action);
        set_error_handler(static fn (): bool => true, E_USER_NOTICE);
        try {
            $response = $this->SendSensitiveData(self::NATIVE_UPDATE_TOPIC . '/request/' . $action, $request, $action === 'check-service' ? 18_000 : 9500);
        } finally {
            restore_error_handler();
        }
        if (!is_array($response) || !$this->IsSignedNativeUpdateResponse($response, $request['id'], $key, $base, $action)) {
            return $this->Translate($action === 'check-service'
                ? 'No verified update response from the maintenance service. Check the key and bootstrap the service once on the Linux host.'
                : 'No verified response from the maintenance listener. Check the key and whether the listener is running.');
        }
        return $response;
    }

    private function IsNativeUpdateOffer(string $operation, string $installed, string $target): bool
    {
        if ($operation === 'restore') {
            return ($installed === '' || preg_match(self::DEV_VERSION_PATTERN, $installed)) && preg_match(self::STABLE_RESTORE_PATTERN, $target);
        }
        if ($operation === 'dev') {
            return (preg_match(self::STABLE_VERSION_PATTERN, $installed) || preg_match(self::DEV_VERSION_PATTERN, $installed))
                && preg_match(self::DEV_COMMIT_PATTERN, $target) === 1;
        }
        if ($operation === 'service') {
            return preg_match(self::STABLE_VERSION_PATTERN, $installed) && preg_match(self::DEV_COMMIT_PATTERN, $target);
        }
        return preg_match(self::STABLE_VERSION_PATTERN, $installed)
            && preg_match(self::STABLE_VERSION_PATTERN, $target)
            && version_compare($target, $installed, '>');
    }

    private function ReceiveNativeStableUpdate(array $response, string $receiveTopic, string $base): void
    {
        $prefix = $base . self::NATIVE_UPDATE_TOPIC . '/response/';
        if (in_array($receiveTopic, [$prefix . 'status', $prefix . 'check', $prefix . 'check-dev', $prefix . 'check-restore', $prefix . 'check-service'], true)) {
            $this->UpdateTransaction($response);
            return;
        }
        $job = $this->NativeMaintenanceJob ?? [];
        if (($job['deadline'] ?? 0) < time() || $receiveTopic !== $prefix . $job['action'] || $job['base'] !== $base
            || $job['gateway'] !== $this->GetBridgeMqttGatewayID()
            || !$this->IsSignedNativeUpdateResponse($response, $job['id'], $job['replyKey'], $base, $job['action'])
            || $response['target'] !== $job['target']) {
            return;
        }
        if ($job['action'] === 'apply-service') {
            $this->ApplyNativeServiceUpdateResponse($response);
            return;
        }
        $status = match ($response['status']) {
            'running'         => $this->Translate(match ($job['action']) {
                'apply'     => 'The Linux host is installing the stable update.',
                'apply-dev' => 'The Linux host is installing the confirmed Zigbee2MQTT Dev commit.',
                default     => 'The Linux host is changing the Zigbee2MQTT channel.'
            }),
            'updated'         => $this->NativeUpdateSuccessCaption($job, $response['installed']),
            'current'         => $job['action'] === 'apply-dev' ? $this->NativeDevCurrentCaption($response['installed'], $response['target']) : '',
            'rolled-back'     => $this->Translate($job['action'] === 'apply-dev' && preg_match(self::DEV_VERSION_PATTERN, $job['previous'] ?? '')
                ? 'The Dev update failed. The host restored the previous local Dev build and its data.'
                : 'The update failed. The host restored the previous version and data.'),
            'rollback-failed' => $this->Translate('The update and rollback failed. Check the maintenance worker journal on the Linux host.'),
            'busy'            => $this->Translate('A Zigbee2MQTT update is already pending.'),
            'failed'          => $this->Translate('The host could not apply the update. Check the maintenance worker journal on the Linux host.'),
            default           => ''
        };
        if ($status !== '') {
            if ($response['status'] !== 'running') {
                $this->NativeMaintenanceJob = [];
            }
            $this->SetNativeMaintenanceStatus($status);
        }
    }

    private function NativeUpdateRetryCaption(string $operation): string
    {
        return $this->Translate(match ($operation) {
            'update'  => 'Check for a stable update again.',
            'service' => 'Check for a maintenance service update again.',
            default   => 'Check the Zigbee2MQTT version again.'
        });
    }

    private function ApplyNativeServiceUpdateResponse(array $response): void
    {
        [$message, $color] = match ($response['status']) {
            'running'         => ['The Linux host is preparing the maintenance service update.', 0x875600],
            'updated'         => ['Maintenance service update successful. Commit %s is running and connected to the MQTT broker.', 0x187839],
            'current'         => ['The maintenance service is already up to date.', 0x187839],
            'rolled-back'     => ['The new maintenance service could not start. The previous service is running again.', 0x875600],
            'rollback-failed' => ['Maintenance service update and rollback failed. Check the worker journal on the Linux host.', 0xA1281C],
            'busy'            => ['Another host maintenance operation is already running.', 0x875600],
            'failed'          => ['The maintenance service update failed. Check the worker journal on the Linux host.', 0xA1281C],
            default           => ['', 0]
        };
        if ($message === '') {
            return;
        }
        if ($response['status'] !== 'running') {
            $this->NativeMaintenanceJob = [];
        }
        $this->SetNativeServiceUpdateStatus(sprintf($this->Translate($message), $response['target']), $color);
    }

    private function SetNativeServiceUpdateStatus(string $caption, int $color): void
    {
        $this->WriteAttributeArray(self::ATTRIBUTE_NATIVE_SERVICE_UPDATE_STATUS, ['caption' => $caption, 'color' => $color]);
        $this->TryUpdateFormField('NativeServiceUpdateStatus', 'color', $color);
        $this->TryUpdateFormField('NativeServiceUpdateStatus', 'caption', $caption);
        $this->TryUpdateFormField('NativeServiceUpdateStatus', 'visible', true);
    }

    private function NativeDevCurrentCaption(string $version, string $commit): string
    {
        return preg_match(self::DEV_VERSION_PATTERN, $version) && preg_match(self::DEV_COMMIT_PATTERN, $commit)
            ? sprintf($this->Translate('Zigbee2MQTT %s is already on the latest Dev commit %s.'), $version, $commit)
            : '';
    }

    private function NativeUpdateSuccessCaption(array $job, string $installed): string
    {
        return match ($job['action']) {
            'apply-dev'     => preg_match(self::DEV_VERSION_PATTERN, $installed)
                ? sprintf($this->Translate('Zigbee2MQTT Dev %s was started. Commit %s.'), $installed, $job['target']) : '',
            'apply-restore' => $installed === explode('@', $job['target'], 2)[0]
                ? sprintf($this->Translate('Zigbee2MQTT Stable %s and its saved data were restored.'), $installed) : '',
            default         => $installed === $job['target']
                ? sprintf($this->Translate('Zigbee2MQTT %s was installed and started.'), $installed) : ''
        };
    }

    private function BuildNativeUpdateRequest(string $key, string $base, string $action, string $target = ''): array
    {
        $id = bin2hex(random_bytes(16));
        $expires = time() + 60;
        return [
            'id'        => $id,
            'expires'   => $expires,
            'target'    => $target,
            'signature' => hash_hmac('sha256', implode("\n", ['request', $base, $action, $id, $expires, $target]), $key)
        ];
    }

    private function IsSignedNativeUpdateResponse(array $response, string $id, string $key, string $base, string $action): bool
    {
        if (($response['id'] ?? '') !== $id || !is_string($response['signature'] ?? null)
            || !is_string($response['status'] ?? null) || !preg_match('/^[a-z-]+$/D', $response['status'])) {
            return false;
        }
        if (!is_string($response['installed'] ?? null) || !is_string($response['target'] ?? null)
            || ($response['installed'] !== '' && !preg_match(self::STABLE_VERSION_PATTERN, $response['installed']) && !preg_match(self::DEV_VERSION_PATTERN, $response['installed']))
            || !preg_match('/^[a-f0-9.@]{0,50}$/D', $response['target'])) {
            return false;
        }
        $fields = ['response', $base, $action, $id, $response['status'], $response['installed'], $response['target']];
        return hash_equals(hash_hmac('sha256', implode("\n", $fields), $key), $response['signature']);
    }

    private function IsNativeUpdateKey(string $key): bool
    {
        return preg_match('/^[a-f0-9]{64}$/D', $key) === 1;
    }

    private function SetNativeMaintenanceStatus(string $status): void
    {
        $this->NativeMaintenanceStatus = $status;
        $this->TryUpdateFormField('NativeMaintenanceStatus', 'caption', $status);
    }

    private function BuildNativeMaintenanceStatus(): string
    {
        $deadline = $this->NativeMaintenanceJob['deadline'] ?? 0;
        if ($deadline !== 0 && $deadline < time()) {
            return $this->Translate('The update result is unavailable. Check the version and status on the Linux host.');
        }
        return $this->NativeMaintenanceStatus ?: $this->Translate('Check the Linux host before starting native maintenance.');
    }
}

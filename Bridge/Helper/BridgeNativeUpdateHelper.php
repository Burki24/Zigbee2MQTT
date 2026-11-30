<?php

declare(strict_types=1);

/** @property array $NativeStableOffer
 *  @property array $NativeStableJob
 *  @property string $NativeStableStatus
 */
trait BridgeNativeUpdateHelper
{
    private const NATIVE_UPDATE_TOPIC = '/bridge/symcon-native-update';
    private const NATIVE_UPDATE_SUFFIX = ['update' => '', 'dev' => '-dev', 'restore' => '-restore'];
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

    public function UICheckNativeUpdate(string $Key, string $Operation): string
    {
        if (!isset(self::NATIVE_UPDATE_SUFFIX[$Operation])) {
            return $this->Translate('Check the Zigbee2MQTT version again.');
        }
        $this->NativeStableOffer = [];
        $key = trim($Key);
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        if (!$this->IsNativeUpdateKey($key) || $base === '' || preg_match('~[\r\n/+#]~', $base)) {
            return $this->Translate('Enter the 64-character maintenance key from the Linux host.');
        }
        if (($this->NativeStableJob['deadline'] ?? 0) >= time()) {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        $action = 'check' . self::NATIVE_UPDATE_SUFFIX[$Operation];
        $request = $this->BuildNativeUpdateRequest($key, $base, $action);
        set_error_handler(static fn (): bool => true, E_USER_NOTICE);
        try {
            $response = $this->SendSensitiveData(self::NATIVE_UPDATE_TOPIC . '/request/' . $action, $request, 6500);
        } finally {
            restore_error_handler();
        }
        if (!is_array($response) || !$this->IsSignedNativeUpdateResponse($response, $request['id'], $key, $base, $action)) {
            return $this->Translate('No verified response from the maintenance listener. Check the key and whether the listener is running.');
        }
        if ($Operation === 'update' && $response['status'] === 'current' && preg_match(self::STABLE_VERSION_PATTERN, $response['installed'])) {
            return sprintf($this->Translate('Zigbee2MQTT %s is already up to date.'), $response['installed']);
        }
        if ($response['status'] === 'busy') {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        if ($response['status'] === 'wrong-channel') {
            return $this->Translate(match ($Operation) {
                'dev'     => 'Zigbee2MQTT is already on the Dev channel.',
                'restore' => 'Zigbee2MQTT is already on the Stable channel.',
                default   => 'Restore Stable before checking for a stable update.'
            });
        }
        if ($Operation === 'restore' && $response['status'] === 'no-restore') {
            return $this->Translate('The Linux host has no saved Stable installation to restore.');
        }
        if ($response['status'] !== 'available' || !$this->IsNativeUpdateOffer($Operation, $response['installed'], $response['target'])) {
            return $this->Translate($Operation === 'update'
                ? 'The maintenance listener could not determine a stable update.'
                : 'The maintenance listener could not prepare the channel change.');
        }
        $this->NativeStableOffer = [
            'id'        => $request['id'],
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
        $offer = $this->NativeStableOffer ?? [];
        if (($offer['deadline'] ?? 0) < time() || $offer['operation'] !== $Operation) {
            return [['type' => 'Label', 'caption' => $this->NativeUpdateRetryCaption($Operation)]];
        }
        $caption = match ($Operation) {
            'dev'     => sprintf($this->Translate('Switch from Zigbee2MQTT Stable %s to Dev commit %s? The host saves the Stable installation and its data before restarting Zigbee2MQTT.'), $offer['installed'], $offer['target']),
            'restore' => sprintf($this->Translate('Restore Zigbee2MQTT Stable %s and its saved data? Changes such as paired devices, groups and settings made during Dev will no longer be in the active data.'), explode('@', $offer['target'], 2)[0]),
            default   => sprintf($this->Translate('Update Zigbee2MQTT from %s to %s? The host backs up the data and restarts the service.'), $offer['installed'], $offer['target'])
        };
        return [
            [
                'type'    => 'Label',
                'caption' => $caption
            ],
            [
                'type'    => 'ValidationTextBox',
                'name'    => match ($Operation) {
                    'dev'     => 'NativeDevOfferID',
                    'restore' => 'NativeRestoreOfferID',
                    default   => 'NativeStableOfferID'
                },
                'visible' => false,
                'value'   => $offer['id']
            ]
        ];
    }

    public function UIConfirmNativeUpdate(string $Key, string $OfferID, string $Operation): string
    {
        $key = trim($Key);
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        if (!$this->lock('NativeStableUpdate')) {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        try {
            $offer = $this->NativeStableOffer ?? [];
            if (($offer['deadline'] ?? 0) < time() || $offer['id'] !== $OfferID || $offer['base'] !== $base || $offer['operation'] !== $Operation
                || !$this->IsNativeUpdateKey($key) || !hash_equals($offer['keyHash'], hash('sha256', $key))) {
                return $this->NativeUpdateRetryCaption($Operation);
            }
            if (($this->NativeStableJob['deadline'] ?? 0) >= time()) {
                return $this->Translate('A Zigbee2MQTT update is already pending.');
            }
            $action = 'apply' . self::NATIVE_UPDATE_SUFFIX[$Operation];
            $request = $this->BuildNativeUpdateRequest($key, $base, $action, $offer['target']);
            $this->NativeStableOffer = [];
            $this->NativeStableJob = ['id' => $request['id'], 'key' => $key, 'base' => $base, 'target' => $offer['target'], 'action' => $action, 'deadline' => time() + 1800];
        } finally {
            $this->unlock('NativeStableUpdate');
        }

        $this->SetNativeStableStatus($this->Translate($Operation === 'update'
            ? 'Update requested. Waiting for the Linux host.'
            : 'Channel change requested. Waiting for the Linux host.'));
        if ($this->SendSensitiveData(self::NATIVE_UPDATE_TOPIC . '/request/' . $action, $request, 0) !== true) {
            $this->NativeStableJob = [];
            $this->SetNativeStableStatus($this->Translate($Operation === 'update'
                ? 'The native update request could not be sent.'
                : 'The channel change request could not be sent.'));
        }
        return $this->BuildNativeStableStatus();
    }

    private function IsNativeUpdateOffer(string $operation, string $installed, string $target): bool
    {
        if ($operation === 'restore') {
            return preg_match(self::DEV_VERSION_PATTERN, $installed) && preg_match(self::STABLE_RESTORE_PATTERN, $target);
        }
        if (!preg_match(self::STABLE_VERSION_PATTERN, $installed)) {
            return false;
        }
        return $operation === 'dev' ? preg_match(self::DEV_COMMIT_PATTERN, $target) === 1
            : preg_match(self::STABLE_VERSION_PATTERN, $target) && version_compare($target, $installed, '>');
    }

    private function ReceiveNativeStableUpdate(array $response, string $receiveTopic, string $base): void
    {
        $prefix = $base . self::NATIVE_UPDATE_TOPIC . '/response/';
        if (in_array($receiveTopic, [$prefix . 'check', $prefix . 'check-dev', $prefix . 'check-restore'], true)) {
            $this->UpdateTransaction($response);
            return;
        }
        $job = $this->NativeStableJob ?? [];
        if (($job['deadline'] ?? 0) < time() || $receiveTopic !== $prefix . $job['action'] || $job['base'] !== $base
            || !$this->IsSignedNativeUpdateResponse($response, $job['id'], $job['key'], $base, $job['action'])
            || $response['target'] !== $job['target']) {
            return;
        }
        $status = match ($response['status']) {
            'running'         => $this->Translate($job['action'] === 'apply' ? 'The Linux host is installing the stable update.' : 'The Linux host is changing the Zigbee2MQTT channel.'),
            'updated'         => $this->NativeUpdateSuccessCaption($job, $response['installed']),
            'rolled-back'     => $this->Translate('The update failed. The host restored the previous version and data.'),
            'rollback-failed' => $this->Translate('The update and rollback failed. Check the maintenance worker journal on the Linux host.'),
            'busy'            => $this->Translate('A Zigbee2MQTT update is already pending.'),
            'failed'          => $this->Translate('The host could not apply the update. Check the maintenance worker journal on the Linux host.'),
            default           => ''
        };
        if ($status !== '') {
            if ($response['status'] !== 'running') {
                $this->NativeStableJob = [];
            }
            $this->SetNativeStableStatus($status);
        }
    }

    private function NativeUpdateRetryCaption(string $operation): string
    {
        return $this->Translate($operation === 'update' ? 'Check for a stable update again.' : 'Check the Zigbee2MQTT version again.');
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

    private function SetNativeStableStatus(string $status): void
    {
        $this->NativeStableStatus = $status;
        $this->TryUpdateFormField('NativeStableStatus', 'caption', $status);
    }

    private function BuildNativeStableStatus(): string
    {
        $deadline = $this->NativeStableJob['deadline'] ?? 0;
        if ($deadline !== 0 && $deadline < time()) {
            return $this->Translate('The update result is unavailable. Check the version and status on the Linux host.');
        }
        return $this->NativeStableStatus ?: $this->Translate('Enable native maintenance on the Linux host before checking for a stable update.');
    }
}

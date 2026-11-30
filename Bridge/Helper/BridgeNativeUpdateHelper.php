<?php

declare(strict_types=1);

/** @property array $NativeStableOffer
 *  @property array $NativeStableJob
 *  @property string $NativeStableStatus
 */
trait BridgeNativeUpdateHelper
{
    private const NATIVE_UPDATE_TOPIC = '/bridge/symcon-native-update';
    private const STABLE_VERSION_PATTERN = '/^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}$/D';

    public function UICheckNativeStableUpdate(string $Key): string
    {
        $this->NativeStableOffer = [];
        $key = trim($Key);
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        if (!$this->IsNativeUpdateKey($key) || $base === '' || preg_match('~[\r\n/+#]~', $base)) {
            return $this->Translate('Enter the 64-character maintenance key from the Linux host.');
        }
        if (($this->NativeStableJob['deadline'] ?? 0) >= time()) {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        $request = $this->BuildNativeUpdateRequest($key, $base, 'check');
        set_error_handler(static fn (): bool => true, E_USER_NOTICE);
        try {
            $response = $this->SendSensitiveData(self::NATIVE_UPDATE_TOPIC . '/request/check', $request, 6500);
        } finally {
            restore_error_handler();
        }
        if (!is_array($response) || !$this->IsSignedNativeUpdateResponse($response, $request['id'], $key, $base, 'check')) {
            return $this->Translate('No verified response from the maintenance listener. Check the key and whether the listener is running.');
        }
        if ($response['status'] === 'current') {
            return sprintf($this->Translate('Zigbee2MQTT %s is already up to date.'), $response['installed']);
        }
        if ($response['status'] === 'busy') {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        if ($response['status'] !== 'available'
            || !preg_match(self::STABLE_VERSION_PATTERN, $response['installed'])
            || !preg_match(self::STABLE_VERSION_PATTERN, $response['target'])
            || !version_compare($response['target'], $response['installed'], '>')) {
            return $this->Translate('The maintenance listener could not determine a stable update.');
        }
        $this->NativeStableOffer = [
            'id'        => $request['id'],
            'keyHash'   => hash('sha256', $key),
            'base'      => $base,
            'installed' => $response['installed'],
            'target'    => $response['target'],
            'deadline'  => time() + 300
        ];
        return '';
    }

    public function UIGetNativeStableUpdateItems(): array
    {
        $offer = $this->NativeStableOffer ?? [];
        if (($offer['deadline'] ?? 0) < time()) {
            return [['type' => 'Label', 'caption' => $this->Translate('Check for a stable update again.')]];
        }
        return [
            [
                'type'    => 'Label',
                'caption' => sprintf($this->Translate('Update Zigbee2MQTT from %s to %s? The host backs up the data and restarts the service.'), $offer['installed'], $offer['target'])
            ],
            [
                'type'    => 'ValidationTextBox',
                'name'    => 'NativeStableOfferID',
                'visible' => false,
                'value'   => $offer['id']
            ]
        ];
    }

    public function UIConfirmNativeStableUpdate(string $Key, string $OfferID): string
    {
        $key = trim($Key);
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        if (!$this->lock('NativeStableUpdate')) {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        try {
            $offer = $this->NativeStableOffer ?? [];
            if (($offer['deadline'] ?? 0) < time() || $offer['id'] !== $OfferID || $offer['base'] !== $base
                || !$this->IsNativeUpdateKey($key) || !hash_equals($offer['keyHash'], hash('sha256', $key))) {
                return $this->Translate('Check for a stable update again.');
            }
            if (($this->NativeStableJob['deadline'] ?? 0) >= time()) {
                return $this->Translate('A Zigbee2MQTT update is already pending.');
            }
            $request = $this->BuildNativeUpdateRequest($key, $base, 'apply', $offer['target']);
            $this->NativeStableOffer = [];
            $this->NativeStableJob = ['id' => $request['id'], 'key' => $key, 'base' => $base, 'target' => $offer['target'], 'deadline' => time() + 1800];
        } finally {
            $this->unlock('NativeStableUpdate');
        }

        $this->SetNativeStableStatus($this->Translate('Update requested. Waiting for the Linux host.'));
        if ($this->SendSensitiveData(self::NATIVE_UPDATE_TOPIC . '/request/apply', $request, 0) !== true) {
            $this->NativeStableJob = [];
            $this->SetNativeStableStatus($this->Translate('The native update request could not be sent.'));
        }
        return $this->BuildNativeStableStatus();
    }

    private function ReceiveNativeStableUpdate(array $response, string $receiveTopic, string $base): void
    {
        if ($receiveTopic === $base . self::NATIVE_UPDATE_TOPIC . '/response/check') {
            $this->UpdateTransaction($response);
            return;
        }
        $job = $this->NativeStableJob ?? [];
        if ($receiveTopic !== $base . self::NATIVE_UPDATE_TOPIC . '/response/apply'
            || ($job['deadline'] ?? 0) < time() || $job['base'] !== $base
            || !$this->IsSignedNativeUpdateResponse($response, $job['id'], $job['key'], $base, 'apply')
            || $response['target'] !== $job['target']) {
            return;
        }
        $status = match ($response['status']) {
            'running'         => $this->Translate('The Linux host is installing the stable update.'),
            'updated'         => $response['installed'] === $job['target'] ? sprintf($this->Translate('Zigbee2MQTT %s was installed and started.'), $response['installed']) : '',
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
        foreach (['installed', 'target'] as $field) {
            if (!is_string($response[$field] ?? null)
                || ($response[$field] !== '' && !preg_match(self::STABLE_VERSION_PATTERN, $response[$field]))) {
                return false;
            }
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

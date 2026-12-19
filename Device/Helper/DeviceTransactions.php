<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

trait DeviceTransactions
{
    private const DEVICE_TRANSACTION_SUPPORT = 'DeviceTransactionSupport';
    private const DEVICE_TRANSACTION_PROBE_TIMEOUT = 1500;
    private const DEVICE_TRANSACTION_CACHE_SECONDS = 60;

    /** Sends a device write and returns the Zigbee2MQTT response when supported. */
    public function RequestSet(array $Payload, int $Timeout = 10000): array
    {
        return $this->RequestDeviceCommand('set', $Payload, $Timeout);
    }

    /** Requests device properties. Their values still arrive on the device state topic. */
    public function RequestGet(array $Payload, int $Timeout = 10000): array
    {
        return $this->RequestDeviceCommand('get', $Payload, $Timeout);
    }

    public function Command(string $topic, string $value): bool
    {
        $operation = trim($topic, '/');
        if (!\in_array($operation, ['request/set', 'request/get'], true)) {
            return parent::Command($topic, $value);
        }

        $payload = $this->DecodeCommandPayload($value);
        if ($payload === null) {
            return false;
        }
        $result = $this->RequestDeviceCommand(substr($operation, 8), $payload, 10000);
        return \in_array($result['status'], ['ok', 'sent'], true);
    }

    private function RequestDeviceCommand(string $operation, array $payload, int $timeout): array
    {
        if ($payload === [] || array_is_list($payload) || $timeout <= 0) {
            return ['status' => 'invalid', 'data' => []];
        }
        $scope = $this->ReadDeviceTransactionScope();
        if ($scope === null || !$this->HasActiveParent()) {
            return ['status' => 'unavailable', 'data' => []];
        }
        // Appending /request/get or /request/set makes a final /request part of the name.
        // Embedded /get and /set still split the topic before the intended operation.
        if (!$this->ValidateFriendlyName($scope['device'], allowRequestSuffix: true)) {
            return ['status' => 'invalid', 'data' => []];
        }

        $requestSuffix = str_ends_with($scope['device'], '/request');
        $legacy = $scope['legacy'];
        // A converter may expose an actual property named "transaction" on the original topics.
        $property = array_key_exists('transaction', $payload);
        if ($requestSuffix && !$legacy && $property) {
            return ['status' => 'invalid', 'data' => []];
        }
        $supported = !$legacy && !$property && $this->ProbeDeviceTransactions($scope);
        if ($this->ReadDeviceTransactionScope() !== $scope || !$this->HasActiveParent()) {
            return ['status' => 'unavailable', 'data' => []];
        }
        $topic = '/' . $scope['device'];
        if (!$supported) {
            // A failed probe is never evidence that a classic command will reach this device.
            if (($requestSuffix && (!$legacy || !$this->HasLegacyCommandBridge()))
                || !$this->ValidateMQTTRoute($scope['device'], $scope['device'])) {
                return ['status' => 'unavailable', 'data' => []];
            }
            $sent = $this->SendData($topic . '/' . $operation, $payload, 0) === true;
            return ['status' => $sent ? 'sent' : 'unavailable', 'data' => []];
        }

        $result = $this->SendConfirmedDeviceCommand($topic, $operation, $payload, $timeout, $scope['response']);
        if ($result !== false && $this->ReadDeviceTransactionScope() === $scope) {
            return $result;
        }

        // A missing response does not establish that the write was never executed.
        $cache = $this->GetBuffer(self::DEVICE_TRANSACTION_SUPPORT);
        if ((json_decode($cache, true)['scope'] ?? null) === $scope) {
            $this->SetBuffer(self::DEVICE_TRANSACTION_SUPPORT, '');
        }
        return ['status' => 'unconfirmed', 'data' => []];
    }

    private function ReadDeviceTransactionScope(): ?array
    {
        $base = trim($this->ReadPropertyString(self::MQTT_BASE_TOPIC), '/');
        $device = trim($this->ReadPropertyString(self::MQTT_TOPIC), '/');
        if ($base === '' || $device === '') {
            return null;
        }
        $recipient = $this->ConfiguredMQTTRecipient($device, $this->ReadMQTTRoutes());
        if ($recipient === null) {
            return null;
        }
        return [
            'base'     => $base,
            'device'   => $device,
            'gateway'  => (int) IPS_GetInstance($this->InstanceID)['ConnectionID'],
            'identity' => $recipient['id'],
            'response' => $recipient['name'],
            'legacy'   => $this->HasLegacyCommandBridge()
        ];
    }

    private function ProbeDeviceTransactions(array $scope): bool
    {
        $cached = json_decode($this->GetBuffer(self::DEVICE_TRANSACTION_SUPPORT), true);
        if (($cached['scope'] ?? null) === $scope && $cached['expires'] > time()) {
            return $cached['supported'];
        }

        // With only the generated transaction ID, upstream has no Zigbee attributes to read.
        $response = $this->SendConfirmedDeviceCommand('/' . $scope['device'], 'get', [], self::DEVICE_TRANSACTION_PROBE_TIMEOUT, $scope['response']);
        $supported = ($response['status'] ?? '') === 'ok';
        if ($this->ReadDeviceTransactionScope() === $scope) {
            $this->SetBuffer(self::DEVICE_TRANSACTION_SUPPORT, json_encode([
                'scope'     => $scope,
                'supported' => $supported,
                'expires'   => time() + self::DEVICE_TRANSACTION_CACHE_SECONDS
            ], JSON_THROW_ON_ERROR));
        }
        return $supported;
    }

    private function GetDeviceTransactionResponseTopics(): array
    {
        $topic = trim($this->ReadPropertyString(self::MQTT_TOPIC), '/');
        if (self::IsMQTTIEEEAddress($topic)) {
            $topic = $this->ConfiguredMQTTRecipient($topic, $this->ReadMQTTRoutes())['name'] ?? '';
        }
        return $topic === '' ? [] : ['/' . $topic . '/response/set', '/' . $topic . '/response/get'];
    }
}

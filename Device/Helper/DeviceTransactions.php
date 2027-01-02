<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

trait DeviceTransactions
{
    private const DEVICE_TRANSACTION_SUPPORT = 'DeviceTransactionSupport';
    private const DEVICE_TRANSACTION_SESSION = 'DeviceTransactionSession';
    private const DEVICE_TRANSACTION_PARENT = 'DeviceTransactionParent';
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
        if ($operation === 'set' && (array_key_exists('pin_code', $payload) || array_key_exists('rfid_code', $payload))
            && !$this->ValidUserCodeCommand($payload)) {
            return ['status' => 'invalid', 'data' => []];
        }
        if ($operation === 'set' && CompositeCommand::Contains($payload) && !$this->ValidCompositeCommand($payload)) {
            return ['status' => 'invalid', 'data' => []];
        }
        $policy = $this->DevicePolicy();
        if (($reason = DeviceCompatibility::RejectReason($policy, $operation, $payload)) !== null) {
            $this->SendDebug(__FUNCTION__, $reason, 0);
            return ['status' => !empty($policy['blocked']) ? 'unavailable' : 'invalid', 'data' => []];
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
        $supported = $legacy || $property ? false : $this->ProbeDeviceTransactions($scope);
        if ($supported === null) {
            return ['status' => 'unavailable', 'data' => []];
        }
        $topic = '/' . $scope['device'];
        if (!$supported) {
            // A failed probe is never evidence that a classic command will reach this device.
            if (($requestSuffix && (!$legacy || !$this->HasLegacyCommandBridge()))
                || !$this->ValidateMQTTRoute($scope['device'], $scope['device'])
                || !$this->HasActiveParent() || $this->ReadDeviceTransactionScope() !== $scope) {
                return ['status' => 'unavailable', 'data' => []];
            }
            $sent = $this->SendData($topic . '/' . $operation, $payload, 0) === true;
            return ['status' => $sent ? 'sent' : 'unavailable', 'data' => []];
        }

        $support = $this->GetBuffer(self::DEVICE_TRANSACTION_SUPPORT);
        $result = $this->SendInDeviceSession($scope, $operation, $payload, $timeout);
        if ($result === false) {
            return ['status' => 'unavailable', 'data' => []];
        }
        if (\in_array($result['status'], ['ok', 'error'], true) && $this->ReadDeviceTransactionScope() === $scope) {
            return $result;
        }

        // A missing response does not establish that the write was never executed.
        $this->ExecuteWithTransactionLock(function () use ($support, $scope): void
        {
            if ($this->GetBuffer(self::DEVICE_TRANSACTION_SUPPORT) === $support && (json_decode($support, true)['scope'] ?? null) === $scope) {
                $this->SetBuffer(self::DEVICE_TRANSACTION_SUPPORT, '');
            }
        });
        return ['status' => 'unconfirmed', 'data' => []];
    }

    private function SendInDeviceSession(array $scope, string $operation, array $payload, int $timeout): array|false
    {
        return $this->SendConfirmedDeviceCommand(
            '/' . $scope['device'],
            $operation,
            $payload,
            $timeout,
            $scope['response'],
            fn (): bool => $this->HasActiveParent() && $this->ReadDeviceTransactionScope() === $scope
        );
    }

    /** Auch Geräte ohne Bridge müssen nach einer Trennung neu prüfen. */
    private function ResetDeviceTransactionSession(): void
    {
        $this->SetBuffer('LockReport', '');
        $this->SetBuffer('SecurityReportedValues', '');
        $this->SetBuffer(self::DEVICE_TRANSACTION_SESSION, bin2hex(random_bytes(12)));
        $this->SetBuffer(self::DEVICE_TRANSACTION_SUPPORT, '');
        $previous = (int) $this->GetBuffer(self::DEVICE_TRANSACTION_PARENT);
        $current = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($previous > 0 && $previous !== $current) {
            $this->UnregisterMessage($previous, IM_CHANGESTATUS);
        }
        if ($current > 0 && $previous !== $current) {
            $this->RegisterMessage($current, IM_CHANGESTATUS);
        }
        $this->SetBuffer(self::DEVICE_TRANSACTION_PARENT, (string) $current);
    }

    private function ReadDeviceTransactionScope(): ?array
    {
        $base = $this->MQTTBaseTopic();
        $device = trim($this->ReadPropertyString(self::MQTT_TOPIC), '/');
        if ($base === '' || $device === '') {
            $this->SendDebug('MQTT-Versand', $base === '' ? 'Das MQTT-Basistopic fehlt.' : 'Das MQTT-Topic der Instanz fehlt.', 0);
            return null;
        }
        $recipient = $this->ConfiguredMQTTRecipient($device, $this->ReadMQTTRoutes(), $reason);
        if ($recipient === null) {
            $this->SendDebug('MQTT-Versand', 'Zielprüfung für den bestätigten Befehl fehlgeschlagen. ' . $reason, 0);
            return null;
        }
        $gateway = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $bridge = $this->FindMatchingBridgeInstanceID();
        $session = ['id' => '', 'legacy' => false];
        if ($bridge !== false) {
            try {
                $session = \Z2M_GetMQTTCommandSession($bridge, $gateway, $base);
            } catch (\Throwable $error) {
                $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
                return null;
            }
            if (($session['offline'] ?? null) !== false || !\is_string($session['id'] ?? null) || !\is_bool($session['legacy'] ?? null)) {
                $this->SendDebug('MQTT-Versand', ($session['offline'] ?? null) === true
                    ? 'Die Bridge meldet Zigbee2MQTT als offline.'
                    : 'Die Bridge liefert keine gültige MQTT-Sitzung.', 0);
                return null;
            }
        }
        return [
            'base'          => $base,
            'device'        => $device,
            'gateway'       => $gateway,
            'session'       => $this->GetBuffer(self::DEVICE_TRANSACTION_SESSION),
            'bridge'        => $bridge,
            'bridgeSession' => $session['id'],
            'definition'    => $this->DevicePolicy()['revision'] ?? '',
            'identity'      => $recipient['id'],
            'response'      => $recipient['name'],
            'legacy'        => $session['legacy']
        ];
    }

    /** true = bestätigt, false = stille Legacy-Probe, null = abgebrochen oder abgelehnt. */
    private function ProbeDeviceTransactions(array $scope): ?bool
    {
        $previous = $this->GetBuffer(self::DEVICE_TRANSACTION_SUPPORT);
        $cached = json_decode($previous, true);
        if (($cached['scope'] ?? null) === $scope && \is_int($cached['expires'] ?? null)
            && $cached['expires'] > time() && \is_bool($cached['supported'] ?? null)) {
            return $cached['supported'];
        }

        // With only the generated transaction ID, upstream has no Zigbee attributes to read.
        $response = $this->SendInDeviceSession($scope, 'get', [], self::DEVICE_TRANSACTION_PROBE_TIMEOUT);
        $supported = match ($response['status'] ?? null) {
            'ok'      => true,
            'timeout' => false,
            default   => null
        };
        if ($supported === null || $this->ReadDeviceTransactionScope() !== $scope) {
            return null;
        }
        // Keine Sperre während des Wartens. Eine überholte stille Probe darf
        // weder einen neueren Nachweis löschen noch einen Ersatzbefehl auslösen.
        $stored = $this->ExecuteWithTransactionLock(function () use ($previous, $scope, $supported): bool
        {
            if (!$supported && $previous !== $this->GetBuffer(self::DEVICE_TRANSACTION_SUPPORT)) {
                return false;
            }
            $this->SetBuffer(self::DEVICE_TRANSACTION_SUPPORT, json_encode([
                'scope'     => $scope,
                'supported' => $supported,
                'expires'   => time() + self::DEVICE_TRANSACTION_CACHE_SECONDS
            ], JSON_THROW_ON_ERROR));
            return true;
        });
        return $stored ? $supported : null;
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

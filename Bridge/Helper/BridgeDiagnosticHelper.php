<?php

declare(strict_types=1);

/**
 * Sammelt, speichert und visualisiert Diagnoseinformationen der Bridge.
 */
trait BridgeDiagnosticHelper
{
    /**
     * HealthCheck
     *
     * @return bool true, wenn Zigbee2MQTT eine gesunde Bridge meldet.
     */
    public function HealthCheck(): bool
    {
        $started = hrtime(true);
        $data = $this->SendCheckedBridgeRequest('/bridge/request/health_check', [], 10000);
        if ($data === false) {
            return false;
        }

        $this->StoreDiagnosticResult(self::ATTRIBUTE_DIAGNOSTIC_HEALTH, $data, $started);
        return (bool) ($data['healthy'] ?? false);
    }

    /**
     * CoordinatorCheck
     *
     * @return bool true, wenn keine fehlenden Router gemeldet wurden.
     */
    public function CoordinatorCheck(): bool
    {
        $started = hrtime(true);
        $data = $this->SendCheckedBridgeRequest('/bridge/request/coordinator_check', [], 10000);
        if ($data === false) {
            return false;
        }

        $this->StoreDiagnosticResult(self::ATTRIBUTE_DIAGNOSTIC_COORDINATOR, $data, $started);
        return $this->ReadDiagnosticMissingRouters($data) === [];
    }

    /**
     * ClearBridgeDiagnostics
     *
     * @return bool
     */
    public function ClearBridgeDiagnostics(): bool
    {
        $this->WriteAttributeArray(self::ATTRIBUTE_DIAGNOSTIC_EVENTS, []);
        $this->WriteAttributeArray(self::ATTRIBUTE_DIAGNOSTIC_LOGS, []);
        $this->WriteAttributeArray(self::ATTRIBUTE_DIAGNOSTIC_UNSUPPORTED_DEVICES, []);
        $this->WriteAttributeArray(self::ATTRIBUTE_DIAGNOSTIC_INTERVIEW_DEVICES, []);
        return true;
    }
    /**
     * Liest die Diagnose des verbundenen MQTT-5-Gateways ohne MQTT-Anfrage.
     */
    private function BuildMqtt5GatewayFormFields(): array
    {
        $gateway = $this->GetMqtt5GatewayID();
        if ($gateway === 0) {
            return [['Mqtt5GatewayDiagnostics', 'visible', false]];
        }

        [$connection] = $this->ReadMqtt5GatewayString($gateway, 'Connection');
        [$subscriptionJson] = $this->ReadMqtt5GatewayString($gateway, 'SubscriptionsResult');
        [$publication, $updated] = $this->ReadMqtt5GatewayString($gateway, 'PublicationResult');
        $capabilities = [];
        if (\function_exists('MOSQ5_GetBrokerCapabilities')) {
            try {
                $capabilities = MOSQ5_GetBrokerCapabilities($gateway);
            } catch (\Exception) {
                // The gateway can become unavailable between reading its ID and calling its interface.
            }
        }
        $maxQos = $capabilities['MaximumQoS'] ?? null;
        $receiveMax = $capabilities['ReceiveMaximum'] ?? null;
        $retain = $capabilities['RetainAvailable'] ?? null;
        $hasCapabilities = \in_array($maxQos, [0, 1, 2], true) && \is_int($receiveMax) && \is_bool($retain);
        $qos = $this->ReadPropertyInteger(self::MQTT_PUBLISH_QOS);
        $packetSize = $capabilities['MaximumPacketSize'] ?? null;
        $subscriptions = json_decode($subscriptionJson, true);
        $rows = [];
        foreach (\is_array($subscriptions) ? $subscriptions : [] as $subscription) {
            $topic = $subscription['Topic'] ?? null;
            $reason = $subscription['ReasonCode'] ?? null;
            if (!\is_string($topic) || !$this->IsMqttReasonCode($reason)) {
                continue;
            }
            $rows[] = [
                'topic'  => $topic,
                'result' => match (true) {
                    $reason <= 2    => sprintf($this->Translate('Granted QoS %d'), $reason),
                    $reason >= 0x80 => $this->Translate('Rejected by broker'),
                    default         => $this->Translate('Unrecognized broker result')
                },
                'reason' => sprintf('0x%02X', $reason)
            ];
        }

        return [
            ['Mqtt5GatewayDiagnostics', 'visible', true],
            ['Mqtt5GatewayConnection', 'caption', sprintf(
                $this->Translate('Gateway %s. %s'),
                IPS_GetName($gateway),
                $connection !== '' ? $connection : $this->Translate('Broker connection status is unavailable.')
            )],
            ['Mqtt5GatewayCapabilities', 'visible', $hasCapabilities],
            ['Mqtt5GatewayCapabilities', 'caption', $hasCapabilities ? sprintf(
                $this->Translate('Broker limits: QoS %d, packet size %s, receive maximum %d, retained messages %s.'),
                $maxQos,
                \is_int($packetSize) ? sprintf($this->Translate('%d bytes'), $packetSize) : $this->Translate('not advertised'),
                $receiveMax,
                $this->Translate($retain ? 'supported' : 'unsupported')
            ) : ''],
            ['Mqtt5GatewayQosWarning', 'visible', $hasCapabilities && $qos > $maxQos],
            ['Mqtt5GatewayQosWarning', 'caption', $hasCapabilities && $qos > $maxQos ? sprintf(
                $this->Translate('Commands are blocked: configured QoS %d exceeds the broker maximum of %d. Choose a supported QoS.'),
                $qos,
                $maxQos
            ) : ''],
            ['Mqtt5GatewayPublication', 'caption', $this->BuildMqtt5PublicationCaption($publication, $updated)],
            ['Mqtt5GatewaySubscriptions', 'values', $rows]
        ];
    }

    /**
     * Liest einen Diagnosewert ausschließlich vom verbundenen MQTT-5-Gateway.
     */
    private function ReadMqtt5GatewayString(int $gateway, string $ident): array
    {
        $id = @IPS_GetObjectIDByIdent($ident, $gateway);
        if (!$id || !IPS_VariableExists($id)) {
            return ['', 0];
        }
        $variable = IPS_GetVariable($id);
        if ($variable['VariableType'] !== VARIABLETYPE_STRING) {
            return ['', 0];
        }
        return [GetValueString($id), (int) $variable['VariableUpdated']];
    }

    private function BuildMqtt5PublicationCaption(string $publication, int $updated): string
    {
        $entry = json_decode($publication, true);
        $packet = $entry['PacketId'] ?? null;
        $reason = $entry['ReasonCode'] ?? null;
        if (!\is_int($packet) || $packet < 1 || $packet > 65535 || !$this->IsMqttReasonCode($reason)) {
            return $this->Translate('No broker publish confirmation recorded for this gateway.');
        }

        $caption = sprintf(
            $this->Translate('Last broker publish confirmation for this gateway. %s (0x%02X, packet %d).'),
            $this->DescribeMqtt5ReasonCode($reason),
            $reason,
            $packet
        );
        $time = $this->FormatDiagnosticTimestamp($updated);
        return $time === '' ? $caption : $caption . ' ' . $time;
    }

    private function IsMqttReasonCode(mixed $reason): bool
    {
        return \is_int($reason) && $reason >= 0 && $reason <= 0xFF;
    }

    private function DescribeMqtt5ReasonCode(int $reason): string
    {
        return $this->Translate(match (true) {
            $reason === 0     => 'Accepted by broker',
            $reason === 0x10  => 'No matching subscribers',
            $reason >= 0x80   => 'Rejected by broker',
            default           => 'Unrecognized broker result'
        });
    }

    /**
     * Fuehrt den Health-Check aus der Bridge-Konfiguration ohne technische Notice aus.
     */
    private function RunHealthCheckFromForm(): bool
    {
        $started = hrtime(true);
        $data = $this->SendQuietCheckedBridgeRequest('/bridge/request/health_check', [], 10000);
        if ($data === false) {
            $this->ShowDiagnosticMessage(
                'Zigbee2MQTT is not reachable',
                'Zigbee2MQTT did not respond to the health check. Please check whether Zigbee2MQTT is running and connected to MQTT.'
            );
            return false;
        }

        $this->StoreDiagnosticResult(self::ATTRIBUTE_DIAGNOSTIC_HEALTH, $data, $started);
        $this->UpdateDiagnosticFormFields();
        return (bool) ($data['healthy'] ?? false);
    }

    /**
     * Fuehrt den Coordinator-Check aus der Bridge-Konfiguration ohne technische Notice aus.
     */
    private function RunCoordinatorCheckFromForm(): bool
    {
        $started = hrtime(true);
        $data = $this->SendQuietCheckedBridgeRequest('/bridge/request/coordinator_check', [], 10000);
        if ($data === false) {
            $this->ShowDiagnosticMessage(
                'Zigbee2MQTT is not reachable',
                'Zigbee2MQTT did not respond to the coordinator check. Please check whether Zigbee2MQTT is running and connected to MQTT.'
            );
            return false;
        }

        $this->StoreDiagnosticResult(self::ATTRIBUTE_DIAGNOSTIC_COORDINATOR, $data, $started);
        $this->UpdateDiagnosticFormFields();
        return $this->ReadDiagnosticMissingRouters($data) === [];
    }

    /**
     * Die zuletzt gestartete erfolgreiche Prüfung bestimmt die Anzeige. Eine fehlgeschlagene
     * Anfrage verdrängt kein Ergebnis. Während der MQTT-Anfrage bleibt die Sperre frei.
     */
    private function StoreDiagnosticResult(string $attribute, array $data, int|float $started): void
    {
        $order = $attribute . 'Order';
        if (!$this->lock($order)) {
            $this->SendDebug(__FUNCTION__, 'Diagnostic result locked: ' . $attribute, 0);
            return;
        }
        try {
            $latest = $this->GetBuffer($order) ?: '0';
            if ($started === 0 && $latest > 0) {
                return;
            }
            if ($attribute === self::ATTRIBUTE_DIAGNOSTIC_HEALTH) {
                // bridge/health kann Telemetrie ohne Prüfergebnis liefern. Beide haben eine eigene Reihenfolge.
                $previous = $this->ReadAttributeArray($attribute);
                if (\array_key_exists('healthy', $data) && $started >= ($this->GetBuffer('HealthyOrder') ?: '0')) {
                    if ($started < $latest) {
                        $data = ['healthy' => $data['healthy']] + $previous;
                    }
                    $this->SetBuffer('HealthyOrder', json_encode($started, JSON_THROW_ON_ERROR));
                } elseif ($started < $latest) {
                    return;
                } elseif (\array_key_exists('healthy', $previous)) {
                    $data['healthy'] = $previous['healthy'];
                }
            } elseif ($started < $latest) {
                return;
            }
            $data['checked_at'] = time();
            $this->WriteAttributeArray($attribute, $data);
            if ($started >= $latest) {
                $this->SetBuffer($order, json_encode($started, JSON_THROW_ON_ERROR));
            }
        } finally {
            $this->unlock($order);
        }
    }

    /**
     * Aktualisiert die sichtbaren Diagnosefelder in einer geoeffneten Bridge-Konfiguration.
     */
    private function UpdateDiagnosticFormFields(): void
    {
        $this->TryUpdateFormField('DiagnosticHealthStatus', 'caption', $this->BuildHealthStatusCaption());
        $this->TryUpdateFormField('DiagnosticCoordinatorStatus', 'caption', $this->BuildCoordinatorStatusCaption());
        $missingRouters = $this->BuildMissingRouterFormValues();
        $this->TryUpdateFormField('DiagnosticMissingRoutersList', 'values', json_encode($missingRouters));
        $this->TryUpdateFormField('DiagnosticMissingRoutersList', 'rowCount', min(8, max(4, \count($missingRouters) + 1)));
    }

    /**
     * Zeigt eine lesbare Diagnosemeldung im Bridge-Formular.
     */
    private function ShowDiagnosticMessage(string $title, string $message): void
    {
        $this->TryUpdateFormField('DiagnosticMessageTitle', 'caption', $this->Translate($title));
        $this->TryUpdateFormField('DiagnosticMessageText', 'caption', $this->Translate($message));
        $this->TryUpdateFormField('DiagnosticMessage', 'visible', true);
    }

    /**
     * Sammelt warnende und fehlerhafte Bridge-Logmeldungen.
     */
    private function AppendBridgeLog(array $payload): void
    {
        $level = strtolower((string) ($payload['level'] ?? ''));
        if (!\in_array($level, ['warning', 'warn', 'error'], true)) {
            return;
        }

        $this->AppendDiagnosticEntry(self::ATTRIBUTE_DIAGNOSTIC_LOGS, [
            'time'      => time(),
            'level'     => $level === 'warn' ? 'warning' : $level,
            'namespace' => (string) ($payload['namespace'] ?? ''),
            'message'   => $this->FormatDiagnosticValue($payload['message'] ?? $payload)
        ]);
    }

    /**
     * Sammelt Bridge-Events als Ringpuffer.
     */
    private function AppendBridgeEvent(array $payload): void
    {
        $data = \is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $this->AppendDiagnosticEntry(self::ATTRIBUTE_DIAGNOSTIC_EVENTS, [
            'time'    => time(),
            'type'    => (string) ($payload['type'] ?? ''),
            'device'  => (string) ($data['friendly_name'] ?? $data['device'] ?? $data['id'] ?? ''),
            'message' => $this->FormatDiagnosticValue($data === [] ? $payload : $data)
        ]);
    }

    /**
     * Aktualisiert Diagnose-Listen aus bridge/devices.
     */
    private function UpdateDeviceDiagnostics(array $devices, bool $retained): void
    {
        // Ein erneutes Abo darf einen laufenden oder abgeschlossenen Interviewstand nicht zurücksetzen.
        if ($retained && $devices !== [] && $this->GetBuffer('LiveDeviceInventory') === '1') {
            return;
        }
        $hasInterview = false;
        $networkDevices = [];
        $unsupported = [];
        $interviewIssues = [];
        foreach ($devices as $device) {
            if (!\is_array($device)) {
                continue;
            }

            $hasInterview = $hasInterview || \Zigbee2MQTT\DeviceInterview::Status($device) !== '';
            $row = $this->BuildDeviceDiagnosticRow($device);
            if (($row['status'] ?? '') !== 'Coordinator') {
                $networkDevices[] = $this->BuildCachedNetworkDeviceRow($device, $row);
            }
            if (($device['supported'] ?? true) === false || (\array_key_exists('definition', $device) && $device['definition'] === null)) {
                $unsupported[] = $row;
            }

            if (\Zigbee2MQTT\DeviceInterview::Incomplete($device)) {
                $interviewing = \Zigbee2MQTT\DeviceInterview::Status($device) === 'IN_PROGRESS';
                $row['status'] = $interviewing ? $this->Translate('Interview running') : $this->Translate('Interview incomplete');
                $interviewIssues[] = $row;
            }
        }

        usort($networkDevices, static fn (array $left, array $right): int => strnatcasecmp($left['friendly_name'], $right['friendly_name']));
        $this->WriteAttributeArray(self::ATTRIBUTE_NETWORK_DEVICES, $networkDevices);
        $this->WriteAttributeArray(self::ATTRIBUTE_NETWORK_SOURCE, $this->NetworkSource() + ['retained' => $retained]);
        if (!$retained) {
            // Ältere Listen ohne Interviewdaten behalten das bisherige Verhalten.
            $this->SetBuffer('LiveDeviceInventory', $hasInterview || $devices === [] ? '1' : '');
        }
        $this->RefreshAvailabilityDevices($networkDevices);
        $this->WriteAttributeArray(self::ATTRIBUTE_DIAGNOSTIC_UNSUPPORTED_DEVICES, $unsupported);
        $this->WriteAttributeArray(self::ATTRIBUTE_DIAGNOSTIC_INTERVIEW_DEVICES, $interviewIssues);
        $this->SynchronizeOTAMessageSubscriptions($networkDevices);
    }

    /**
     * Fuegt einen Eintrag an den Anfang eines Diagnose-Ringpuffers.
     */
    private function AppendDiagnosticEntry(string $attribute, array $entry): void
    {
        $entries = $this->ReadAttributeArray($attribute);
        array_unshift($entries, $entry);
        $this->WriteAttributeArray($attribute, \array_slice($entries, 0, self::MAX_DIAGNOSTIC_ENTRIES));
    }

    /**
     * Erstellt eine Diagnose-Zeile fuer ein Geraet.
     */
    private function BuildDeviceDiagnosticRow(array $device): array
    {
        $definition = \is_array($device['definition'] ?? null) ? $device['definition'] : [];
        return [
            'friendly_name' => (string) ($device['friendly_name'] ?? $device['friendlyName'] ?? ''),
            'ieee_address'  => (string) ($device['ieee_address'] ?? $device['ieeeAddr'] ?? ''),
            'model'         => (string) ($definition['model'] ?? $device['model'] ?? ''),
            'vendor'        => (string) ($definition['vendor'] ?? $device['vendor'] ?? ''),
            'status'        => (string) ($device['type'] ?? '')
        ];
    }

    /**
     * Erstellt eine Cache-Zeile fuer den Konfigurator und lokale Auswahlfelder.
     */
    private function BuildCachedNetworkDeviceRow(array $device, array $diagnosticRow): array
    {
        $definition = \is_array($device['definition'] ?? null) ? $device['definition'] : [];
        $friendlyName = (string) ($device['friendly_name'] ?? $device['friendlyName'] ?? $diagnosticRow['friendly_name'] ?? '');
        $ieeeAddress = (string) ($device['ieee_address'] ?? $device['ieeeAddr'] ?? $diagnosticRow['ieee_address'] ?? '');

        return [
            'friendly_name'    => $friendlyName,
            'ieee_address'     => $ieeeAddress,
            'ieeeAddr'         => $ieeeAddress,
            'networkAddress'   => $device['networkAddress'] ?? $device['network_address'] ?? '',
            'type'             => (string) ($device['type'] ?? $diagnosticRow['status'] ?? ''),
            'model'            => (string) ($definition['model'] ?? $device['model'] ?? $diagnosticRow['model'] ?? ''),
            'vendor'           => (string) ($definition['vendor'] ?? $device['vendor'] ?? $diagnosticRow['vendor'] ?? ''),
            'description'      => (string) ($definition['description'] ?? $device['description'] ?? ''),
            'supports_ota'     => (bool) ($definition['supports_ota'] ?? $device['supports_ota'] ?? false),
            'manufacturerName' => (string) ($device['manufacturerName'] ?? $device['manufacturer_name'] ?? ''),
            'powerSource'      => (string) ($device['powerSource'] ?? $device['power_source'] ?? ''),
            'modelID'          => (string) ($device['modelID'] ?? $device['model_id'] ?? $definition['model'] ?? $device['model'] ?? ''),
            'interview_state'  => \Zigbee2MQTT\DeviceInterview::Status($device),
            'endpoints'        => \is_array($device['endpoints'] ?? null) ? $device['endpoints'] : []
        ];
    }

    /**
     * Formatiert den Health-Status fuer die Form.
     */
    private function BuildHealthStatusCaption(): string
    {
        $health = $this->ReadAttributeArray(self::ATTRIBUTE_DIAGNOSTIC_HEALTH);
        if ($health === []) {
            return $this->Translate('Health status: not checked');
        }

        $status = \array_key_exists('healthy', $health)
            ? ((bool) $health['healthy'] ? $this->Translate('healthy') : $this->Translate('unhealthy'))
            : $this->Translate('health data received');

        return $this->Translate('Health status') . ': ' . $status . $this->FormatDiagnosticSuffix($health);
    }

    /**
     * Formatiert den Coordinator-Status fuer die Form.
     */
    private function BuildCoordinatorStatusCaption(): string
    {
        $coordinator = $this->ReadAttributeArray(self::ATTRIBUTE_DIAGNOSTIC_COORDINATOR);
        if ($coordinator === []) {
            return $this->Translate('Coordinator status: not checked');
        }

        $missingRouters = $this->ReadDiagnosticMissingRouters($coordinator);
        $status = \count($missingRouters) === 0
            ? $this->Translate('no missing routers')
            : \sprintf($this->Translate('%d missing routers'), \count($missingRouters));

        return $this->Translate('Coordinator status') . ': ' . $status . $this->FormatDiagnosticSuffix($coordinator);
    }

    /**
     * Gibt die fehlenden Router aus dem letzten Coordinator-Check zurueck.
     */
    private function ReadDiagnosticMissingRouters(?array $coordinator = null): array
    {
        $coordinator ??= $this->ReadAttributeArray(self::ATTRIBUTE_DIAGNOSTIC_COORDINATOR);
        $missingRouters = $coordinator['missing_routers'] ?? $coordinator['missingRouters'] ?? [];
        return \is_array($missingRouters) ? $missingRouters : [];
    }

    /**
     * Baut die Formwerte fuer fehlende Router.
     */
    private function BuildMissingRouterFormValues(): array
    {
        $values = [];
        foreach ($this->ReadDiagnosticMissingRouters() as $router) {
            if (!\is_array($router)) {
                continue;
            }

            $values[] = [
                'friendly_name' => (string) ($router['friendly_name'] ?? ''),
                'ieee_address'  => (string) ($router['ieee_address'] ?? $router['ieeeAddr'] ?? '')
            ];
        }

        return $values;
    }

    /**
     * Baut die Formwerte fuer Geraete-Diagnoselisten.
     */
    private function BuildDeviceDiagnosticFormValues(string $attribute): array
    {
        $values = [];
        foreach ($this->ReadAttributeArray($attribute) as $entry) {
            if (!\is_array($entry)) {
                continue;
            }

            $values[] = [
                'friendly_name' => (string) ($entry['friendly_name'] ?? ''),
                'ieee_address'  => (string) ($entry['ieee_address'] ?? ''),
                'model'         => (string) ($entry['model'] ?? ''),
                'vendor'        => (string) ($entry['vendor'] ?? ''),
                'status'        => (string) ($entry['status'] ?? '')
            ];
        }

        return $values;
    }

    /**
     * Baut die Formwerte fuer Bridge-Events.
     */
    private function BuildEventFormValues(): array
    {
        $values = [];
        foreach ($this->ReadAttributeArray(self::ATTRIBUTE_DIAGNOSTIC_EVENTS) as $entry) {
            if (!\is_array($entry)) {
                continue;
            }

            $values[] = [
                'time'    => $this->FormatDiagnosticTimestamp($entry['time'] ?? 0),
                'type'    => (string) ($entry['type'] ?? ''),
                'device'  => (string) ($entry['device'] ?? ''),
                'message' => (string) ($entry['message'] ?? '')
            ];
        }

        return $values;
    }

    /**
     * Baut die Formwerte fuer Bridge-Warnungen und Fehler.
     */
    private function BuildLogFormValues(): array
    {
        $values = [];
        foreach ($this->ReadAttributeArray(self::ATTRIBUTE_DIAGNOSTIC_LOGS) as $entry) {
            if (!\is_array($entry)) {
                continue;
            }

            $values[] = [
                'time'      => $this->FormatDiagnosticTimestamp($entry['time'] ?? 0),
                'level'     => (string) ($entry['level'] ?? ''),
                'namespace' => (string) ($entry['namespace'] ?? ''),
                'message'   => (string) ($entry['message'] ?? '')
            ];
        }

        return $values;
    }

    /**
     * Formatiert einen Diagnose-Zeitstempel.
     */
    private function FormatDiagnosticTimestamp(mixed $timestamp): string
    {
        $timestamp = (int) $timestamp;
        return $timestamp > 0 ? date('d.m.Y H:i:s', $timestamp) : '';
    }

    /**
     * Liefert einen optionalen Zeitstempel-Suffix fuer Statuszeilen.
     */
    private function FormatDiagnosticSuffix(array $entry): string
    {
        $timestamp = $this->FormatDiagnosticTimestamp($entry['checked_at'] ?? 0);
        return $timestamp === '' ? '' : ' (' . $timestamp . ')';
    }

    /**
     * Formatiert Diagnosewerte kompakt fuer Formularlisten.
     */
    private function FormatDiagnosticValue(mixed $value): string
    {
        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (\is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $value = \is_string($encoded) ? $encoded : '';
        }

        $text = (string) $value;
        return \strlen($text) > 240 ? \substr($text, 0, 237) . '...' : $text;
    }
}

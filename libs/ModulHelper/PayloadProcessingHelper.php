<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/**
 * Validierung, Zuordnung und Vorverarbeitung eingehender MQTT-Payloads.
 */
trait PayloadProcessingHelper
{
    /** Bereits geprüfte Zuordnung für alle Werte derselben Meldung. */
    private array $reportPolicy = [];

    protected function ReportScope(): array
    {
        return [
            IPS_GetInstance($this->InstanceID)['ConnectionID'],
            $this->MQTTBaseTopic(),
            $this->ReadPropertyString(self::MQTT_TOPIC)
        ];
    }

    /** Nur Einzelgeräte besitzen eine eindeutige IEEE-Zuordnung. */
    protected function AvailabilityScope(): array
    {
        return [];
    }

    protected function SynchronizeDeviceAvailability(): void
    {
        $scope = $this->AvailabilityScope();
        [$gateway, $base, $topic, $ieee] = $scope;
        if ($gateway <= 0 || $this->GetStatus() !== IS_ACTIVE || $ieee === '' || $base === '' || $topic === '') {
            return;
        }
        $encoded = json_encode($scope, JSON_THROW_ON_ERROR);
        $previous = $this->GetBuffer('AvailabilityScope');
        if ($previous === $encoded || !$this->HasActiveParent()) {
            return;
        }
        $variable = $this->GetObjectIDByIdent('device_status');
        // Bestehende Geräte beim ersten Laden und bewusst unterdrückte Variablen unverändert lassen.
        if (($variable !== false && ($previous === '' || IPS_GetObject($variable)['ObjectIsDisabled']))
            || $this->IsVariableCreationSuppressed('device_status')) {
            $this->SetBuffer('AvailabilityScope', $encoded);
            return;
        }
        $bridge = $this->FindMatchingBridgeInstanceID();
        $state = '';
        if ($bridge !== false && \function_exists('Z2M_GetCachedAvailability') && $this->AcceptMQTTReport($topic, true)) {
            try {
                $state = \Z2M_GetCachedAvailability($bridge, $gateway, $base, $topic, $ieee);
            } catch (\Throwable) {
                // Während eines Modulupdates bleibt der nächste reguläre Empfang maßgeblich.
                $this->SendDebug('Availability', 'Bridge cache unavailable.', 0);
            }
        }
        if (!$this->lock('Availability')) {
            return;
        }
        try {
            if ($scope !== $this->AvailabilityScope() || $previous !== $this->GetBuffer('AvailabilityScope')) {
                return;
            }
            $this->SetBuffer('AvailabilityScope', $encoded);
            if (\in_array($state, ['online', 'offline'], true)) {
                $this->WithVariableCatalogBatch(fn (): bool => $this->UpdateAvailability(['state' => $state]));
            }
        } finally {
            $this->unlock('Availability');
        }
    }

    protected function HasAccessCodeContext(): bool
    {
        return false;
    }

    /** Vor der Warteschlange filtern. Unveränderte Meldungen behalten das originale JSON. */
    private function ProtectReportFrame(array $frame): ?array
    {
        $raw = self::DecodePayload($frame['Payload']);
        if (!PayloadPrivacy::NeedsInspection($raw)) {
            return $frame;
        }
        $data = json_decode($raw);
        if (!\is_array($data) && !$data instanceof \stdClass) {
            return null;
        }
        if (PayloadPrivacy::Filter($data, $this->HasAccessCodeContext())) {
            $frame['Payload'] = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }
        return $frame;
    }

    /** Nur überlappende Meldungen puffern. Auch getrennte PHP-Ausführungen teilen den Instanzpuffer. */
    private function RunOrderedMQTTReport(array $frame, int|float $received): void
    {
        $queue = 'Z2M_ReportQueue_' . $this->InstanceID;
        $worker = 'Z2M_ReportWorker_' . $this->InstanceID;
        $owner = false;
        try {
            while (true) {
                if (!IPS_SemaphoreEnter($queue, 5000)) {
                    throw new \RuntimeException('MQTT report queue locked');
                }
                try {
                    if (!$owner) {
                        $owner = IPS_SemaphoreEnter($worker, 0);
                        if (!$owner) {
                            $frame = $this->ProtectReportFrame($frame);
                            if ($frame === null) {
                                return;
                            }
                            $pending = $this->Multi_PendingMQTTReports ?: [];
                            $pending[] = [$this->ReportScope(), $frame, $received];
                            $this->Multi_PendingMQTTReports = $pending;
                            return;
                        }
                    }
                    $batch = $this->Multi_PendingMQTTReports ?: [];
                    if ($batch !== []) {
                        $this->Multi_PendingMQTTReports = [];
                    }
                    if ($frame !== []) {
                        $batch[] = [null, $frame, $received];
                        $frame = [];
                    }
                    if ($batch === []) {
                        // Leere Warteschlange und Freigabe müssen für den nächsten Empfänger atomar sein.
                        IPS_SemaphoreLeave($worker);
                        $owner = false;
                        break;
                    }
                } finally {
                    IPS_SemaphoreLeave($queue);
                }
                foreach ($batch as [$scope, $message, $arrival]) {
                    try {
                        if ($scope !== null && $this->BUFFER_MQTT_SUSPENDED) {
                            $this->SendDebug('MQTT-Empfang', 'Gepufferte Nachricht verworfen. Die MQTT-Verarbeitung ist ausgesetzt.', 0);
                            continue;
                        }
                        if ($scope !== null && $scope !== $this->ReportScope()) {
                            $this->SendDebug('MQTT-Empfang', 'Gepufferte Nachricht verworfen. Die Sitzung oder die MQTT-Zuordnung hat sich geändert.', 0);
                            continue;
                        }
                        // Auch ältere Puffereinträge und inzwischen geänderte Gerätezuordnungen berücksichtigen.
                        $message = $this->ProtectReportFrame($message);
                        if ($message !== null) {
                            $this->DispatchMQTTMessage($message, $arrival);
                        }
                    } catch (\Throwable $error) {
                        // Folgemeldungen weiterhin zustellen und danach den ersten Fehler weitergeben.
                        $failure ??= $error;
                    }
                }
            }
        } finally {
            if ($owner) {
                IPS_SemaphoreLeave($worker);
            }
        }
        if (isset($failure)) {
            throw $failure;
        }
    }
    /**
     * Validiert eine von Symcon empfangene MQTT-Nachricht und dekodiert deren Payload.
     *
     * @param string|null $rawPayload Bereinigtes JSON für die typgenaue Prüfung der FP400-Zonenliste.
     *
     * @return array{0:array<int,string>|false,1:array|null|false} Topic-Bestandteile und Payload
     *         oder zweimal `false`, wenn die Nachricht nicht verarbeitet werden darf.
     */
    private function validateAndParseMessage(string|array $messageData, bool &$retained = false, ?string &$rawPayload = null): array
    {
        $baseTopic = $this->MQTTBaseTopic();
        $mqttTopic = $this->ReadPropertyString(self::MQTT_TOPIC);

        if ($baseTopic === '' || $mqttTopic === '') {
            $this->SendDebug(__FUNCTION__, 'BaseTopic oder MQTTTopic ist leer', 0);
            return [false, false];
        }

        if (\is_string($messageData)) {
            $messageData = json_decode($messageData, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->SendDebug(__FUNCTION__, 'JSON Decodierung fehlgeschlagen: ' . json_last_error_msg(), 0);
                return [false, false];
            }
        }

        if (!\is_array($messageData)
            || !isset($messageData['Topic'], $messageData['Payload'])
            || !\is_string($messageData['Topic'])
            || !\is_string($messageData['Payload'])
        ) {
            $this->SendDebug(__FUNCTION__, 'Ungueltiger MQTT-Datenrahmen', 0);
            return [false, false];
        }

        $retained = (bool) ($messageData['Retain'] ?? false);
        $receivedTopic = (string) $messageData['Topic'];
        if (!$this->IsExpectedReceiveTopic($receivedTopic, $baseTopic, $mqttTopic)) {
            $this->SendDebug('MQTT-Empfang', 'Nachricht abgelehnt. Das Topic gehört weder zur Instanz noch zu einem erwarteten Antwort-Topic.', 0);
            return [false, false];
        }

        $topic = substr($receivedTopic, \strlen($baseTopic) + 1);
        $availability = $topic === $mqttTopic . '/' . self::AVAILABILITY_TOPIC;
        $rawPayload = self::DecodePayload($messageData['Payload']);
        if ($availability) {
            if (!$this->AcceptMQTTReport($mqttTopic, true)) {
                return [false, false];
            }
            if ($rawPayload === '') {
                return [explode('/', $topic), null];
            }
            if (\in_array($rawPayload, ['online', 'offline'], true)) {
                return [explode('/', $topic), ['state' => $rawPayload]];
            }
        }
        if (str_starts_with('/' . $topic, self::SYMCON_EXTENSION_RESPONSE . self::FP400_ZONE_QUERY)) {
            // Preserve JSON object/list types: an empty object is not a confirmed empty zone list.
            $reply = json_decode($rawPayload);
            return !$retained && \is_object($reply) ? [explode('/', $topic), (array) $reply] : [false, false];
        }
        $payloadData = json_decode($rawPayload, true);
        if (json_last_error() !== JSON_ERROR_NONE || !\is_array($payloadData)) {
            $this->SendDebug(__FUNCTION__, 'Ignored invalid MQTT payload: expected a JSON object or array', 0);
            return [false, false];
        }
        if (($topic === $mqttTopic || '/' . $topic === self::SYMCON_EXTENSION_RESPONSE . static::$ExtensionTopic . $mqttTopic)
            && !$this->AcceptMQTTReport($mqttTopic, false, $payloadData)) {
            return [false, false];
        }
        return [explode('/', $topic), $payloadData];
    }

    /**
     * Prüft, ob ein vollständiges MQTT-Topic zu dieser Geräte- oder Gruppeninstanz gehört.
     */
    private function IsExpectedReceiveTopic(string $receivedTopic, string $baseTopic, string $mqttTopic): bool
    {
        $deviceTopic = $baseTopic . '/' . $mqttTopic;
        if ($receivedTopic === $deviceTopic || $receivedTopic === $deviceTopic . '/' . self::AVAILABILITY_TOPIC
            || $receivedTopic === $baseTopic . self::SYMCON_EXTENSION_RESPONSE . static::$ExtensionTopic . $mqttTopic) {
            return true;
        }
        return str_starts_with($receivedTopic, $baseTopic . self::SYMCON_EXTENSION_LIST_RESPONSE)
            || (str_starts_with($receivedTopic, $baseTopic . '/')
                && \in_array(substr($receivedTopic, \strlen($baseTopic)), $this->GetAdditionalMqttResponseTopics(), true));
    }

    /**
     * Verarbeitet eine Availability-Nachricht und aktualisiert die Statusvariable.
     *
     * @param array<int,string> $topics  Bestandteile des relativen MQTT-Topics.
     * @param array|null        $payload Dekodierte Availability-Payload.
     *
     * @return bool `true`, wenn es sich um eine vollständig behandelte Availability-Nachricht handelte.
     */
    private function handleAvailability(array $topics, ?array $payload): bool
    {
        if (implode('/', $topics) !== $this->ReadPropertyString(self::MQTT_TOPIC) . '/' . self::AVAILABILITY_TOPIC) {
            return false;
        }
        if ($payload !== null && !\in_array($payload['state'] ?? null, ['online', 'offline'], true)) {
            return true;
        }
        $scope = $this->AvailabilityScope();
        if ($scope !== []) {
            // Ein laufender Cache-Abruf darf eine neuere MQTT-Meldung nicht überschreiben.
            $locked = $this->lock('Availability');
            try {
                $this->SetBuffer('AvailabilityScope', json_encode($scope, JSON_THROW_ON_ERROR));
                return $this->WithVariableCatalogBatch(fn (): bool => $this->UpdateAvailability($payload));
            } finally {
                if ($locked) {
                    $this->unlock('Availability');
                }
            }
        }
        return $this->WithVariableCatalogBatch(fn (): bool => $this->UpdateAvailability($payload));
    }

    private function UpdateAvailability(?array $payload): bool
    {
        $this->RememberVariableDefinition('device_status', ['property' => 'device_status', 'type' => 'binary', 'label' => 'Availability'], 'system');
        if (!$this->CanCreateVariable('device_status', ['property' => 'device_status', 'type' => 'binary', 'label' => 'Availability'], 'system')) {
            return true;
        }
        $deviceStatusPresentation = $this->BuildDeviceStatusPresentation() ?? '';
        $this->RecordLegacyProfilePresentationReplacement('device_status', $deviceStatusPresentation);
        $this->RegisterVariableBoolean('device_status', $this->Translate('Availability'), $deviceStatusPresentation);
        $this->MarkVariableCreated('device_status');
        if (isset($payload['state'])) {
            $this->SetValueDirect('device_status', $payload['state'] == 'online');
        } else {
            $this->SetValueDirect('device_status', false);
        }
        return true;
    }

    /**
     * Ordnet Antworten der Symcon-Erweiterung einer offenen MQTT-Transaktion zu.
     *
     * @param array<int,string> $topics  Bestandteile des relativen Antwort-Topics.
     * @param array             $payload Dekodierte Antwortdaten.
     *
     * @return bool `true`, wenn das Topic zur Symcon-Erweiterung gehört.
     */
    private function handleSymconExtensionResponses(array $topics, array $payload, bool $retained): bool
    {
        $mqttTopic = $this->ReadPropertyString(self::MQTT_TOPIC);
        $fullTopic = '/' . implode('/', $topics);
        if ($fullTopic === self::SYMCON_EXTENSION_RESPONSE . static::$ExtensionTopic . $mqttTopic
            || str_starts_with($fullTopic, self::SYMCON_EXTENSION_LIST_RESPONSE)) {
            if (!$retained) {
                $this->MatchMQTTResponse($fullTopic, $payload);
            }
            return true;
        }
        return false;
    }

    /**
     * Verarbeitet eine Geräte-Payload innerhalb einer gemeinsamen Katalogtransaktion.
     */
    private function processPayload(array $payload, ?string $rawPayload = null, bool $retained = false): void
    {
        if ($this instanceof \Zigbee2MQTTGroup) {
            $this->WithGroupStateLock(function () use ($payload, $rawPayload, $retained): void
            {
                $this->processSinglePayload($this->FilterGroupReport($payload, $retained), $rawPayload, $retained);
            });
            return;
        }
        if ($this instanceof \Zigbee2MQTTDevice && $this->HasDevicePolicy()) {
            $this->WithCompatibilityLock(function () use ($payload, $rawPayload, $retained): void
            {
                $policy = $this->DevicePolicy();
                $values = $this->CompatibleReport($payload, $retained, $policy);
                if (!empty($policy['fields']['state']['lock'])) {
                    $this->ObserveLockReport($payload, $values, $retained, $policy);
                }
                // Aktuelle Einheiten übernehmen, aber niemals Zugriffsrechte aus einem Statusbericht ändern.
                if (isset($values['exposes']) && ($retained || !\is_array($values['exposes'])
                    || DeviceCompatibility::Features($values['exposes']) !== $policy['fields']
                    || !$this->MatchesListCommands($values['exposes']))) {
                    unset($values['exposes']);
                }
                $outer = $this->reportPolicy;
                $this->reportPolicy = $policy;
                try {
                    $this->processDeviceLists($values, $rawPayload, $retained);
                } finally {
                    $this->reportPolicy = $outer;
                }
            });
            return;
        }
        $this->processDeviceLists($payload, $rawPayload, $retained);
    }

    private function processDeviceLists(array $payload, ?string $rawPayload, bool $retained): void
    {
        if ($this instanceof \Zigbee2MQTTDevice && $rawPayload !== null) {
            $this->RunListPayload($payload, fn (array $values) => $this->processSinglePayload($values, $rawPayload, $retained));
            return;
        }
        $this->processSinglePayload($payload, $rawPayload, $retained);
    }

    private function processSinglePayload(array $payload, ?string $rawPayload, bool $retained): void
    {
        $this->TraceHelperCall(
            'VariableCatalogHelper',
            'BeginVariableCatalogBatch',
            fn (): mixed => $this->BeginVariableCatalogBatch(),
            'Source=Payload'
        );
        // Nur Metadaten wiederverwenden. Jede Meldung durchläuft alle regulären Schreibpfade.
        $nested = $this->payloadTile !== null;
        $outerTileUpdates = $this->pendingTileUpdates;
        $this->pendingTileUpdates = [];
        $this->payloadTile = [];
        $this->payloadVariableIDs = [];
        $this->payloadKnownVariables = null;
        try {
            $this->WithCachedAttributes(
                [self::ATTRIBUTE_EXPOSES],
                fn (): mixed => $this->WithTranslationCache(function () use ($payload, $rawPayload, $retained): void
                {
                    $this->processPayloadBatch($payload, $rawPayload, $retained);
                    // Auch reine Alarme und verworfene Teilmeldungen können die Anzeige ändern.
                    if ($this instanceof \Zigbee2MQTTDevice && $this->GetBuffer('LockReport') !== '') {
                        $this->pendingTileUpdates['security'] = $this->UpdateSecurityTileValue(...);
                    }
                    if ($this->pendingTileUpdates !== []) {
                        $type = $this->payloadTile['type'] ?? $this->GetCustomTileType();
                        if (isset($this->pendingTileUpdates[$type])) {
                            ($this->pendingTileUpdates[$type])();
                        }
                    }
                })
            );
        } finally {
            // Ein verschachtelter Report kann Exposes und Variablen verändert haben.
            $this->payloadTile = $nested ? [] : null;
            $this->pendingTileUpdates = $outerTileUpdates;
            $this->payloadVariableIDs = $nested ? [] : null;
            $this->payloadKnownVariables = null;
            $this->TraceHelperCall(
                'VariableCatalogHelper',
                'EndVariableCatalogBatch',
                fn (): mixed => $this->EndVariableCatalogBatch(),
                'Source=Payload'
            );
        }
    }

    /**
     * Übernimmt Exposes, führt Payload-Zustände zusammen und aktualisiert die Variablen.
     */
    private function processPayloadBatch(array $payload, ?string $rawPayload, bool $retained): void
    {
        if (isset($payload['exposes'])) {
            if (\is_array($payload['exposes'])) {
                $this->WriteAttributeArray(self::ATTRIBUTE_EXPOSES, $payload['exposes']);
                if (!$retained && $rawPayload !== null) {
                    $this->RecordVariableExposes($payload['exposes']);
                }
                if ($this instanceof \Zigbee2MQTTDevice) {
                    $this->SynchronizeDynamicListContext();
                }
                $this->TraceHelperCall(
                    'ExposeVariableRegistrationHelper',
                    'mapExposesToVariables',
                    fn (): mixed => $this->mapExposesToVariables($payload['exposes']),
                    'Source=Payload'
                );
            }
            unset($payload['exposes']);
        }

        $payload = $this->filterPayloadRootIdentEntries($payload);
        $this->latestPayload = $payload;
        if ($payload === []) {
            return;
        }

        $this->lastPayload = $this->MergeLastPayload($this->lastPayload, $payload);
        $positions = $snapshots = [];
        $report = $this instanceof \Zigbee2MQTTDevice && $rawPayload !== null
            ? $this->ObserveDynamicLists($payload, $rawPayload, $retained, $positions, $snapshots) : null;
        try {
            $failedLists = [];
            $failure = $this->processPayloadValues($payload, $positions, $failedLists, !$retained && $rawPayload !== null);
            if ($this instanceof \Zigbee2MQTTDevice) {
                $this->CompleteSecurityReport($payload, $retained, $this->reportPolicy);
            }
        } catch (\Throwable $error) {
            if ($report !== null) {
                $this->RejectDynamicListReport($report);
            }
            throw $error;
        }
        if ($report !== null) {
            // Alle Positionsereignisse bleiben in MQTT-Reihenfolge vor den vollständigen Listen.
            foreach (array_diff_key($snapshots, $failedLists) as $path => $entries) {
                try {
                    if (!$this->PublishListSnapshot($path, $report[$path], $entries)) {
                        $failedLists[$path] = true;
                    }
                } catch (\Throwable $error) {
                    $failedLists[$path] = true;
                    $failure ??= $error;
                }
            }
            $this->CompleteDynamicListReport($report, $failedLists);
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function processPayloadValues(array $payload, array $positions, array &$failedLists, bool $live): ?\Throwable
    {
        $flattenedPayload = $this->TraceHelperCall(
            'PayloadStructureHelper',
            'flattenPayload',
            fn (): mixed => $this->flattenPayload($payload, lists: $positions),
            'Properties=' . \count($payload)
        );
        if ($live) {
            $keys = array_keys($flattenedPayload);
            foreach ($positions as $entries) {
                array_push($keys, ...array_keys($entries));
            }
            $this->RecordVariableHistory($keys);
        }
        foreach ($flattenedPayload as $key => $value) {
            if (!\is_string($key)) {
                $this->SendDebug('processPayload', 'Ueberspringe Payload-Eintrag ohne Variablen-Ident: ' . $key, 0);
                continue;
            }
            if (!isset($positions[$key])) {
                if (!str_contains($key, '__') || !$this->IsLocalStatusIdent($key)) {
                    $this->processPayloadEntry($key, $value);
                }
                continue;
            }
            foreach ($positions[$key] as $ident => [$feature, $entry]) {
                try {
                    if (!$this->processListPosition($ident, $feature, $entry)) {
                        $failedLists[$key] = true;
                    }
                } catch (\Throwable $error) {
                    if (\count($positions) < 2) {
                        throw $error;
                    }
                    // Unabhängige Listen abschließen, den ursprünglichen Fehler danach weitergeben.
                    $failedLists[$key] = true;
                    $failure ??= $error;
                }
            }
        }
        return $failure ?? null;
    }

    /**
     * Führt neue Payload-Daten rekursiv mit dem zuletzt bekannten Zustand zusammen.
     *
     * Assoziative Teilstrukturen werden zusammengeführt, Listen und skalare Werte ersetzt.
     */
    private function MergeLastPayload(array $currentPayload, array $newPayload): array
    {
        foreach ($newPayload as $key => $newValue) {
            $currentValue = $currentPayload[$key] ?? null;
            if (\is_array($currentValue)
                && \is_array($newValue)
                && !array_is_list($currentValue)
                && !array_is_list($newValue)
            ) {
                $currentPayload[$key] = $this->MergeLastPayload($currentValue, $newValue);
                continue;
            }

            $currentPayload[$key] = $newValue;
        }

        return $currentPayload;
    }

    /**
     * Entfernt Einträge ohne String-Schlüssel aus der obersten Payload-Ebene.
     */
    private function filterPayloadRootIdentEntries(array $payload): array
    {
        $filteredPayload = [];
        foreach ($payload as $key => $value) {
            if (!\is_string($key)) {
                $this->SendDebug('processPayload', 'Ueberspringe Payload-Eintrag ohne Variablen-Ident: ' . $key, 0);
                continue;
            }

            if ($this->IsLocalStatusIdent($key)) {
                continue;
            }
            $source = DeviceCompatibility::ValiditySource($key);
            if ($source !== null && $this->GetValidityFeature($source) !== null) {
                // Nur der gemeldete Zahlenwert darf den lokalen Status ändern.
                continue;
            }
            if (\is_array($value) && isset(DeviceCompatibility::VALIDITY_LABELS[$key]) && $this->GetValidityFeature($key) !== null) {
                // Ein Objekt anstelle einer Zahl ist ungültig und darf keine Untervariablen erzeugen.
                $value = null;
            }
            $filteredPayload[$key] = $value;
        }

        return $filteredPayload;
    }

    /**
     * Leitet einen einzelnen Payload-Wert an die Sonder- oder Standardverarbeitung weiter.
     */
    private function processPayloadEntry(string $key, mixed $value): void
    {
        if ($key === 'action_transaction' && $this instanceof \Zigbee2MQTTDevice && !empty($this->reportPolicy['fields'][$key]['panel'])) {
            $feature = ['property' => $key, 'name' => $key, 'type' => 'numeric', 'access' => 1];
            $id = $this->getOrRegisterVariable($key, $feature);
            if ($id && IPS_GetVariable($id)['VariableType'] === VARIABLETYPE_INTEGER) {
                $this->WritePayloadVariable($key, $id, $value);
            }
            return;
        }
        if (isset(DeviceCompatibility::VALIDITY_LABELS[$key]) && ($feature = $this->GetValidityFeature($key)) !== null) {
            $this->ProcessNumberWithValidity($key, $feature, $value);
            return;
        }
        if ($value === null) {
            $this->SendDebug('processPayload', \sprintf('Skip empty value for key=%s', $key), 0);
            return;
        }

        $this->SendLimitedDebug('processPayload', [$key => $value], 0);
        // processPayload protokolliert den gesamten Aufruf. Nur Fehler benötigen zusätzlich den Einzelpfad.
        $call = 'VariableValueProcessingHelper::processSpecialVariable';
        try {
            if (!$this->processSpecialVariable($key, $value)) {
                $call = 'PayloadVariableHelper::processVariable';
                $this->processVariable($key, $value);
            }
        } catch (\Throwable $exception) {
            $this->TraceHelperFailure($call, $exception, 'Ident=' . $key);
            throw $exception;
        }
    }

    /** Das Modell kann ohne lokal gespeichertes Gerätebild noch leer sein. */
    private function GetValidityFeature(string $key): ?array
    {
        if (!$this instanceof \Zigbee2MQTTDevice) {
            return null;
        }
        // Eine gleichnamige Eingabe in einem Composite ist keine Zustandsmeldung.
        $feature = $this->findExposeFeatureByProperty($key, includeComposite: false);
        if (($feature['type'] ?? '') !== 'numeric' || !(($feature['access'] ?? 1) & 1) || $this->HasExposeProperty($key . '_valid')) {
            return null;
        }
        return $feature;
    }

    /** Erst den Zahlenwert schreiben, danach die Gültigkeit für genau diesen Report. */
    private function ProcessNumberWithValidity(string $key, array $feature, mixed $value): void
    {
        $valid = false;
        $accepted = match ($key) {
            'credential_id', 'credential_code'  => \is_int($value) && DeviceCompatibility::InRange($feature, $value),
            DeviceCompatibility::POWER_ON_DELAY => DeviceCompatibility::InRange($feature, $value, null),
            default                             => \is_numeric($value) && \is_finite((float) $value)
                && $value >= ($feature['value_min'] ?? -INF) && $value <= ($feature['value_max'] ?? INF)
        };
        if ($accepted) {
            $id = $this->getOrRegisterVariable($key, $feature);
            $valid = $id !== null && $this->WritePayloadVariable($key, $id, $value);
            if ($valid) {
                $this->RememberVariableDefinition($key, $feature, 'expose', $value);
            }
        } elseif ($value !== null) {
            $this->SendDebug(__FUNCTION__, 'Invalid numeric report for ' . $key, 0);
        }

        $this->UpdateNumberValidity($key, $valid);
    }

    /** Auch bei manueller Wiederherstellung bleibt die Quelle eine abgeleitete Variable. */
    private function UpdateNumberValidity(string $key, bool $valid): void
    {
        $ident = $key . '_valid';
        $status = [
            'property'  => $ident,
            'label'     => DeviceCompatibility::VALIDITY_LABELS[$key],
            'type'      => 'binary',
            'access'    => 1,
            'value_on'  => 'Valid',
            'value_off' => 'Invalid'
        ];
        $id = $this->GetObjectIDByIdent($ident);
        if ($id !== false && ($this->ReadVariableCatalog()[$ident]['source'] ?? '') !== 'derived') {
            $this->SendDebug(__FUNCTION__, 'Ident already in use: ' . $ident, 0);
            return;
        }
        if (!$this->CanCreateVariable($ident, $status, 'derived', $valid)) {
            return;
        }
        if ($id === false) {
            $this->RegisterVariableBoolean(
                $ident,
                $this->Translate($status['label']),
                $this->BuildBinaryFeaturePresentation($status) ?? ''
            );
            $this->MarkVariableCreated($ident);
            $this->synchronizeVariableAction($ident, $status);
        }
        $this->SetValue($ident, $valid);
    }
}

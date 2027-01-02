<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

require_once __DIR__ . '/ModuleUpdateGuard.php';

require_once __DIR__ . '/ModuleConstants.php';
require_once __DIR__ . '/MQTTAssignment.php';
require_once __DIR__ . '/MQTTNameHelper.php';
require_once __DIR__ . '/DeviceInterview.php';
require_once __DIR__ . '/MQTTRoutingHelper.php';
require_once __DIR__ . '/DeviceCompatibility.php';
require_once __DIR__ . '/helper/DebugHelper.php';
require_once __DIR__ . '/PayloadPrivacy.php';

/**
 * Sendet MQTT-Nachrichten und verwaltet die zugehörigen Request-/Response-Transaktionen.
 *
 * @property array $TransactionData Legacy-Buffer fuer aktuelle Anfragen und Antworten von/zur Z2M Bridge
 * @property array $Multi_TransactionData Chunked Buffer fuer aktuelle Anfragen und Antworten von/zur Z2M Bridge
 */
trait SendData
{
    use \Burki24\SymconModuleHelper\DebugHelper;
    use Constants;
    use MQTTAssignment;
    use MQTTNameHelper;
    use MQTTRoutingHelper;

    private const TRANSACTION_ID_MIN = 1;
    // JSON integers must round-trip exactly through Zigbee2MQTT's JavaScript runtime.
    private const TRANSACTION_ID_MAX = 9007199254740991;
    // Bei verbundenen Instanzen trennen die letzten fünf Stellen die Absender im selben Kernel.
    private const TRANSACTION_INSTANCE_RANGE = 100000;
    private const LATE_RESPONSE_SECONDS = 5.0;
    private const LEGACY_RESPONSE_BUFFER = 'LateMQTTResponses';
    private const MQTT_MESSAGE_EXPIRY_MAX = 4294967295;
    private const ATTRIBUTE_TRANSACTION_ID_HIGH_WATER_MARK = 'TransactionIdHighWaterMark';
    private const ATTRIBUTE_TRANSACTION_ID_DECIMAL = 'TransactionIdHighWaterMarkDecimal';

    /**
     * Command
     *
     * @param  string $topic
     * @param  string $value
     * @return bool
     */
    public function Command(string $topic, string $value): bool
    {
        $payload = $this->DecodeCommandPayload($value);
        if ($payload === null) {
            return false;
        }

        $configuredTopic = $this->BuildConfiguredMQTTTopic(self::MQTT_TOPIC, $topic);
        if ($configuredTopic === null || !$this->ValidateBridgeNameChange($configuredTopic, $payload)) {
            return false;
        }

        return $this->SendData($configuredTopic, $payload, 0);
    }

    /**
     * CommandExt
     *
     * @param  string $topic
     * @param  string $value
     * @return bool
     */
    public function CommandExt(string $topic, string $value): bool //ohne MQTTTopic
    {
        $payload = $this->DecodeCommandPayload($value);
        if ($payload === null || !$this->ValidateBridgeNameChange($topic, $payload)) {
            return false;
        }
        // A raw topic has no separate target. Use RequestGet/RequestSet for confirmed device requests.
        if (preg_match('~^(?!bridge/)(.+)/(?:get|set)(?:/|\z)~', trim($topic, '/'), $match)
            && (!$this->ValidateClassicCommandTarget($match[1]) || !$this->ValidateMQTTRoute($match[1]))) {
            return false;
        }

        return $this->SendData('/' . $topic, $payload, 0);
    }

    protected function ValidateFriendlyName(string $name, bool $allowRequestSuffix = false): bool
    {
        if (!self::IsAmbiguousFriendlyName($name, $allowRequestSuffix)) {
            return true;
        }

        $this->RejectMQTTCommand(!$allowRequestSuffix && str_ends_with(trim($name, '/'), '/request')
            ? 'Die Endung /request macht das Ziel des klassischen Befehls mehrdeutig.'
            : 'Der Friendly Name enthält ein reserviertes Pfadsegment für /get oder /set.');
        trigger_error(\sprintf($this->Translate('Ambiguous MQTT name "%s". Choose a different friendly name in Zigbee2MQTT.'), $name), E_USER_NOTICE);
        return false;
    }

    protected function ValidateClassicCommandTarget(string $name): bool
    {
        $allowRequestSuffix = str_ends_with(trim($name, '/'), '/request') && $this->HasLegacyCommandBridge();
        return $this->ValidateFriendlyName($name, $allowRequestSuffix);
    }

    protected function HasLegacyCommandBridge(): bool
    {
        if (!isset($this->InstanceID) || !IPS_InstanceExists($this->InstanceID) || !\function_exists('Z2M_UsesLegacyCommandTopics')) {
            return false;
        }
        try {
            $bridge = $this->FindMatchingBridgeInstanceID();
            if ($bridge === false) {
                return false;
            }
            $gateway = IPS_GetInstance($this->InstanceID)['ConnectionID'];
            $base = $this->MQTTBaseTopic();
            return $bridge === $this->InstanceID
                ? $this->UsesLegacyCommandTopics($gateway, $base)
                : \Z2M_UsesLegacyCommandTopics($bridge, $gateway, $base) === true;
        } catch (\Throwable) {
            // A missing or reloading bridge cannot establish that the old parser is active.
            return false;
        }
    }

    /**
     * SendData
     *
     * Sendet eine MQTT Nachricht an den Parent.
     * Bei aktivem Timeout wird die Nachtricht mit einer TransactionId versehen,
     * und auf eine eingehende Nachricht mit der entsprechenden TransactionId gewartet.
     * Transaktions-IDs werden für Bridge-, Extension- und bestätigte Geräteanfragen verwendet.
     * @param  string $Topic
     * @param  array $Payload
     * @param  int $Timeout default 5000ms, 0 = senden ohne auf die Antwort zuw arten
     * @return array|bool Enthält die Antwort als Array, oder True bei inaktivem Timeout, oder false im Fehlerfall.
     */
    protected function SendData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
    {
        return $this->SendDataInternal($Topic, $Payload, $Timeout, false);
    }

    /**
     * Sendet ohne Wartezeit und liefert bei MQTT 5 mit QoS 1 oder 2 die Publikationsreferenz.
     */
    protected function SendAsyncMqttRequest(string $Topic, array $Payload): array|bool
    {
        return $this->SendDataInternal($Topic, $Payload, 0, false, true);
    }

    /**
     * Sendet sensible Daten an den Parent, ohne den Payload im Debug-Protokoll offenzulegen.
     */
    protected function SendSensitiveData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
    {
        return $this->SendDataInternal($Topic, $Payload, $Timeout, true);
    }

    /**
     * Sendet eine Anfrage ohne technische Timeout-Notice.
     */
    protected function SendDataQuiet(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
    {
        return $this->SendWithoutRequestNotice(fn (): array|bool => $this->SendData($Topic, $Payload, $Timeout));
    }

    protected function SendConfirmedDeviceCommand(string $DeviceTopic, string $Operation, array $Payload, int $Timeout, string $ResponseName, ?\Closure $canPublish = null): array|false
    {
        $result = $this->SendWithoutRequestNotice(fn (): array|bool => $this->SendDataInternal(
            $DeviceTopic . '/request/' . $Operation,
            $Payload,
            $Timeout,
            false,
            DeviceResponseTopic: '/' . $ResponseName . '/response/' . $Operation,
            canPublish: $canPublish
        ));
        return \is_array($result) ? $result : false;
    }

    /**
     * Dekodiert Payloads nach IPSModuleStrict-Regel (HEX) und übernimmt alte,
     * bereits als UTF-8 uebergebene Test- oder Installationsdaten unverändert.
     */
    protected static function DecodePayload(string $Payload): string
    {
        if ((\strlen($Payload) % 2) === 0 && ctype_xdigit($Payload)) {
            $decoded = hex2bin($Payload);
            if ($decoded !== false) {
                return $decoded;
            }
        }
        return $Payload;
    }

    /**
     * Leert den Transaction-Buffer inklusive Legacy-Buffer.
     */
    protected function ClearTransactionData(): void
    {
        $this->ExecuteWithTransactionLock(function (): void
        {
            $this->Multi_TransactionData = [];
            $this->TransactionData = [];
        });
    }

    /**
     * Schreibt Debug-Ausgaben gekuerzt, damit grosse MQTT-Nachrichten den Symcon-Ausgabepuffer nicht sprengen.
     */
    protected function SendLimitedDebug(string $Message, mixed $Data, int $Format, int $Limit = 8192): bool
    {
        // Bestehende Aufrufer dürfen auch Limits unterhalb des Helper-Minimums angeben.
        $Data = $this->FormatSafeDebugData($Data, $Limit >= 64 ? $Limit : PHP_INT_MAX, PayloadPrivacy::DEBUG_KEYS);
        if ($Limit < 64 && \strlen($Data) > $Limit) {
            $Data = substr($Data, 0, $Limit) . \sprintf("\n... truncated, original length %d bytes", \strlen($Data));
        }
        $this->SendDebug($Message, $Data, $Format);
        return true;
    }

    protected function FindMatchingBridgeInstanceID(): int|false
    {
        return $this->ResolveMQTTBridge() ?? false;
    }

    protected function GetMqtt5GatewayID(): int
    {
        if (!isset($this->InstanceID) || !IPS_InstanceExists($this->InstanceID)) {
            return 0;
        }
        $gateway = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($gateway <= 0 || !IPS_InstanceExists($gateway)) {
            return 0;
        }
        $moduleID = IPS_GetInstance($gateway)['ModuleInfo']['ModuleID'];
        return isset(self::MQTT5_SOCKET_BY_CLIENT[$moduleID]) ? $gateway : 0;
    }

    protected function ReadMqttPublishReason(array $publication): ?int
    {
        if (!\function_exists('MOSQ5_GetPublishConfirmation')) {
            return null;
        }
        [$gatewayID, $reference] = $publication;
        try {
            $result = \MOSQ5_GetPublishConfirmation($gatewayID, $reference);
        } catch (\Exception) {
            return null;
        }
        $reason = $result['ReasonCode'] ?? null;
        return \is_int($reason) && $reason >= 0 && $reason <= 0xFF ? $reason : null;
    }

    /**
     * Dekodiert Command-Payloads robust, damit oeffentliche Z2M_Command-Aufrufe
     * bei ungueltigem JSON nicht in einen TypeError laufen.
     */
    protected function DecodeCommandPayload(string $value): ?array
    {
        $payload = json_decode($value, true);
        if (\is_array($payload)) {
            // Der assoziative Decoder verliert die Unterscheidung zwischen {} und [].
            if (\in_array([], $payload, true)) {
                $object = json_decode($value);
                foreach ($payload as $key => $part) {
                    if ($part === [] && ($object->$key ?? null) instanceof \stdClass) {
                        $payload[$key] = new \stdClass();
                    }
                }
            }
            return $payload;
        }

        trigger_error($this->Translate('Command payload must be a valid JSON object or array.'), E_USER_NOTICE);
        return null;
    }

    protected function UpdateDeviceTransaction(string $topic, array $response): bool
    {
        return $this->UpdateTransaction($response, $topic, true);
    }

    /**
     * Fuehrt einen Zugriff auf den Transaktionsbuffer unter garantiertem Lock aus.
     *
     * Ein belegter Lock liefert false, ohne fremde Daten zu lesen oder zu aendern.
     * Ein erworbener Lock wird auch bei Exceptions garantiert freigegeben.
     */
    protected function ExecuteWithTransactionLock(\Closure $Operation): mixed
    {
        if (!$this->lock('TransactionData')) {
            $this->SendDebug(__FUNCTION__ . ':Busy', $this->Translate('Transaction Data is locked'), 0);
            return false;
        }

        try {
            return $Operation();
        } finally {
            $this->unlock('TransactionData');
        }
    }

    /** Ein leerer Code darf nur aus dem bestätigten Löschdialog stammen. */
    protected function SendUserCodeCommand(array $payload, string $revision, bool $remove): bool
    {
        $topic = $this->BuildConfiguredMQTTTopic(self::MQTT_TOPIC, 'set');
        return $topic !== null && $this->SendDataInternal($topic, $payload, 0, true, userCodeRevision: $revision, removeCode: $remove) === true;
    }

    private function RegisterTransactionCounter(): void
    {
        $this->RegisterAttributeInteger(self::ATTRIBUTE_TRANSACTION_ID_HIGH_WATER_MARK, 0);
        $this->RegisterAttributeString(self::ATTRIBUTE_TRANSACTION_ID_DECIMAL, '');
    }

    /** false lässt Altinstallationen ohne Bridge zu. null sperrt mehrdeutige Zuordnungen. */
    private function ResolveMQTTBridge(): int|false|null
    {
        $splitterID = IPS_InstanceExists($this->InstanceID) ? IPS_GetInstance($this->InstanceID)['ConnectionID'] : 0;
        $matches = $this->MatchingMQTTBridges($splitterID, $this->MQTTBaseTopic());
        return \count($matches) > 1 ? null : ($matches[0] ?? false);
    }

    /** Nur ID-lose Bridge- und Extension-Antworten dürfen über das Topic zugeordnet werden. */
    private function MatchMQTTResponse(string $topic, array $response): bool
    {
        return array_key_exists('transaction', $response)
            ? $this->UpdateTransaction($response, $topic)
            : $this->UpdateTransactionByResponseTopic($topic, $response);
    }

    private static function IsValidCommandResponse(array $response, bool $device): bool
    {
        $status = $response['status'] ?? null;
        if (!\in_array($status, ['ok', 'error'], true)
            || (array_key_exists('data', $response) && !\is_array($response['data']))) {
            return false;
        }
        if ($status === 'ok') {
            return (!$device || isset($response['data'])) && !isset($response['error'])
                && (!isset($response['error_details']) || $response['error_details'] === []);
        }
        return (!isset($response['error']) || \is_string($response['error']))
            && (!isset($response['error_details']) || \is_array($response['error_details']));
    }

    private function SendWithoutRequestNotice(\Closure $request): array|bool
    {
        set_error_handler(static function (): bool
        {
            return true;
        }, E_USER_NOTICE);

        try {
            return $request();
        } finally {
            restore_error_handler();
        }
    }

    /** Sendet eine MQTT-Nachricht an den Parent und wartet optional auf die Antwort. */
    private function SendDataInternal(
        string $Topic,
        array $Payload,
        int $Timeout,
        bool $Sensitive,
        bool $trackPublication = false,
        ?string $DeviceResponseTopic = null,
        ?\Closure $canPublish = null,
        ?string $userCodeRevision = null,
        bool $removeCode = false
    ): array|bool {
        // Auch beim Warten auf die Instanzschnittstelle kann ein Interview den Empfänger ändern.
        if (str_starts_with(ltrim($Topic, '/'), 'bridge/request/')) {
            $operation = strtolower(substr(ltrim($Topic, '/'), \strlen('bridge/request/')));
            $beforeBridgePublish = $canPublish;
            $canPublish = fn (): bool => ($beforeBridgePublish === null || $beforeBridgePublish()) && $this->ValidateBridgeEndpoints($operation, $Payload);
        }
        // Teilaufträge über /set/<property> dürfen die Prüfung des vollständigen Objekts nicht umgehen.
        if (preg_match('~/set/([^/]+)~', $Topic, $part)
            && (DeviceCompatibility::IsUserCode($part[1]) || CompositeCommand::Handles($part[1]))) {
            return false;
        }
        if (CompositeCommand::Contains($Payload)) {
            $Sensitive = true;
            if (preg_match('~/set(?:/|$)~', $Topic)) {
                if (!$this instanceof \Zigbee2MQTTDevice) {
                    return false;
                }
                $beforeComposite = $canPublish;
                $canPublish = fn (): bool => ($beforeComposite === null || $beforeComposite())
                    && $this->ValidCompositeCommand($Payload, $Topic, $userCodeRevision, $removeCode);
            }
        }
        if (array_key_exists('pin_code', $Payload) || array_key_exists('rfid_code', $Payload)) {
            $Sensitive = true;
            if (preg_match('~/set(?:/|$)~', $Topic)) {
                if (!$this instanceof \Zigbee2MQTTDevice) {
                    return false;
                }
                $beforeCode = $canPublish;
                $canPublish = fn (): bool => ($beforeCode === null || $beforeCode())
                    && $this->ValidUserCodeCommand($Payload, $Topic, $userCodeRevision, $removeCode);
            }
        }
        // Die ursprüngliche Nutzlast prüfen, bevor das Transportfeld transaction ergänzt wird.
        if (preg_match('~/(?:set|get)(?:/|$)~', $Topic) && ($Payload !== [] || $DeviceResponseTopic === null)) {
            $previousCheck = $canPublish;
            $canPublish = fn (): bool => ($previousCheck === null || $previousCheck()) && $this->CheckCompatibilityRoute($Topic, $Payload);
        }
        $TransactionId = null;
        $Deadline = $Timeout > 0 ? microtime(true) + ($Timeout / 1000) : null;
        if ($Timeout) {
            $TransactionId = $this->ExecuteWithAvailableInstanceInterface(
                function () use (&$Payload, $Topic, $Deadline, $DeviceResponseTopic): int|string|false
                {
                    return $this->AddTransaction($Payload, $Topic, $Deadline, $DeviceResponseTopic);
                },
                null
            );
            if (!\is_int($TransactionId) && !\is_string($TransactionId)) {
                return false;
            }
        }

        $Sensitive = $Sensitive || isset($Payload['state']['code']) || isset($Payload['code'])
            || isset($Payload['options']['integration_code']) || isset($Payload['integration_code']);
        $DebugMethod = $Sensitive ? 'SendSensitiveData' : 'SendData';
        $this->SendDebug($DebugMethod . ':Topic', $Topic, 0);
        $this->SendLimitedDebug($DebugMethod . ':Payload', $Sensitive ? '[redacted]' : $Payload, 0);
        $this->SendDebug($DebugMethod . ':Timeout', (string) $Timeout, 0);
        $configuredTopic = $this->BuildConfiguredMQTTTopic(self::MQTT_BASE_TOPIC, $Topic);
        if ($configuredTopic !== null) {
            // MQTT topics are relative names. A leading slash creates a different
            // topic tree which Zigbee2MQTT does not subscribe to.
            $configuredTopic = ltrim($configuredTopic, '/');
            $this->SendDebug($DebugMethod . ':ConfiguredTopic', $configuredTopic, 0);
        }
        $publication = $configuredTopic === null ? false : $this->SendDataToParentSafely(
            $configuredTopic,
            $Payload,
            $trackPublication || $TransactionId !== null,
            $Deadline,
            $canPublish
        );
        if ($publication === false) {
            if ($TransactionId !== null) {
                $this->RemoveTransactionSafely($TransactionId, published: false);
            }
            return false;
        }

        if ($Timeout) {
            $brokerReason = null;
            $tracked = \is_array($publication);
            $silent = false;
            $Result = $this->WaitForTransactionEnd($TransactionId, $Timeout, $Deadline, $tracked ? $publication : null, $brokerReason, $silent);
            $Sensitive = $Sensitive || isset($Result['options']['integration_code']) || isset($Result['data']['options']['integration_code']);
            $this->SendLimitedDebug($DebugMethod . ' :Result', $Sensitive ? '[redacted]' : $Result, 0);
            if ($Result === false) {
                $this->ReportMqttRequestFailure($tracked ? $configuredTopic : $Topic, $tracked, $brokerReason);
                if ($DeviceResponseTopic !== null) {
                    // Nur die leere Probe darf einen stillen Timeout als Legacy-Hinweis auswerten.
                    return ['status' => $silent ? 'timeout' : 'unconfirmed', 'data' => []];
                }
                return false;
            }
            return $Result;
        }
        return $publication;
    }

    /**
     * Baut ein MQTT-Topic aus einer konfigurierten Property und einem optionalen Suffix.
     *
     * Während eines Modul-Updates kann Symcon die Instanzschnittstelle kurzzeitig
     * entladen. In diesem Fall wird kein unvollständiges Topic erzeugt.
     */
    private function BuildConfiguredMQTTTopic(string $Property, string $Suffix = ''): ?string
    {
        $configuredTopic = $this->ExecuteWithAvailableInstanceInterface(
            fn (): string => $Property === self::MQTT_BASE_TOPIC ? $this->MQTTBaseTopic() : $this->ReadPropertyString($Property),
            null
        );
        if (!\is_string($configuredTopic)) {
            return null;
        }
        if (trim($configuredTopic, '/') === '') {
            $this->RejectMQTTCommand($Property === self::MQTT_BASE_TOPIC
                ? 'Das MQTT-Basistopic fehlt.'
                : 'Das MQTT-Topic der Instanz fehlt.');
            return null;
        }
        if ($Property === self::MQTT_TOPIC && !$this->ValidateClassicCommandTarget($configuredTopic)) {
            return null;
        }

        $topicParts = [trim($configuredTopic, '/')];
        if (trim($Suffix, '/') !== '') {
            $topicParts[] = trim($Suffix, '/');
        }

        $relative = implode('/', $topicParts);
        if ($Property === self::MQTT_TOPIC) {
            preg_match('~^(.+?)/(?:get|set)(?:/|\z)~', $relative, $match);
            if (!$this->ValidateMQTTRoute($match[1] ?? $topicParts[0], $topicParts[0])) {
                return null;
            }
        }
        return '/' . $relative;
    }

    /**
     * Sendet Daten über das verbundene MQTT-Gateway.
     */
    private function SendDataToParentSafely(string $Topic, array $Payload, bool $trackPublication, ?float $deadline = null, ?\Closure $canPublish = null): array|bool
    {
        return $this->ExecuteWithAvailableInstanceInterface(
            function () use ($Topic, $Payload, $trackPublication, $deadline, $canPublish): array|bool
            {
                $gatewayID = $this->GetMqtt5GatewayID();
                [$qos, $expiry] = $this->ResolveMqttPublishSettings($gatewayID);
                // Während der ID-Vergabe oder der Gateway-Abfrage kann die Sitzung wechseln.
                if (($canPublish !== null && !$canPublish()) || ($deadline !== null && microtime(true) >= $deadline)) {
                    return false;
                }
                $track = $trackPublication && $qos !== 0
                    && \function_exists('MOSQ5_PublishTracked') && \function_exists('MOSQ5_GetPublishConfirmation');
                if ($track || $expiry !== 0) {
                    return $this->PublishMqtt5($gatewayID, $Topic, $Payload, $qos, $expiry, $track);
                }

                $this->SendDataToParent(self::BuildRequest($Topic, $Payload, $qos));
                return true;
            },
            false
        );
    }

    private function ResolveMqttPublishSettings(int $gatewayID): array
    {
        if ($gatewayID === 0) {
            return [0, 0];
        }
        if (IPS_GetInstance($this->InstanceID)['ModuleInfo']['ModuleID'] === self::GUID_MODULE_BRIDGE) {
            $qos = $this->ReadPropertyInteger(self::MQTT_PUBLISH_QOS);
            $expiry = $this->ReadPropertyInteger(self::MQTT_PUBLISH_EXPIRY);
        } else {
            $bridgeID = $this->FindMatchingBridgeInstanceID();
            if ($bridgeID === false) {
                return [0, 0];
            }
            $qos = IPS_GetProperty($bridgeID, self::MQTT_PUBLISH_QOS);
            $expiry = IPS_GetProperty($bridgeID, self::MQTT_PUBLISH_EXPIRY);
        }
        return [\in_array($qos, [1, 2], true) ? $qos : 0, $expiry];
    }

    private function PublishMqtt5(int $gatewayID, string $topic, array $payload, int $qos, int $expiry, bool $track): array|bool
    {
        if ($expiry < 0 || $expiry > self::MQTT_MESSAGE_EXPIRY_MAX || (!$track && !\function_exists('MOSQ5_Publish'))
            || $gatewayID !== $this->GetMqtt5GatewayID()) {
            $this->SendDebug(__FUNCTION__, 'Invalid MQTT message expiry or MQTT 5 publisher unavailable.', 0);
            return false;
        }

        try {
            // The native MQTT data flow carries neither properties nor a publication reference.
            $properties = $expiry === 0 ? '{}' : json_encode(['MessageExpiryInterval' => $expiry], JSON_THROW_ON_ERROR);
            $message = json_encode($payload, JSON_THROW_ON_ERROR);
            if ($track) {
                return [$gatewayID, \MOSQ5_PublishTracked($gatewayID, $topic, $message, $qos, false, $properties)];
            }
            \MOSQ5_Publish($gatewayID, $topic, $message, $qos, false, $properties);
            return true;
        } catch (\Exception) {
            $this->SendDebug(__FUNCTION__, 'Unable to publish the MQTT 5 command.', 0);
            return false;
        }
    }

    private function ReportMqttRequestFailure(string $topic, bool $tracked, ?int $reason): void
    {
        $message = match (true) {
            !$tracked         => 'Zigbee2MQTT did not response on Topic %s',
            $reason === null  => 'No MQTT broker confirmation or Zigbee2MQTT response for %s.',
            $reason >= 0x80   => 'The MQTT broker rejected the command on %s (0x%02X).',
            $reason === 0x10  => 'The MQTT broker found no matching subscribers for %s (0x%02X).',
            default           => 'The MQTT broker accepted the command on %s (0x%02X), but Zigbee2MQTT did not respond.'
        };
        trigger_error(sprintf($this->Translate($message), $topic, $reason), $tracked ? E_USER_WARNING : E_USER_NOTICE);
    }

    /**
     * Entfernt eine abgebrochene Transaktion ohne Warnung während eines Modul-Updates.
     */
    private function RemoveTransactionSafely(int|string $TransactionId, bool $published = true): void
    {
        $this->ExecuteWithAvailableInstanceInterface(
            function () use ($TransactionId, $published): bool
            {
                $this->RemoveTransaction($TransactionId, $published);
                return true;
            },
            false
        );
    }

    /**
     * Führt eine Instanzoperation aus und fängt ausschließlich das kurze
     * InstanceInterface-Fenster während eines Symcon-Modul-Updates ab.
     */
    private function ExecuteWithAvailableInstanceInterface(\Closure $Operation, mixed $Fallback): mixed
    {
        return ModuleUpdateGuard::Execute($Operation, $Fallback);
    }

    /**
     * WaitForTransactionEnd
     *
     * Liefert die Antwort aus dem Buffer Multi_TransactionData.
     *
     * @param  int|string $TransactionId
     * @param  int $Timeout
     * @return array|false Enthält die Antwort, oder false beim erreichen des Timeout oder im Fehlerfall.
     */
    private function WaitForTransactionEnd(int|string $TransactionId, int $Timeout, ?float $Deadline = null, ?array $publication = null, ?int &$brokerReason = null, bool &$silent = false): array|false
    {
        $Deadline ??= microtime(true) + ($Timeout / 1000);
        $Sleep = max(10, min(250, intdiv($Timeout, 100)));
        $this->SendDebug(__FUNCTION__ . ':Start', sprintf('Transaction %s, Timeout %d ms, Sleep %d ms', $TransactionId, $Timeout, $Sleep), 0);
        // Auch bei verzögerter Rückkehr vom Publisher eine fristgerechte Antwort abholen.
        while (true) {
            $poll = $this->ExecuteWithTransactionLock(function () use ($TransactionId, $Deadline): array
            {
                $data = $this->ReadTransactionData($TransactionId);
                if (!array_key_exists($TransactionId, $data)) {
                    return ['state' => 'missing'];
                }
                $transaction = $data[$TransactionId];
                if (!\is_array($transaction)) {
                    return ['state' => 'invalid'];
                }
                if (!$this->HasTransactionResult($transaction)) {
                    return [
                        'state'        => microtime(true) >= $Deadline ? 'expired' : 'pending',
                        'invalidReply' => $transaction['__meta']['invalidReply'] ?? false
                    ];
                }
                $result = $this->GetTransactionResult($transaction);
                unset($data[$TransactionId]);
                $this->WriteTransactionData($data);
                return ['state' => 'complete', 'result' => $result];
            });
            if ($poll === false || $poll['state'] === 'pending' || $poll['state'] === 'expired') {
                if ($publication !== null && $brokerReason === null) {
                    $brokerReason = $this->ReadMqttPublishReason($publication);
                    if ($brokerReason !== null && $brokerReason >= 0x80) {
                        $this->RemoveTransactionSafely($TransactionId);
                        return false;
                    }
                }
                if (($poll === false && microtime(true) >= $Deadline) || ($poll !== false && $poll['state'] === 'expired')) {
                    $silent = $poll !== false && !$poll['invalidReply'] && ($brokerReason === null || $brokerReason === 0);
                    break;
                }
                $remaining = (int) ceil(($Deadline - microtime(true)) * 1000);
                if ($remaining > 0) {
                    IPS_Sleep(min($Sleep, $remaining));
                }
                continue;
            }
            if ($poll['state'] !== 'complete') {
                $this->RemoveTransactionSafely($TransactionId);
                $this->SendDebug(__FUNCTION__ . ':Abort', sprintf('Transaction %s: %s', $TransactionId, $poll['state']), 0);
                return false;
            }
            $result = $poll['result'];
            unset($result['transaction']);
            $this->SendDebug(__FUNCTION__ . ':Done', sprintf('Transaction %s finished', $TransactionId), 0);
            return $result;
        }
        // If the lock remains busy, expiry reclaims the entry on the next locked access.
        $this->RemoveTransactionSafely($TransactionId);
        $this->SendDebug(__FUNCTION__ . ':Timeout', sprintf('Transaction %s timed out after %d ms', $TransactionId, $Timeout), 0);
        return false;
    }

    /**
     * Vergibt IDs monoton und ohne Wiederverwendung, auch nach Timeout oder Neustart.
     * Der Aufrufer serialisiert die Vergabe pro Instanz. Der persistente Zaehler
     * wird vor dem Pufferzugriff fortgeschrieben, damit auch Schreibfehler keine ID freigeben.
     */
    private function FindAvailableTransactionId(array $TransactionData, bool $connected): int|string
    {
        $LastId = $this->ReadAttributeInteger(self::ATTRIBUTE_TRANSACTION_ID_HIGH_WATER_MARK);
        $decimal = $this->ReadAttributeString(self::ATTRIBUTE_TRANSACTION_ID_DECIMAL);
        if ($decimal !== '') {
            $LastId = max($LastId, $this->NormalizeTransactionId($decimal)
                ?? throw new \RuntimeException($this->Translate('No transaction IDs available'), E_USER_NOTICE));
        }
        foreach (array_keys($TransactionData) as $Id) {
            $NormalizedId = $this->NormalizeTransactionId($Id);
            if ($NormalizedId !== null) {
                $LastId = max($LastId, $NormalizedId);
            }
        }
        if ($LastId >= self::TRANSACTION_ID_MAX) {
            throw new \RuntimeException($this->Translate('No transaction IDs available'), E_USER_NOTICE);
        }

        // The clock seed also separates new installations from the former 1..10000 IDs.
        // Persisted state takes precedence if the clock moves backwards or requests coincide.
        // All integers through 2^53 - 1 are exact in a double. On 32-bit PHP neither
        // an integer cast nor the % operator can represent the microsecond counter.
        $Candidate = max(self::TRANSACTION_ID_MIN, floor(microtime(true) * 1000000), $LastId + 1);
        if ($connected) {
            $range = self::TRANSACTION_INSTANCE_RANGE;
            $Candidate += ($range + $this->InstanceID - (int) fmod($Candidate, $range)) % $range;
        }
        if ($Candidate > self::TRANSACTION_ID_MAX) {
            throw new \RuntimeException($this->Translate('No transaction IDs available'), E_USER_NOTICE);
        }
        // Keep native integers on 64-bit. Wider IDs travel as decimal strings on
        // 32-bit so JSON, array keys and the persisted counter use the same digits.
        $Candidate = $Candidate > PHP_INT_MAX ? sprintf('%.0F', $Candidate) : (int) $Candidate;
        $saved = \is_string($Candidate)
            ? $this->WriteAttributeString(self::ATTRIBUTE_TRANSACTION_ID_DECIMAL, $Candidate)
            : $this->WriteAttributeInteger(self::ATTRIBUTE_TRANSACTION_ID_HIGH_WATER_MARK, $Candidate);
        if (!$saved) {
            throw new \RuntimeException($this->Translate('No transaction IDs available'), E_USER_NOTICE);
        }
        return $Candidate;
    }

    /**
     * Akzeptiert ausschliesslich numerische Transaktions-IDs aus dem gueltigen Bereich.
     */
    private function NormalizeTransactionId(mixed $TransactionId): int|string|null
    {
        if (\is_string($TransactionId)) {
            if (!ctype_digit($TransactionId) || $TransactionId[0] === '0' || $TransactionId > self::TRANSACTION_ID_MAX) {
                return null;
            }
            return $TransactionId > PHP_INT_MAX ? $TransactionId : (int) $TransactionId;
        }
        if (!\is_int($TransactionId) || $TransactionId < self::TRANSACTION_ID_MIN || $TransactionId > self::TRANSACTION_ID_MAX) {
            return null;
        }
        return $TransactionId;
    }

    /**
     * AddTransaction
     *
     * Generiert eine TransactionId, fuegt diese dem Payload hinzu und erzeugt einen Eintrag im Transaktionsbuffer.
     *
     * @param  array $Payload MQTT Payload als Referenz
     * @param  string $Topic Request-Topic zur Zuordnung von Antworten ohne TransactionId
     * @return int|string|false Erzeugte TransactionId oder false bei belegtem Lock
     */
    private function AddTransaction(array &$Payload, string $Topic, ?float $Deadline = null, ?string $DeviceResponseTopic = null): int|string|false
    {
        return $this->ExecuteWithTransactionLock(
            function () use (&$Payload, $Topic, $Deadline, $DeviceResponseTopic): int|string
            {
                $TransactionData = $this->ReadTransactionData();
                $scope = $this->TransactionScope($DeviceResponseTopic !== null);
                $TransactionId = $this->FindAvailableTransactionId($TransactionData, ($scope[0] ?? 0) > 0);
                $responseTopic = $DeviceResponseTopic ?? self::GetResponseTopicForRequest($Topic);
                $TransactionData[$TransactionId] = [
                    '__meta'   => [
                        'expiresAt'     => $Deadline ?? microtime(true) + 5.0,
                        'requestTopic'  => self::NormalizeTransactionTopic($Topic),
                        'responseTopic' => $responseTopic,
                        'scope'         => $scope,
                        'requiresId'    => $DeviceResponseTopic !== null || $this->RequiresTransactionId($scope, $responseTopic),
                        'deviceRequest' => $DeviceResponseTopic !== null
                    ],
                    '__result' => null
                ];
                $this->WriteTransactionData($TransactionData);
                $Payload['transaction'] = $TransactionId;
                return $TransactionId;
            }
        );
    }

    /**
     * UpdateTransaction
     *
     * Aktualisiert einen Eintrag im Transaktionsbuffer.
     *
     * @param  array $Data Payload welches im Buffer abgelegt werden soll.
     * @return bool true, wenn eine offene Transaktion gefunden wurde.
     */
    private function UpdateTransaction(array $Data, ?string $ResponseTopic = null, bool $device = false): bool
    {
        $TransactionId = $this->NormalizeTransactionId($Data['transaction'] ?? null);
        if ($TransactionId === null) {
            $this->SendDebug(__FUNCTION__, 'Ignored response with invalid transaction id', 0);
            return false;
        }

        $Updated = $this->ExecuteWithTransactionLock(
            function () use ($Data, $TransactionId, $ResponseTopic, $device): bool
            {
                $TransactionData = $this->ReadTransactionData();
                if (!array_key_exists($TransactionId, $TransactionData)) {
                    return false;
                }

                $Transaction = $TransactionData[$TransactionId];
                if (!\is_array($Transaction)) {
                    return false;
                }
                $meta = $Transaction['__meta'] ?? [];
                if ($this->HasTransactionResult($Transaction) || ($meta['deviceRequest'] ?? false) !== $device
                    || (isset($meta['scope']) && $meta['scope'] !== $this->TransactionScope($device))
                    || ($ResponseTopic !== null && isset($meta['responseTopic']) && $meta['responseTopic'] !== $ResponseTopic)) {
                    return false;
                }
                if (($device || ($ResponseTopic !== null && str_starts_with($ResponseTopic, '/bridge/response/')))
                    && !self::IsValidCommandResponse($Data, $device)) {
                    // Eine fehlerhafte Probe ist kein Beleg für ein älteres Gerät.
                    if ($device) {
                        $TransactionData[$TransactionId]['__meta']['invalidReply'] = true;
                        $this->WriteTransactionData($TransactionData);
                    }
                    return false;
                }

                $TransactionData[$TransactionId] = $this->SetTransactionResult($Transaction, $Data);
                $this->WriteTransactionData($TransactionData);
                return true;
            }
        );
        if ($Updated) {
            return true;
        }

        $this->SendDebug(
            __FUNCTION__,
            \sprintf('No pending transaction for id %s', $TransactionId),
            0
        );
        return false;
    }

    /**
     * Aktualisiert eine offene Transaktion ueber das Response-Topic.
     *
     * Einige Zigbee2MQTT-Antworten, z.B. Backup-Downloads, enthalten keine
     * TransactionId. In diesem Fall wird die Antwort ueber das erwartete
     * bridge/response-Topic der offenen Anfrage zugeordnet.
     *
     * @param string $ResponseTopic MQTT-Response-Topic relativ zum Base Topic.
     * @param array  $Data         Payload welches im Buffer abgelegt werden soll.
     *
     * @return bool true, wenn eine offene Transaktion gefunden wurde.
     */
    private function UpdateTransactionByResponseTopic(string $ResponseTopic, array $Data): bool
    {
        // An explicit ID must never be replaced by the topic fallback.
        if (array_key_exists('transaction', $Data)) {
            return false;
        }
        if (str_starts_with($ResponseTopic, '/bridge/response/') && !self::IsValidCommandResponse($Data, false)) {
            return false;
        }
        return $this->ExecuteWithTransactionLock(
            function () use ($ResponseTopic, $Data): bool
            {
                $TransactionData = $this->ReadTransactionData();
                $Matches = [];
                $scope = $this->TransactionScope();
                // Die ältere Anfrage kann erst nach dem Start dieser Anfrage abgelaufen sein.
                if ($this->RequiresTransactionId($scope, $ResponseTopic)) {
                    return false;
                }
                foreach ($TransactionData as $TransactionId => $Transaction) {
                    if (!\is_array($Transaction) || ($Transaction['__result'] ?? null) !== null) {
                        continue;
                    }
                    $Meta = $Transaction['__meta'] ?? null;
                    $NormalizedId = $this->NormalizeTransactionId($TransactionId);
                    if (\is_array($Meta) && empty($Meta['deviceRequest']) && ($Meta['responseTopic'] ?? '') === $ResponseTopic && $NormalizedId !== null) {
                        if (!empty($Meta['requiresId']) || (isset($Meta['scope']) && $Meta['scope'] !== $scope)) {
                            return false;
                        }
                        $Matches[] = $NormalizedId;
                    }
                }
                if (\count($Matches) !== 1) {
                    return false;
                }
                $TransactionId = $Matches[0];
                $Data['transaction'] = $TransactionId;
                $TransactionData[$TransactionId] = $this->SetTransactionResult($TransactionData[$TransactionId], $Data);
                $this->WriteTransactionData($TransactionData);
                return true;
            }
        );
    }

    /**
     * Speichert das Ergebnis, ohne die Metadaten der Transaktion zu verlieren.
     */
    private function SetTransactionResult(array $Transaction, array $Data): array
    {
        $Meta = $Transaction['__meta'] ?? [];
        if (\is_array($Meta)) {
            $Data = $this->PrepareTransactionResult($Meta, $Data);
        }

        if (array_key_exists('__meta', $Transaction)) {
            $Transaction['__result'] = $Data;
            return $Transaction;
        }

        return $Data;
    }

    /**
     * Hält grosse Spezialantworten aus dem Transaction-Buffer heraus.
     */
    private function PrepareTransactionResult(array $Meta, array $Data): array
    {
        if (($Meta['responseTopic'] ?? '') !== '/bridge/response/backup') {
            return $Data;
        }

        $Zip = $Data['data']['zip'] ?? null;
        if (!\is_string($Zip) || $Zip === '') {
            return $Data;
        }

        $Data['data']['zip_file'] = $this->WriteTransactionDataFile('backup', $Zip);
        unset($Data['data']['zip']);
        return $Data;
    }

    /**
     * Schreibt grosse Transaktionsdaten in eine temporaere Datei.
     */
    private function WriteTransactionDataFile(string $Prefix, string $Data): string
    {
        $Directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'IPSZigbee2MQTT';
        if (is_link($Directory) || (!is_dir($Directory) && !@mkdir($Directory, 0700, true) && !is_dir($Directory))) {
            return '';
        }

        $Filename = @tempnam($Directory, $Prefix . '-');
        if ($Filename === false) {
            return '';
        }
        if (dirname($Filename) !== realpath($Directory) || @file_put_contents($Filename, $Data, LOCK_EX) !== \strlen($Data)) {
            @unlink($Filename);
            return '';
        }
        return $Filename;
    }

    /**
     * Prueft, ob eine Transaktion bereits ein Ergebnis enthaelt.
     */
    private function HasTransactionResult(array $Transaction): bool
    {
        if (array_key_exists('__result', $Transaction)) {
            return \is_array($Transaction['__result']);
        }

        return \count($Transaction) > 0;
    }

    /**
     * Liefert das gespeicherte Ergebnis einer Transaktion.
     */
    private function GetTransactionResult(array $Transaction): array
    {
        if (isset($Transaction['__result']) && \is_array($Transaction['__result'])) {
            return $Transaction['__result'];
        }

        return $Transaction;
    }

    /**
     * Ermittelt das erwartete Response-Topic fuer ein Request-Topic.
     */
    private static function GetResponseTopicForRequest(string $Topic): string
    {
        $Topic = self::NormalizeTransactionTopic($Topic);
        // Der Friendly Name kann selbst ein weiteres /request/ enthalten.
        return preg_replace('~/request/~', '/response/', $Topic, 1);
    }

    /**
     * Normalisiert MQTT-Topics fuer robuste Vergleiche.
     */
    private static function NormalizeTransactionTopic(string $Topic): string
    {
        return '/' . trim($Topic, '/');
    }

    /**
     * RemoveTransaction
     *
     * Entfernt den Eintrag der TransactionId aus dem Transaktionsbuffer.
     *
     * @param  int|string $TransactionId
     * @return void
     */
    private function RemoveTransaction(int|string $TransactionId, bool $published = true): void
    {
        $this->ExecuteWithTransactionLock(function () use ($TransactionId, $published): void
        {
            // Ohne Übergabe an MQTT ist keine verspätete Antwort zu erwarten.
            $TransactionData = $this->ReadTransactionData($published ? null : $TransactionId);
            unset($TransactionData[$TransactionId]);
            $this->WriteTransactionData($TransactionData);
        });
    }

    /**
     * Liest die Transaktionsdaten aus dem chunked Buffer.
     *
     * Der alte TransactionData-Buffer bleibt als Fallback erhalten, damit ein
     * laufender Update-Zyklus keine offenen Antworten verliert. Neue Daten
     * werden immer in Multi_TransactionData geschrieben, weil grosse Antworten
     * von Zigbee2MQTT sonst die Symcon-Buffergrenze ueberschreiten koennen.
     */
    private function ReadTransactionData(int|string|null $skipExpiryFor = null): array
    {
        $data = $this->Multi_TransactionData;
        if (!\is_array($data) || $data === []) {
            $legacy = $this->TransactionData;
            $data = \is_array($legacy) ? $legacy : [];
        }
        $now = microtime(true);
        $changed = false;
        foreach ($data as $id => $transaction) {
            if ($id === $skipExpiryFor) {
                continue;
            }
            $expiry = \is_array($transaction) ? ($transaction['__meta']['expiresAt'] ?? null) : null;
            // Ein anderer Aufruf darf ein rechtzeitig gespeichertes Ergebnis nicht
            // sofort verwerfen. Verwaiste Ergebnisse bleiben nur kurz im Puffer.
            if ((\is_float($expiry) || \is_int($expiry)) && $expiry <= $now
                && (!$this->HasTransactionResult($transaction) || $expiry + self::LATE_RESPONSE_SECONDS <= $now)) {
                if (!$this->HasTransactionResult($transaction)) {
                    $this->RememberExpiredTopic($transaction['__meta'], $now);
                }
                unset($data[$id]);
                $changed = true;
            }
        }
        if ($changed) {
            $this->WriteTransactionData($data);
        }
        return $data;
    }

    /** Gerätebefehle prüfen ihre vollständige Sitzung bereits in DeviceTransactions. */
    private function TransactionScope(bool $device = false): array
    {
        if (!isset($this->InstanceID) || !IPS_InstanceExists($this->InstanceID)) {
            return [];
        }
        $gateway = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $base = $this->MQTTBaseTopic();
        if ($device || $gateway <= 0) {
            return [$gateway, $base];
        }
        if ($this instanceof \Zigbee2MQTTBridge) {
            return [$gateway, $base, $this->ReadCommandSession($gateway, $base)['id']];
        }

        $bridge = $this->FindMatchingBridgeInstanceID();
        $session = null;
        if ($bridge !== false) {
            try {
                $session = \Z2M_GetMQTTCommandSession($bridge, $gateway, $base)['id'] ?? null;
            } catch (\Throwable $error) {
                $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
            }
        }
        $local = $this instanceof \Zigbee2MQTTDevice || $this instanceof \Zigbee2MQTTGroup ? $this->ReportScope() : [];
        return [$gateway, $base, $bridge, $session, $local];
    }

    /** Unter dem Transaktionslock nur unmittelbare Folgeanfragen auf demselben Antworttopic schützen. */
    private function RememberExpiredTopic(array $meta, float $now): void
    {
        if (!empty($meta['deviceRequest']) || empty($meta['scope']) || empty($meta['responseTopic'])) {
            return;
        }
        $until = $meta['expiresAt'] + self::LATE_RESPONSE_SECONDS;
        if ($until <= $now) {
            return;
        }
        $recent = json_decode($this->GetBuffer(self::LEGACY_RESPONSE_BUFFER), true);
        $recent = \is_array($recent) ? array_filter($recent, static fn ($expiry): bool => $expiry > $now) : [];
        // Antworten ohne ID bleiben auch über einen kurzen Verbindungsabbruch hinweg mehrdeutig.
        $key = hash('sha256', serialize([array_slice($meta['scope'], 0, 2), $meta['responseTopic']]));
        $recent[$key] = max($until, $recent[$key] ?? 0);
        $this->SetBuffer(self::LEGACY_RESPONSE_BUFFER, json_encode($recent, JSON_THROW_ON_ERROR));
    }

    private function RequiresTransactionId(array $scope, string $topic): bool
    {
        if ($scope === []) {
            return false;
        }
        $recent = json_decode($this->GetBuffer(self::LEGACY_RESPONSE_BUFFER), true);
        $key = hash('sha256', serialize([array_slice($scope, 0, 2), $topic]));
        return ($recent[$key] ?? 0) > microtime(true);
    }

    /**
     * Schreibt Transaktionsdaten in den chunked Buffer und leert den Legacy-Buffer.
     */
    private function WriteTransactionData(array $TransactionData): void
    {
        $this->Multi_TransactionData = $TransactionData;
        $this->TransactionData = [];
    }

    /**
     * BuildRequest
     *
     * Erzeugt ein JSON-String für den Datenaustausch mit einem MQTT-Splitter
     *
     * @param  string $Topic MQTT Topic
     * @param  array $Payload MQTT Payload welches als JSON kodierter Payload gesetzt wird.
     * @param  int   $QoS     QoS-Stufe fuer die ausgehende Nachricht
     * @return string JSON-String des Datenaustausch
     */
    private static function BuildRequest(string $Topic, array $Payload, int $QoS): string
    {
        return json_encode(
            [
                'DataID'           => self::GUID_MQTT_SEND,
                'PacketType'       => 3,
                'QualityOfService' => $QoS,
                'Retain'           => false,
                'Topic'            => $Topic,
                'Payload'          => bin2hex(json_encode($Payload))
            ],
            JSON_UNESCAPED_SLASHES
        );
    }
}

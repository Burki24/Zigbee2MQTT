<?php

declare(strict_types=1);

/**
 * Grundlegende Konfigurations- und Wartungsbefehle der Zigbee2MQTT-Bridge.
 */
trait BridgeConfigurationCommandHelper
{
    private const ATTRIBUTE_REPORTED_MQTT_PROTOCOL = 'ReportedMqttProtocol';
    private const COMMAND_SESSION = 'MQTTCommandSession';
    private const STABLE_RELEASE_URL = 'https://api.github.com/repos/Koenkk/zigbee2mqtt/releases/latest';
    private const STABLE_VERSION_PATTERN = '/^v?([0-9]{1,9}\.[0-9]{1,9}\.[0-9]{1,9})\z/';

    public function UICheckZigbee2MQTTStableRelease(): string
    {
        $metadata = $this->ReadZigbee2MQTTReleaseMetadata();
        $release = $metadata === false ? null : json_decode($metadata, true);
        $tag = $release['tag_name'] ?? null;
        if (($release['draft'] ?? null) !== false || ($release['prerelease'] ?? null) !== false
            || !\is_string($tag) || preg_match(self::STABLE_VERSION_PATTERN, $tag, $latest) !== 1) {
            return $this->Translate('The latest stable Zigbee2MQTT release could not be retrieved.');
        }

        $reported = trim((string) $this->GetValue('version'));
        if (preg_match(self::STABLE_VERSION_PATTERN, $reported, $installed) === 1) {
            $comparison = version_compare($installed[1], $latest[1]);
            if ($comparison < 0) {
                return sprintf($this->Translate('Zigbee2MQTT %s is available. The Bridge last reported %s.'), $latest[1], $reported);
            }
            if ($comparison === 0) {
                return sprintf($this->Translate('The Bridge last reported Zigbee2MQTT %s, the latest stable release.'), $reported);
            }
        }
        if (preg_match('/^[A-Za-z0-9._+~-]{1,80}$/D', $reported) !== 1) {
            return sprintf($this->Translate('Latest stable release is Zigbee2MQTT %s. An installed version has not yet been reported.'), $latest[1]);
        }
        return sprintf($this->Translate('Latest stable release is Zigbee2MQTT %s. The Bridge last reported %s.'), $latest[1], $reported);
    }

    /**
     * Installiert die zur erkannten Zigbee-Herdsman-Version passende Symcon-Erweiterung.
     *
     * @return bool `true`, wenn die Erweiterung gespeichert wurde.
     */
    public function InstallSymconExtension(): bool
    {
        if ($this->installedZhVersion == 0) {
            $this->LogMessage($this->Translate('Cannot determine ZH Version. No Extension installed.'), KL_WARNING);
            return false;
        }
        if (!isset(self::EXTENSION_ZH_VERSION[(int) $this->installedZhVersion])) {
            return false;
        }

        $ExtensionPath = dirname(__DIR__, 2) . '/libs/' . self::EXTENSION_ZH_VERSION[(int) $this->installedZhVersion];
        $ExtensionCode = @file_get_contents($ExtensionPath);
        if ($ExtensionCode === false) {
            $this->LogMessage(sprintf($this->Translate('Cannot read Symcon extension file: %s. No extension installed.'), $ExtensionPath), KL_ERROR);
            return false;
        }

        $ExtensionFilename = $this->ExtensionFilename == '' ? 'IPSymconExtension.js' : $this->ExtensionFilename;
        $Topic = '/bridge/request/extension/save';
        $Payload = ['name'=>$ExtensionFilename, 'code'=>$ExtensionCode];
        return $this->SendCheckedBridgeRequest($Topic, $Payload) !== false;
    }

    /**
     * Fragt die aktuelle Zigbee2MQTT-Konfiguration ab.
     *
     * @param int $Timeout Maximale Wartezeit auf die Bridge-Antwort in Millisekunden.
     *
     * @return bool `true`, wenn Zigbee2MQTT innerhalb des Timeouts geantwortet hat.
     */
    public function RequestOptions(int $Timeout = self::TIMEOUT_ZIGBEE_OPTIONS_REQUEST): bool
    {
        $Topic = '/bridge/request/options';
        $Payload = [
            'options'=> []
        ];
        return $this->SendQuietCheckedBridgeRequest($Topic, $Payload, $Timeout) !== false;
    }

    /**
     * Aktiviert die Ausgabe von `last_seen` als Unix-Zeitstempel.
     */
    public function SetLastSeen(): bool
    {
        $Topic = '/bridge/request/options';
        $Payload = [
            'options'=> [
                'advanced'=> [
                    'last_seen'=> 'epoch'
                ]
            ]
        ];
        return $this->SendCheckedBridgeRequest($Topic, $Payload) !== false;
    }

    /**
     * Setzt die dauerhafte `permit_join`-Option in der Zigbee2MQTT-Konfiguration.
     *
     * @param bool $PermitJoin Neuer Zustand der Konfigurationsoption.
     */
    public function SetPermitJoinOption(bool $PermitJoin): bool
    {
        $Topic = '/bridge/request/options';
        $Payload = ['options'=> ['permit_join' => $PermitJoin]];
        return $this->SendCheckedBridgeRequest($Topic, $Payload) !== false;
    }

    /**
     * Öffnet oder schließt das globale Anlernfenster mit der maximalen Laufzeit.
     *
     * @param bool $PermitJoin `true` zum Öffnen, `false` zum Schließen.
     */
    public function SetPermitJoin(bool $PermitJoin): bool
    {
        return $this->SetPermitJoinTarget($PermitJoin ? self::MAX_PERMIT_JOIN_DURATION : 0);
    }

    /**
     * Setzt Dauer und optionales Ziel des Zigbee2MQTT-Anlernfensters.
     *
     * Die von der Bridge bestätigten Werte werden in den lokalen Pairing-Zustand übernommen.
     *
     * @param int    $Duration Dauer in Sekunden; Werte werden auf den zulässigen Bereich begrenzt.
     * @param string $Device   Optionaler Friendly Name oder die IEEE-Adresse des Coordinators/Routers.
     */
    public function SetPermitJoinTarget(int $Duration, string $Device = ''): bool
    {
        $Duration = max(0, min(self::MAX_PERMIT_JOIN_DURATION, $Duration));
        $Device = trim($Device);
        $Payload = ['time' => $Duration];
        if ($Duration > 0 && $Device !== '') {
            $Payload['device'] = $Device;
        }

        $Data = $this->SendCheckedBridgeRequest('/bridge/request/permit_join', $Payload);
        if ($Data === false) {
            return false;
        }

        $Duration = max(0, min(self::MAX_PERMIT_JOIN_DURATION, (int) ($Data['time'] ?? $Duration)));
        $Target = $Duration > 0 ? trim((string) ($Data['device'] ?? $Device)) : '';
        $this->ApplyPermitJoinState($Duration > 0, $Duration > 0 ? time() + $Duration : 0, $Target);
        return true;
    }

    /**
     * Ersetzt die Zigbee2MQTT-Blockliste durch die übergebene JSON-Liste.
     */
    public function SetBlocklist(string $DevicesJSON): bool
    {
        return $this->SetNetworkSecurityList('blocklist', $DevicesJSON);
    }

    /**
     * Ersetzt die Zigbee2MQTT-Passliste durch die übergebene JSON-Liste.
     */
    public function SetPasslist(string $DevicesJSON): bool
    {
        return $this->SetNetworkSecurityList('passlist', $DevicesJSON);
    }

    /**
     * Ändert den Log-Level der Zigbee2MQTT-Bridge.
     */
    public function SetLogLevel(string $LogLevel): bool
    {
        $Topic = '/bridge/request/options';
        $Payload = ['options' =>['advanced' => ['log_level'=> $LogLevel]]];
        return $this->SendCheckedBridgeRequest($Topic, $Payload) !== false;
    }

    /**
     * Fordert einen Neustart von Zigbee2MQTT an.
     */
    public function Restart(): bool
    {
        $Topic = '/bridge/request/restart';
        return $this->SendCheckedBridgeRequest($Topic) !== false;
    }

    /**
     * Startet ein erneutes Interview des angegebenen Geräts.
     *
     * @param string $DeviceName Friendly Name oder IEEE-Adresse des Geräts.
     */
    public function InterviewDevice(string $DeviceName): bool
    {
        return $this->SendQuietCheckedBridgeRequest(
            '/bridge/request/device/interview',
            ['id' => $DeviceName],
            self::TIMEOUT_ZIGBEE_DEVICE_MAINTENANCE_REQUEST
        ) !== false;
    }

    /**
     * Startet die erneute Zigbee2MQTT-Konfiguration des angegebenen Geräts.
     *
     * @param string $DeviceName Friendly Name oder IEEE-Adresse des Geräts.
     */
    public function ConfigureDevice(string $DeviceName): bool
    {
        return $this->SendQuietCheckedBridgeRequest(
            '/bridge/request/device/configure',
            ['id' => $DeviceName],
            self::TIMEOUT_ZIGBEE_DEVICE_MAINTENANCE_REQUEST
        ) !== false;
    }

    /**
     * Liefert die zuletzt gemeldete MQTT-Protokollstufe fuer die aktuelle Installation, sonst 0.
     */
    public function GetReportedMQTTProtocol(): int
    {
        $gateway = $this->GetBridgeMqttGatewayID();
        $reported = $this->ReadAttributeArray(self::ATTRIBUTE_REPORTED_MQTT_PROTOCOL);
        $version = $reported['version'] ?? null;
        return $gateway > 0 && ($reported['gateway'] ?? null) === $gateway
            && ($reported['baseTopic'] ?? null) === $this->MQTTBaseTopic()
            && \in_array($version, [3, 4, 5], true) ? $version : 0;
    }

    /** Only an online stable release through 2.14.4 can safely address a legacy name ending in /request. */
    public function UsesLegacyCommandTopics(int $GatewayID, string $BaseTopic): bool
    {
        return $this->GetMQTTCommandSession($GatewayID, $BaseTopic)['legacy'] ?? false;
    }

    /** Flüchtiger Sitzungsnachweis für Geräteanfragen. Keine Freigabe aus gespeicherten Anzeigewerten. */
    public function GetMQTTCommandSession(int $GatewayID, string $BaseTopic): array
    {
        $BaseTopic = trim($BaseTopic, '/');
        if ($GatewayID <= 0 || $this->GetBridgeMqttGatewayID() !== $GatewayID || $BaseTopic === ''
            || $this->MQTTBaseTopic() !== $BaseTopic || !$this->HasActiveParent()) {
            return [];
        }
        $session = $this->ReadCommandSession($GatewayID, $BaseTopic);
        $legacy = $session['state'] === 'online' && preg_match(self::STABLE_VERSION_PATTERN, $session['version'], $match)
            && version_compare($match[1], '2.14.4', '<=');
        return ['id' => $session['id'], 'offline' => $session['state'] === 'offline', 'legacy' => $legacy];
    }

    protected function ReadZigbee2MQTTReleaseMetadata(): string|false
    {
        $context = stream_context_create([
            'http' => [
                'user_agent'     => 'Symcon-Zigbee2MQTT',
                'header'         => 'Accept: application/vnd.github+json',
                'timeout'        => 5,
                'follow_location'=> 0
            ]
        ]);
        return @file_get_contents(self::STABLE_RELEASE_URL, false, $context, 0, 1048576);
    }
    /** Reads the bundled version afresh; never installs an extension. */
    private function RefreshExtensionVersionStatus(): bool
    {
        $this->actualExtensionVersion = 0;
        $herdsman = (string) $this->GetValue('zigbee_herdsman');
        $this->installedZhVersion = $herdsman;
        $filename = self::EXTENSION_ZH_VERSION[(int) $herdsman] ?? null;
        if ($filename !== null) {
            $code = @file_get_contents(dirname(__DIR__, 2) . '/libs/' . $filename);
            if ($code !== false && preg_match('/Version: ([0-9]+\.[0-9]+)/', $code, $matches)) {
                $this->actualExtensionVersion = (float) $matches[1];
            }
        }
        $installed = (string) $this->GetValue('extension_version');
        $current = $this->GetValue('extension_loaded')
            && $this->actualExtensionVersion > 0
            && is_numeric(trim($installed))
            && (float) $installed >= $this->actualExtensionVersion;
        $this->SetValue('extension_is_current', $current);
        $this->TryUpdateFormField('InstallExtension', 'enabled', !$current);
        $this->TryUpdateFormField('InstallExtension', 'caption', $this->Translate($current ? 'Symcon-Extension is up-to-date' : 'Install or upgrade Symcon-Extension'));
        $this->UpdateBridgeVersionFormFields();
        return $current;
    }

    private function BuildBridgeVersionSummary(): string
    {
        $unknown = $this->Translate('Unknown');
        $version = trim((string) $this->GetValue('version'));
        $installed = trim((string) $this->GetValue('extension_version'));
        return sprintf(
            $this->Translate('Zigbee2MQTT: %s | Installed extension: %s | Bundled extension: %s'),
            $version !== '' ? $version : $unknown,
            is_numeric($installed) ? $installed : $unknown,
            $this->actualExtensionVersion > 0 ? number_format($this->actualExtensionVersion, 2, '.', '') : $unknown
        );
    }

    private function BuildBridgeConnectionStatus(): string
    {
        return $this->Translate($this->HasActiveParent() && $this->GetValue('state') ? 'Online' : 'Offline - version information was last reported');
    }

    private function ReadCommandSession(int $gateway, string $base): array
    {
        $session = json_decode($this->GetBuffer(self::COMMAND_SESSION), true);
        $source = [$gateway, $base];
        if (($session['source'] ?? null) !== $source || !\is_string($session['id'] ?? null)
            || !\is_string($session['state'] ?? null) || !\is_string($session['version'] ?? null)) {
            return ['source' => $source, 'id' => '', 'state' => '', 'version' => ''];
        }
        return $session;
    }

    /** Status und Version dürfen in beliebiger Reihenfolge eintreffen. Gleiche Meldungen erhalten die Probe. */
    private function UpdateCommandSession(string $topic = '', string $value = ''): void
    {
        if ($topic !== '' && !$this->HasActiveParent()) {
            return;
        }
        if (!$this->lock(self::COMMAND_SESSION)) {
            $this->SetBuffer(self::COMMAND_SESSION, '');
            return;
        }
        try {
            $session = $this->ReadCommandSession($this->GetBridgeMqttGatewayID(), $this->MQTTBaseTopic());
            if ($topic === 'info') {
                if ($value !== '' && $session['version'] === $value) {
                    return;
                }
                $session['version'] = $value;
            } elseif ($topic === 'state' && $value === 'online') {
                if ($session['state'] === 'online') {
                    return;
                }
                $session['state'] = 'online';
            } else {
                $session['state'] = $value;
                $session['version'] = '';
            }
            $session['id'] = bin2hex(random_bytes(12));
            $this->SetBuffer(self::COMMAND_SESSION, json_encode($session, JSON_THROW_ON_ERROR));
        } finally {
            $this->unlock(self::COMMAND_SESSION);
        }
    }

    /**
     * Speichert nur die gemeldete MQTT-Protokollstufe fuer die aktuelle Installation.
     */
    private function RememberReportedMqttProtocol(array $info, string $baseTopic): void
    {
        $version = $info['mqtt']['version'] ?? null;
        $gateway = $this->GetBridgeMqttGatewayID();
        $reported = $gateway > 0 && \in_array($version, [3, 4, 5], true)
            ? ['baseTopic' => $baseTopic, 'gateway' => $gateway, 'version' => $version]
            : [];
        if ($reported !== $this->ReadAttributeArray(self::ATTRIBUTE_REPORTED_MQTT_PROTOCOL)) {
            $this->WriteAttributeArray(self::ATTRIBUTE_REPORTED_MQTT_PROTOCOL, $reported);
        }
    }

    private function BuildBridgeMqttProtocolsCaption(): string
    {
        $gateway = $this->GetBridgeMqttGatewayID();
        $module = $gateway > 0 && IPS_InstanceExists($gateway)
            ? IPS_GetInstance($gateway)['ModuleInfo']['ModuleID']
            : '';
        $gatewayProtocol = match (true) {
            isset(self::MQTT5_SOCKET_BY_CLIENT[$module]) => 'MQTT 5',
            $module === self::GUID_MQTT_CLIENT           => 'MQTT 3.1.1',
            $module === self::GUID_MQTT_SERVER           => $this->Translate('MQTT Server'),
            default                                      => $this->Translate('Unknown')
        };
        $reportedProtocol = match ($this->GetReportedMQTTProtocol()) {
            3       => 'MQTT 3.1',
            4       => 'MQTT 3.1.1',
            5       => 'MQTT 5',
            default => ''
        };
        if ($reportedProtocol === '') {
            $reportedProtocol = $this->Translate('not reported');
        } elseif (!$this->HasActiveParent() || !$this->GetValue('state')) {
            $reportedProtocol = sprintf($this->Translate('%s (last reported)'), $reportedProtocol);
        }
        return sprintf($this->Translate('Symcon gateway %s | Zigbee2MQTT %s'), $gatewayProtocol, $reportedProtocol);
    }

    private function GetBridgeMqttGatewayID(): int
    {
        return IPS_InstanceExists($this->InstanceID) ? (int) IPS_GetInstance($this->InstanceID)['ConnectionID'] : 0;
    }

    /** A development version can stay the same across different commits. */
    private function UpdateReportedCommit(mixed $value, string $baseTopic): void
    {
        $commit = \is_string($value) ? trim($value) : '';
        if (!preg_match('/^[0-9a-f]{7,40}$/iD', $commit)) {
            $commit = '';
        }
        $source = [$this->GetBridgeMqttGatewayID(), $baseTopic];
        if ($this->ReadAttributeArray(self::ATTRIBUTE_COMMIT_SOURCE) !== $source) {
            $this->WriteAttributeArray(self::ATTRIBUTE_COMMIT_SOURCE, $source);
        }
        $this->SetValue('commit', $commit);
    }

    /** Observes the current MQTT parent's connection status and follows parent changes. */
    private function SynchronizeBridgeConnectionMessages(): void
    {
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $previous = $this->ReadAttributeInteger('ConnectionStatusParentID');
        $current = $this->GetBridgeMqttGatewayID();
        $commitSource = $this->ReadAttributeArray(self::ATTRIBUTE_COMMIT_SOURCE);
        if ($commitSource !== [] && $commitSource !== [$current, $this->MQTTBaseTopic()]) {
            $this->SetValue('commit', '');
            $this->WriteAttributeArray(self::ATTRIBUTE_COMMIT_SOURCE, []);
        }
        $reported = $this->ReadAttributeArray(self::ATTRIBUTE_REPORTED_MQTT_PROTOCOL);
        if ($reported !== [] && (($reported['gateway'] ?? null) !== $current
            || ($reported['baseTopic'] ?? null) !== $this->MQTTBaseTopic())) {
            $this->WriteAttributeArray(self::ATTRIBUTE_REPORTED_MQTT_PROTOCOL, []);
        }
        if ($previous > 0 && $previous !== $current) {
            $this->UnregisterMessage($previous, IM_CHANGESTATUS);
        }
        if ($current > 0) {
            $this->RegisterMessage($current, IM_CHANGESTATUS);
        }
        $this->WriteAttributeInteger('ConnectionStatusParentID', $current);
    }

    /** Avoid repainting unchanged version and connection labels on repeated MQTT messages. */
    private function UpdateBridgeVersionFormFields(): void
    {
        $captions = $this->BridgeVersionFormCaptions;
        if (!is_array($captions)) {
            $captions = [];
        }
        foreach ([
            'BridgeVersions'         => $this->BuildBridgeVersionSummary(),
            'BridgeConnectionStatus' => $this->BuildBridgeConnectionStatus(),
            'BridgeMqttProtocols'    => $this->BuildBridgeMqttProtocolsCaption()
        ] as $name => $caption) {
            if (($captions[$name] ?? null) !== $caption && $this->TryUpdateFormField($name, 'caption', $caption)) {
                $captions[$name] = $caption;
            }
        }
        $this->BridgeVersionFormCaptions = $captions;
    }
}

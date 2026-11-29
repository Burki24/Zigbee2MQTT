<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/ModuleConstants.php';
require_once dirname(__DIR__) . '/libs/BufferHelper.php';
require_once dirname(__DIR__) . '/libs/ModuleUpdateGuard.php';
require_once dirname(__DIR__) . '/libs/phpMQTT.php';

/**
 * Erkennt Zigbee2MQTT-Systeme anhand gespeicherter MQTT-Topics oder einer direkten Brokerabfrage.
 *
 * @property string $SelectedConfiguratorMove
 * @property array $ManuelTopics
 * @property array $ManuelBrokerConfig
 * @property bool  $DiscoveryRefreshRunning
 * @property bool  $DiscoveryRefreshScheduled
 */
class Zigbee2MQTTDiscovery extends IPSModuleStrict
{
    use Zigbee2MQTT\Constants;
    use Zigbee2MQTT\BufferHelper;

    private const ATTRIBUTE_DISCOVERY_CACHE = 'DiscoveryCache';
    private const TIMER_DISCOVERY_REFRESH = 'DiscoveryRefresh';
    private const DISCOVERY_CACHE_TTL_SECONDS = 60;

    /** Merkt, ob der letzte direkte MQTT-Verbindungsaufbau fehlgeschlagen ist. */
    private bool $lastBridgeSearchConnectionFailed = false;

    /**
     * Initialisiert Eigenschaften, Attribute und Timer der Discovery-Instanz.
     *
     * @return void
     *
     * @uses IPSModule::Create()
     */
    public function Create(): void
    {
        //Never delete this line!
        parent::Create();
        // Init Buffers
        $this->ManuelBrokerConfig = [];
        $this->SelectedConfiguratorMove = '';
        $this->ManuelTopics = [];
        $this->DiscoveryRefreshRunning = false;
        $this->DiscoveryRefreshScheduled = false;
        $this->RegisterAttributeString(self::ATTRIBUTE_DISCOVERY_CACHE, '');
        $this->RegisterTimer(
            self::TIMER_DISCOVERY_REFRESH,
            0,
            "@IPS_RequestAction(\$_IPS['TARGET'], 'RefreshDiscoveryCache', true);"
        );
    }

    /**
     * ApplyChanges
     *
     * @return void
     *
     * @uses IPSModule::ApplyChanges()
     */
    public function ApplyChanges(): void
    {
        //Never delete this line!
        parent::ApplyChanges();
        // Buffer leeren
        $this->SelectedConfiguratorMove = '';
        $this->ManuelTopics = [];
        $this->ManuelBrokerConfig = [];
        $this->DiscoveryRefreshRunning = false;
        $this->DiscoveryRefreshScheduled = false;
        if ($this->IsDiscoveryCacheStale($this->ReadDiscoveryCache())) {
            $this->ScheduleDiscoveryRefresh();
        }
    }

    /**
     * RequestAction
     *
     * @param  string $ident
     * @param  mixed $value
     *
     * @return void
     *
     * @uses Zigbee2MQTTDiscovery::SearchBridges()
     * @uses IPSModule::SendDebug()
     * @uses IPSModule::ReloadForm()
     * @uses IPSModule::UpdateFormField()
     * @uses IPSModule::Translate()
     * @uses IPSModule::ReloadForm()
     * @uses json_decode()
     * @uses json_encode()
     * @uses parse_url()
     * @uses empty()
     * @uses isset()
     * @uses in_array()
     */
    public function RequestAction(string $ident, mixed $value): void
    {
        switch ($ident) {
            case 'RefreshDiscovery':
                $this->UpdateFormField('RefreshDiscovery', 'caption', $this->Translate('Please wait'));
                $this->UpdateFormField('RefreshDiscovery', 'enabled', false);
                $this->ScheduleDiscoveryRefresh();
                break;
            case 'RefreshDiscoveryCache':
                $this->RefreshDiscoveryCache();
                break;
            case 'SelectConfiguratorMove':
                $this->SelectedConfiguratorMove = (string) $value;
                $this->ReloadForm();
                break;
            case 'CheckMQTTBroker':
                $this->SelectedConfiguratorMove = '';
                $Config = json_decode($value, true);
                $this->SendRedactedDebug(
                    'Manuel CheckMQTTBroker',
                    \is_array($Config) ? $Config : ['Input' => '[invalid JSON]']
                );
                $Url = \is_array($Config) ? parse_url((string) ($Config['Url'] ?? '')) : false;
                if (!\is_array($Config)
                    || !\is_array($Url)
                    || empty($Url['host'])
                    || !\in_array($Url['scheme'] ?? '', ['mqtt', 'mqtts'], true)) {
                    $this->ManuelTopics = [];
                    $this->ManuelBrokerConfig = [];
                    $this->ReloadForm();
                } else {
                    $this->UpdateFormField('CheckMQTTBroker', 'caption', $this->Translate('Please wait'));
                    $this->UpdateFormField('CheckMQTTBroker', 'enabled', false);

                    $Config['Host'] = $Url['host'];
                    if ($Url['scheme'] === 'mqtts') {
                        $Config['Port'] = isset($Url['port']) ? $Url['port'] : 8883;
                        $Config['UseSSL'] = true;
                        $Config['VerifyPeer'] = (bool) ($Config['VerifyPeer'] ?? true);
                        $Config['VerifyHost'] = (bool) ($Config['VerifyHost'] ?? true);
                    } else {
                        $Config['Port'] = isset($Url['port']) ? $Url['port'] : 1883;
                        $Config['UseSSL'] = false;
                        $Config['VerifyPeer'] = true;
                        $Config['VerifyHost'] = true;
                    }
                    $Topics = $this->SearchBridges($Config);
                    if ($Topics == null) {
                        $this->UpdateFormField('CheckMQTTBroker', 'caption', $this->Translate('Save'));
                        $this->UpdateFormField('CheckMQTTBroker', 'enabled', true);
                        $this->UpdateFormField(
                            'ErrorText',
                            'caption',
                            $this->Translate(
                                $Config['UseSSL']
                                    ? 'The TLS connection failed. Check the broker address, port, credentials and TLS verification settings. Discovery never falls back to an unencrypted connection.'
                                    : 'The unencrypted MQTT connection failed. Check the broker address, port, credentials and whether anonymous access is permitted.'
                            )
                        );
                        $this->UpdateFormField('ErrorPopup', 'visible', true);
                    } else {
                        $this->SendDebug('Found Zigbee2MQTT', json_encode($Topics), 0);
                        $this->ManuelTopics = $Topics;
                        $this->ManuelBrokerConfig = $Config;
                        $this->ReloadForm();
                    }
                }
                break;
            case 'EditMQTTBroker':
                $this->UpdateFormField('BrokerTitle', 'caption', $this->Translate('Edit configuration'));
                $Config = $this->ManuelBrokerConfig;
                if (count($Config)) {
                    $this->UpdateFormField('Url', 'value', $Config['Url']);
                    $this->UpdateFormField('VerifyPeer', 'value', (bool) ($Config['VerifyPeer'] ?? true));
                    $this->UpdateFormField('VerifyHost', 'value', (bool) ($Config['VerifyHost'] ?? true));
                    $this->UpdateFormField('UserName', 'value', $Config['UserName']);
                    $this->UpdateFormField('Password', 'value', $Config['Password']);
                }
                $this->UpdateFormField('BrokerPopup', 'visible', true);
                break;
        }
    }

    /** Builds the download for the Docker setup wizard. */
    public function UIExportDockerCompose(string $Broker, string $BaseTopic, string $Adapter, string $Coordinator): string
    {
        $broker = trim($Broker);
        $baseTopic = trim($BaseTopic);
        $coordinator = trim($Coordinator);

        if (!$this->IsDockerSetupAddress($broker, ['mqtt', 'mqtts'])) {
            return $this->Translate('Enter an MQTT broker address such as mqtt://broker:1883. Enter credentials during Zigbee2MQTT onboarding.');
        }
        if (str_starts_with($baseTopic, '$') || preg_match('~\A[^/+#\p{C}\p{Z}]+\z~u', $baseTopic) !== 1) {
            return $this->Translate('Enter a single MQTT topic level without wildcards, such as zigbee2mqtt.');
        }
        if (!\in_array($Adapter, ['zstack', 'ember', 'deconz', 'zigate', 'zboss'], true)) {
            return $this->Translate('Select the coordinator adapter type.');
        }

        $usb = preg_match('~\A/dev/(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*\z~', $coordinator) === 1;
        if (!$usb && !$this->IsDockerSetupAddress($coordinator, ['tcp'], true)) {
            return $this->Translate('Enter a Linux device path under /dev or a network address such as tcp://coordinator:6638.');
        }

        // JSON strings are YAML double-quoted scalars. Compose still interpolates dollar signs in them.
        $quote = static fn (string $value): string => json_encode(str_replace('$', '$$', $value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $lines = [
            'services:',
            '  zigbee2mqtt:',
            '    image: ghcr.io/koenkk/zigbee2mqtt:2',
            '    restart: unless-stopped',
            '    volumes:',
            '      - ./data:/app/data',
            '    ports:',
            '      - "127.0.0.1:8080:8080"',
            '    environment:',
            '      ZIGBEE2MQTT_CONFIG_MQTT_SERVER: ' . $quote($broker),
            '      ZIGBEE2MQTT_CONFIG_MQTT_BASE_TOPIC: ' . $quote($baseTopic),
            '      ZIGBEE2MQTT_CONFIG_SERIAL_ADAPTER: ' . $quote($Adapter),
            '      ZIGBEE2MQTT_CONFIG_SERIAL_PORT: ' . $quote($usb ? '/dev/ttyACM0' : $coordinator),
            '      ZIGBEE2MQTT_CONFIG_FRONTEND_ENABLED: "true"'
        ];
        if ($usb) {
            $lines[] = '    devices:';
            $lines[] = '      - ' . $quote($coordinator . ':/dev/ttyACM0');
        }

        return 'data:text/yaml;base64,' . base64_encode(implode("\n", $lines) . "\n");
    }

    /**
     * GetConfigurationForm
     *
     * @return string
     *
     * @uses Zigbee2MQTTDiscovery::checkAllMqttServers()
     * @uses Zigbee2MQTTDiscovery::GetConfigurators()
     * @uses Zigbee2MQTTDiscovery::SearchBridges()
     * @uses IPSModule::SendDebug()
     * @uses IPS_GetInstance()
     * @uses IPS_GetConfiguration()
     * @uses IPS_GetProperty()
     * @uses IPS_GetName()
     * @uses json_decode()
     * @uses json_encode()
     * @uses file_get_contents()
     * @uses count()
     * @uses in_array()
     * @uses array_search()
     * @uses array_column()
     * @uses array_intersect_key()
     * @uses array_merge()
     * @uses unset()
     */
    public function GetConfigurationForm(): string
    {
        return \Zigbee2MQTT\ModuleUpdateGuard::Execute(
            fn (): string => $this->GetConfigurationFormWithAvailableInstanceInterface(),
            '{}'
        );
    }

    /**
     * Fuehrt den eigentlichen Scan aus und stellt einen schmalen Test- und Erweiterungspunkt bereit.
     */
    protected function ScanMqttServers(array $fallbackTopics = []): ?array
    {
        return $this->checkAllMqttServers($fallbackTopics);
    }

    private function IsDockerSetupAddress(string $address, array $schemes, bool $requirePort = false): bool
    {
        if (preg_match('~\A([a-z]+)://(\[[0-9a-fA-F:.]+\]|[A-Za-z0-9_](?:[A-Za-z0-9_.-]*[A-Za-z0-9_.])?)(?::([0-9]{1,5}))?\z~', $address, $parts) !== 1
            || !\in_array($parts[1], $schemes, true)) {
            return false;
        }

        if (str_starts_with($parts[2], '[') && filter_var(substr($parts[2], 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }

        return isset($parts[3]) ? (int) $parts[3] >= 1 && (int) $parts[3] <= 65535 : !$requirePort;
    }

    /**
     * Baut das Discovery-Formular nach Aktivierung des Reload-Schutzes auf.
     */
    private function GetConfigurationFormWithAvailableInstanceInterface(): string
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);

        if (!count($this->ManuelBrokerConfig)) {
            $Form['actions'][0]['caption'] = 'Add external broker';
        }

        $DiscoveryCache = $this->ReadDiscoveryCache();
        $FoundZ2mBySplitterId = $DiscoveryCache['topics'] ?? null;
        if ($this->IsDiscoveryCacheStale($DiscoveryCache)) {
            $this->ScheduleDiscoveryRefresh();
        }
        $IPSConfigurators = $this->GetConfigurators();
        $this->SendDebug('Known Configurators', json_encode($IPSConfigurators), 0);
        $Values = [];
        $KnownManualTopics = [];
        $MoveTargets = [];

        if ($FoundZ2mBySplitterId === null) {
            if (!count($this->ManuelTopics)) {
                $Form['actions'][3]['visible'] = true;
            }
        } else {
            foreach ($FoundZ2mBySplitterId as $SplitterId => $Topics) {
                if (!IPS_InstanceExists((int) $SplitterId)) {
                    continue;
                }
                foreach ($Topics as $key => $Topic) {
                    if ($this->IsManualBrokerSplitter((int) $SplitterId)) {
                        $KnownManualTopics[] = $Topic;
                    }
                    $instanceID = $this->FindConfigurator($Topic, $IPSConfigurators, (int) $SplitterId);
                    if ($instanceID) {
                        unset($IPSConfigurators[$instanceID]);
                    }
                    // Konfigeintrag mit Kette zu SplitterId
                    $value = []; //Array leeren
                    if ($instanceID) {
                        $value['name'] = IPS_GetName($instanceID);
                        $value['instanceID'] = $instanceID;

                    } else {
                        $value['name'] = $Topic . ' ' . $this->Translate('Configurator');
                        $value['instanceID'] = 0;
                    }
                    $value['topic'] = $Topic;
                    $value['create'] = [
                        [
                            'moduleID'      => self::GUID_MODULE_CONFIGURATOR,
                            'configuration' => [
                                self::MQTT_BASE_TOPIC    => $Topic
                            ]
                        ],
                        [
                            'moduleID'      => IPS_GetInstance($SplitterId)['ModuleInfo']['ModuleID'],
                            'configuration' => json_decode(IPS_GetConfiguration($SplitterId), true)
                        ],
                        [
                            'moduleID'      => IPS_GetInstance(IPS_GetInstance($SplitterId)['ConnectionID'])['ModuleInfo']['ModuleID'],
                            'configuration' => json_decode(IPS_GetConfiguration(IPS_GetInstance($SplitterId)['ConnectionID']), true)
                        ]
                    ];
                    if (!$instanceID) {
                        $MoveTargets[] = ['row' => count($Values), 'topic' => $Topic,
                            'key'               => 'splitter:' . $SplitterId . ':' . hash('sha256', json_encode($this->RedactSensitiveDebugData($value['create']))),
                            'label'             => IPS_GetName((int) $SplitterId) . ' (#' . $SplitterId . ')'];
                    }
                    $Values[] = $value;
                }
            }
        }
        foreach ($this->ManuelTopics as $Topic) {
            if (in_array($Topic, $KnownManualTopics, true)) {
                //skip found topics
                continue;
            }
            $instanceID = $this->FindConfigurator($Topic, $IPSConfigurators);
            if ($instanceID) {
                unset($IPSConfigurators[$instanceID]);
            }
            // Konfigeintrag mit Kette für neuen MQTT-Client an externe Broker
            $value = []; //Array leeren
            if ($instanceID) {
                $value['name'] = IPS_GetName($instanceID);
                $value['instanceID'] = $instanceID;

            } else {
                $value['name'] = $Topic;
                $value['instanceID'] = 0;
            }
            $value['topic'] = $Topic;
            $value['create'] = [
                [
                    'moduleID'      => self::GUID_MODULE_CONFIGURATOR,
                    'configuration' => [
                        self::MQTT_BASE_TOPIC    => $Topic
                    ]
                ],
                [
                    'moduleID'      => self::GUID_MQTT_CLIENT,
                    'configuration' => array_intersect_key($this->ManuelBrokerConfig, array_flip(['UserName', 'Password']))
                ],
                [
                    'moduleID'      => self::GUID_CLIENT_SOCKET,
                    'configuration' => array_merge(
                        array_intersect_key($this->ManuelBrokerConfig, array_flip(['Host', 'Port', 'UseSSL'])),
                        ['Open' => true]
                    )

                ]
            ];
            if (!$instanceID) {
                $MoveTargets[] = ['row' => count($Values), 'topic' => $Topic,
                    'key'               => 'manual:' . hash('sha256', json_encode(array_intersect_key($this->ManuelBrokerConfig, array_flip(['Host', 'Port', 'UseSSL', 'UserName'])))),
                    'label'             => $this->Translate('External broker') . ' ' . ($this->ManuelBrokerConfig['Host'] ?? '') . ':' . ($this->ManuelBrokerConfig['Port'] ?? '')];
            }
            $Values[] = $value;

        }
        $MoveOptions = [['caption' => $this->Translate('Do not reuse a configurator'), 'value' => '']];
        $MoveCandidates = [];
        foreach ($MoveTargets as $Target) {
            foreach ($IPSConfigurators as $ConfiguratorID => $Topic) {
                if ($Topic !== $Target['topic']) {
                    continue;
                }
                $Key = $ConfiguratorID . '|' . $Target['key'] . '|' . $Target['topic'];
                $MoveOptions[] = ['caption' => IPS_GetName($ConfiguratorID) . ' (#' . $ConfiguratorID . ') → ' . $Target['label'] . ' [' . $Topic . ']', 'value' => $Key];
                $MoveCandidates[$Key] = ['id' => $ConfiguratorID, 'row' => $Target['row']];
            }
        }
        $Selection = $this->SelectedConfiguratorMove;
        if (!isset($MoveCandidates[$Selection])) {
            $Selection = '';
            $this->SelectedConfiguratorMove = '';
        } else {
            $Candidate = $MoveCandidates[$Selection];
            $Values[$Candidate['row']]['instanceID'] = $Candidate['id'];
            $Values[$Candidate['row']]['name'] = IPS_GetName($Candidate['id']);
            unset($IPSConfigurators[$Candidate['id']]);
        }
        foreach ($Form['actions'] as &$Action) {
            if (($Action['name'] ?? '') === 'ConfiguratorMove') {
                $Action['visible'] = count($MoveOptions) > 1;
                $Action['options'] = $MoveOptions;
                $Action['value'] = $Selection;
            }
            if (($Action['name'] ?? '') === 'ConfiguratorMoveInfo') {
                $Action['visible'] = count($MoveOptions) > 1;
            }
        }
        unset($Action);
        foreach ($IPSConfigurators as $instanceID => $Topic) {
            // nicht gefundene Konfiguratoren werden hier in rot auflisten
            $value = []; //Array leeren
            $value['name'] = IPS_GetName($instanceID);
            $value['instanceID'] = $instanceID;
            $value['topic'] = IPS_GetProperty($instanceID, self::MQTT_BASE_TOPIC);
            $Values[] = $value;
        }

        $Form['actions'][1]['values'] = $Values;
        $this->SendRedactedDebug('Form', $Form);
        return json_encode($Form);
    }

    /**
     * Plant eine einmalige Discovery-Aktualisierung ausserhalb des Formularaufbaus.
     */
    private function ScheduleDiscoveryRefresh(): void
    {
        try {
            $this->ExecuteWithAvailableDiscoveryInterface(function (): void
            {
                if ($this->DiscoveryRefreshRunning || $this->DiscoveryRefreshScheduled) {
                    return;
                }

                $this->DiscoveryRefreshScheduled = true;
                $this->SetTimerInterval(self::TIMER_DISCOVERY_REFRESH, 100);
            });
        } catch (\Throwable) {
            $this->ExecuteWithAvailableDiscoveryInterface(function (): void
            {
                $this->DiscoveryRefreshScheduled = false;
            });
        }
    }

    /**
     * Aktualisiert den persistenten Discovery-Cache im Timer-Kontext.
     */
    private function RefreshDiscoveryCache(): void
    {
        $this->ExecuteWithAvailableDiscoveryInterface(function (): void
        {
            $this->SetTimerInterval(self::TIMER_DISCOVERY_REFRESH, 0);
            $this->DiscoveryRefreshScheduled = false;
            if ($this->DiscoveryRefreshRunning) {
                return;
            }

            $this->DiscoveryRefreshRunning = true;
            try {
                $previousCache = $this->ReadDiscoveryCache();
                $previousTopics = isset($previousCache['topics']) && \is_array($previousCache['topics'])
                    ? $previousCache['topics']
                    : [];
                $topics = $this->ScanMqttServers($previousTopics);
                $cache = json_encode([
                    'timestamp' => time(),
                    'topics'    => $topics
                ]);
                $this->WriteAttributeString(
                    self::ATTRIBUTE_DISCOVERY_CACHE,
                    \is_string($cache) ? Zigbee2MQTT\DataCompressionHelper::Encode($cache) : ''
                );
            } catch (\Throwable $e) {
                if (self::IsUnavailableDiscoveryInterfaceError($e->getMessage())) {
                    throw $e;
                }
                $this->SendDebug('RefreshDiscoveryCache', $e->getMessage(), 0);
            } finally {
                $this->DiscoveryRefreshRunning = false;
            }

            $this->ReloadForm();
        });
    }

    /**
     * Fuehrt Timer-, Buffer-, Attribut- und Formularzugriffe nur bei verfuegbarer Instanzschnittstelle aus.
     */
    private function ExecuteWithAvailableDiscoveryInterface(\Closure $operation): bool
    {
        set_error_handler(static function (int $severity, string $message): bool
        {
            if (self::IsUnavailableDiscoveryInterfaceError($message)) {
                throw new \RuntimeException($message);
            }
            return false;
        });
        try {
            $operation();
            return true;
        } catch (\Throwable $e) {
            if (self::IsUnavailableDiscoveryInterfaceError($e->getMessage())) {
                return false;
            }
            throw $e;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Erkennt das kurze Zeitfenster ohne InstanceInterface waehrend eines Modul-Reloads.
     */
    private static function IsUnavailableDiscoveryInterfaceError(string $message): bool
    {
        return str_contains($message, 'InstanceInterface is not available');
    }

    /**
     * Liest und validiert den zuletzt erfolgreich aufgebauten Discovery-Cache.
     *
     * @return array{timestamp:int,topics:array|null}|null
     */
    private function ReadDiscoveryCache(): ?array
    {
        try {
            $storedCache = $this->ReadAttributeString(self::ATTRIBUTE_DISCOVERY_CACHE);
        } catch (\Throwable) {
            return null;
        }
        $cacheData = Zigbee2MQTT\DataCompressionHelper::Decode($storedCache);
        if ($cacheData === null) {
            return null;
        }
        $cache = json_decode($cacheData, true);
        if (!\is_array($cache)
            || !isset($cache['timestamp'])
            || !\is_int($cache['timestamp'])
            || !\array_key_exists('topics', $cache)
            || ($cache['topics'] !== null && !\is_array($cache['topics']))
        ) {
            return null;
        }

        if (!Zigbee2MQTT\DataCompressionHelper::IsEncoded($storedCache)) {
            $compressedCache = Zigbee2MQTT\DataCompressionHelper::Encode($cacheData);
            try {
                if ($compressedCache !== $storedCache) {
                    $this->WriteAttributeString(self::ATTRIBUTE_DISCOVERY_CACHE, $compressedCache);
                }
            } catch (\Throwable) {
                // Der gelesene Cache bleibt auch waehrend eines Modul-Updates nutzbar.
            }
        }

        return $cache;
    }

    /**
     * Ermittelt, ob eine Discovery im Hintergrund neu angestossen werden muss.
     */
    private function IsDiscoveryCacheStale(?array $cache): bool
    {
        return $cache === null
            || time() - (int) $cache['timestamp'] >= self::DISCOVERY_CACHE_TTL_SECONDS;
    }

    /**
     * Matches configurators only within the discovered MQTT connection.
     */
    private function FindConfigurator(string $topic, array $configurators, ?int $splitterID = null): int|false
    {
        $matches = [];
        foreach ($configurators as $instanceID => $baseTopic) {
            if ($baseTopic !== $topic) {
                continue;
            }
            $parentID = IPS_GetInstance($instanceID)['ConnectionID'];
            if ($splitterID !== null) {
                if ($parentID === $splitterID) {
                    $matches[] = $instanceID;
                }
                continue;
            }
            if ($this->IsManualBrokerSplitter($parentID)) {
                $matches[] = $instanceID;
            }
        }
        return \count($matches) === 1 ? $matches[0] : false;
    }

    /**
     * Compares the MQTT connection with the manually selected broker.
     */
    private function IsManualBrokerSplitter(int $splitterID): bool
    {
        if (!$splitterID || IPS_GetInstance($splitterID)['ModuleInfo']['ModuleID'] !== self::GUID_MQTT_CLIENT) {
            return false;
        }
        $socketID = IPS_GetInstance($splitterID)['ConnectionID'];
        if (!$socketID) {
            return false;
        }
        $broker = array_merge(json_decode(IPS_GetConfiguration($splitterID), true), json_decode(IPS_GetConfiguration($socketID), true));
        $keys = array_flip(['Host', 'Port', 'UseSSL', 'UserName', 'Password']);
        return array_intersect_key($broker, $keys) == array_intersect_key($this->ManuelBrokerConfig, $keys);
    }

    /**
     * GetConfigurators
     *
     * @return array
     *
     * @uses IPS_GetInstanceListByModuleID()
     * @uses IPS_GetProperty()
     * @uses array_filter()
     */
    private function GetConfigurators(): array
    {
        $ConfiguratorList = [];
        $InstanceIDList = IPS_GetInstanceListByModuleID(self::GUID_MODULE_CONFIGURATOR);
        foreach ($InstanceIDList as $InstanceID) {
            $ConfiguratorList[$InstanceID] = @IPS_GetProperty($InstanceID, self::MQTT_BASE_TOPIC);
        }
        return $ConfiguratorList;
    }

    /**
     * SearchBridges
     * @param array $Config
     * @return ?array
     *
     * @uses Zigbee2MQTT\phpMQTT::setSslContextOptions()
     * @uses Zigbee2MQTT\phpMQTT::connect()
     * @uses Zigbee2MQTT\phpMQTT::subscribe()
     * @uses Zigbee2MQTT\phpMQTT::proc()
     * @uses Zigbee2MQTT\phpMQTT::close()
     * @uses IPSModule::SendDebug()
     * @uses IPS_GetName()
     * @uses IPS_GetLicensee()
     * @uses array_filter()
     * @uses strstr()
     */
    private function SearchBridges(array $Config): ?array
    {
        $this->lastBridgeSearchConnectionFailed = false;
        $ClientId = IPS_GetName(0) . IPS_GetLicensee();
        $mqtt = new \Zigbee2MQTT\phpMQTT($Config['Host'], $Config['Port'], $ClientId);
        if ($Config['UseSSL']) {
            $verifyPeer = (bool) ($Config['VerifyPeer'] ?? true);
            $verifyHost = (bool) ($Config['VerifyHost'] ?? true);
            $sslOptions = [
                'verify_peer'       => $verifyPeer,
                'verify_peer_name'  => $verifyHost,
                'allow_self_signed' => !$verifyPeer,
                'SNI_enabled'       => true
            ];
            if ($verifyHost) {
                $sslOptions['peer_name'] = $Config['Host'];
            }
            $mqtt->setSslContextOptions(
                [
                    'ssl' => $sslOptions
                ]
            );
        }
        if (!$mqtt->connect(true, null, $Config['UserName'], $Config['Password'])) {
            $this->lastBridgeSearchConnectionFailed = true;
            return null;
        }

        $mqtt->subscribe(['+/bridge/state' => 0]);

        $i = 0;
        $Topics = [];
        while ($i < 5) {
            $ret = $mqtt->proc();
            if (is_array($ret)) {
                $this->SendDebug('Receive ' . $ret[0], $ret[1], 0);
                if ($ret[1] === '{"state":"online"}') {
                    $Topics[] = strstr($ret[0], '/', true);
                }
                $ret = false;
            }
            $i++;
        }
        $mqtt->close();
        return count($Topics) ? array_unique($Topics) : null;
    }

    /**
     * checkAllMqttServers
     *
     * @return null|array
     *
     * @uses Zigbee2MQTTDiscovery::getAllMqTTSplitterInstances()
     * @uses Zigbee2MQTTDiscovery::SearchBridges()
     * @uses IPSModule::SendDebug()
     * @uses Zigbee2MQTTDiscovery::FindRetainedBridgeTopics()
     * @uses count()
     * @uses isset()
     * @uses array_filter()
     * @uses array_unique()
     * @uses strstr()
     * @uses json_encode()
     */
    private function checkAllMqttServers(array $fallbackTopics = []): ?array
    {
        $Topics = [];
        $MqttSplitters = $this->getAllMqTTSplitterInstances();
        if (!count($MqttSplitters)) {
            $this->SendDebug('No MQTT Splitters found', '', 0);
            return null;
        }
        foreach ($MqttSplitters as $SplitterId => $Config) {
            // client
            if (IPS_GetInstance($SplitterId)['ModuleInfo']['ModuleID'] == self::GUID_MQTT_CLIENT) {
                if (isset($Config['Host'])) {
                    $FoundTopics = $this->SearchBridges($Config);
                    if ($FoundTopics !== null) {
                        $Topics[$SplitterId] = $FoundTopics;
                    } elseif ($this->lastBridgeSearchConnectionFailed
                        && isset($fallbackTopics[$SplitterId])
                        && \is_array($fallbackTopics[$SplitterId])
                    ) {
                        $Topics[$SplitterId] = $fallbackTopics[$SplitterId];
                    }
                }
            }
            if (IPS_GetInstance($SplitterId)['ModuleInfo']['ModuleID'] == self::GUID_MQTT_SERVER) {
                $FoundTopics = $this->FindRetainedBridgeTopics($SplitterId);
                if (\count($FoundTopics)) {
                    $Topics[$SplitterId] = $FoundTopics;
                }
            }
        }
        $this->SendDebug('Found Zigbee2MQTT', json_encode($Topics), 0);
        return $Topics;
    }

    /**
     * Liefert alle online gemeldeten Zigbee2MQTT-Basen eines internen MQTT-Servers.
     *
     * @uses MQTT_GetRetainedMessageTopicList()
     * @uses MQTT_GetRetainedMessage()
     */
    private function FindRetainedBridgeTopics(int $splitterID): array
    {
        $foundTopics = [];
        foreach (array_filter(MQTT_GetRetainedMessageTopicList($splitterID), [$this, 'FilterTopics']) as $topic) {
            if (MQTT_GetRetainedMessage($splitterID, $topic)['Payload'] !== '{"state":"online"}') {
                continue;
            }

            $foundTopics[] = strstr($topic, '/', true);
        }

        return array_values(array_unique($foundTopics));
    }

    /**
     * FilterTopics
     *
     * @param string $Topic
     *
     * @return bool
     *
     * @uses explode()
     * @uses array_shift()
     * @uses implode()
     */
    private function FilterTopics(string $Topic): bool
    {
        $Topics = explode('/', $Topic);
        array_shift($Topics);
        return implode('/', $Topics) === 'bridge/state';
    }

    /**
     * getAllMqTTSplitterInstances
     *
     * @return array
     *
     * @uses IPSModule::SendDebug()
     * @uses IPS_GetInstanceListByModuleID()
     * @uses IPS_GetInstance()
     * @uses IPS_GetConfiguration()
     * @uses array_intersect_key()
     * @uses json_decode()
     * @uses array_merge()
     * @uses array_flip()
     */
    private function getAllMqTTSplitterInstances(): array
    {
        $MqttSplitter = [];
        foreach (IPS_GetInstanceListByModuleID(self::GUID_MQTT_SERVER) as $mqttInstanceId) {
            $MqttSplitter[$mqttInstanceId] = array_intersect_key(json_decode(IPS_GetConfiguration($mqttInstanceId), true), array_flip(['UserName', 'Password']));
        }
        foreach (IPS_GetInstanceListByModuleID(self::GUID_MQTT_CLIENT) as $mqttInstanceId) {
            $ioInstance = IPS_GetInstance($mqttInstanceId)['ConnectionID'];
            if (IPS_InstanceExists($ioInstance) && IPS_GetInstance($ioInstance)['ModuleInfo']['ModuleID'] == self::GUID_CLIENT_SOCKET) {
                $MqttSplitter[$mqttInstanceId] =
                    array_merge(
                        array_intersect_key(json_decode(IPS_GetConfiguration($mqttInstanceId), true), array_flip(['UserName', 'Password'])),
                        array_intersect_key(json_decode(IPS_GetConfiguration($ioInstance), true), array_flip(['Host', 'Port', 'UseSSL']))
                    );
            }
        }
        $this->SendRedactedDebug('MQTTSplitter', $MqttSplitter);
        return $MqttSplitter;
    }

    /**
     * Gibt strukturierte Debugdaten aus, nachdem Zugangsdaten rekursiv maskiert wurden.
     */
    private function SendRedactedDebug(string $message, mixed $data): void
    {
        $encodedData = json_encode($this->RedactSensitiveDebugData($data));
        $this->SendDebug($message, $encodedData === false ? '[unencodable debug data]' : $encodedData, 0);
    }

    /**
     * Maskiert typische Zugangsdaten und Geheimnisse in beliebig verschachtelten Daten.
     */
    private function RedactSensitiveDebugData(mixed $data): mixed
    {
        if (\is_object($data)) {
            $data = get_object_vars($data);
        }
        if (!\is_array($data)) {
            return $data;
        }

        $redacted = [];
        foreach ($data as $key => $value) {
            if (\is_string($key) && $this->IsSensitiveDebugKey($key)) {
                $redacted[$key] = $value === '' || $value === null ? $value : '[redacted]';
                continue;
            }
            if (\is_string($key) && \is_string($value) && $this->IsUrlDebugKey($key)) {
                $redacted[$key] = $this->RedactSensitiveUrl($value);
                continue;
            }
            $redacted[$key] = $this->RedactSensitiveDebugData($value);
        }

        return $redacted;
    }

    /**
     * Erkennt Zugangsdaten unabhaengig von Grossschreibung und Trennzeichen im Schluessel.
     */
    private function IsSensitiveDebugKey(string $key): bool
    {
        $normalizedKey = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key));
        foreach (
            [
                'username',
                'password',
                'passphrase',
                'token',
                'secret',
                'apikey',
                'installcode',
                'privatekey',
                'pincode'
            ] as $sensitiveSuffix
        ) {
            if (str_ends_with($normalizedKey, $sensitiveSuffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Erkennt Felder, deren URL moeglicherweise eingebettete Zugangsdaten enthaelt.
     */
    private function IsUrlDebugKey(string $key): bool
    {
        return \in_array(
            strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key)),
            ['url', 'uri', 'brokerurl', 'brokeruri'],
            true
        );
    }

    /**
     * Entfernt Benutzerinformationen und geheime Query-Parameter aus einer Debug-URL.
     */
    private function RedactSensitiveUrl(string $url): string
    {
        $url = (string) preg_replace(
            '#^([a-z][a-z0-9+.-]*://)[^/@\s]+@#i',
            '$1[redacted]@',
            $url
        );

        return (string) preg_replace(
            '/([?&][a-z0-9_-]*(?:user(?:name)?|password|passphrase|token|secret|api[_-]?key|install[_-]?code|private[_-]?key|pin[_-]?code)=)[^&#]*/i',
            '$1[redacted]',
            $url
        );
    }

}

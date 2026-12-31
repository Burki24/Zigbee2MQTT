<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/ModuleConstants.php';
require_once dirname(__DIR__) . '/libs/MQTTAssignment.php';
require_once dirname(__DIR__) . '/libs/BufferHelper.php';
require_once dirname(__DIR__) . '/libs/ModuleUpdateGuard.php';
require_once dirname(__DIR__) . '/libs/phpMQTT.php';
require_once dirname(__DIR__) . '/libs/helper/DebugHelper.php';
require_once dirname(__DIR__) . '/libs/PayloadPrivacy.php';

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
    use Burki24\SymconModuleHelper\DebugHelper;
    use Zigbee2MQTT\Constants;
    use Zigbee2MQTT\MQTTAssignment;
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
        $this->ConfigureTopicObservers(true);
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

    public function Destroy(): void
    {
        if (!IPS_InstanceExists($this->InstanceID)) {
            $this->ConfigureTopicObservers(false);
        }
        parent::Destroy();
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

    /** Exports a standalone Compose file for interactive Zigbee2MQTT onboarding. */
    public function UIExportDockerCompose(string $Broker, string $BaseTopic, string $Adapter, string $Coordinator): string
    {
        $setup = $this->GetInstallationSettings($Broker, $BaseTopic, $Adapter, $Coordinator);
        if (is_string($setup)) {
            return $setup;
        }

        $compose = $this->BuildDockerCompose($setup['usbDevice'], [
            'ZIGBEE2MQTT_CONFIG_MQTT_SERVER'       => $setup['broker'],
            'ZIGBEE2MQTT_CONFIG_MQTT_BASE_TOPIC'   => $setup['baseTopic'],
            'ZIGBEE2MQTT_CONFIG_SERIAL_ADAPTER'    => $setup['adapter'],
            'ZIGBEE2MQTT_CONFIG_SERIAL_PORT'       => $setup['usbDevice'] !== '' ? '/dev/ttyACM0' : $setup['serialPort'],
            'ZIGBEE2MQTT_CONFIG_FRONTEND_ENABLED'  => 'true'
        ]);
        return 'data:text/yaml;base64,' . base64_encode($compose);
    }

    /**
     * Exports a Docker project without credentials. The unused credential arguments
     * preserve calls from existing clients and cached configuration forms.
     */
    public function UIExportDockerSetup(string $Broker, string $BaseTopic, string $Adapter, string $Coordinator, string $Username = '', string $Password = '', bool $Mqtt5 = false): string
    {
        $setup = $this->GetInstallationSettings($Broker, $BaseTopic, $Adapter, $Coordinator);
        if (is_string($setup)) {
            return $setup;
        }

        $mqtt = ['server: ' . $this->QuoteSetupYaml($setup['broker']), 'base_topic: ' . $this->QuoteSetupYaml($setup['baseTopic'])];
        if ($Mqtt5) {
            $mqtt[] = 'version: 5';
        }

        $configuration = [
            'version: 5',
            'mqtt:',
            '  ' . implode("\n  ", $mqtt),
            'serial:',
            '  adapter: ' . $this->QuoteSetupYaml($setup['adapter']),
            '  port: ' . $this->QuoteSetupYaml($setup['usbDevice'] !== '' ? '/dev/ttyACM0' : $setup['serialPort']),
            'advanced:',
            '  network_key: GENERATE',
            '  pan_id: GENERATE',
            '  ext_pan_id: GENERATE',
            'frontend:',
            '  enabled: true'
        ];
        $files = [
            'compose.yaml'             => $this->BuildDockerCompose($setup['usbDevice']),
            'data/configuration.yaml'  => implode("\n", $configuration) . "\n"
        ];

        return 'data:application/zip;base64,' . base64_encode($this->BuildSetupZip($files));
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

    protected function SearchBridges(array $Config): ?array
    {
        $this->lastBridgeSearchConnectionFailed = false;
        $clientId = IPS_GetName(0) . IPS_GetLicensee();
        $host = $Config['Host'];
        $address = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $host . ']' : $host;
        $mqtt = new \Zigbee2MQTT\phpMQTT($address, $Config['Port'], $clientId);
        if ($Config['UseSSL']) {
            $verifyPeer = (bool) ($Config['VerifyPeer'] ?? true);
            $verifyHost = (bool) ($Config['VerifyHost'] ?? true);
            $sslOptions = [
                'verify_peer'      => $verifyPeer,
                'verify_peer_name' => $verifyHost,
                'allow_self_signed'=> !$verifyPeer,
                'SNI_enabled'      => true
            ];
            if ($verifyHost) {
                $sslOptions['peer_name'] = trim($host, '[]');
            }
            foreach (['CAFile' => 'cafile', 'CertificateFile' => 'local_cert', 'KeyFile' => 'local_pk', 'KeyPassword' => 'passphrase'] as $setting => $option) {
                if (($Config[$setting] ?? '') !== '') {
                    $sslOptions[$option] = $Config[$setting];
                }
            }
            $mqtt->setSslContextOptions(['ssl' => $sslOptions]);
        }
        $topics = [];
        $mqtt->limitDuration(5.0);
        try {
            if (!$mqtt->connect(true, null, $Config['UserName'], $Config['Password'])) {
                $this->lastBridgeSearchConnectionFailed = true;
                return null;
            }
            $mqtt->subscribe(['+/bridge/state' => 0]);
            // Retained-Nachrichten innerhalb des Restbudgets sammeln, auch bei mehr als fünf Bridges.
            $mqtt->limitDuration(1.0);
            while (($result = $mqtt->proc(false)) !== false) {
                if (!\is_array($result)) {
                    continue;
                }
                $this->SendRedactedDebug('Receive ' . $result[0], $result[1]);
                if ($result[1] === 'online' || (json_decode($result[1], true)['state'] ?? '') === 'online') {
                    $topics[] = strstr($result[0], '/', true);
                }
            }
        } catch (\RuntimeException $error) {
            $this->SendSafeDebugException('Discovery', $error, 8192, Zigbee2MQTT\PayloadPrivacy::DEBUG_KEYS);
            $this->lastBridgeSearchConnectionFailed = $topics === [];
        } finally {
            $mqtt->close();
        }

        return $topics ? array_values(array_unique($topics)) : null;
    }

    private function GetInstallationSettings(string $broker, string $baseTopic, string $adapter, string $coordinator): array|string
    {
        $broker = trim($broker);
        $baseTopic = trim($baseTopic);
        $coordinator = trim($coordinator);

        if (!$this->IsInstallationAddress($broker, ['mqtt', 'mqtts'])) {
            return $this->Translate('Enter an MQTT broker address such as mqtt://broker:1883.');
        }
        if (str_starts_with($baseTopic, '$') || preg_match('~\A[^/+#\p{C}\p{Z}]+\z~u', $baseTopic) !== 1) {
            return $this->Translate('Enter a single MQTT topic level without wildcards, such as zigbee2mqtt.');
        }
        if (!\in_array($adapter, ['zstack', 'ember', 'deconz', 'zigate', 'zboss'], true)) {
            return $this->Translate('Select the coordinator adapter type.');
        }

        $usb = preg_match('~\A/dev/(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*\z~', $coordinator) === 1;
        if (!$usb && !$this->IsInstallationAddress($coordinator, ['tcp'], true)) {
            return $this->Translate('Enter a Linux device path under /dev or a network address such as tcp://coordinator:6638.');
        }

        return [
            'broker'     => $broker,
            'baseTopic'  => $baseTopic,
            'adapter'    => $adapter,
            'serialPort' => $coordinator,
            'usbDevice'  => $usb ? $coordinator : ''
        ];
    }

    private function BuildDockerCompose(string $usbDevice, array $environment = []): string
    {
        $lines = [
            'services:',
            '  zigbee2mqtt:',
            '    image: ghcr.io/koenkk/zigbee2mqtt:2',
            '    restart: unless-stopped',
            '    volumes:',
            '      - ./data:/app/data',
            '    ports:',
            '      - "127.0.0.1:8080:8080"'
        ];
        if ($environment !== []) {
            $lines[] = '    environment:';
            foreach ($environment as $key => $value) {
                $lines[] = '      ' . $key . ': ' . $this->QuoteSetupYaml(str_replace('$', '$$', $value));
            }
        }
        if ($usbDevice !== '') {
            $lines[] = '    devices:';
            $lines[] = '      - ' . $this->QuoteSetupYaml($usbDevice . ':/dev/ttyACM0');
        }

        return implode("\n", $lines) . "\n";
    }

    private function QuoteSetupYaml(string $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** Stores the small setup files in memory so the password never needs a temporary file. */
    private function BuildSetupZip(array $files): string
    {
        $entries = '';
        $directory = '';
        $dosDate = 0x21; // 1980-01-01, the earliest date representable in a ZIP entry.
        foreach ($files as $name => $content) {
            $offset = strlen($entries);
            $size = strlen($content);
            $nameSize = strlen($name);
            $checksum = crc32($content);
            // Local header and central directory record for an uncompressed ZIP entry.
            $entries .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0, 0, 0, $dosDate, $checksum, $size, $size, $nameSize, 0) . $name . $content;
            $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 0x0314, 20, 0, 0, 0, $dosDate, $checksum, $size, $size, $nameSize, 0, 0, 0, 0, 0100600 << 16, $offset) . $name;
        }
        $count = count($files);
        return $entries . $directory . pack('VvvvvVVv', 0x06054B50, 0, 0, $count, $count, strlen($directory), strlen($entries), 0);
    }

    private function IsInstallationAddress(string $address, array $schemes, bool $requirePort = false): bool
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
                $manualBroker = $this->IsManualBrokerSplitter((int) $SplitterId);
                foreach ($this->UniqueDiscoveryTopics($Topics) as $Topic) {
                    if ($manualBroker) {
                        $KnownManualTopics[] = $Topic;
                    }
                    $instanceID = $this->ResolveDiscoveredConfigurator($Form, $IPSConfigurators, $Topic, (int) $SplitterId);
                    if ($instanceID === null) {
                        continue;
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
                    $value['gateway'] = $this->FormatGateway((int) $SplitterId);
                    $value['create'] = [
                        [
                            'moduleID'      => self::GUID_MODULE_CONFIGURATOR,
                            'configuration' => [
                                self::MQTT_BASE_TOPIC    => $instanceID ? IPS_GetProperty($instanceID, self::MQTT_BASE_TOPIC) : $Topic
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
        foreach ($this->UniqueDiscoveryTopics($this->ManuelTopics) as $Topic) {
            if (in_array($Topic, $KnownManualTopics, true)) {
                //skip found topics
                continue;
            }
            $instanceID = $this->ResolveDiscoveredConfigurator($Form, $IPSConfigurators, $Topic);
            if ($instanceID === null) {
                continue;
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
            $value['gateway'] = $instanceID ? $this->FormatGateway(IPS_GetInstance($instanceID)['ConnectionID'])
                : $this->Translate('External broker') . ' (MQTT 3.1.1)';
            $value['create'] = [
                [
                    'moduleID'      => self::GUID_MODULE_CONFIGURATOR,
                    'configuration' => [
                        self::MQTT_BASE_TOPIC    => $instanceID ? IPS_GetProperty($instanceID, self::MQTT_BASE_TOPIC) : $Topic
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
            $Values[$Candidate['row']]['create'][0]['configuration'][self::MQTT_BASE_TOPIC] = IPS_GetProperty($Candidate['id'], self::MQTT_BASE_TOPIC);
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
            $value['gateway'] = $this->FormatGateway(IPS_GetInstance($instanceID)['ConnectionID']);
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
                $this->SendSafeDebugException('RefreshDiscoveryCache', $e, 8192, Zigbee2MQTT\PayloadPrivacy::DEBUG_KEYS);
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

    private function UniqueDiscoveryTopics(array $topics): array
    {
        $normalized = array_map(self::NormalizeMQTTBaseTopic(...), $topics);
        return array_unique(array_diff($normalized, ['']));
    }

    /** Mehrdeutige Treffer weder neu anlegen noch als Verschiebeziel oder -quelle anbieten. */
    private function ResolveDiscoveredConfigurator(array &$form, array &$available, string $topic, ?int $gateway = null): ?int
    {
        $matches = $this->MatchingConfigurators($topic, $available, $gateway);
        foreach ($matches as $id) {
            unset($available[$id]);
        }
        if (\count($matches) <= 1) {
            return $matches[0] ?? 0;
        }
        $connection = $gateway === null ? $this->Translate('External broker') : $this->FormatGateway($gateway) . ' (#' . $gateway . ')';
        $form['elements'][] = [
            'type'    => 'Label',
            'caption' => sprintf($this->Translate('Multiple configurators for %s and base topic "%s". Check the existing instances before creating another one.'), $connection, $topic)
                . "\n" . $this->MQTTAssignmentNames($matches)
        ];
        return null;
    }

    private function MatchingConfigurators(string $topic, array $configurators, ?int $splitterID = null): array
    {
        if ($splitterID !== null) {
            return $this->MatchingMQTTInstances(array_keys($configurators, $topic, true), $splitterID, $topic);
        }
        // Für einen externen Broker gibt es noch keine ausgewählte Gateway-ID.
        $matches = [];
        foreach ($configurators as $instanceID => $baseTopic) {
            if ($baseTopic !== $topic || !IPS_InstanceExists($instanceID)) {
                continue;
            }
            $parentID = IPS_GetInstance($instanceID)['ConnectionID'];
            if ($this->IsManualBrokerSplitter($parentID)) {
                $matches[] = $instanceID;
            }
        }
        return $matches;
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

    private function FormatGateway(int $splitterID): string
    {
        if (!$splitterID || !IPS_InstanceExists($splitterID)) {
            return '';
        }
        $name = IPS_GetName($splitterID);
        $moduleID = IPS_GetInstance($splitterID)['ModuleInfo']['ModuleID'];
        $type = match (true) {
            $moduleID === self::GUID_MQTT_CLIENT           => 'MQTT 3.1.1',
            isset(self::MQTT5_SOCKET_BY_CLIENT[$moduleID]) => 'MQTT 5',
            $moduleID === self::GUID_MQTT_SERVER           => $this->Translate('MQTT Server'),
            default                                        => ''
        };
        return $type !== '' && $name !== $type ? $name . ' (' . $type . ')' : $name;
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
            $ConfiguratorList[$InstanceID] = $this->MQTTBaseTopic($InstanceID);
        }
        return $ConfiguratorList;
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
            $moduleID = IPS_GetInstance($SplitterId)['ModuleInfo']['ModuleID'];
            if ($moduleID === self::GUID_MQTT_SERVER) {
                $FoundTopics = $this->FindRetainedBridgeTopics($SplitterId);
                if (\count($FoundTopics)) {
                    $Topics[$SplitterId] = $FoundTopics;
                }
                continue;
            }
            if (self::HasMqtt5TopicDiscovery($moduleID)) {
                $foundTopics = $this->FindMqtt5BridgeTopics($SplitterId);
                if ($foundTopics !== []) {
                    $Topics[$SplitterId] = $foundTopics;
                }
                continue;
            }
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
        foreach ([self::GUID_MQTT_CLIENT, ...array_keys(self::MQTT5_SOCKET_BY_CLIENT)] as $clientModuleID) {
            if (!IPS_ModuleExists($clientModuleID)) {
                continue;
            }
            foreach (IPS_GetInstanceListByModuleID($clientModuleID) as $mqttInstanceId) {
                if (self::HasMqtt5TopicDiscovery($clientModuleID)) {
                    $MqttSplitter[$mqttInstanceId] = [];
                    continue;
                }
                $broker = $this->GetMqttClientBroker($mqttInstanceId);
                if ($broker !== null) {
                    $MqttSplitter[$mqttInstanceId] = $broker;
                }
            }
        }
        $this->SendRedactedDebug('MQTTSplitter', $MqttSplitter);
        return $MqttSplitter;
    }

    private static function HasMqtt5TopicDiscovery(string $moduleID): bool
    {
        return isset(self::MQTT5_SOCKET_BY_CLIENT[$moduleID])
            && (self::SupportsTopicObservers() || function_exists('MOSQ5_GetZigbeeBridgeTopics'));
    }

    private static function SupportsTopicObservers(): bool
    {
        return function_exists('MOSQ5_RegisterTopicObserver') && function_exists('MOSQ5_GetObservedMessages');
    }

    private function ConfigureTopicObservers(bool $register): void
    {
        if (!self::SupportsTopicObservers()) {
            return;
        }
        foreach (array_keys(self::MQTT5_SOCKET_BY_CLIENT) as $moduleID) {
            if (!IPS_ModuleExists($moduleID)) {
                continue;
            }
            foreach (IPS_GetInstanceListByModuleID($moduleID) as $gateway) {
                try {
                    if ($register) {
                        $this->ObserveBridgeTopics($gateway);
                    } elseif (function_exists('MOSQ5_UnregisterTopicObserver')) {
                        MOSQ5_UnregisterTopicObserver($gateway, $this->ObserverName());
                    }
                } catch (\Throwable) {
                    // Beim Laden oder Entfernen einer Bibliothek kann der Client noch nicht bereit sein.
                    $this->SendDebug('MQTT 5 Discovery', 'Topic observer unavailable.', 0);
                }
            }
        }
    }

    private function ObserverName(): string
    {
        return 'Z2M.Discovery.' . $this->InstanceID;
    }

    private function ObserveBridgeTopics(int $gateway): bool
    {
        return MOSQ5_RegisterTopicObserver($gateway, $this->ObserverName(), '+/bridge/state');
    }

    private function ReadObserverSnapshot(int $gateway): ?array
    {
        if (!function_exists('MOSQ5_GetTopicObserverSnapshot')) {
            return null;
        }
        try {
            $snapshot = MOSQ5_GetTopicObserverSnapshot($gateway, $this->ObserverName());
            return is_array($snapshot) ? $snapshot : null;
        } catch (\Throwable) {
            $this->SendDebug('MQTT 5 Discovery', 'Topic snapshot unavailable.', 0);
            return null;
        }
    }

    /** Ein erfolgreicher Snapshot enthält auch frühere Meldungen. Eine leere Antwort ist verbindlich. */
    private function FindMqtt5BridgeTopics(int $gateway): array
    {
        $states = [];
        $snapshot = null;
        try {
            if (self::SupportsTopicObservers() && $this->ObserveBridgeTopics($gateway)) {
                $snapshot = $this->ReadObserverSnapshot($gateway);
                foreach ($snapshot ?? MOSQ5_GetObservedMessages($gateway, $this->ObserverName()) as $message) {
                    $topic = $message['Topic'] ?? null;
                    $hex = $message['PayloadHex'] ?? null;
                    if (!is_string($topic) || !preg_match('~^([^/+#\x00]+)/bridge/state$~D', $topic, $matches)
                        || !is_string($hex) || strlen($hex) > 2048 || strlen($hex) % 2 !== 0 || ($hex !== '' && !ctype_xdigit($hex))) {
                        continue;
                    }
                    $raw = hex2bin($hex);
                    $state = json_decode($raw, true)['state'] ?? $raw;
                    $states[$matches[1]] = $state === 'online'
                        && (($message['ExpiresAt'] ?? 0) === 0 || $message['ExpiresAt'] > time());
                }
            }
        } catch (\Throwable) {
            $this->SendDebug('MQTT 5 Discovery', 'Topic observer unavailable.', 0);
        }
        if ($snapshot === null && function_exists('MOSQ5_GetZigbeeBridgeTopics')) {
            try {
                foreach (MOSQ5_GetZigbeeBridgeTopics($gateway) as $topic) {
                    if (is_string($topic) && preg_match('~^[^/+#\x00]+$~D', $topic)) {
                        $states[$topic] ??= true;
                    }
                }
            } catch (\Throwable) {
                $this->SendDebug('MQTT 5 Discovery', 'The gateway state is unavailable.', 0);
            }
        }
        return array_map('strval', array_keys(array_filter($states)));
    }

    private function GetMqttClientBroker(int $splitterID): ?array
    {
        $splitter = IPS_GetInstance($splitterID);
        $moduleID = $splitter['ModuleInfo']['ModuleID'];
        $socketModule = $moduleID === self::GUID_MQTT_CLIENT
            ? self::GUID_CLIENT_SOCKET
            : (self::MQTT5_SOCKET_BY_CLIENT[$moduleID] ?? null);
        $socketID = $splitter['ConnectionID'];
        if ($socketModule === null || !$socketID || !IPS_InstanceExists($socketID)
            || IPS_GetInstance($socketID)['ModuleInfo']['ModuleID'] !== $socketModule) {
            return null;
        }
        $client = json_decode(IPS_GetConfiguration($splitterID), true);
        $socket = json_decode(IPS_GetConfiguration($socketID), true);
        $host = trim((string) ($socket['Host'] ?? ''));
        if ($host === '') {
            return null;
        }
        $broker = [
            'Host'     => $host,
            'Port'     => $socket['Port'],
            'UseSSL'   => $socket['UseTLS'] ?? $socket['UseSSL'] ?? false,
            'UserName' => $client['Username'] ?? $client['UserName'] ?? '',
            'Password' => $client['Password'] ?? ''
        ];
        return isset(self::MQTT5_SOCKET_BY_CLIENT[$moduleID])
            ? $broker + array_intersect_key($socket, array_flip(['VerifyPeer', 'VerifyHost', 'CAFile', 'CertificateFile', 'KeyFile', 'KeyPassword']))
            : $broker;
    }

    /**
     * Gibt strukturierte Debugdaten aus, nachdem Zugangsdaten rekursiv maskiert wurden.
     */
    private function SendRedactedDebug(string $message, mixed $data): void
    {
        $this->SendSafeDebug($message, $this->RedactSensitiveDebugData($data), 8192, Zigbee2MQTT\PayloadPrivacy::DEBUG_KEYS);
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
            if (\is_string($key) && $this->IsSensitiveBrokerKey($key)) {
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
     * Ergänzt die Standardmaskierung um brokerspezifische Endungen.
     */
    private function IsSensitiveBrokerKey(string $key): bool
    {
        $normalizedKey = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key));
        foreach (
            [
                'username',
                'passphrase',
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

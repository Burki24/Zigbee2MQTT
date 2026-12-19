<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/BufferHelper.php';
require_once dirname(__DIR__) . '/libs/SemaphoreHelper.php';
require_once dirname(__DIR__) . '/libs/MQTTHelper.php';

/**
 * Erkennt Zigbee2MQTT-Geräte und -Gruppen und ordnet sie vorhandenen Symcon-Instanzen zu.
 */
class Zigbee2MQTTConfigurator extends IPSModuleStrict
{
    use \Zigbee2MQTT\BufferHelper;
    use \Zigbee2MQTT\Semaphore;
    use \Zigbee2MQTT\SendData;

    /**
     * Kurzer Timeout fuer die reine Konfigurator-Uebersicht.
     *
     * Detail-, Backup- und Wartungsfunktionen verwenden weiterhin die laengeren
     * fachlichen Timeouts aus den Modulkonstanten. Die Startansicht des
     * Konfigurators darf dagegen nicht mehrere lange Listen-Timeouts sammeln,
     * wenn die Symcon-Extension bei frischen Installationen noch nicht aktuell ist.
     */
    private const TIMEOUT_CONFIGURATOR_QUICK_REQUEST = 5000;
    private const CACHE_TTL = 60;
    private const REFRESH_TIMER = 'RefreshConfigurator';

    /** @var array $DeviceValues */
    private static $DeviceValues = [
        'name'               => '',
        'id'                 => '',
        'parent'             => '',
        'instanceID'         => 0,
        'ieee_address'       => '',
        'topic'              => '',
        'networkAddress'     => '',
        'type'               => '',
        'vendor'             => '',
        'modelID'            => '',
        'description'        => '',
        'power_source'       => ''
    ];
    /** @var array $GroupValues */
    private static $GroupValues = [
        'name'               => '',
        'id'                 => '',
        'parent'             => '',
        'instanceID'         => 0,
        'ID'                 => 0,
        'topic'              => '',
        'DevicesCount'       => ''
    ];

    /**
     * Initialisiert Eigenschaften, Attribute und Timer der Configurator-Instanz.
     *
     * @return void
     *
     * @uses IPSModule::Create()
     * @uses IPSModule::RegisterPropertyString()
     */
    public function Create(): void
    {
        //Never delete this line!
        parent::Create();
        $this->RegisterAttributeInteger(self::ATTRIBUTE_TRANSACTION_ID_HIGH_WATER_MARK, 0);
        $this->RegisterPropertyString(self::MQTT_BASE_TOPIC, '');
        $this->RegisterTimer(self::REFRESH_TIMER, 0, "@IPS_RequestAction(\$_IPS['TARGET'], 'RefreshConfigurator', true);");
        // Init Buffers
        $this->ClearTransactionData();
    }

    /**
     * ApplyChanges
     *
     * @return void
     *
     * @uses IPSModule::ApplyChanges()
     * @uses IPSModule::ReadPropertyString()
     * @uses IPSModule::SetReceiveDataFilter()
     * @uses IPSModule::SetStatus()
     * @uses IPSModule::SendDebug()
     * @uses preg_quote()
     * @uses empty()
     */
    public function ApplyChanges(): void
    {
        $this->ClearTransactionData();

        //Never delete this line!
        parent::ApplyChanges();
        $this->SetTimerInterval(self::REFRESH_TIMER, 0);
        $this->Multi_ConfiguratorCache = [];
        $this->ConfiguratorForceRefresh = false;
        $this->ConfiguratorScheduled = false;

        $BaseTopic = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        if (empty($BaseTopic)) {
            $this->SetStatus(IS_INACTIVE);
            $this->SetReceiveDataFilter('NOTHING_TO_RECEIVE'); //block all
            return;
        }
        $this->SetStatus(IS_ACTIVE);
        //Setze Filter für ReceiveData
        $Filter1 = preg_quote('"Topic":"' . $BaseTopic . '/bridge/response/options');
        $Filter2 = preg_quote('"Topic":"' . $BaseTopic . self::SYMCON_EXTENSION_LIST_RESPONSE . 'getDevicesLight');
        $Filter3 = preg_quote('"Topic":"' . $BaseTopic . self::SYMCON_EXTENSION_LIST_RESPONSE . 'getGroups');
        $this->SendDebug('Filter', '.*(' . $Filter1 . '|' . $Filter2 . '|' . $Filter3 . ').*', 0);
        $this->SetReceiveDataFilter('.*(' . $Filter1 . '|' . $Filter2 . '|' . $Filter3 . ').*');
    }

    /**
     * RequestAction
     *
     * @param  string $ident
     * @param  mixed $value
     *
     * @return void
     *
     * @uses Zigbee2MQTTConfigurator::ReloadForm();
     */
    public function RequestAction(string $ident, mixed $value): void
    {
        switch ($ident) {
            case self::REFRESH_TIMER:
                $this->RefreshConfigurator();
                break;
            case 'ReloadForm':
                $cache = $this->Multi_ConfiguratorCache;
                if (\is_array($cache)) {
                    unset($cache['checked']);
                    $this->Multi_ConfiguratorCache = $cache;
                }
                $this->ConfiguratorForceRefresh = true;
                $this->ReloadForm();
                break;
        }
    }

    /**
     * GetConfigurationForm
     *
     * @return string
     *
     * @uses IPSModule::GetStatus()
     * @uses IPSModule::HasActiveParent()
     * @uses IPSModule::SendDebug()
     * @uses IPSModule::ReadPropertyString()
     * @uses IPSModule::Translate()
     * @uses Zigbee2MQTTConfigurator::RequestOptions()
     * @uses Zigbee2MQTTConfigurator::GetIPSInstancesByIEEE()
     * @uses Zigbee2MQTTConfigurator::GetIPSInstancesByBaseTopic()
     * @uses Zigbee2MQTTConfigurator::GetIPSInstancesByGroupId()
     * @uses Zigbee2MQTTConfigurator::AddParentElement()
     * @uses IPS_GetKernelRunlevel()
     * @uses IPS_GetInstance()
     * @uses IPS_GetConfiguration()
     * @uses IPS_GetName()
     * @uses IPS_GetProperty()
     * @uses json_decode()
     * @uses json_encode()
     * @uses file_get_contents()
     * @uses count()
     * @uses explode()
     * @uses isset()
     * @uses unset()
     * @uses empty()
     * @uses array_key_first()
     * @uses array_merge()
     * @uses array_push()
     * @uses array_pop()
     */
    public function GetConfigurationForm(): string
    {
        return \Zigbee2MQTT\ModuleUpdateGuard::Execute(
            fn (): string => $this->GetConfigurationFormWithAvailableInstanceInterface(),
            '{}'
        );
    }

    /**
     * ReceiveData
     *
     * @param  string $JSONString
     *
     * @return string
     *
     * @uses IPSModule::GetStatus()
     * @uses IPSModule::SendDebug()
     * @uses IPSModule::ReadPropertyString()
     * @uses Zigbee2MQTTConfigurator::UpdateTransaction()
     * @uses json_decode()
     * @uses Zigbee2MQTTConfigurator::DecodePayload()
     * @uses empty()
     * @uses isset()
     * @uses strpos()
     */
    public function ReceiveData(string $JSONString): string
    {
        return \Zigbee2MQTT\ModuleUpdateGuard::Execute(
            fn (): string => $this->ReceiveDataWithAvailableInstanceInterface($JSONString),
            ''
        );
    }

    protected function getTime(): int
    {
        return time();
    }

    /**
     * Baut das Configurator-Formular nach Aktivierung des Reload-Schutzes auf.
     */
    private function GetConfigurationFormWithAvailableInstanceInterface(): string
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        if (($this->GetStatus() == IS_CREATING) || (IPS_GetKernelRunlevel() != KR_READY)) {
            return json_encode($Form);
        }
        if (!$this->HasActiveParent()) {
            $Form['actions'][0]['expanded'] = false;
            $Form['actions'][1]['expanded'] = false;
            $Form['actions'][] = [
                'type'  => 'PopupAlert',
                'popup' => [
                    'items' => [[
                        'type'    => 'Label',
                        'caption' => $this->Translate('Instance has no active parent.')
                    ]]
                ]
            ];
            $this->SendDebug('Form', json_encode($Form), 0);
            return json_encode($Form);
        }
        $BaseTopic = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);

        if (empty($BaseTopic)) {
            $this->SendDebug('Form', json_encode($Form), 0);
            return json_encode($Form);
        }
        $snapshot = $this->ReadConfiguratorSnapshot();
        $expired = ($snapshot['checked'] ?? 0) < $this->getTime() - self::CACHE_TTL;
        if ($expired && !$this->ConfiguratorScheduled && !$this->ConfiguratorRunning) {
            $this->SetTimerInterval(self::REFRESH_TIMER, 100);
            $this->ConfiguratorScheduled = true;
        }
        $currentDevices = $this->IsCurrentList($snapshot, 'devices');
        $currentGroups = $this->IsCurrentList($snapshot, 'groups');
        $status = match (true) {
            $expired                            => 'Showing local data. Updating in the background.',
            !($snapshot['online'] ?? false)     => 'Zigbee2MQTT does not respond!',
            !$currentDevices || !$currentGroups => 'Some lists are unavailable or outdated.',
            default                             => 'Lists are up to date.'
        };
        $Form['elements'][] = ['type' => 'Label', 'caption' => $this->Translate($status)];
        $Form['elements'][] = [
            'type'    => 'Button', 'caption' => $this->Translate('Refresh lists'),
            'onClick' => 'IPS_RequestAction($id, "ReloadForm", true);'
        ];
        $Devices = $this->NormalizeDevices($snapshot['devices']['list'] ?? []);
        $Groups = $this->NormalizeGroups($snapshot['groups']['list'] ?? []);
        $Form['actions'][0]['items'][1]['visible'] = $Devices === [];
        $this->SendDebug('NetworkDevices', 'Count: ' . \count($Devices), 0);
        $IPSDevicesByIEEE = $this->GetIPSInstancesByIEEE(); // ALLE Device-Instanzen mit IEEE holen
        $this->SendDebug('IPS Devices IEEE', json_encode($IPSDevicesByIEEE), 0);
        $IPSDevicesByTopic = $this->GetIPSInstancesByBaseTopic(self::GUID_MODULE_DEVICE, $BaseTopic); // Nur Device-Instanzen mit gleichem BaseTopic holen
        $IPSGroupByTopic = $this->GetIPSInstancesByBaseTopic(self::GUID_MODULE_GROUP, $BaseTopic);
        // Include locally configured names even when the network snapshot is stale or already renamed.
        $ambiguousNames = array_filter(array_unique(array_merge(
            $IPSDevicesByTopic,
            $IPSGroupByTopic,
            array_column($Devices, 'friendly_name'),
            array_column($Groups, 'friendly_name')
        )), static fn (mixed $name): bool => \is_string($name) && self::IsAmbiguousFriendlyName($name));
        if ($ambiguousNames !== []) {
            $Form['elements'][] = [
                'type'    => 'Label',
                'caption' => $this->Translate('These MQTT names may cause commands to reach the wrong target. Review them before upgrading Zigbee2MQTT.')
            ];
            foreach ($ambiguousNames as $name) {
                $Form['elements'][] = ['type' => 'Label', 'caption' => $name];
            }
        }
        $this->SendDebug('IPS Devices Topic', json_encode($IPSDevicesByTopic), 0);
        $paths = [];
        $primaryIndex = $this->BuildInstanceIndex($IPSDevicesByIEEE);
        $topicIndex = $this->BuildInstanceIndex($IPSDevicesByTopic);
        $valuesDevices = [];
        $valueId = 1;

        foreach ($Devices as $device) { // Geräte von Z2M durchgehen
            if ($device['type'] === 'Coordinator') {
                continue;
            }

            $value = self::$DeviceValues; // Array leeren
            $Location = explode('/', $device['friendly_name']);
            $Name = array_pop($Location);
            $instanceID = $this->TakeInstance($primaryIndex, $device['ieeeAddr'], $IPSDevicesByIEEE)
                ?: $this->TakeInstance($topicIndex, $device['friendly_name'], $IPSDevicesByTopic);
            if ($instanceID) {
                unset($IPSDevicesByIEEE[$instanceID], $IPSDevicesByTopic[$instanceID]);
            }
            if ($instanceID) {
                $value['name'] = IPS_GetName($instanceID);
                $value['instanceID'] = $instanceID;

            } else {
                $value['name'] = $Name;
                $value['instanceID'] = 0;
            }
            $value['parent'] = $this->AddParentElement($valueId, $valuesDevices, $Location, self::$DeviceValues, $paths);
            $value['id'] = $valueId++;
            $value['ieee_address'] = $device['ieeeAddr'];
            $value['topic'] = $device['friendly_name'];
            $value['networkAddress'] = $device['networkAddress'];
            $value['type'] = $device['type'];
            $value['vendor'] = $device['vendor'] ?? $this->Translate('Unknown');
            $value['modelID'] = $device['modelID'] ?? $this->Translate('Unknown');
            $value['description'] = $device['description'] ?? $this->Translate('Unknown');
            $value['power_source'] = isset($device['powerSource']) ? $this->Translate($device['powerSource']) : $this->Translate('Unknown');
            // The create descriptor also marks an existing instance as still discovered by the configurator.
            $value['create'] = [
                'moduleID'      => self::GUID_MODULE_DEVICE,
                'location'      => $Location,
                'configuration' => [
                    self::MQTT_BASE_TOPIC    => $BaseTopic,
                    self::MQTT_TOPIC         => $device['friendly_name'],
                    'IEEE'                   => $device['ieeeAddr']
                ]
            ];
            if (!$instanceID && !$currentDevices) {
                unset($value['create']);
            }
            $paths[$value['topic']] ??= $value['id'];
            $valuesDevices[] = $value;
        }
        foreach ($IPSDevicesByIEEE as $instanceID => $IEEE) { // Nur die restlichen IEEE Einträge anzeigen welche an unserem Splitter hängen
            if ((IPS_GetInstance($instanceID)['ConnectionID'] != IPS_GetInstance($this->InstanceID)['ConnectionID']) ||
            (IPS_GetProperty($instanceID, self::MQTT_BASE_TOPIC) != $BaseTopic)) {
                continue;
            }
            $Topic = '';
            if (isset($IPSDevicesByTopic[$instanceID])) { // wenn auch in IPSDevicesByTopic vorhanden, hier löschen
                $Topic = $IPSDevicesByTopic[$instanceID];
                unset($IPSDevicesByTopic[$instanceID]);
            }
            $Location = explode('/', $Topic);
            array_pop($Location);
            $valuesDevices[] = [
                'name'               => IPS_GetName($instanceID),
                'id'                 => $valueId++,
                'parent'             => $this->AddParentElement($valueId, $valuesDevices, $Location, self::$DeviceValues, $paths),
                'instanceID'         => $instanceID,
                'ieee_address'       => $IEEE,
                'topic'              => $Topic,
                'networkAddress'     => '',
                'type'               => '',
                'vendor'             => '',
                'modelID'            => '',
                'description'        => '',
                'power_source'       => ''

            ];
        }
        foreach ($IPSDevicesByTopic as $instanceID => $Topic) { // Die restlichen Einträge der Topic Liste unserer Instanzen (also mit gleichem BaseTopic) anzeigen
            $Location = explode('/', $Topic);
            array_pop($Location);
            $valuesDevices[] = [
                'name'               => IPS_GetName($instanceID),
                'id'                 => $valueId++,
                'parent'             => $this->AddParentElement($valueId, $valuesDevices, $Location, self::$DeviceValues, $paths),
                'instanceID'         => $instanceID,
                'ieee_address'       => @IPS_GetProperty($instanceID, 'IEEE'),
                'topic'              => $Topic,
                'networkAddress'     => '',
                'type'               => '',
                'vendor'             => '',
                'modelID'            => '',
                'description'        => '',
                'power_source'       => ''

            ];
        }

        //Groups
        $this->SendDebug('NetworkGroups', 'Count: ' . \count($Groups), 0);
        $IPSGroupById = $this->GetIPSInstancesByGroupId(); // Alle Gruppen Instanzen holen wo BaseTopic und Splitter zu uns passen
        $this->SendDebug('IPS Group Id', json_encode($IPSGroupById), 0);
        $this->SendDebug('IPS Group Topic', json_encode($IPSGroupByTopic), 0);

        $paths = [];
        $primaryIndex = $this->BuildInstanceIndex($IPSGroupById);
        $topicIndex = $this->BuildInstanceIndex($IPSGroupByTopic);
        $valuesGroups = [];
        $valueId = 1;
        foreach ($Groups as $group) {
            $value = []; //Array leeren
            $instanceID = $this->TakeInstance($primaryIndex, $group['ID'], $IPSGroupById)
                ?: $this->TakeInstance($topicIndex, $group['friendly_name'], $IPSGroupByTopic);
            if ($instanceID) {
                unset($IPSGroupById[$instanceID], $IPSGroupByTopic[$instanceID]);
            }
            $Location = explode('/', $group['friendly_name']);
            $Name = array_pop($Location);
            if ($instanceID) {
                $value['name'] = IPS_GetName($instanceID);
                $value['instanceID'] = $instanceID;

            } else {
                $value['name'] = $Name;
                $value['instanceID'] = 0;
            }
            $value['parent'] = $this->AddParentElement($valueId, $valuesGroups, $Location, self::$GroupValues, $paths);
            $value['id'] = $valueId++;
            $value['ID'] = $group['ID'];
            $value['topic'] = $group['friendly_name'];
            $value['DevicesCount'] = (string) count($group['devices']);
            // The create descriptor also marks an existing instance as still discovered by the configurator.
            $value['create'] = [
                'moduleID'      => self::GUID_MODULE_GROUP,
                'location'      => $Location,
                'configuration' => [
                    self::MQTT_BASE_TOPIC    => $BaseTopic,
                    self::MQTT_TOPIC         => $group['friendly_name'],
                    'GroupId'                => $group['ID']
                ]
            ];
            if (!$instanceID && !$currentGroups) {
                unset($value['create']);
            }
            $paths[$value['topic']] ??= $value['id'];
            $valuesGroups[] = $value;
        }
        foreach ($IPSGroupById as $instanceID => $ID) {
            $Topic = '';
            if (isset($IPSGroupByTopic[$instanceID])) { //wenn auch in IPSGroupByTopic vorhanden, hier löschen
                $Topic = $IPSGroupByTopic[$instanceID];
                unset($IPSGroupByTopic[$instanceID]);
            }
            $Location = explode('/', $Topic);
            array_pop($Location);
            $valuesGroups[] = [
                'name'                  => IPS_GetName($instanceID),
                'id'                    => $valueId++,
                'parent'                => $this->AddParentElement($valueId, $valuesGroups, $Location, self::$GroupValues, $paths),
                'instanceID'            => $instanceID,
                'ID'                    => $ID,
                'topic'                 => $Topic,
                'DevicesCount'          => ''

            ];
        }
        foreach ($IPSGroupByTopic as $instanceID => $Topic) {
            $Location = explode('/', $Topic);
            array_pop($Location);
            $valuesGroups[] = [
                'name'                  => IPS_GetName($instanceID),
                'id'                    => $valueId++,
                'parent'                => $this->AddParentElement($valueId, $valuesGroups, $Location, self::$GroupValues, $paths),
                'instanceID'            => $instanceID,
                'ID'                    => @IPS_GetProperty($instanceID, 'GroupId'),
                'topic'                 => $Topic,
                'DevicesCount'          => ''

            ];
        }

        $Form['actions'][0]['items'][0]['values'] = $valuesDevices;
        $Form['actions'][0]['items'][0]['rowCount'] = (count($valuesDevices) > 15 ? 15 : count($valuesDevices) + 1);
        $Form['actions'][1]['items'][0]['values'] = $valuesGroups;
        $Form['actions'][1]['items'][0]['rowCount'] = (count($valuesGroups) > 15 ? 15 : count($valuesGroups) + 1);
        $json = json_encode($Form);
        $this->SendDebug('Form', $json, 0);
        return $json;
    }

    /**
     * Verarbeitet Configurator-Nachrichten nach Aktivierung des Reload-Schutzes.
     */
    private function ReceiveDataWithAvailableInstanceInterface(string $JSONString): string
    {
        if ($this->GetStatus() == IS_CREATING) {
            return '';
        }
        $BaseTopic = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        if (empty($BaseTopic)) {
            return '';
        }
        $this->SendLimitedDebug('ReceiveData', $JSONString, 0);
        $Buffer = json_decode($JSONString, true);
        if (!\is_array($Buffer)
            || !isset($Buffer['Topic'], $Buffer['Payload'])
            || !\is_string($Buffer['Topic'])
            || !\is_string($Buffer['Payload'])
        ) {
            return '';
        }
        $ReceiveTopic = $Buffer['Topic'];
        $this->SendDebug('MQTT FullTopic', $ReceiveTopic, 0);
        if (!$this->IsExpectedResponseTopic($ReceiveTopic, $BaseTopic)) {
            return '';
        }
        $this->SendDebug('MQTT Topic', $ReceiveTopic, 0);
        $payloadJson = self::DecodePayload($Buffer['Payload']);
        $this->SendLimitedDebug('MQTT Payload', $payloadJson, 0);
        $Payload = json_decode($payloadJson, true);
        if (isset($Payload['transaction']) && $this->UpdateTransaction($Payload)) {
            return '';
        }
        if (\is_array($Payload)) {
            $this->UpdateTransactionByResponseTopic(substr($ReceiveTopic, \strlen($BaseTopic)), $Payload);
        }
        return '';
    }

    /**
     * Prüft, ob eine empfangene MQTT-Antwort zu einer Configurator-Transaktion gehören kann.
     *
     * @param string $ReceiveTopic
     * @param string $BaseTopic
     *
     * @return bool
     */
    private function IsExpectedResponseTopic(string $ReceiveTopic, string $BaseTopic): bool
    {
        return \in_array($ReceiveTopic, [
            $BaseTopic . '/bridge/response/options',
            $BaseTopic . self::SYMCON_EXTENSION_LIST_RESPONSE . 'getDevicesLight',
            $BaseTopic . self::SYMCON_EXTENSION_LIST_RESPONSE . 'getGroups'
        ], true);
    }

    private function ConfiguratorScope(): array
    {
        return [IPS_GetInstance($this->InstanceID)['ConnectionID'], $this->ReadPropertyString(self::MQTT_BASE_TOPIC), $this->FindMatchingBridgeInstanceID()];
    }

    private function IsCurrentList(array $snapshot, string $key): bool
    {
        return ($snapshot['online'] ?? true) && ($snapshot[$key]['received'] ?? 0) >= $this->getTime() - self::CACHE_TTL;
    }

    private function ReadConfiguratorSnapshot(): array
    {
        $scope = $this->ConfiguratorScope();
        $cache = $this->Multi_ConfiguratorCache;
        if (($cache['scope'] ?? null) !== $scope) {
            $cache = ['scope' => $scope];
        }
        $bridgeID = $scope[2];
        if ($bridgeID !== false && \function_exists('Z2M_GetConfiguratorSnapshot')) {
            try {
                $json = @\Z2M_GetConfiguratorSnapshot($bridgeID);
            } catch (\Throwable $error) {
                $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
                return $cache;
            }
            $bridge = \is_string($json) ? json_decode($json, true) : [];
            foreach (['devices', 'groups'] as $key) {
                if (($bridge[$key]['received'] ?? 0) > ($cache[$key]['received'] ?? 0) && isset($bridge[$key]['list'])) {
                    $cache[$key] = $bridge[$key];
                }
            }
        }
        return $cache;
    }

    /** Einmaliger Timer. Kein MQTT-Warten während des Formularaufbaus. */
    private function RefreshConfigurator(): void
    {
        $this->SetTimerInterval(self::REFRESH_TIMER, 0);
        $this->ConfiguratorScheduled = false;
        if ($this->ConfiguratorRunning || !$this->HasActiveParent() || $this->ReadPropertyString(self::MQTT_BASE_TOPIC) === '') {
            return;
        }
        $this->ConfiguratorRunning = true;
        $force = $this->ConfiguratorForceRefresh;
        $this->ConfiguratorForceRefresh = false;
        try {
            $snapshot = $this->ReadConfiguratorSnapshot();
            $snapshot['online'] = @$this->RequestOptions();
            if ($snapshot['online']) {
                foreach (['devices' => 'getDevicesLight', 'groups' => 'getGroups'] as $key => $request) {
                    if ($snapshot['scope'] !== $this->ConfiguratorScope()) {
                        return;
                    }
                    if (!$force && $this->IsCurrentList($snapshot, $key)) {
                        continue;
                    }
                    $response = @$this->SendData(self::SYMCON_EXTENSION_LIST_REQUEST . $request, [], self::TIMEOUT_CONFIGURATOR_QUICK_REQUEST);
                    if (\is_array($response['list'] ?? null)) {
                        $snapshot[$key] = ['received' => $this->getTime(), 'list' => $response['list']];
                    }
                }
            }
            if ($snapshot['scope'] === $this->ConfiguratorScope()) {
                $snapshot['checked'] = $this->getTime();
                $this->Multi_ConfiguratorCache = $snapshot;
            }
        } catch (\Throwable $error) {
            $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
            if (isset($snapshot) && $snapshot['scope'] === $this->ConfiguratorScope()) {
                $snapshot['online'] = false;
                $snapshot['checked'] = $this->getTime();
                $this->Multi_ConfiguratorCache = $snapshot;
            }
        } finally {
            $this->ConfiguratorRunning = false;
            $this->ReloadForm();
        }
    }

    /**
     * RequestOptions
     *
     * @return bool
     *
     * @uses Zigbee2MQTTConfigurator::SendDataQuiet()
     * @uses trigger_error()
     * @uses isset()
     */
    private function RequestOptions(): bool
    {
        $Topic = '/bridge/request/options';
        $Payload = [
            'options'=> []
        ];
        $Result = $this->SendDataQuiet($Topic, $Payload, self::TIMEOUT_CONFIGURATOR_QUICK_REQUEST);
        if (isset($Result['error'])) {
            trigger_error($Result['error'], E_USER_NOTICE);
        }
        if (isset($Result['status'])) {
            return $Result['status'] == 'ok';
        }
        return false;
    }

    private function NormalizeGroups(array $groups): array
    {
        $result = [];
        foreach ($groups as $group) {
            $id = $group['ID'] ?? $group['id'] ?? null;
            $members = $group['devices'] ?? $group['members'] ?? [];
            if (!is_numeric($id) || !\is_string($group['friendly_name'] ?? null) || $group['friendly_name'] === '') {
                continue;
            }
            $result[] = ['ID' => (int) $id, 'friendly_name' => $group['friendly_name'], 'devices' => \is_array($members) ? $members : []];
        }
        return $result;
    }

    private function NormalizeDevices(array $Decoded): array
    {
        $Devices = [];
        foreach ($Decoded as $Device) {
            if (!\is_array($Device)) {
                continue;
            }

            $Normalized = $this->NormalizeCachedNetworkDevice($Device);
            if ($Normalized['friendly_name'] === '' && $Normalized['ieeeAddr'] === '') {
                continue;
            }

            $Devices[] = $Normalized;
        }

        return $Devices;
    }

    /**
     * Normalisiert Bridge-Cache-Daten auf das Format der SymconExtension-Geraeteliste.
     */
    private function NormalizeCachedNetworkDevice(array $Device): array
    {
        $FriendlyName = (string) ($Device['friendly_name'] ?? $Device['friendlyName'] ?? '');
        $IeeeAddress = (string) ($Device['ieeeAddr'] ?? $Device['ieee_address'] ?? $Device['ieeeAddress'] ?? '');

        return [
            'ieeeAddr'       => $IeeeAddress,
            'friendly_name'  => $FriendlyName,
            'type'           => (string) ($Device['type'] ?? ''),
            'networkAddress' => $Device['networkAddress'] ?? $Device['network_address'] ?? '',
            'vendor'         => (string) ($Device['vendor'] ?? ''),
            'modelID'        => (string) ($Device['modelID'] ?? $Device['model_id'] ?? $Device['model'] ?? ''),
            'description'    => (string) ($Device['description'] ?? ''),
            'powerSource'    => (string) ($Device['powerSource'] ?? $Device['power_source'] ?? '')
        ];
    }

    /** Identische Schlüssel in der bisherigen Reihenfolge verbrauchen. */
    private function BuildInstanceIndex(array $instances): array
    {
        $index = [];
        foreach (array_reverse($instances, true) as $id => $key) {
            $index[(string) $key][] = $id;
        }
        return $index;
    }

    private function TakeInstance(array &$index, string|int $key, array $remaining): int|false
    {
        while (!empty($index[$key])) {
            $id = array_pop($index[$key]);
            if (isset($remaining[$id])) {
                return $id;
            }
        }
        return false;
    }

    private function AddParentElement(int &$Id, array &$Result, array $Topics, array $EmptyValuesArray, array &$paths): int
    {
        $parentId = 0; // Für root-Verzeichnisse setzen wir parent auf 0
        $currentPath = ''; // Der aktuelle Pfad wird hier zusammengebaut

        // Durchlaufe jedes Teil des Verzeichnisses
        foreach ($Topics as $Topic) {
            // Baue den aktuellen Pfad schrittweise auf
            $currentPath .= ($currentPath === '' ? '' : '/') . $Topic;

            // Prüfe, ob das Verzeichnis bereits existiert (nur anhand des vollständigen Pfads)
            $existingId = $paths[$currentPath] ?? false;

            if ($existingId === false) {
                // Füge das Verzeichnis dem Ergebnis hinzu
                $Result[] = array_merge($EmptyValuesArray, [
                    'id'      => $Id,
                    'topic'   => $currentPath, // Fügt den gesamten Pfad hinzu
                    'parent'  => $parentId, // Für root 0, sonst parentId des vorherigen Verzeichnisses
                    'expanded'=> true
                ]);

                // Setze den parentId für das nächste Verzeichnis
                $paths[$currentPath] = $Id;
                $parentId = $Id;
                $Id++; // Erhöhe die ID für das nächste Verzeichnis
            } else {
                // Falls das Verzeichnis existiert, setze parentId auf die ID des existierenden Verzeichnisses
                $parentId = $existingId;
            }
        }
        return $parentId;
    }

    /**
     * GetIPSInstancesByIEEE
     *
     * @return array
     *
     * @uses IPS_GetInstanceListByModuleID()
     * @uses IPS_GetProperty()
     * @uses array_filter()
     */
    private function GetIPSInstancesByIEEE(): array
    {
        $Devices = [];
        $InstanceIDList = array_filter(IPS_GetInstanceListByModuleID(self::GUID_MODULE_DEVICE), [$this, 'FilterInstances']);
        foreach ($InstanceIDList as $InstanceID) {
            $Devices[$InstanceID] = @IPS_GetProperty($InstanceID, 'IEEE');
        }
        return array_filter($Devices);
    }

    /**
     * GetIPSInstancesByGroupId
     *
     * @return array
     *
     * @uses Zigbee2MQTTConfigurator::FilterInstances()
     * @uses IPS_GetInstanceListByModuleID()
     * @uses IPS_GetProperty()
     * @uses array_filter()
     */
    private function GetIPSInstancesByGroupId(): array
    {
        $Devices = [];

        $InstanceIDList = array_filter(IPS_GetInstanceListByModuleID(self::GUID_MODULE_GROUP), [$this, 'FilterInstances']);
        foreach ($InstanceIDList as $InstanceID) {
            $Devices[$InstanceID] = @IPS_GetProperty($InstanceID, 'GroupId');
        }
        return array_filter($Devices);
    }

    /**
     * GetIPSInstancesByBaseTopic
     *
     * @param  string $GUID
     * @param  string $BaseTopic
     *
     * @return array
     *
     * @uses IPS_GetInstanceListByModuleID()
     * @uses IPS_GetProperty()
     */
    private function GetIPSInstancesByBaseTopic(string $GUID, string $BaseTopic): array
    {
        $Devices = [];
        $InstanceIDList = array_filter(IPS_GetInstanceListByModuleID($GUID), [$this, 'FilterInstancesByConnection']);
        foreach ($InstanceIDList as $InstanceID) {
            if (@IPS_GetProperty($InstanceID, 'MQTTBaseTopic') == $BaseTopic) {
                $Devices[$InstanceID] = @IPS_GetProperty($InstanceID, self::MQTT_TOPIC);
            }
        }
        return $Devices;
    }

    /**
     * FilterInstances
     *
     * @param  int $InstanceID
     *
     * @return bool
     *
     * @uses Zigbee2MQTTConfigurator::FilterInstancesByConnection()
     * @uses Zigbee2MQTTConfigurator::FilterInstancesByBaseTopic()
     */
    private function FilterInstances(int $InstanceID): bool
    {
        return
            $this->FilterInstancesByConnection($InstanceID)
         && (
             $this->FilterInstancesByBaseTopic($InstanceID)
         );
    }

    /**
     * FilterInstancesByConnection
     *
     * @param  int $InstanceID
     *
     * @return bool
     *
     * @uses IPS_GetInstance()
     */
    private function FilterInstancesByConnection(int $InstanceID): bool
    {
        return IPS_GetInstance($InstanceID)['ConnectionID'] == IPS_GetInstance($this->InstanceID)['ConnectionID'];
    }

    /**
     * FilterInstancesByBaseTopic
     *
     * @param  int $InstanceID
     *
     * @return bool
     *
     * @uses IPS_GetProperty()
     */
    private function FilterInstancesByBaseTopic(int $InstanceID): bool
    {
        return IPS_GetProperty($InstanceID, self::MQTT_BASE_TOPIC) == IPS_GetProperty($this->InstanceID, self::MQTT_BASE_TOPIC);
    }
}

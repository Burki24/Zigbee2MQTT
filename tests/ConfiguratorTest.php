<?php

declare(strict_types=1);

include_once __DIR__ . '/DumpInclude.php';

/**
 * Prüft die splittergebundene Zuordnung von Configurator-Instanzen.
 */
class ConfiguratorTest extends DumpInclude
{
    private const CONFIGURATOR_MODULE_ID = '{D30BADA8-F261-4D9F-89A9-2E9961AF021F}';
    private const BRIDGE_MODULE_ID = '{00160D82-9E2F-D1BD-6D0B-952F945332C5}';
    private const DEVICE_MODULE_ID = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const GROUP_MODULE_ID = '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}';
    private const VIRTUAL_IO_MODULE_ID = '{6179ED6A-FC31-413C-BB8E-1204150CF376}';

    public function testConfiguratorShowsBridgeAssignmentEvenWhenOffline(): void
    {
        $gateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $id = IPS_CreateInstance(self::CONFIGURATOR_MODULE_ID);
        IPS_SetProperty($id, 'MQTTBaseTopic', '/home');
        IPS_ConnectInstance($id, $gateway);
        IPS_ApplyChanges($id);
        $configurator = new class($id) extends Zigbee2MQTTConfigurator {
            protected function HasActiveParent(): bool
            {
                return false;
            }

            protected function ReadPropertyString(string $Name): string
            {
                return IPS_GetProperty($this->InstanceID, $Name);
            }
        };
        $configurator->Create();
        $assignment = static function () use ($configurator): string
        {
            $form = json_decode($configurator->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
            return array_column($form['elements'], 'caption', 'name')['BridgeAssignment'] ?? '';
        };
        $this->assertStringContainsString('No Bridge', $assignment());
        foreach (['home/', 'home'] as $index => $base) {
            $bridge = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
            IPS_SetName($bridge, 'Bridge ' . $index);
            IPS_SetProperty($bridge, 'MQTTBaseTopic', $base);
            IPS_ApplyChanges($bridge);
            IPS_ConnectInstance($bridge, $gateway);
            $caption = $assignment();
            $this->assertStringContainsString('#' . $gateway, $caption);
            $this->assertStringContainsString('#' . $bridge, $caption);
            $this->assertStringContainsString('Bridge 0', $caption);
        }
        $this->assertStringContainsString('Multiple Bridges', $caption);
        IPS_DisconnectInstance($bridge);
        IPS_ConnectInstance($bridge, IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID));
        $this->assertStringNotContainsString('Bridge 1', $assignment());
        $this->assertSame('/home', IPS_GetProperty($id, 'MQTTBaseTopic'));
    }

    public function testAmbiguousFriendlyNamesAreListedWithoutChangingExistingAssignments(): void
    {
        $splitter = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $id = IPS_CreateInstance(self::CONFIGURATOR_MODULE_ID);
        IPS_SetProperty($id, 'MQTTBaseTopic', 'zigbee2mqtt');
        IPS_ConnectInstance($id, $splitter);
        IPS_ApplyChanges($id);
        $device = $this->CreateConfiguredDevice('zigbee2mqtt', 'Desk/request', $splitter);
        $this->CreateConfiguredDevice('other', 'Other/request', $splitter);
        $this->CreateConfiguredDevice('zigbee2mqtt', 'Foreign/request', IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID));
        $group = IPS_CreateInstance(self::GROUP_MODULE_ID);
        IPS_SetConfiguration($group, json_encode(['MQTTBaseTopic' => 'zigbee2mqtt', 'MQTTTopic' => 'Lights/request', 'GroupId' => 14]));
        IPS_ConnectInstance($group, $splitter);
        IPS_ApplyChanges($group);
        $configurator = new class($id) extends Zigbee2MQTTConfigurator {
            protected function HasActiveParent(): bool
            {
                return true;
            }

            protected function ReadPropertyString(string $Name): string
            {
                return IPS_GetProperty($this->InstanceID, $Name);
            }
        };
        $configurator->Create();
        $configurator->Multi_ConfiguratorCache = [
            'scope'   => [$splitter, 'zigbee2mqtt', false],
            'devices' => ['list' => [
                ['friendly_name' => 'Safe/request/Lamp', 'ieeeAddr' => '0x1234', 'type' => 'Router'],
                ['friendly_name' => 'New/request', 'ieeeAddr' => '0x5678', 'type' => 'Router']
            ]],
            'groups'  => ['list' => [['id' => 14, 'friendly_name' => 'Lights/request', 'members' => []]]]
        ];
        $form = json_decode($configurator->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $labels = implode("\n", array_column($form['elements'], 'caption'));
        foreach (['Desk/request', 'Lights/request', 'New/request'] as $name) {
            $this->assertSame(1, substr_count($labels, $name));
        }
        $this->assertStringNotContainsString('Safe/request', $labels);
        $this->assertStringNotContainsString('Foreign/request', $labels);
        $this->assertStringNotContainsString('Other/request', $labels);
        $this->assertSame('Desk/request', IPS_GetProperty($device, 'MQTTTopic'));
        $this->assertSame('Lights/request', IPS_GetProperty($group, 'MQTTTopic'));
        foreach ([$device, $group] as $index => $instance) {
            $rows = array_column($form['actions'][$index]['items'][0]['values'], null, 'topic');
            $this->assertSame($instance, $rows[IPS_GetProperty($instance, 'MQTTTopic')]['instanceID']);
        }
    }

    public function testReceiveDataIgnoresIncompleteMqttFrames(): void
    {
        $configuratorID = IPS_CreateInstance(self::CONFIGURATOR_MODULE_ID);
        IPS_SetConfiguration($configuratorID, json_encode(['MQTTBaseTopic' => 'zigbee2mqtt']));
        IPS_ApplyChanges($configuratorID);
        $configurator = IPS\InstanceManager::getInstanceInterface($configuratorID);

        $this->assertSame('', $configurator->ReceiveData(json_encode(['Topic' => 'zigbee2mqtt/bridge/response/options'])));
        $this->assertSame('', $configurator->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/response/options',
            'Payload' => []
        ])));
        $this->assertSame('', $configurator->ReceiveData(json_encode([
            'Topic'   => [],
            'Payload' => bin2hex('{}')
        ])));
    }

    public function testConfiguratorOnlyReturnsInstancesFromItsOwnSplitter(): void
    {
        $splitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $otherSplitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $configuratorID = IPS_CreateInstance(self::CONFIGURATOR_MODULE_ID);
        IPS_SetConfiguration($configuratorID, json_encode(['MQTTBaseTopic' => 'zigbee2mqtt']));
        IPS_ConnectInstance($configuratorID, $splitterID);
        IPS_ApplyChanges($configuratorID);

        $correctDeviceID = $this->CreateConfiguredDevice('zigbee2mqtt', 'Wohnzimmer/Licht', $splitterID);
        $this->CreateConfiguredDevice('zigbee2mqtt', 'Kueche/Licht', $otherSplitterID);
        $this->CreateConfiguredDevice('zigbee2mqtt', 'Flur/Licht', $otherSplitterID);
        $otherBaseDeviceID = $this->CreateConfiguredDevice('other_base', 'Nicht/Anzeigen', $otherSplitterID);

        $configurator = IPS\InstanceManager::getInstanceInterface($configuratorID);
        $matchingMethod = new ReflectionMethod($configurator, 'GetIPSInstancesByBaseTopic');

        $this->assertSame(
            [$correctDeviceID => 'Wohnzimmer/Licht'],
            $matchingMethod->invoke($configurator, self::DEVICE_MODULE_ID, 'zigbee2mqtt')
        );
        $this->assertNotContains($otherBaseDeviceID, array_keys($matchingMethod->invoke($configurator, self::DEVICE_MODULE_ID, 'zigbee2mqtt')));
    }

    public function testConfiguratorDoesNotExposeOrManipulateForeignSplitterInstances(): void
    {
        $form = json_decode(file_get_contents(__DIR__ . '/../Configurator/form.json'), true);
        $source = file_get_contents(__DIR__ . '/../Configurator/module.php');

        $this->assertNotContains('WrongConnectedInstancesPopup', array_column($form['actions'], 'name'));
        $this->assertStringNotContainsString('RepairWrongConnection', $source);
        $this->assertStringNotContainsString('IPS_ConnectInstance(', $source);
        $this->assertStringNotContainsString('IPS_DisconnectInstance(', $source);
        $this->assertStringNotContainsString('IPS_CreateInstance(', $source);
        $this->assertStringNotContainsString('IPS_SetProperty(', $source);
        $this->assertStringNotContainsString('IPS_ApplyChanges(', $source);
    }

    public function testConfiguratorUsesTolerantQuietAvailabilityCheck(): void
    {
        $source = file_get_contents(__DIR__ . '/../Configurator/module.php');

        $this->assertStringContainsString(
            '$this->SendDataQuiet($Topic, $Payload, self::TIMEOUT_CONFIGURATOR_QUICK_REQUEST)',
            $source
        );
    }

    public function testConfiguratorRetainsAssignedInstancesAndNeverShowsBridgeOrCoordinator(): void
    {
        $splitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $otherSplitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $configuratorID = IPS_CreateInstance(self::CONFIGURATOR_MODULE_ID);
        IPS_SetProperty($configuratorID, 'MQTTBaseTopic', 'zigbee2mqtt');
        IPS_ConnectInstance($configuratorID, $splitterID);
        IPS_ApplyChanges($configuratorID);

        $deviceID = $this->CreateConfiguredDevice('zigbee2mqtt', 'Wohnzimmer/Licht', $splitterID);
        $this->CreateConfiguredDevice('zigbee2mqtt', 'Wohnzimmer/Licht', $otherSplitterID);
        $this->CreateConfiguredDevice('other_base', 'Flur/Licht', $splitterID);
        $groupIDs = [];
        foreach ([$splitterID, $otherSplitterID] as $connectionID) {
            $groupID = IPS_CreateInstance(self::GROUP_MODULE_ID);
            IPS_ConnectInstance($groupID, $connectionID);
            IPS_SetConfiguration($groupID, json_encode(['MQTTBaseTopic' => 'zigbee2mqtt', 'MQTTTopic' => 'Wohnzimmer/Gruppe', 'GroupId' => 14]));
            IPS_ApplyChanges($groupID);
            $groupIDs[] = $groupID;
        }
        $bridgeID = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_SetProperty($bridgeID, 'MQTTBaseTopic', 'zigbee2mqtt');
        IPS_ApplyChanges($bridgeID);
        IPS_ConnectInstance($bridgeID, $splitterID);
        $configurator = $this->refreshFixture($configuratorID);
        $coordinator = ['friendly_name' => 'Coordinator', 'ieeeAddr' => '0x0000000000000001', 'networkAddress' => 0, 'type' => 'Coordinator'];

        foreach ([[], [$coordinator]] as $devices) {
            $configurator->devices = $devices;
            $configurator->RequestAction('ReloadForm', true);
            $before = $configurator->requests;
            $configurator->GetConfigurationForm();
            $this->assertSame($before, $configurator->requests);
            $configurator->RequestAction('RefreshConfigurator', true);
            $json = $configurator->GetConfigurationForm();
            $form = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $deviceRows = $form['actions'][0]['items'][0]['values'];
            $groupRows = $form['actions'][1]['items'][0]['values'];
            $this->assertSame([$deviceID], array_values(array_filter(array_column($deviceRows, 'instanceID'))));
            $this->assertSame([$groupIDs[0]], array_values(array_filter(array_column($groupRows, 'instanceID'))));
            $this->assertNotContains('Coordinator', array_column($deviceRows, 'topic'));
            $this->assertStringNotContainsString(self::BRIDGE_MODULE_ID, $json);
            $this->assertStringNotContainsString('"objectID":' . $bridgeID, $json);
        }

        $configurator->now += 61;
        $configurator->devices = [
            ['friendly_name' => 'Wohnzimmer/Licht', 'ieeeAddr' => '0x1234', 'type' => 'Router'],
            ['friendly_name' => 'Wohnzimmer/Neu', 'ieeeAddr' => '0x5678', 'type' => 'Router']
        ];
        $configurator->groups = [
            ['id' => 14, 'friendly_name' => 'Wohnzimmer/Gruppe', 'members' => [['endpoint' => 1]]],
            ['ID' => 20, 'friendly_name' => 'Wohnzimmer/Neu', 'devices' => [1, 2]]
        ];
        $configurator->RequestAction('RefreshConfigurator', true);
        $form = json_decode($configurator->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $rows = array_column($form['actions'][0]['items'][0]['values'], null, 'topic');
        $this->assertSame($deviceID, $rows['Wohnzimmer/Licht']['instanceID']);
        $this->assertSame('0x5678', $rows['Wohnzimmer/Neu']['create']['configuration']['IEEE']);
        $groups = array_column($form['actions'][1]['items'][0]['values'], null, 'topic');
        $this->assertSame($groupIDs[0], $groups['Wohnzimmer/Gruppe']['instanceID']);
        $this->assertSame('1', $groups['Wohnzimmer/Gruppe']['DevicesCount']);
        $this->assertSame('2', $groups['Wohnzimmer/Neu']['DevicesCount']);
        $configurator->now += 61;
        $configurator->online = false;
        $configurator->updates = [];
        $configurator->GetConfigurationForm();
        $configurator->RequestAction('RefreshConfigurator', true);
        $this->assertSame('Zigbee2MQTT does not respond!', $configurator->updates['ListStatus']['caption']);
        $offline = json_decode($configurator->updates['DeviceConfigurator']['values'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('create', array_column($offline, null, 'topic')['Wohnzimmer/Neu']);
        $form = json_decode($configurator->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $rows = array_column($form['actions'][0]['items'][0]['values'], null, 'topic');
        $this->assertArrayNotHasKey('create', $rows['Wohnzimmer/Neu']);
        $configurator->online = true;
        $configurator->RequestAction('ReloadForm', true);
        $configurator->RequestAction('RefreshConfigurator', true);
        $fresh = json_decode($configurator->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $freshRows = array_column($fresh['actions'][0]['items'][0]['values'], null, 'topic');
        $this->assertArrayHasKey('create', $freshRows['Wohnzimmer/Neu']);
        $this->assertSame($freshRows, array_column(json_decode($configurator->updates['DeviceConfigurator']['values'], true, flags: JSON_THROW_ON_ERROR), null, 'topic'));
        $this->assertSame(0, $configurator->reloads);
        $this->assertSame($deviceID, $rows['Wohnzimmer/Licht']['instanceID']);
    }

    public function testDiscoveryAndManualRefreshLeaveUnchangedTablesAlone(): void
    {
        $gateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $id = IPS_CreateInstance(self::CONFIGURATOR_MODULE_ID);
        IPS_SetProperty($id, 'MQTTBaseTopic', 'zigbee2mqtt');
        IPS_ConnectInstance($id, $gateway);
        IPS_ApplyChanges($id);
        $this->CreateConfiguredDevice('zigbee2mqtt', 'Desk', $gateway);
        $configurator = $this->refreshFixture($id);
        $configurator->devices = [['friendly_name' => 'Desk', 'ieeeAddr' => '0x' . substr(sha1('Desk'), 0, 16), 'type' => 'Router']];
        $configurator->GetConfigurationForm();
        $this->assertSame([], $configurator->requests);
        $configurator->RequestAction('RefreshConfigurator', true);
        $this->assertSame(0, $configurator->reloads);
        $this->assertArrayHasKey('values', $configurator->updates['DeviceConfigurator']);
        $this->assertFalse($configurator->updates['NoDeviceData']['visible']);
        $this->assertSame('Lists are up to date.', $configurator->updates['ListStatus']['caption']);
        $this->assertArrayNotHasKey('GroupConfigurator', $configurator->updates);

        for ($i = 0; $i < 2; ++$i) {
            $configurator->updates = [];
            $configurator->now += 61;
            $configurator->GetConfigurationForm();
            $configurator->GetConfigurationForm();
            $this->assertSame(100, $configurator->timer());
            $configurator->RequestAction('RefreshConfigurator', true);
            $this->assertSame(0, $configurator->timer());
            $this->assertSame(0, $configurator->reloads);
            $this->assertArrayNotHasKey('DeviceConfigurator', $configurator->updates);
            $this->assertArrayNotHasKey('GroupConfigurator', $configurator->updates);
        }

        $configurator->groups = [['id' => 14, 'friendly_name' => 'Desk/request', 'members' => []]];
        $configurator->requests = $configurator->updates = [];
        $configurator->RequestAction('ReloadForm', true);
        $this->assertSame(100, $configurator->timer());
        $this->assertSame([], $configurator->requests);
        $configurator->RequestAction('RefreshConfigurator', true);
        $this->assertCount(3, $configurator->requests);
        $this->assertSame(0, $configurator->reloads);
        $this->assertArrayNotHasKey('DeviceConfigurator', $configurator->updates);
        $rows = json_decode($configurator->updates['GroupConfigurator']['values'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(14, $rows[1]['create']['configuration']['GroupId']);
        $this->assertTrue($configurator->updates['MQTTNameWarnings']['visible']);
        $this->assertStringContainsString('Desk/request', $configurator->updates['MQTTNameWarnings']['caption']);
        $configurator->groups = [];
        $configurator->RequestAction('ReloadForm', true);
        $configurator->RequestAction('RefreshConfigurator', true);
        $this->assertSame('[]', $configurator->updates['GroupConfigurator']['values']);
        $this->assertFalse($configurator->updates['MQTTNameWarnings']['visible']);
        $this->assertSame(0, $configurator->reloads);
    }

    public function testRefreshDiscardsResponsesAfterNetworkChange(): void
    {
        $gateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $id = IPS_CreateInstance(self::CONFIGURATOR_MODULE_ID);
        IPS_SetProperty($id, 'MQTTBaseTopic', 'first');
        IPS_ConnectInstance($id, $gateway);
        IPS_ApplyChanges($id);
        $configurator = $this->refreshFixture($id);
        $configurator->GetConfigurationForm();
        $configurator->duringRequest = static function () use ($id): void
        {
            IPS_SetProperty($id, 'MQTTBaseTopic', 'second');
            IPS_ApplyChanges($id);
        };
        $configurator->RequestAction('RefreshConfigurator', true);
        $this->assertSame(['/bridge/request/options'], $configurator->requests);
        $this->assertSame([], $configurator->updates);
        $this->assertSame(0, $configurator->reloads);
        $configurator->GetConfigurationForm();
        $this->assertSame(100, $configurator->timer());
    }

    public function testDuplicateKeysRetainOrderAndCannotReuseAnAssignedInstance(): void
    {
        $configurator = IPS\InstanceManager::getInstanceInterface(IPS_CreateInstance(self::CONFIGURATOR_MODULE_ID));
        $build = (new ReflectionMethod($configurator, 'BuildInstanceIndex'))->getClosure($configurator);
        $take = (new ReflectionMethod($configurator, 'TakeInstance'))->getClosure($configurator);
        $remaining = [103 => 'Room', 101 => 'Room', 102 => 'Room'];
        $index = $build($remaining);
        $this->assertSame(103, $take($index, 'Room', $remaining));
        unset($remaining[101]); // Bereits über die IEEE-Adresse zugeordnet.
        $this->assertSame(102, $take($index, 'Room', $remaining));
        $this->assertFalse($take($index, 'Room', $remaining));
    }

    public function testDiscoveredExistingInstancesKeepCreateDescriptors(): void
    {
        $source = file_get_contents(__DIR__ . '/../Configurator/module.php');

        $this->assertDoesNotMatchRegularExpression(
            '/if\s*\(\!\$instanceID\)\s*\{\s*\$value\[[\'"]create[\'"]\]/',
            $source
        );
        $this->assertSame(
            2,
            substr_count($source, 'The create descriptor also marks an existing instance as still discovered by the configurator.')
        );
    }

    private function refreshFixture(int $configuratorID): Zigbee2MQTTConfigurator
    {
        $configurator = new class($configuratorID) extends Zigbee2MQTTConfigurator {
            public array $updates = [];
            public ?Closure $duringRequest = null;
            public int $reloads = 0;
            public array $devices = [];
            public array $requests = [];
            public array $groups = [];
            public bool $online = true;
            public int $now = 1700000000;

            public function timer(): int
            {
                return $this->GetTimerInterval('RefreshConfigurator');
            }

            protected function ReloadForm(): bool
            {
                ++$this->reloads;
                return true;
            }

            protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
            {
                $this->updates[$Field][$Parameter] = $Value;
                return true;
            }

            protected function getTime(): int
            {
                return $this->now;
            }

            protected function HasActiveParent(): bool
            {
                return true;
            }

            protected function ReadPropertyString(string $Name): string
            {
                return IPS_GetProperty($this->InstanceID, $Name);
            }

            protected function SendData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                $this->requests[] = $Topic;
                if ($this->duringRequest !== null) {
                    ($this->duringRequest)();
                }
                return match ($Topic) {
                    '/bridge/request/options'                        => ['status' => $this->online ? 'ok' : 'error'],
                    '/SymconExtension/lists/request/getDevicesLight' => ['list' => $this->devices],
                    '/SymconExtension/lists/request/getGroups'       => ['list' => $this->groups],
                    default                                          => false
                };
            }
        };
        $configurator->Create();
        return $configurator;
    }

    private function CreateConfiguredDevice(string $BaseTopic, string $Topic, int $SplitterID): int
    {
        $instanceID = IPS_CreateInstance(self::DEVICE_MODULE_ID);
        IPS_SetConfiguration($instanceID, json_encode([
            'MQTTBaseTopic' => $BaseTopic,
            'MQTTTopic'     => $Topic,
            'IEEE'          => '0x' . substr(sha1($Topic), 0, 16)
        ]));
        IPS_ConnectInstance($instanceID, $SplitterID);
        IPS_ApplyChanges($instanceID);

        return $instanceID;
    }
}

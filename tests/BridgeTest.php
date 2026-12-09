<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';

use PHPUnit\Framework\TestCase;

/**
 * Prüft Bridge-Requests, Diagnosefunktionen und Zigbee2MQTT-Verwaltungsaktionen.
 */
class BridgeTest extends TestCase
{
    private const BRIDGE_MODULE_ID = '{00160D82-9E2F-D1BD-6D0B-952F945332C5}';
    private const DEVICE_MODULE_ID = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const GROUP_MODULE_ID = '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}';
    private const VIRTUAL_IO_MODULE_ID = '{6179ED6A-FC31-413C-BB8E-1204150CF376}';

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');

        parent::setUp();
    }

    public function testDisconnectedParentOverridesRetainedOnlineStateWithoutChangingVersions(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $parent = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        IPS_ConnectInstance($id, $parent);
        $bridge = $this->createBridgeTestDouble(true, $id);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->ApplyChanges();
        $bridge->parentActive = true;
        $bridge->setVersionValuesForTest('6.11', '11.1.0', '2.14.2', true);
        $form = json_decode($bridge->GetConfigurationForm(), true);
        $summary = $this->findFormField($form, 'BridgeVersions')['caption'];
        $this->assertSame('Online', $this->findFormField($form, 'BridgeConnectionStatus')['caption']);
        $bridge->formFieldCalls = [];
        $bridge->parentActive = false;
        $bridge->MessageSink(time(), $parent, IM_CHANGESTATUS, [IS_INACTIVE]);
        $bridge->MessageSink(time(), $parent, IM_CHANGESTATUS, [IS_INACTIVE]);
        $this->assertSame('Offline - version information was last reported', $bridge->updatedFields['BridgeConnectionStatus']['caption']);
        $this->assertTrue($bridge->readPairingValue('state'));
        $this->assertSame($summary, $this->findFormField(json_decode($bridge->GetConfigurationForm(), true), 'BridgeVersions')['caption']);
        $bridge->parentActive = true;
        $bridge->MessageSink(time(), $parent, IM_CHANGESTATUS, [IS_ACTIVE]);
        $this->assertSame('Online', $bridge->updatedFields['BridgeConnectionStatus']['caption']);
        $this->assertSame([], array_values(array_filter($bridge->formFieldCalls, static fn (array $call): bool => $call['Field'] === 'BridgeVersions')));
        $this->assertCount(2, array_values(array_filter($bridge->formFieldCalls, static fn (array $call): bool => $call['Field'] === 'BridgeConnectionStatus')));
    }

    public function testParentConnectionSubscriptionsFollowReconnects(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $old = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $new = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        IPS_ConnectInstance($id, $old);
        $bridge = $this->createBridgeTestDouble(true, $id);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->ApplyChanges();
        $this->assertContains([$old, IM_CHANGESTATUS], $bridge->registeredMessages);
        $this->assertContains([$id, FM_CONNECT], $bridge->registeredMessages);
        $this->assertContains([$id, FM_DISCONNECT], $bridge->registeredMessages);
        IPS_DisconnectInstance($id);
        $bridge->parentActive = false;
        $bridge->MessageSink(time(), $id, FM_DISCONNECT, []);
        $this->assertContains([$old, IM_CHANGESTATUS], $bridge->unregisteredMessages);
        IPS_ConnectInstance($id, $new);
        $bridge->parentActive = true;
        $bridge->MessageSink(time(), $id, FM_CONNECT, []);
        $this->assertContains([$new, IM_CHANGESTATUS], $bridge->registeredMessages);
        $bridge->formFieldCalls = [];
        $bridge->MessageSink(time(), $old, IM_CHANGESTATUS, [IS_INACTIVE]);
        $this->assertSame([], $bridge->formFieldCalls);
    }

    public function testRawNetworkMapIsStoredAsJsonAndTextFormatsRemainUnchanged(): void
    {
        $bridge = $this->createBridgeTestDouble(true, IPS_CreateInstance(self::BRIDGE_MODULE_ID));
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $raw = ['nodes' => [['friendlyName' => 'Room/Sensor']], 'links' => []];
        foreach (['raw' => $raw, 'graphviz' => 'digraph G {}', 'plantuml' => '@startuml'] as $type => $value) {
            $bridge->ReceiveData(json_encode(['Topic' => 'zigbee2mqtt/bridge/response/networkmap', 'Payload' => bin2hex(json_encode([
                'transaction' => 123456, 'status' => 'ok', 'data' => ['type' => $type, 'value' => $value]
            ]))]));
            $stored = $bridge->readPairingValue($type);
            $this->assertIsString($stored);
            $this->assertSame($value, $type === 'raw' ? json_decode($stored, true, 512, JSON_THROW_ON_ERROR) : $stored);
        }
    }

    public function testMalformedNetworkMapResponsesDoNotOverwriteStoredMap(): void
    {
        $bridge = $this->createBridgeTestDouble(true, IPS_CreateInstance(self::BRIDGE_MODULE_ID));
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $send = static function (array $payload) use ($bridge): void
        {
            $bridge->ReceiveData(json_encode(['Topic' => 'zigbee2mqtt/bridge/response/networkmap', 'Payload' => bin2hex(json_encode($payload))]));
        };
        $send(['status' => 'ok', 'data' => ['type' => 'raw', 'value' => ['nodes' => [], 'links' => []]]]);
        $stored = $bridge->readPairingValue('raw');
        foreach ([
            ['status' => 'error', 'data' => ['type' => 'raw', 'value' => []]],
            ['status' => 'ok'],
            ['status' => 'ok', 'data' => ['type' => 'raw', 'value' => null]],
            ['status' => 'ok', 'data' => ['type' => 'graphviz', 'value' => []]],
            ['status' => 'ok', 'data' => ['type' => 'unknown', 'value' => 'text']]
        ] as $payload) {
            $send($payload);
            $this->assertSame($stored, $bridge->readPairingValue('raw'));
            $this->assertNull($bridge->readPairingValue('graphviz'));
        }
    }

    public function testReceiveDataIgnoresIncompleteMqttFrames(): void
    {
        $bridgeID = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_SetConfiguration($bridgeID, json_encode(['MQTTBaseTopic' => 'zigbee2mqtt']));
        IPS_ApplyChanges($bridgeID);
        $bridge = IPS\InstanceManager::getInstanceInterface($bridgeID);

        $this->assertSame('', $bridge->ReceiveData(json_encode(['Topic' => 'zigbee2mqtt/bridge/state'])));
        $this->assertSame('', $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/state',
            'Payload' => []
        ])));
        $this->assertSame('', $bridge->ReceiveData(json_encode([
            'Topic'   => [],
            'Payload' => bin2hex('{}')
        ])));
    }

    public function testInstallSymconExtensionLoadsBothVersionsFromRootLibs(): void
    {
        foreach ([2 => 'IPSymconExtension.js', 3 => 'IPSymconExtension2.js', 18 => 'IPSymconExtension2.js'] as $version => $filename) {
            $bridge = $this->createBridgeTestDouble(['status' => 'ok', 'data' => []]);
            $bridge->installedZhVersion = $version;

            $this->assertTrue($bridge->InstallSymconExtension());
            $this->assertSame('/bridge/request/extension/save', $bridge->lastTopic);
            $this->assertSame('IPSymconExtension.js', $bridge->lastPayload['name']);
            $this->assertIsString($bridge->lastPayload['code']);
            $this->assertNotEmpty($bridge->lastPayload['code']);
            $this->assertSame(file_get_contents(__DIR__ . '/../libs/' . $filename), $bridge->lastPayload['code']);
        }
    }

    public function testInstallSymconExtensionPreservesExistingRemoteFilename(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->installedZhVersion = 3;
        $bridge->ExtensionFilename = 'ExistingSymconExtension.js';

        $this->assertTrue($bridge->InstallSymconExtension());
        $this->assertSame('ExistingSymconExtension.js', $bridge->lastPayload['name']);
        $this->assertIsString($bridge->lastPayload['code']);
        $this->assertSame(file_get_contents(__DIR__ . '/../libs/IPSymconExtension2.js'), $bridge->lastPayload['code']);
    }

    public function testInstallSymconExtensionDoesNotSendUnreadableCode(): void
    {
        $bridge = new class() {
            use BridgeConfigurationCommandHelper;

            private const EXTENSION_ZH_VERSION = [3 => '__missing_extension_for_test__.js'];
            public int $installedZhVersion = 3;
            public string $ExtensionFilename = '';
            public bool $requestSent = false;
            public array $messages = [];

            private function SendCheckedBridgeRequest(string $topic, array $payload): array|false
            {
                $this->requestSent = true;
                return [];
            }

            public function Translate(string $text): string
            {
                return $text;
            }

            public function LogMessage(string $message, int $severity): void
            {
                $this->messages[] = ['message' => $message, 'severity' => $severity];
            }
        };

        $this->assertFalse($bridge->InstallSymconExtension());
        $this->assertFalse($bridge->requestSent);
        $this->assertCount(1, $bridge->messages);
        $this->assertSame(KL_ERROR, $bridge->messages[0]['severity']);
        $this->assertStringContainsString('__missing_extension_for_test__.js', $bridge->messages[0]['message']);
    }

    public function testCheckOTAUpdateUsesCurrentZigbee2MqttResponseField(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => [
                'id'               => 'test_device',
                'update_available' => true
            ]
        ]);

        $this->assertTrue($bridge->CheckOTAUpdate('test_device'));
        $this->assertSame('/bridge/request/device/ota_update/check', $bridge->lastTopic);
        $this->assertSame(['id' => 'test_device'], $bridge->lastPayload);
        $this->assertSame(10000, $bridge->lastTimeout);
    }

    public function testRequestActionReportsResponsibleBridgeHelper(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $bridge->RequestAction('RunHealthCheck', true);

        $helperTraces = array_values(array_filter(
            $bridge->debugMessages,
            static fn (array $entry): bool => $entry['Message'] === 'HelperTrace'
                && str_contains($entry['Data'], 'BridgeDiagnosticHelper::RunHealthCheck')
        ));
        $this->assertCount(2, $helperTraces);
        $this->assertStringContainsString('[START]', $helperTraces[0]['Data']);
        $this->assertStringContainsString('[END]', $helperTraces[1]['Data']);
    }

    public function testConfigurationFormShowsCachedBridgeStatusOnDirectActionButtons(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setCachedBridgeStatusForTest(true, true, 'epoch');
        $bridge->parentActive = true;
        $bridge->setVersionValuesForTest('6.11', '11.1.0', '2.14.2', true);

        $form = json_decode($bridge->GetConfigurationForm(), true);
        $actions = array_column($form['actions'][0]['items'], null, 'name');

        $this->assertFalse($actions['InstallExtension']['enabled']);
        $this->assertSame('Symcon-Extension is up-to-date', $actions['InstallExtension']['caption']);
        $this->assertFalse($actions['SetLastSeen']['enabled']);
        $this->assertSame('last_seen setting is correct', $actions['SetLastSeen']['caption']);
        $this->assertTrue($actions['PermitJoinOption']['visible']);
    }

    public function testFormRefreshesStaleExpectedExtensionVersionWithoutInstalling(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setCachedBridgeStatusForTest(true, true, 'epoch');
        $bridge->parentActive = true;
        $bridge->setVersionValuesForTest('6.05', '11.1.0', '2.14.2', false);
        $bridge->actualExtensionVersion = 6.05;
        $form = json_decode($bridge->GetConfigurationForm(), true);
        $button = $this->findFormField($form, 'InstallExtension');
        $this->assertTrue($button['enabled']);
        $this->assertFalse($bridge->readPairingValue('extension_is_current'));
        $this->assertSame(6.11, $bridge->actualExtensionVersion);
        $summary = $this->findFormField($form, 'BridgeVersions')['caption'];
        $this->assertStringContainsString('Zigbee2MQTT: 2.14.2', $summary);
        $this->assertStringContainsString('Installed extension: 6.05', $summary);
        $this->assertSame('Offline - version information was last reported', $this->findFormField($form, 'BridgeConnectionStatus')['caption']);
        $this->assertStringContainsString('Bundled extension: 6.11', $summary);
        $this->assertSame('', $bridge->lastTopic);
    }

    public function testUnknownVersionsAreNotReportedAsCurrent(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setCachedBridgeStatusForTest(true, true, 'epoch');
        $bridge->parentActive = true;
        $bridge->setVersionValuesForTest('unknown', '', '', false);
        $form = json_decode($bridge->GetConfigurationForm(), true);
        $this->assertTrue($this->findFormField($form, 'InstallExtension')['enabled']);
        $this->assertFalse($bridge->readPairingValue('extension_is_current'));
        $this->assertStringContainsString('Bundled extension: Unknown', $this->findFormField($form, 'BridgeVersions')['caption']);
    }

    public function testConnectionChangesOnlyUpdateSeparateStatusField(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->setCachedBridgeStatusForTest(true, false, 'epoch');
        $bridge->parentActive = true;
        $bridge->setVersionValuesForTest('6.05', '11.1.0', '2.14.2', false);
        $form = json_decode($bridge->GetConfigurationForm(), true);
        $summary = $this->findFormField($form, 'BridgeVersions')['caption'];
        $bridge->formFieldCalls = [];
        foreach (['offline', 'online', 'online', 'offline', 'offline'] as $state) {
            $bridge->ReceiveData(json_encode([
                'Topic'   => 'zigbee2mqtt/bridge/state',
                'Payload' => json_encode(['state' => $state])
            ]));
        }
        $calls = array_values(array_filter($bridge->formFieldCalls, static fn (array $call): bool => in_array($call['Field'], ['BridgeVersions', 'BridgeConnectionStatus'], true)));
        $this->assertSame([
            ['Field' => 'BridgeConnectionStatus', 'Parameter' => 'caption', 'Value' => 'Online'],
            ['Field' => 'BridgeConnectionStatus', 'Parameter' => 'caption', 'Value' => 'Offline - version information was last reported']
        ], $calls);
        $this->assertSame($summary, $this->findFormField(json_decode($bridge->GetConfigurationForm(), true), 'BridgeVersions')['caption']);
    }

    public function testRepeatedBridgeInfoOnlyUpdatesChangedVersionCaption(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->setCachedBridgeStatusForTest(true, false, 'epoch');
        $bridge->parentActive = true;
        $bridge->setVersionValuesForTest('6.05', '11.1.0', '2.14.2', true);
        $bridge->GetConfigurationForm();
        $bridge->formFieldCalls = [];
        foreach (['2.14.2', '2.14.3', '2.14.3'] as $version) {
            $bridge->ReceiveData(json_encode([
                'Topic'   => 'zigbee2mqtt/bridge/info',
                'Payload' => json_encode(['version' => $version])
            ]));
        }
        $calls = array_values(array_filter($bridge->formFieldCalls, static fn (array $call): bool => in_array($call['Field'], ['BridgeVersions', 'BridgeConnectionStatus'], true)));
        $this->assertCount(1, $calls);
        $this->assertSame('BridgeVersions', $calls[0]['Field']);
        $this->assertStringContainsString('Zigbee2MQTT: 2.14.3', $calls[0]['Value']);
    }

    public function testBridgeShowsGatewayAndReportedZigbee2MqttProtocolsIndependently(): void
    {
        $library = '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}';
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', $library);
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqttClient', $library);
        $mqtt5 = IPS_CreateInstance('{7B0A22DD-3D1D-4812-A178-64F11B37A17D}');
        $mqtt3 = IPS_CreateInstance('{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}');
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_ConnectInstance($id, $mqtt5);
        $bridge = $this->createBridgeTestDouble(true, $id);
        $bridge->setBaseTopicForTest('test-z2m');
        $bridge->parentActive = true;
        $bridge->setVersionValuesForTest('', '11.1.0', '2.14.3', true);
        $caption = fn (): string => $this->findFormField(json_decode($bridge->GetConfigurationForm(), true), 'BridgeMqttProtocols')['caption'] ?? '';
        $report = static function (array $payload, string $topic = 'test-z2m/bridge/info') use ($bridge): void
        {
            $bridge->ReceiveData(json_encode(['Topic' => $topic, 'Payload' => json_encode($payload)]));
        };

        $this->assertSame('Symcon gateway MQTT 5 | Zigbee2MQTT not reported', $caption());
        $report(['mqtt' => ['version' => 4], 'config' => ['mqtt' => ['version' => 5]]]);
        $this->assertSame(
            'Symcon gateway MQTT 5 | Zigbee2MQTT MQTT 3.1.1',
            $bridge->updatedFields['BridgeMqttProtocols']['caption']
        );
        $report(['mqtt' => ['version' => 5]], 'else-z2m/bridge/info');
        $this->assertSame('Symcon gateway MQTT 5 | Zigbee2MQTT MQTT 3.1.1', $caption());
        $report(['state' => 'offline'], 'test-z2m/bridge/state');
        $this->assertSame('Symcon gateway MQTT 5 | Zigbee2MQTT MQTT 3.1.1 (last reported)', $caption());

        IPS_DisconnectInstance($id);
        IPS_ConnectInstance($id, $mqtt3);
        $bridge->MessageSink(time(), $id, FM_CONNECT, []);
        $this->assertSame('Symcon gateway MQTT 3.1.1 | Zigbee2MQTT not reported', $caption());
        $report(['state' => 'online'], 'test-z2m/bridge/state');
        $report(['mqtt' => ['version' => 5]]);
        $this->assertSame('Symcon gateway MQTT 3.1.1 | Zigbee2MQTT MQTT 5', $caption());
        $report(['config' => ['mqtt' => ['version' => 5]]]);
        $this->assertSame('Symcon gateway MQTT 3.1.1 | Zigbee2MQTT not reported', $caption());
    }

    public function testConnectionCaptionRetriesAfterTemporaryFormUpdateFailure(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->setCachedBridgeStatusForTest(true, false, 'epoch');
        $bridge->parentActive = true;
        $bridge->setVersionValuesForTest('6.05', '11.1.0', '2.14.2', false);
        $bridge->GetConfigurationForm();
        $bridge->formFieldCalls = [];
        $message = json_encode(['Topic' => 'zigbee2mqtt/bridge/state', 'Payload' => '{"state":"online"}']);
        $bridge->failFormUpdates = true;
        $bridge->ReceiveData($message);
        $this->assertSame([], $bridge->formFieldCalls);
        $bridge->failFormUpdates = false;
        $bridge->ReceiveData($message);
        $this->assertSame([
            ['Field' => 'BridgeConnectionStatus', 'Parameter' => 'caption', 'Value' => 'Online']
        ], $bridge->formFieldCalls);
    }

    public function testApplyChangesDoesNotInstallOutdatedExtensionOnOnlineBridge(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_SetProperty($id, 'MQTTBaseTopic', 'zigbee2mqtt');
        $bridge = new class($id) extends Zigbee2MQTTBridge {
            public int $installCalls = 0;
            public function InstallSymconExtension(): bool
            {
                $this->installCalls++;
                return true;
            }
            public function RequestOptions(int $Timeout = 5000): bool
            {
                return true;
            }
            protected function HasActiveParent(): bool
            {
                return true;
            }
        };
        $bridge->Create();
        $bridge->SetProperty('MQTTBaseTopic', 'zigbee2mqtt');
        SetValue(IPS_GetObjectIDByIdent('zigbee_herdsman', $id), '11.1.0');
        SetValue(IPS_GetObjectIDByIdent('extension_version', $id), '6.05');
        SetValue(IPS_GetObjectIDByIdent('extension_loaded', $id), true);
        $bridge->ApplyChanges();
        $this->assertSame(0, $bridge->installCalls);
        $this->assertSame(6.11, $bridge->actualExtensionVersion);
        $this->assertFalse(GetValue(IPS_GetObjectIDByIdent('extension_is_current', $id)));
    }

    public function testUpgradeClearsRetiredHostMaintenance(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $bridge = new class($id) extends Zigbee2MQTTBridge {
            protected function getTime(): int
            {
                return 100;
            }

            public function restoreLegacyRuntimeState(): void
            {
                $this->RegisterTimer('CheckNativeUpdatePublication', 1000, '');
                $this->SetBuffer('NativeStableOffer', 'Legacy offer');
                $this->SetBuffer('NativeStableJob', 'Legacy maintenance key');
                $this->SetBuffer('NativeStableStatus', 'Legacy status');
            }

            public function legacyRuntimeState(): array
            {
                return [
                    $this->GetTimerInterval('CheckNativeUpdatePublication'),
                    $this->GetBuffer('NativeStableOffer'),
                    $this->GetBuffer('NativeStableJob'),
                    $this->GetBuffer('NativeStableStatus')
                ];
            }
        };
        $bridge->Create();
        $bridge->restoreLegacyRuntimeState();

        $bridge->ApplyChanges();

        $this->assertSame([0, '', '', ''], $bridge->legacyRuntimeState());

        $form = json_decode(file_get_contents(__DIR__ . '/../Bridge/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($this->findFormField($form, 'NativeStableStatus'));
        $this->assertNotNull($this->findFormField($form, 'NativeStableUpdateWizard'));
        $this->assertNotNull($this->findFormField($form, 'NativeDevWizard'));
        $this->assertNotNull($this->findFormField($form, 'NativeRestoreWizard'));
    }

    public function testNativeHostStatusUsesTheGatewayBaseTopicAndAValidSignature(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $bridge = new class($id) extends Zigbee2MQTTBridge {
            public string $replyBase = 'test/Z2M-1';
            public string $replyStatus = 'running';
            public array $topics = [];
            public array $updatedFields = [];

            protected function SendSensitiveData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                $this->topics[] = $Topic;
                $id = $Payload['id'];
                $fields = ['response', $this->replyBase, 'status', $id, $this->replyStatus, '2.14.4', ''];
                return [
                    'id'        => $id,
                    'status'    => $this->replyStatus,
                    'installed' => '2.14.4',
                    'target'    => '',
                    'signature' => hash_hmac('sha256', implode("\n", $fields), str_repeat('a', 64))
                ];
            }

            protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
            {
                $this->updatedFields[$Field][$Parameter] = $Value;
                return true;
            }
        };
        $bridge->Create();
        $bridge->SetProperty('MQTTBaseTopic', 'test/Z2M-2');
        $bridge->ApplyChanges();
        IPS_SetName($id, 'Pi 5 Bad');
        $key = str_repeat('a', 64);

        $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $popup = $this->findFormField($form, 'NativeMaintenanceStatusWizard')['popup'];
        $this->assertSame('PasswordTextBox', $this->findFormField($popup, 'NativeMaintenanceKey')['type']);
        $resultField = $this->findFormField($popup, 'NativeHostStatusResult');
        $this->assertNotNull($resultField);
        $this->assertSame('Label', $resultField['type']);
        $this->assertFalse($resultField['visible']);
        $this->assertArrayNotHasKey('buttons', $popup);
        $button = $this->findFormField($popup, 'NativeHostStatusCheck');
        $this->assertSame('Button', $button['type']);
        $this->assertSame('Z2M_UICheckNativeHostStatus($id, $NativeMaintenanceKey ?? \'\', $NativeMaintenanceRememberKey ?? false);', $button['onClick']);

        $error = $bridge->UICheckNativeHostStatus($key);
        $this->assertStringContainsString('No verified response', $error);
        $this->assertSame(0xA1281C, $bridge->updatedFields['NativeHostStatusResult']['color']);
        $this->assertSame($error, $bridge->updatedFields['NativeHostStatusResult']['caption']);
        $this->assertTrue($bridge->updatedFields['NativeHostStatusResult']['visible']);

        $bridge->replyBase = 'test/Z2M-2';
        $running = $bridge->UICheckNativeHostStatus($key);
        $this->assertSame('Zigbee2MQTT 2.14.4 on Pi 5 Bad (test/Z2M-2) is running.', $running);
        $this->assertSame(0x187839, $bridge->updatedFields['NativeHostStatusResult']['color']);
        $this->assertSame($running, $bridge->updatedFields['NativeHostStatusResult']['caption']);

        $bridge->replyStatus = 'stopped';
        $stopped = $bridge->UICheckNativeHostStatus($key);
        $this->assertSame('Zigbee2MQTT 2.14.4 on Pi 5 Bad (test/Z2M-2) is stopped.', $stopped);
        $this->assertSame(0x875600, $bridge->updatedFields['NativeHostStatusResult']['color']);
        $this->assertSame($stopped, $bridge->updatedFields['NativeHostStatusResult']['caption']);
        $this->assertSame(array_fill(0, 3, '/bridge/symcon-native-update/request/status'), $bridge->topics);
    }

    public function testNativeMaintenanceKeyIsOptInAndLockedToTheBridgeConnection(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $parent = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $bridge = new class($id) extends Zigbee2MQTTBridge {
            public bool $verified = true;
            public array $sent = [];

            protected function SendSensitiveData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                $this->sent[] = $Payload;
                if ($Timeout === 0) {
                    return true;
                }
                $action = basename($Topic);
                $id = $Payload['id'];
                $status = $action === 'status' ? 'running' : 'available';
                $target = $action === 'status' ? '' : '2.14.5';
                $fields = ['response', 'test/Z2M-2', $action, $id, $status, '2.14.4', $target];
                return [
                    'id'        => $id,
                    'status'    => $status,
                    'installed' => '2.14.4',
                    'target'    => $target,
                    'signature' => hash_hmac('sha256', implode("\n", $fields), str_repeat($this->verified ? 'a' : 'b', 64))
                ];
            }
        };
        $bridge->Create();
        $bridge->SetProperty('MQTTBaseTopic', 'test/Z2M-2');
        $bridge->ApplyChanges();
        IPS_ConnectInstance($id, $parent);
        $key = str_repeat('a', 64);
        $missingKey = 'Enter the 64-character maintenance key from the Linux host.';
        $wizardStates = function (array $form): array
        {
            $states = [];
            foreach (['Stable' => 'NativeStableUpdateWizard', 'Dev' => 'NativeDevWizard', 'Restore' => 'NativeRestoreWizard'] as $action => $wizard) {
                $page = $this->findFormField($form, $wizard)['popup']['pages'][0];
                $states[$action] = [
                    $this->findFormField($page, 'Native' . $action . 'Key')['visible'],
                    $this->findFormField($page, 'Native' . $action . 'SavedKeyHint')['visible']
                ];
            }
            return $states;
        };
        $this->assertSame(
            array_fill_keys(['Stable', 'Dev', 'Restore'], [true, false]),
            $wizardStates(json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR))
        );

        $this->assertStringContainsString('is running', $bridge->UICheckNativeHostStatus($key));
        $this->assertSame($missingKey, $bridge->UICheckNativeHostStatus(''));
        $bridge->verified = false;
        $this->assertStringContainsString('No verified response', $bridge->UICheckNativeHostStatus($key, true));
        $this->assertSame($missingKey, $bridge->UICheckNativeHostStatus(''));
        $bridge->verified = true;
        $this->assertStringContainsString('is running', $bridge->UICheckNativeHostStatus($key, true));
        $this->assertStringContainsString('is running', $bridge->UICheckNativeHostStatus(''));
        $this->assertSame('', $bridge->UICheckNativeStableUpdate(''));
        $offer = $bridge->UIGetNativeStableUpdateItems()[1]['value'];
        $this->assertStringContainsString('requested', $bridge->UIConfirmNativeStableUpdate('', $offer));
        $formJson = $bridge->GetConfigurationForm();
        $form = json_decode($formJson, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($this->findFormField($form, 'NativeMaintenanceSavedKeyHint')['visible']);
        $this->assertSame(array_fill_keys(['Stable', 'Dev', 'Restore'], [false, true]), $wizardStates($form));
        $this->assertStringNotContainsString($key, $formJson);
        $this->assertStringNotContainsString($key, json_encode($bridge->sent, JSON_THROW_ON_ERROR));

        IPS_DisconnectInstance($id);
        $bridge->SetProperty('MQTTBaseTopic', 'test/Z2M-1');
        $bridge->ApplyChanges();
        IPS_ConnectInstance($id, $parent);
        $this->assertSame($missingKey, $bridge->UICheckNativeHostStatus(''));
        IPS_DisconnectInstance($id);
        $bridge->SetProperty('MQTTBaseTopic', 'test/Z2M-2');
        $bridge->ApplyChanges();
        IPS_ConnectInstance($id, IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID));
        $this->assertSame($missingKey, $bridge->UICheckNativeHostStatus(''));
        IPS_DisconnectInstance($id);
        IPS_ConnectInstance($id, $parent);
        $bridge->UIForgetNativeHostKey();
        $this->assertSame($missingKey, $bridge->UICheckNativeHostStatus(''));
        $this->assertSame(
            array_fill_keys(['Stable', 'Dev', 'Restore'], [true, false]),
            $wizardStates(json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR))
        );
    }

    public function testMaintenanceSetupDownloadsAndVerifiesTheSelectedInstallation(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $parent = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $bridge = new class($id) extends Zigbee2MQTTBridge {
            public bool $verified = false;
            public array $setupKeys = [];
            public array $topics = [];
            public string $command = '';

            protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
            {
                if ($Field === 'MaintenanceSetupCommand' && $Parameter === 'value') {
                    $this->command = $Value;
                }
                return parent::UpdateFormField($Field, $Parameter, $Value);
            }

            protected function SendDataToParent(string $Data): string
            {
                $packet = json_decode($Data, true, flags: JSON_THROW_ON_ERROR);
                $request = json_decode(hex2bin($packet['Payload']), true, flags: JSON_THROW_ON_ERROR);
                $this->topics[] = $packet['Topic'];
                if (!isset($request['id'], $request['transaction'])) {
                    return '';
                }
                $action = basename($packet['Topic']);
                $fields = ['response', 'zigbee2mqtt', $action, $request['id'], 'running', '2.14.4', ''];
                $key = $this->setupKeys[$action] ?? '';
                $response = [
                    'id'          => $request['id'],
                    'status'      => 'running',
                    'installed'   => '2.14.4',
                    'target'      => '',
                    'transaction' => $request['transaction'],
                    'signature'   => hash_hmac('sha256', implode("\n", $fields), $this->verified ? $key : str_repeat('b', 64))
                ];
                $this->ReceiveData(json_encode([
                    'Topic'   => str_replace('/request/', '/response/', $packet['Topic']),
                    'Payload' => bin2hex(json_encode($response, JSON_THROW_ON_ERROR))
                ], JSON_THROW_ON_ERROR));
                return '';
            }
        };
        $bridge->Create();
        $bridge->SetProperty('MQTTBaseTopic', 'zigbee2mqtt');
        $bridge->ApplyChanges();
        $this->assertNotSame('', $bridge->UIValidateMaintenanceSetup('compose'));
        IPS_ConnectInstance($id, $parent);
        $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(4, $this->findFormField($form, 'MaintenanceSetupWizard')['popup']['pages']);
        $this->assertStringNotContainsString('MaintenanceSetupKey', json_encode($form, JSON_THROW_ON_ERROR));
        $this->assertSame('maintenanceInstall', $bridge->UIGetMaintenanceSetupNextPage('compose', true));
        $this->assertStringContainsString('download the installer', $bridge->UIConnectMaintenanceSetup('compose'));
        $this->assertSame('', $bridge->UIShowMaintenanceSetupCommand('native', 'paste'));
        $this->assertSame(1, preg_match('~\n([a-z0-9+/=\n]+)\nSYMCON_Z2M_INSTALLER\n~i', $bridge->command, $paste));
        $pastedScript = gzdecode(base64_decode($paste[1], true));
        $this->assertStringContainsString(hash('sha256', $pastedScript), $bridge->command);
        foreach (['native', 'compose'] as $mode) {
            $download = $bridge->UIDownloadMaintenanceSetup($mode);
            $prefix = 'data:text/plain;base64,';
            $this->assertStringStartsWith($prefix, $download);
            $script = base64_decode(substr($download, strlen($prefix)), true);
            if ($mode === 'native') {
                $this->assertSame($pastedScript, $script);
            }
            $this->assertStringContainsString("mode='$mode'", $script);
            $this->assertStringContainsString("'" . base64_encode('zigbee2mqtt') . "'", $script);
            $this->assertSame(1, preg_match("/base64\\.b64decode\\('([A-Za-z0-9+\\/=]+)'/", $script, $matches));
            $files = json_decode(base64_decode($matches[1], true), true, flags: JSON_THROW_ON_ERROR);
            $key = trim(base64_decode($files['setup-key'], true));
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $key);
            $bridge->setupKeys[$mode === 'native' ? 'status' : 'status-compose'] = $key;
            $this->assertSame($download, $bridge->UIDownloadMaintenanceSetup($mode));
        }
        $this->assertNotSame($bridge->setupKeys['status'], $bridge->setupKeys['status-compose']);
        $this->assertSame('maintenancePair', $bridge->UIGetMaintenanceSetupNextPage('compose', true));
        $this->assertStringContainsString('No verified response', $bridge->UIConnectMaintenanceSetup('compose'));
        $this->assertStringContainsString('Enter the 64-character', $bridge->UICheckNativeHostStatus(''));

        $bridge->verified = true;
        $this->assertSame('', $bridge->UIConnectMaintenanceSetup('native'));
        $this->assertStringEndsWith('/request/status', end($bridge->topics));
        $this->assertSame('', $bridge->UIConnectMaintenanceSetup('compose'));
        $this->assertStringEndsWith('/request/status-compose', end($bridge->topics));
        $this->assertStringContainsString('connected', $bridge->UIGetMaintenanceSetupResult()[0]['caption']);
        $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($this->findFormField($form, 'NativeStableUpdateWizard')['visible']);
        $this->assertStringContainsString('Docker Compose', $bridge->UICheckNativeStableUpdate(''));
        $this->assertStringContainsString('is running', $bridge->UICheckNativeHostStatus(''));
        $this->assertStringEndsWith('/request/status-compose', end($bridge->topics));
        $this->assertStringNotContainsString($bridge->setupKeys['status-compose'], json_encode($form, JSON_THROW_ON_ERROR));
    }

    public function testMaintenanceSetupDownloadExpiresAndCanOnlyBeUsedOnceForItsBridge(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $parent = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $bridge = new class($id) extends Zigbee2MQTTBridge {
            public string $command = '';
            public string $hook = '';

            protected function RegisterHook(string $HookPath): bool
            {
                $this->hook = $HookPath;
                return true;
            }

            protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
            {
                if ($Field === 'MaintenanceSetupCommand' && $Parameter === 'value') {
                    $this->command = $Value;
                }
                return parent::UpdateFormField($Field, $Parameter, $Value);
            }

            public function ExpireDownload(): void
            {
                $grant = json_decode($this->GetBuffer('MaintenanceSetupDownload'), true, flags: JSON_THROW_ON_ERROR);
                $grant['expires'] = time() - 1;
                $this->SetBuffer('MaintenanceSetupDownload', json_encode($grant, JSON_THROW_ON_ERROR));
            }
        };
        $bridge->Create();
        $bridge->SetProperty('MQTTBaseTopic', 'zigbee2mqtt');
        $bridge->ApplyChanges();
        IPS_ConnectInstance($id, $parent);
        $consume = new ReflectionMethod(Zigbee2MQTTBridge::class, 'ConsumeMaintenanceSetupDownload');
        $issue = function (string $mode = 'native') use ($bridge, $id): string
        {
            $this->assertSame('', $bridge->UIShowMaintenanceSetupCommand($mode, 'https', 'https://symcon.example:3777/'));
            $this->assertSame('symcon-z2m-setup-' . $id, $bridge->hook);
            $this->assertStringContainsString("--proto '=https'", $bridge->command);
            $this->assertStringContainsString('https://symcon.example:3777/hook/' . $bridge->hook, $bridge->command);
            $this->assertSame(1, preg_match('/X-Symcon-Z2M-Setup: ([a-f0-9]{64})/', $bridge->command, $parts));
            return $parts[1];
        };
        $this->assertNotSame('', $bridge->UIShowMaintenanceSetupCommand('native', 'https', 'http://symcon.example:3777'));
        $this->assertSame('', $bridge->hook);
        $token = $issue();
        $this->assertNull($consume->invoke($bridge, str_repeat('0', 64)));
        $script = $consume->invoke($bridge, $token);
        $this->assertNotNull($script);
        $this->assertStringContainsString(hash('sha256', $script), $bridge->command);
        $this->assertSame('data:text/plain;base64,' . base64_encode($script), $bridge->UIDownloadMaintenanceSetup('native'));
        $this->assertNull($consume->invoke($bridge, $token));

        $expired = $issue();
        $bridge->ExpireDownload();
        $this->assertNull($consume->invoke($bridge, $expired));

        $old = $issue();
        $new = $issue('compose');
        $this->assertNull($consume->invoke($bridge, $old));
        $this->assertStringContainsString("mode='compose'", $consume->invoke($bridge, $new));

        $moved = $issue();
        IPS_DisconnectInstance($id);
        $bridge->SetProperty('MQTTBaseTopic', 'other/zigbee2mqtt');
        $bridge->ApplyChanges();
        IPS_ConnectInstance($id, $parent);
        $this->assertTrue($consume->invoke($bridge, $moved) === null, 'A download must expire when the base topic changes');
        $revoked = $issue();
        $bridge->UIForgetNativeHostKey();
        $this->assertNull($consume->invoke($bridge, $revoked));
    }

    public function testNativeStableUpdateRequiresVerifiedOfferAndCanOnlyBeConfirmedOnce(): void
    {
        $form = json_decode(file_get_contents(__DIR__ . '/../Bridge/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $pages = $this->findFormField($form, 'NativeStableUpdateWizard')['popup']['pages'];
        $this->assertArrayNotHasKey('onConfirm', $pages[0]);
        $this->assertStringContainsString('Z2M_UIConfirmNativeStableUpdate', $pages[1]['onConfirm']);

        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $bridge = new class($id) extends Zigbee2MQTTBridge {
            public array $sent = [];
            public bool $signReply = false;

            protected function SendSensitiveData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                $this->sent[] = [$Topic, $Payload, $Timeout];
                if ($Timeout === 0) {
                    return true;
                }
                $data = ['id' => $Payload['id'], 'status' => 'available', 'installed' => '2.14.2', 'target' => '2.14.3'];
                $fields = ['response', 'native-fixture', 'check', $data['id'], $data['status'], $data['installed'], $data['target']];
                $data['signature'] = hash_hmac('sha256', implode("\n", $fields), str_repeat($this->signReply ? 'a' : 'b', 64));
                return $data;
            }
        };
        $bridge->Create();
        $bridge->SetProperty('MQTTBaseTopic', 'native-fixture');
        $bridge->ApplyChanges();
        $key = str_repeat('a', 64);
        $this->assertNotSame('', $bridge->UICheckNativeStableUpdate($key));
        $this->assertCount(1, $bridge->UIGetNativeStableUpdateItems());

        $bridge->signReply = true;
        $this->assertSame('', $bridge->UICheckNativeStableUpdate($key));
        $items = $bridge->UIGetNativeStableUpdateItems();
        $this->assertStringContainsString('2.14.2 to 2.14.3', $items[0]['caption']);
        $offer = $items[1]['value'];
        $this->assertCount(2, $bridge->sent);
        $this->assertStringContainsString('again', $bridge->UIConfirmNativeStableUpdate($key, 'stale'));
        $this->assertCount(2, $bridge->sent);
        $this->assertStringContainsString('requested', $bridge->UIConfirmNativeStableUpdate($key, $offer));
        $bridge->UIConfirmNativeStableUpdate($key, $offer);
        $this->assertCount(3, $bridge->sent);
        [$topic, $request, $timeout] = $bridge->sent[2];
        $this->assertSame('/bridge/symcon-native-update/request/apply', $topic);
        $this->assertSame(0, $timeout);
        $this->assertSame('2.14.3', $request['target']);
        $this->assertStringNotContainsString($key, json_encode($bridge->sent, JSON_THROW_ON_ERROR));
        $this->assertSame(hash_hmac('sha256', implode("\n", ['request', 'native-fixture', 'apply', $request['id'], $request['expires'], '2.14.3']), $key), $request['signature']);

        $reply = ['id' => $request['id'], 'status' => 'rolled-back', 'installed' => '2.14.2', 'target' => '2.14.3'];
        $fields = ['response', 'native-fixture', 'apply', $reply['id'], $reply['status'], $reply['installed'], $reply['target']];
        $replyKey = hash_hmac('sha256', implode("\n", ['reply', 'native-fixture', 'apply', $request['id']]), $key);
        $reply['signature'] = hash_hmac('sha256', implode("\n", $fields), $replyKey);
        $bridge->ReceiveData(json_encode([
            'Topic'   => 'native-fixture/bridge/symcon-native-update/response/apply',
            'Retain'  => true,
            'Payload' => json_encode($reply, JSON_THROW_ON_ERROR)
        ], JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('requested', $bridge->NativeMaintenanceStatus);
        $bridge->ReceiveData(json_encode([
            'Topic'   => 'native-fixture/bridge/symcon-native-update/response/apply',
            'Payload' => json_encode($reply, JSON_THROW_ON_ERROR)
        ], JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('restored', $bridge->NativeMaintenanceStatus);
        $this->assertSame([], $bridge->NativeMaintenanceJob);
    }

    public function testNativeChannelChangesConfirmTheExactCommitAndStableBackup(): void
    {
        $form = json_decode(file_get_contents(__DIR__ . '/../Bridge/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $key = str_repeat('a', 64);
        $commit = str_repeat('b', 40);
        $backup = '2.14.3@' . str_repeat('c', 32);
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $bridge = new class($id) extends Zigbee2MQTTBridge {
            public array $sent = [];
            public string $installed;
            public string $target;
            public string $checkStatus = 'available';

            protected function SendSensitiveData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                $this->sent[] = [$Topic, $Payload, $Timeout];
                if ($Timeout === 0) {
                    return true;
                }
                return $this->response(basename($Topic), $Payload['id'], $this->checkStatus, $this->installed);
            }

            public function response(string $action, string $id, string $status, string $installed): array
            {
                $payload = ['id' => $id, 'status' => $status, 'installed' => $installed, 'target' => $this->target];
                $key = str_repeat('a', 64);
                if (str_starts_with($action, 'apply')) {
                    $key = hash_hmac('sha256', implode("\n", ['reply', 'native-fixture', $action, $id]), $key);
                }
                $payload['signature'] = hash_hmac('sha256', implode("\n", ['response', 'native-fixture', $action, $id, $status, $installed, $this->target]), $key);
                return $payload;
            }
        };
        $bridge->Create();
        $bridge->SetProperty('MQTTBaseTopic', 'native-fixture');
        $bridge->ApplyChanges();
        $cases = [
            ['dev', 'NativeDevWizard', 'NativeDevOfferID', '2.14.3', '2.14.3-dev', $commit, 'Dev commit ' . $commit, 'updated', 'was started'],
            ['dev', 'NativeDevWizard', 'NativeDevOfferID', '2.14.3-dev', '2.14.3-dev', $commit, 'previous local Dev build', 'updated', 'was started'],
            ['dev', 'NativeDevWizard', 'NativeDevOfferID', '2.14.3-dev', '2.14.3-dev', $commit, 'previous local Dev build', 'rolled-back', 'restored the previous local Dev build'],
            ['restore', 'NativeRestoreWizard', 'NativeRestoreOfferID', '2.14.3-dev', '2.14.3', $backup, 'Changes such as paired devices', 'updated', 'were restored']
        ];
        foreach ($cases as [$operation, $wizard, $offerField, $installed, $started, $target, $confirmation, $status, $result]) {
            $pages = $this->findFormField($form, $wizard)['popup']['pages'];
            $this->assertStringContainsString('UICheckNativeUpdate', $pages[0]['validate']);
            $this->assertArrayNotHasKey('onConfirm', $pages[0]);
            $this->assertStringContainsString($offerField, $pages[1]['onConfirm']);

            $bridge->sent = [];
            $bridge->installed = $installed;
            $bridge->target = $target;
            $this->assertSame('', $bridge->UICheckNativeUpdate($key, $operation));
            $this->assertSame('/bridge/symcon-native-update/request/check-' . $operation, $bridge->sent[0][0]);
            $this->assertCount(1, $bridge->sent);
            $items = $bridge->UIGetNativeUpdateItems($operation);
            $this->assertStringContainsString($confirmation, $items[0]['caption']);
            $this->assertSame($offerField, $items[1]['name']);
            $offer = $items[1]['value'];
            $bridge->UIConfirmNativeUpdate($key, $offer, 'update');
            $this->assertCount(1, $bridge->sent);
            $this->assertStringContainsString('requested', $bridge->UIConfirmNativeUpdate($key, $offer, $operation));
            $bridge->UIConfirmNativeUpdate($key, $offer, $operation);
            $this->assertCount(2, $bridge->sent);
            [$topic, $request, $timeout] = $bridge->sent[1];
            $this->assertSame('/bridge/symcon-native-update/request/apply-' . $operation, $topic);
            $this->assertSame($target, $request['target']);
            $this->assertSame(0, $timeout);

            $bridge->ReceiveData(json_encode([
                'Topic'   => 'native-fixture/bridge/symcon-native-update/response/apply-' . $operation,
                'Payload' => json_encode($bridge->response('apply-' . $operation, $request['id'], $status, $started), JSON_THROW_ON_ERROR)
            ], JSON_THROW_ON_ERROR));
            $this->assertStringContainsString($result, $bridge->NativeMaintenanceStatus);
            $this->assertSame([], $bridge->NativeMaintenanceJob);
        }

        $bridge->sent = [];
        $bridge->installed = '2.14.3-dev';
        $bridge->target = $commit;
        $bridge->checkStatus = 'current';
        $this->assertStringContainsString('already on the latest Dev commit ' . $commit, $bridge->UICheckNativeUpdate($key, 'dev'));
        $this->assertCount(1, $bridge->sent);
    }

    public function testNativeServiceUpdateShowsOnlyVerifiedResultsForTheConfirmedCommit(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $bridge = new class($id) extends Zigbee2MQTTBridge {
            public array $sent = [];

            protected function SendSensitiveData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                $this->sent[] = [$Topic, $Payload, $Timeout];
                if ($Timeout === 0) {
                    return true;
                }
                $target = str_repeat('b', 40);
                $reply = ['id' => $Payload['id'], 'status' => 'available', 'installed' => '1.0.0', 'target' => $target];
                $fields = ['response', 'fixture', 'check-service', $reply['id'], $reply['status'], $reply['installed'], $target];
                $reply['signature'] = hash_hmac('sha256', implode("\n", $fields), str_repeat('a', 64));
                return $reply;
            }
        };
        $bridge->Create();
        $bridge->SetProperty('MQTTBaseTopic', 'fixture');
        $bridge->ApplyChanges();
        $key = str_repeat('a', 64);
        $target = str_repeat('b', 40);
        $readStatus = function () use ($bridge): array
        {
            $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
            return $this->findFormField($form, 'NativeServiceUpdateStatus');
        };
        $respond = static function (array $request, string $status, string $replyTarget) use ($bridge, $key): void
        {
            $replyKey = hash_hmac('sha256', implode("\n", ['reply', 'fixture', 'apply-service', $request['id']]), $key);
            $fields = ['response', 'fixture', 'apply-service', $request['id'], $status, '1.0.0', $replyTarget];
            $payload = [
                'id'        => $request['id'],
                'status'    => $status,
                'installed' => '1.0.0',
                'target'    => $replyTarget,
                'signature' => hash_hmac('sha256', implode("\n", $fields), $replyKey)
            ];
            $bridge->ReceiveData(json_encode([
                'Topic'   => 'fixture/bridge/symcon-native-update/response/apply-service',
                'Retain'  => true,
                'Payload' => json_encode($payload, JSON_THROW_ON_ERROR)
            ], JSON_THROW_ON_ERROR));
        };

        $this->assertFalse($readStatus()['visible']);
        foreach (['updated' => 0x187839, 'rolled-back' => 0x875600] as $status => $color) {
            $bridge->sent = [];
            $this->assertSame('', $bridge->UICheckNativeUpdate($key, 'service'));
            $this->assertSame('/bridge/symcon-native-update/request/check-service', $bridge->sent[0][0]);
            $offer = $bridge->UIGetNativeUpdateItems('service');
            $this->assertStringContainsString($target, $offer[0]['caption']);
            $bridge->UIConfirmNativeServiceUpdate($key, $offer[1]['value']);
            $this->assertSame('/bridge/symcon-native-update/request/apply-service', $bridge->sent[1][0]);
            $request = $bridge->sent[1][1];
            $this->assertSame($target, $request['target']);
            $this->assertCount(2, $bridge->sent);
            $respond($request, $status, str_repeat('c', 40));
            $this->assertSame('Maintenance service update requested.', $readStatus()['caption']);

            $respond($request, $status, $target);
            $field = $readStatus();
            $this->assertTrue($field['visible']);
            $this->assertSame($color, $field['color']);
            $this->assertStringContainsString(
                $status === 'updated' ? 'Maintenance service update successful' : 'previous service is running again',
                $field['caption']
            );
            $this->assertSame([], $bridge->NativeMaintenanceJob);
        }
    }

    public function testConfigurationFormShowsCompactReadOnlyVariableMaintenanceOverview(): void
    {
        $form = json_decode(file_get_contents(__DIR__ . '/../Bridge/form.json'), true);

        $this->assertNotNull($this->findFormField($form, 'StaleVariableInstanceSummary'));
        $this->assertNotNull($this->findFormField($form, 'StaleVariableOpenInstance'));
        $this->assertNotNull($this->findFormField($form, 'CustomProfileList'));
        $this->assertNotNull($this->findFormField($form, 'CustomProfileStatus'));
        $this->assertNotNull($this->findFormField($form, 'CustomProfileOpenVariable'));
        $this->assertNull($this->findFormField($form, 'StaleVariableClearCandidates'));
        $this->assertNull($this->findFormField($form, 'StaleVariableDeleteWarning'));
    }

    public function testCustomProfileScanOnlyListsOverridesFromAssignedInstances(): void
    {
        $splitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $otherSplitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $bridgeID = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_SetConfiguration($bridgeID, json_encode(['MQTTBaseTopic' => 'zigbee2mqtt']));
        IPS_ApplyChanges($bridgeID);
        IPS_ConnectInstance($bridgeID, $splitterID);

        $ownedDeviceID = $this->createConfiguredVariableMaintenanceInstance(
            self::DEVICE_MODULE_ID,
            'zigbee2mqtt',
            'Owned/Device',
            $splitterID
        );
        $ownedGroupID = $this->createConfiguredVariableMaintenanceInstance(
            self::GROUP_MODULE_ID,
            'zigbee2mqtt',
            'Owned/Group',
            $splitterID
        );
        $foreignDeviceID = $this->createConfiguredVariableMaintenanceInstance(
            self::DEVICE_MODULE_ID,
            'zigbee2mqtt',
            'Foreign/Device',
            $otherSplitterID
        );

        $profileVariableID = $this->createCustomProfileTestVariable($ownedDeviceID, 'custom_profile', 'Custom profile');
        IPS_SetVariableCustomProfile($profileVariableID, 'My.CustomProfile');
        $presentationVariableID = $this->createCustomProfileTestVariable($ownedGroupID, 'custom_presentation', 'Custom presentation');
        IPS_SetVariableCustomPresentation($presentationVariableID, ['PRESENTATION' => 'Test.Presentation', 'MIN' => 1]);
        $plainVariableID = $this->createCustomProfileTestVariable($ownedDeviceID, 'plain', 'Plain variable');
        $foreignVariableID = $this->createCustomProfileTestVariable($foreignDeviceID, 'foreign', 'Foreign variable');
        IPS_SetVariableCustomProfile($foreignVariableID, 'Foreign.Profile');

        $bridge = IPS\InstanceManager::getInstanceInterface($bridgeID);
        $bridge->RequestAction('ScanCustomProfiles', true);
        $form = json_decode($bridge->GetConfigurationForm(), true);
        $list = $this->findFormField($form, 'CustomProfileList');
        $rows = $list['values'];
        $rowsByVariableID = array_column($rows, null, 'variable_id');

        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing([$profileVariableID, $presentationVariableID], array_column($rows, 'variable_id'));
        $this->assertSame('My.CustomProfile', $rowsByVariableID[$profileVariableID]['custom_profile']);
        $this->assertSame('My.CustomProfile', $rowsByVariableID[$profileVariableID]['custom_presentation']);
        $this->assertSame('Select', $rowsByVariableID[$profileVariableID]['action']);
        $this->assertSame(
            'Test.Presentation',
            json_decode($rowsByVariableID[$presentationVariableID]['custom_presentation'], true)['PRESENTATION']
        );
        $this->assertNotContains($plainVariableID, array_column($rows, 'variable_id'));
        $this->assertNotContains($foreignVariableID, array_column($rows, 'variable_id'));

        $status = $this->findFormField($form, 'CustomProfileStatus');
        $this->assertSame('Variables with custom configuration: 2', $status['caption']);

        $selectionMethod = new ReflectionMethod($bridge, 'SelectCustomProfileVariableFromForm');
        $this->assertTrue($selectionMethod->invoke($bridge, json_encode(['variable_id' => $profileVariableID])));
        $this->assertFalse($selectionMethod->invoke($bridge, json_encode(['variable_id' => $foreignVariableID])));
    }

    public function testConfigurationFormOmitsObsoleteVariableProfileDiagnostics(): void
    {
        $form = json_decode(file_get_contents(__DIR__ . '/../Bridge/form.json'), true);

        $this->assertNull($this->findFormField($form, 'VariableProfileDiagnostics'));
        $this->assertNull($this->findFormField($form, 'VariableProfileDiagnosticsList'));
    }

    public function testConfigurationFormShowsTestCenterAtTopLevel(): void
    {
        $form = json_decode(file_get_contents(__DIR__ . '/../Bridge/form.json'), true);

        $this->assertSame(
            1,
            count(array_filter(
                $form['actions'],
                static fn (array $item): bool => ($item['type'] ?? '') === 'TestCenter'
            ))
        );
        $this->assertNull($this->findFormField($form, 'BridgeExpertTools'));
    }

    public function testVariableMaintenanceOnlyIncludesInstancesFromSameSplitterAndBaseTopic(): void
    {
        $splitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $otherSplitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $bridgeID = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_SetConfiguration($bridgeID, json_encode(['MQTTBaseTopic' => 'zigbee2mqtt']));
        IPS_ApplyChanges($bridgeID);
        IPS_ConnectInstance($bridgeID, $splitterID);

        $ownedDeviceID = $this->createConfiguredVariableMaintenanceInstance(
            self::DEVICE_MODULE_ID,
            'zigbee2mqtt',
            'Owned/Device',
            $splitterID
        );
        $ownedGroupID = $this->createConfiguredVariableMaintenanceInstance(
            self::GROUP_MODULE_ID,
            'zigbee2mqtt',
            'Owned/Group',
            $splitterID
        );
        $this->createConfiguredVariableMaintenanceInstance(
            self::DEVICE_MODULE_ID,
            'zigbee2mqtt',
            'Foreign/Splitter',
            $otherSplitterID
        );
        $this->createConfiguredVariableMaintenanceInstance(
            self::DEVICE_MODULE_ID,
            'other_base',
            'Foreign/Base',
            $splitterID
        );

        $bridge = IPS\InstanceManager::getInstanceInterface($bridgeID);
        $method = new ReflectionMethod($bridge, 'GetStaleVariableMaintenanceInstanceIDs');
        $expected = [$ownedDeviceID, $ownedGroupID];
        sort($expected);

        $this->assertSame($expected, $method->invoke($bridge));
    }

    public function testExplicitEmptyVariableMaintenanceInstanceFilterScansNothing(): void
    {
        $this->createConfiguredVariableMaintenanceInstance(
            self::DEVICE_MODULE_ID,
            'zigbee2mqtt',
            'Existing/Device',
            0
        );

        $scan = \Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper::Scan(['instanceIDs' => []]);

        $this->assertSame(0, $scan['instanceCount']);
        $this->assertSame([], $scan['clearCandidates']);
        $this->assertSame([], $scan['reviewCandidates']);
    }

    public function testConfigurationFormOffersCoordinatorAndKnownRoutersAsPairingTargets(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setCachedBridgeStatusForTest(false, false, 'epoch');
        $bridge->writeDiagnosticAttribute('NetworkDevices', [
            [
                'friendly_name' => 'Hallway/Router',
                'ieee_address'  => '0x000b57fffec6a5b2',
                'model'         => 'ROUTER',
                'type'          => 'Router'
            ],
            [
                'friendly_name' => 'Bedroom/Sensor',
                'ieee_address'  => '0x000b57fffec6a5b3',
                'model'         => 'SENSOR',
                'type'          => 'EndDevice'
            ]
        ]);

        $pairingTarget = $this->findFormField(json_decode($bridge->GetConfigurationForm(), true), 'PairingTarget');
        $this->assertNotNull($pairingTarget);
        $this->assertSame(
            ['', 'coordinator', '0x000b57fffec6a5b2'],
            array_column($pairingTarget['options'], 'value')
        );
    }

    public function testSetPermitJoinTargetUsesSelectedRouterAndDuration(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['time' => 60]
        ]);

        $this->assertTrue($bridge->SetPermitJoinTarget(60, '0x000b57fffec6a5b2'));
        $this->assertSame('/bridge/request/permit_join', $bridge->lastTopic);
        $this->assertSame([
            'time'   => 60,
            'device' => '0x000b57fffec6a5b2'
        ], $bridge->lastPayload);
        $this->assertGreaterThanOrEqual(59, $bridge->readPairingValue('permit_join_remaining'));
        $this->assertLessThanOrEqual(60, $bridge->readPairingValue('permit_join_remaining'));
    }

    public function testSetPermitJoinKeepsLegacyGlobalDuration(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['time' => 254]
        ]);

        $this->assertTrue($bridge->SetPermitJoin(true));
        $this->assertSame('/bridge/request/permit_join', $bridge->lastTopic);
        $this->assertSame(['time' => 254], $bridge->lastPayload);
    }

    public function testBridgeInfoUpdatesPermitJoinEndAndRemainingTime(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $end = time() + 90;

        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/info',
            'Payload' => bin2hex(json_encode([
                'permit_join'     => true,
                'permit_join_end' => $end
            ]))
        ]));

        $this->assertTrue($bridge->readPairingValue('permit_join'));
        $this->assertSame($end, $bridge->readPairingValue('permit_join_end'));
        $this->assertGreaterThanOrEqual(89, $bridge->readPairingValue('permit_join_remaining'));
        $this->assertLessThanOrEqual(90, $bridge->readPairingValue('permit_join_remaining'));
    }

    public function testBridgeInfoClearsInactivePermitJoinState(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['time' => 60]
        ]);
        $bridge->setBaseTopicForTest('zigbee2mqtt');

        $this->assertTrue($bridge->SetPermitJoinTarget(60, '0x000b57fffec6a5b2'));

        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/info',
            'Payload' => bin2hex(json_encode([
                'permit_join'     => false,
                'permit_join_end' => time() + 60
            ]))
        ]));

        $this->assertFalse($bridge->readPairingValue('permit_join'));
        $this->assertSame(0, $bridge->readPairingValue('permit_join_end'));
        $this->assertSame(0, $bridge->readPairingValue('permit_join_remaining'));
        $this->assertSame('', $bridge->readPairingValue('permit_join_target'));
    }

    public function testCheckOTADowngradeWithUrlUsesDowngradeTopicAndUrlPayload(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => [
                'id'               => 'test_device',
                'update_available' => true
            ]
        ]);

        $this->assertTrue($bridge->CheckOTADowngradeWithUrl('test_device', 'ota/index.json'));
        $this->assertSame('/bridge/request/device/ota_update/check/downgrade', $bridge->lastTopic);
        $this->assertSame(['id' => 'test_device', 'url' => 'ota/index.json'], $bridge->lastPayload);
        $this->assertSame(10000, $bridge->lastTimeout);
    }

    public function testCheckOTAUpdateKeepsLegacyResponseFieldCompatible(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => [
                'id'              => 'test_device',
                'updateAvailable' => true
            ]
        ]);

        $this->assertTrue($bridge->CheckOTAUpdate('test_device'));
    }

    public function testPerformOTAUpdateIsSentAsAsyncBridgeCommand(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $this->assertTrue($bridge->PerformOTAUpdate('test_device'));
        $this->assertSame('/bridge/request/device/ota_update/update', $bridge->lastTopic);
        $this->assertSame(['id' => 'test_device'], $bridge->lastPayload);
        $this->assertSame(0, $bridge->lastTimeout);
    }

    public function testPerformOTADowngradeWithUrlIsSentAsAsyncBridgeCommand(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $this->assertTrue($bridge->PerformOTADowngradeWithUrl('test_device', 'firmware.ota'));
        $this->assertSame('/bridge/request/device/ota_update/update/downgrade', $bridge->lastTopic);
        $this->assertSame(['id' => 'test_device', 'url' => 'firmware.ota'], $bridge->lastPayload);
        $this->assertSame(0, $bridge->lastTimeout);
    }

    public function testScheduleOTAUpdateWithUrlWaitsForBridgeResponse(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['id' => 'test_device']
        ]);

        $this->assertTrue($bridge->ScheduleOTAUpdateWithUrl('test_device', 'ota/index.json'));
        $this->assertSame('/bridge/request/device/ota_update/schedule', $bridge->lastTopic);
        $this->assertSame(['id' => 'test_device', 'url' => 'ota/index.json'], $bridge->lastPayload);
        $this->assertSame(5000, $bridge->lastTimeout);
    }

    public function testScheduleOTADowngradeUsesDowngradeTopic(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['id' => 'test_device']
        ]);

        $this->assertTrue($bridge->ScheduleOTADowngrade('test_device'));
        $this->assertSame('/bridge/request/device/ota_update/schedule/downgrade', $bridge->lastTopic);
        $this->assertSame(['id' => 'test_device'], $bridge->lastPayload);
        $this->assertSame(5000, $bridge->lastTimeout);
    }

    public function testUnscheduleOTAUpdateUsesUnscheduleTopic(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['id' => 'test_device']
        ]);

        $this->assertTrue($bridge->UnscheduleOTAUpdate('test_device'));
        $this->assertSame('/bridge/request/device/ota_update/unschedule', $bridge->lastTopic);
        $this->assertSame(['id' => 'test_device'], $bridge->lastPayload);
        $this->assertSame(5000, $bridge->lastTimeout);
    }

    public function testAbortOTAUpdateUsesAbortTopic(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['id' => 'test_device']
        ]);

        $this->assertTrue($bridge->AbortOTAUpdate('test_device'));
        $this->assertSame('/bridge/request/device/ota_update/update/abort', $bridge->lastTopic);
        $this->assertSame(['id' => 'test_device'], $bridge->lastPayload);
        $this->assertSame(5000, $bridge->lastTimeout);
    }

    public function testReceiveDataStoresOTAUpdateCapabilityInNetworkCache(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');

        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/devices',
            'Payload' => bin2hex(json_encode([
                [
                    'friendly_name' => 'ota-device',
                    'ieee_address'  => '0x1234',
                    'definition'    => [
                        'model'        => 'OTA-DEVICE',
                        'supports_ota' => true
                    ]
                ]
            ]))
        ]));

        $this->assertTrue($bridge->readDiagnosticAttribute('NetworkDevices')[0]['supports_ota']);
    }

    public function testBindingGroupNamesComeFromTheCurrentNetworkCache(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/groups',
            'Payload' => bin2hex(json_encode([['id' => 12, 'friendly_name' => 'Lights/Group']], JSON_THROW_ON_ERROR))
        ], JSON_THROW_ON_ERROR));

        $this->assertSame('Lights/Group', $bridge->GetCachedBindingGroupName(12));
        $this->assertSame('', $bridge->GetCachedBindingGroupName(13));
        $bridge->setBaseTopicForTest('different-network');
        $this->assertSame('', $bridge->GetCachedBindingGroupName(12));
    }

    public function testReceiveDataStoresAsyncOTAUpdateResult(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');

        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/response/device/ota_update/update',
            'Payload' => bin2hex(json_encode([
                'status' => 'ok',
                'data'   => [
                    'id' => 'ota-device'
                ]
            ]))
        ]));

        $result = $bridge->readDiagnosticAttribute('OTAUpdateResults')[0];
        $this->assertSame('ota-device', $result['device_name']);
        $this->assertSame('successful', $result['status']);
        $this->assertTrue($bridge->updatedFields['OTAMessage']['visible']);
    }

    public function testReceiveDataStoresAsyncOTAAbortResult(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');

        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/response/device/ota_update/update/abort',
            'Payload' => bin2hex(json_encode([
                'status' => 'ok',
                'data'   => [
                    'id' => 'ota-device'
                ]
            ]))
        ]));

        $result = $bridge->readDiagnosticAttribute('OTAUpdateResults')[0];
        $this->assertSame('ota-device', $result['device_name']);
        $this->assertSame('aborted', $result['status']);
        $this->assertSame('idle', $bridge->readDiagnosticAttribute('OTACheckResults')['ota-device']['state']);
    }

    public function testOTADeviceRowsUseCachedCapabilityAndConfiguredDeviceInstance(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/devices',
            'Payload' => bin2hex(json_encode([
                [
                    'friendly_name' => 'Kitchen/Light',
                    'ieee_address'  => '0x000b57fffec6a5b2',
                    'definition'    => [
                        'model'        => 'OTA-LIGHT',
                        'supports_ota' => true
                    ]
                ]
            ]))
        ]));

        $deviceID = IPS_CreateInstance(self::DEVICE_MODULE_ID);
        IPS_SetConfiguration($deviceID, json_encode([
            'MQTTBaseTopic' => 'zigbee2mqtt',
            'MQTTTopic'     => 'Kitchen/Light',
            'IEEE'          => '0x000b57fffec6a5b2'
        ]));
        IPS_ApplyChanges($deviceID);

        $method = new ReflectionMethod(Zigbee2MQTTBridge::class, 'BuildOTADeviceRows');
        $values = $method->invoke($bridge);

        $this->assertCount(1, $values);
        $this->assertSame('Kitchen/Light', $values[0]['device_name']);
        $this->assertSame('OTA-LIGHT', $values[0]['model']);
        $this->assertSame('unknown', $values[0]['state']);
    }

    public function testOTADeviceRowsIgnoreStaleVariablesForUnsupportedDevice(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/devices',
            'Payload' => bin2hex(json_encode([
                [
                    'friendly_name' => 'Office/Cover',
                    'ieee_address'  => '0x000b57fffec6a5b3',
                    'definition'    => [
                        'model'        => 'TS130F',
                        'supports_ota' => false
                    ]
                ]
            ]))
        ]));

        $deviceID = IPS_CreateInstance(self::DEVICE_MODULE_ID);
        IPS_SetConfiguration($deviceID, json_encode([
            'MQTTBaseTopic' => 'zigbee2mqtt',
            'MQTTTopic'     => 'Office/Cover',
            'IEEE'          => '0x000b57fffec6a5b3'
        ]));
        IPS_ApplyChanges($deviceID);
        $stateID = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($stateID, $deviceID);
        IPS_SetIdent($stateID, 'update__state');
        SetValue($stateID, 'available');

        $method = new ReflectionMethod(Zigbee2MQTTBridge::class, 'BuildOTADeviceRows');

        $this->assertSame([], $method->invoke($bridge));
        $bridge->RequestAction('RefreshOTAStatus', true);
        $this->assertNotContains($stateID, $bridge->readDiagnosticAttribute('OTAMonitoredVariables'));
    }

    public function testOTADeviceRowsAndSubscriptionsIgnoreDifferentSplitter(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/devices',
            'Payload' => bin2hex(json_encode([
                [
                    'friendly_name' => 'Owned/Light',
                    'ieee_address'  => '0x000b57fffec6a5b2',
                    'definition'    => ['model' => 'OWNED', 'supports_ota' => true]
                ],
                [
                    'friendly_name' => 'Foreign/Light',
                    'ieee_address'  => '0x000b57fffec6a5b3',
                    'definition'    => ['model' => 'FOREIGN', 'supports_ota' => true]
                ]
            ]))
        ]));

        $ownedDeviceID = $this->createConfiguredVariableMaintenanceInstance(
            self::DEVICE_MODULE_ID,
            'zigbee2mqtt',
            'Owned/Light',
            0
        );
        $foreignSplitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $foreignDeviceID = $this->createConfiguredVariableMaintenanceInstance(
            self::DEVICE_MODULE_ID,
            'zigbee2mqtt',
            'Foreign/Light',
            $foreignSplitterID
        );
        $ownedStateID = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($ownedStateID, $ownedDeviceID);
        IPS_SetIdent($ownedStateID, 'update__state');
        $foreignStateID = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($foreignStateID, $foreignDeviceID);
        IPS_SetIdent($foreignStateID, 'update__state');

        $rowsMethod = new ReflectionMethod(Zigbee2MQTTBridge::class, 'BuildOTADeviceRows');
        $rows = $rowsMethod->invoke($bridge);
        $this->assertSame(['Owned/Light'], array_column($rows, 'device_name'));

        $subscriptionsMethod = new ReflectionMethod(Zigbee2MQTTBridge::class, 'SynchronizeOTAMessageSubscriptions');
        $subscriptionsMethod->invoke($bridge);
        $this->assertSame([$ownedDeviceID], $bridge->readDiagnosticAttribute('OTAMonitoredDevices'));
        $this->assertSame([$ownedStateID], $bridge->readDiagnosticAttribute('OTAMonitoredVariables'));
        $this->assertNotContains($foreignStateID, $bridge->readDiagnosticAttribute('OTAMonitoredVariables'));
    }

    public function testBridgeOTAUpdateActionRequiresConfirmationAndStartsAsyncRequest(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $deviceID = $this->createConfiguredOTACapableDevice($bridge);
        IPS_SetName($deviceID, 'Kitchen light');
        foreach (['update__installed_version' => 10, 'update__latest_version' => 12] as $ident => $version) {
            $variableID = IPS_CreateVariable(VARIABLETYPE_INTEGER);
            IPS_SetParent($variableID, $deviceID);
            IPS_SetIdent($variableID, $ident);
            SetValue($variableID, $version);
        }
        $bridge->writeDiagnosticAttribute('OTACheckResults', [
            'Kitchen/Light' => [
                'checked_at'       => time(),
                'update_available' => true
            ]
        ]);

        $popup = $this->findFormField(json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR), 'OTAUpdateConfirmation');
        $this->assertSame('Cancel', $popup['popup']['closeCaption']);
        $this->assertCount(1, $popup['popup']['buttons']);
        $this->assertStringContainsString("'ConfirmOTAUpdate'", $popup['popup']['buttons'][0]['onClick']);
        $this->assertStringContainsString('$OTAConfirmationToken', $popup['popup']['buttons'][0]['onClick']);

        $selection = json_encode(['instance_id' => $deviceID]);
        $bridge->RequestAction('RequestOTAUpdate', $selection);
        $this->assertTrue($bridge->updatedFields['OTAUpdateConfirmation']['visible']);
        $this->assertSame('Action: Start update now', $bridge->updatedFields['OTAConfirmationAction']['caption']);
        $this->assertStringContainsString('Kitchen light', $bridge->updatedFields['OTAConfirmationDevice']['caption']);
        $this->assertSame('Installed version: 10', $bridge->updatedFields['OTAConfirmationInstalledVersion']['caption']);
        $this->assertSame('Target version: 12', $bridge->updatedFields['OTAConfirmationTargetVersion']['caption']);
        $firstToken = $bridge->updatedFields['OTAConfirmationToken']['value'];
        $bridge->RequestAction('RequestOTAUpdate', $selection);
        $secondToken = $bridge->updatedFields['OTAConfirmationToken']['value'];
        $this->assertNotSame($firstToken, $secondToken);
        $bridge->RequestAction('ConfirmOTAUpdate', $firstToken);
        $bridge->RequestAction('ConfirmOTAUpdate', true);
        $this->assertSame('', $bridge->lastTopic);

        $bridge->RequestAction('ConfirmOTAUpdate', $secondToken);
        $this->assertSame('/bridge/request/device/ota_update/update', $bridge->lastTopic);
        $this->assertSame(['id' => 'Kitchen/Light'], $bridge->lastPayload);
        $this->assertSame(0, $bridge->lastTimeout);
        $this->assertTrue($bridge->updatedFields['OTAMessage']['visible']);
        $bridge->lastTopic = '';
        $bridge->RequestAction('ConfirmOTAUpdate', $secondToken);
        $this->assertSame('', $bridge->lastTopic);
    }

    public function testBridgeOTAScheduleActionsRefreshCachedStateImmediately(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['id' => 'Kitchen/Light']
        ]);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $deviceID = $this->createConfiguredOTACapableDevice($bridge);
        $bridge->writeDiagnosticAttribute('OTACheckResults', [
            'Kitchen/Light' => [
                'checked_at'       => time(),
                'update_available' => true,
                'state'            => 'available'
            ]
        ]);

        $selection = json_encode(['instance_id' => $deviceID]);
        $bridge->RequestAction('ScheduleOTAUpdate', $selection);
        $this->assertTrue($bridge->updatedFields['OTAUpdateConfirmation']['visible']);
        $this->assertSame('Action: Schedule update', $bridge->updatedFields['OTAConfirmationAction']['caption']);
        $this->assertSame('', $bridge->lastTopic);
        $this->assertSame('available', $this->readOTADeviceState($bridge));

        $versionID = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        IPS_SetParent($versionID, $deviceID);
        IPS_SetIdent($versionID, 'update__latest_version');
        SetValue($versionID, 12);
        $bridge->RequestAction('ConfirmOTAUpdate', $bridge->updatedFields['OTAConfirmationToken']['value']);
        $this->assertSame('', $bridge->lastTopic);

        $bridge->RequestAction('ScheduleOTAUpdate', $selection);
        $bridge->RequestAction('ConfirmOTAUpdate', $bridge->updatedFields['OTAConfirmationToken']['value']);
        $this->assertSame('/bridge/request/device/ota_update/schedule', $bridge->lastTopic);
        $this->assertSame('scheduled', $this->readOTADeviceState($bridge));

        $stateID = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($stateID, $deviceID);
        IPS_SetIdent($stateID, 'update__state');
        SetValue($stateID, 'scheduled');

        $bridge->RequestAction('UnscheduleOTAUpdate', json_encode(['instance_id' => $deviceID]));
        $this->assertSame('/bridge/request/device/ota_update/unschedule', $bridge->lastTopic);
        $this->assertSame('idle', $this->readOTADeviceState($bridge));
    }

    public function testMqtt5OTAStartReportsOnlyItsOwnBrokerOutcome(): void
    {
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $gatewayID = IPS_CreateInstance('{7B0A22DD-3D1D-4812-A178-64F11B37A17D}');
        $bridgeID = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_SetProperty($bridgeID, 'MQTTBaseTopic', 'zigbee2mqtt');
        IPS_SetProperty($bridgeID, 'MQTTPublishQoS', 1);
        IPS_ApplyChanges($bridgeID);
        IPS_ConnectInstance($bridgeID, $gatewayID);
        $bridge = IPS\InstanceManager::getInstanceInterface($bridgeID);
        $gateway = IPS\InstanceManager::getInstanceInterface($gatewayID);
        $deviceID = $this->createConfiguredOTACapableDevice($bridge);
        IPS_ConnectInstance($deviceID, $gatewayID);
        $read = new ReflectionMethod($bridge, 'ReadAttributeArray');
        $write = new ReflectionMethod($bridge, 'WriteAttributeArray');
        $write->invoke($bridge, 'OTACheckResults', ['Kitchen/Light' => ['checked_at' => time(), 'update_available' => true]]);
        $gateway->publications = [];
        $start = static function () use ($bridge, $read, $deviceID): void
        {
            $bridge->RequestAction('RequestOTAUpdate', json_encode(['instance_id' => $deviceID]));
            $bridge->RequestAction('ConfirmOTAUpdate', $read->invoke($bridge, 'PendingOTAUpdate')['token']);
        };

        $start();
        $this->assertCount(1, $gateway->publications);
        $this->assertSame('zigbee2mqtt/bridge/request/device/ota_update/update', $gateway->publications[0]['Topic']);
        $gateway->confirmations['other'] = ['PacketId' => 90, 'ReasonCode' => 0x87];
        $bridge->RequestAction('UpdateOTAFormFromMessages', true);
        $this->assertSame('requested', $this->readOTADeviceState($bridge));
        $gateway->confirmations['publish-1'] = ['PacketId' => 1, 'ReasonCode' => 0x87];
        $bridge->RequestAction('UpdateOTAFormFromMessages', true);
        $this->assertSame('available', $this->readOTADeviceState($bridge));
        $this->assertStringContainsString('0x87', $read->invoke($bridge, 'OTAUpdateResults')[0]['message']);

        $start();
        $gateway->confirmations['publish-2'] = ['PacketId' => 2, 'ReasonCode' => 0];
        $bridge->RequestAction('UpdateOTAFormFromMessages', true);
        $this->assertSame('requested', $this->readOTADeviceState($bridge));
        $active = $this->findFormField(json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR), 'OTAActiveUpdates');
        $this->assertStringContainsString('0x00', $active['values'][0]['state_caption']);
        $this->assertCount(1, $read->invoke($bridge, 'OTAUpdateResults'));
        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/response/device/ota_update/update',
            'Payload' => bin2hex(json_encode(['status' => 'ok', 'data' => ['id' => 'Kitchen/Light']]))
        ]));
        $this->assertSame([], $read->invoke($bridge, 'OTAPendingRequests'));
        $this->assertSame('successful', $read->invoke($bridge, 'OTAUpdateResults')[0]['status']);

        $write->invoke($bridge, 'OTACheckResults', ['Kitchen/Light' => ['checked_at' => time(), 'update_available' => true]]);
        $start();
        $gateway->confirmations['publish-3'] = ['PacketId' => 3, 'ReasonCode' => 0x10];
        $bridge->RequestAction('UpdateOTAFormFromMessages', true);
        $this->assertSame('available', $this->readOTADeviceState($bridge));
        $this->assertStringContainsString('0x10', $read->invoke($bridge, 'OTAUpdateResults')[0]['message']);

        $gateway->onTrackedPublish = static function () use ($bridge): void
        {
            $bridge->ReceiveData(json_encode([
                'Topic'   => 'zigbee2mqtt/bridge/response/device/ota_update/update',
                'Payload' => bin2hex(json_encode(['status' => 'ok', 'data' => ['id' => 'Kitchen/Light']]))
            ]));
        };
        $start();
        $this->assertSame([], $read->invoke($bridge, 'OTAPendingRequests'));
        $this->assertSame('successful', $read->invoke($bridge, 'OTAUpdateResults')[0]['status']);
    }

    public function testBridgeOTAAbortActionRefreshesCachedStateImmediately(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['id' => 'Kitchen/Light']
        ]);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $deviceID = $this->createConfiguredOTACapableDevice($bridge);
        $stateID = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($stateID, $deviceID);
        IPS_SetIdent($stateID, 'update__state');
        SetValue($stateID, 'updating');

        $bridge->RequestAction('AbortOTAUpdate', json_encode(['instance_id' => $deviceID]));

        $this->assertSame('/bridge/request/device/ota_update/update/abort', $bridge->lastTopic);
        $this->assertSame('idle', $this->readOTADeviceState($bridge));
        $this->assertTrue($bridge->updatedFields['OTAMessage']['visible']);
    }

    public function testOTAActiveUpdateRowsUseStateSpecificActions(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $method = new ReflectionMethod(Zigbee2MQTTBridge::class, 'BuildOTAActiveUpdateFormValues');

        $values = $method->invoke($bridge, [
            ['state' => 'scheduled'],
            ['state' => 'requested'],
            ['state' => 'updating'],
        ]);

        $this->assertSame('Unschedule', $values[0]['action']);
        $this->assertSame('UnscheduleOTAUpdate', $values[0]['action_request']);
        $this->assertSame('Abort', $values[1]['action']);
        $this->assertSame('AbortOTAUpdate', $values[1]['action_request']);
        $this->assertSame('Abort', $values[2]['action']);
        $this->assertSame('AbortOTAUpdate', $values[2]['action_request']);
    }

    public function testBridgeOTAVariableUpdatesRefreshOpenFormAutomatically(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $deviceID = $this->createConfiguredOTACapableDevice($bridge);
        $stateID = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($stateID, $deviceID);
        IPS_SetIdent($stateID, 'update__state');
        SetValue($stateID, 'updating');

        $bridge->RequestAction('RefreshOTAStatus', true);
        $progressID = IPS_CreateVariable(VARIABLETYPE_FLOAT);
        IPS_SetParent($progressID, $deviceID);
        IPS_SetIdent($progressID, 'update__progress');
        SetValue($progressID, 1.1);
        $bridge->MessageSink(0, $deviceID, OM_CHILDADDED, [$progressID]);
        $this->assertContains($progressID, $bridge->readDiagnosticAttribute('OTAMonitoredVariables'));

        $bridge->updatedFields = [];
        SetValue($progressID, 12.5);
        $bridge->MessageSink(0, $progressID, VM_UPDATE, [12.5, true, 1.1, time()]);
        $this->assertSame([], $bridge->updatedFields);
        $this->assertSame(750, $bridge->readOTAFormRefreshTimerInterval());

        $bridge->RequestAction('UpdateOTAFormFromMessages', true);
        $values = json_decode($bridge->updatedFields['OTAActiveUpdates']['values'], true);

        $this->assertSame('12,5 %', $values[0]['progress']);
        $this->assertSame(0, $bridge->readOTAFormRefreshTimerInterval());
    }

    public function testBridgeOTAVariableUpdatesIgnoreUnchangedValues(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->writeDiagnosticAttribute('OTAMonitoredVariables', [12345]);

        $bridge->MessageSink(0, 12345, VM_UPDATE, [12.5, false, 12.5, time()]);

        $this->assertSame([], $bridge->updatedFields);
        $this->assertSame(0, $bridge->readOTAFormRefreshTimerInterval());
    }

    public function testBridgeOTAVariableUpdatesTolerateUnavailableFormInterface(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->writeDiagnosticAttribute('OTAMonitoredVariables', [12345]);
        $bridge->failFormUpdates = true;

        $bridge->MessageSink(0, 12345, VM_UPDATE, [12.5, true, 1.1, time()]);
        $bridge->RequestAction('UpdateOTAFormFromMessages', true);

        $this->assertSame([], $bridge->updatedFields);
        $this->assertCount(1, array_filter(
            $bridge->debugMessages,
            static fn (array $entry): bool => $entry['Message'] === 'TryUpdateFormField'
        ));
    }

    public function testOTAStateTranslationAlwaysReturnsString(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $method = new ReflectionMethod(Zigbee2MQTTBridge::class, 'TranslateOTAState');

        $this->assertSame('Idle', $method->invoke($bridge, 'idle'));
        $this->assertSame('Unknown', $method->invoke($bridge, 'unexpected'));
    }

    public function testStaleVariableCleanupKeepsOnlyRelevantOTAMetadata(): void
    {
        $this->createBridgeTestDouble(true);
        $method = new ReflectionMethod(\Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper::class, 'BuildExpected');

        [$otaExpected] = $method->invoke(null, [
            'SupportsOTA' => true,
            'LastPayload' => [
                'update' => [
                    'installed_version' => 1,
                    'latest_version'    => 2,
                    'state'             => 'idle',
                    'progress'          => 12.5,
                    'remaining'         => 60
                ]
            ],
            'LatestPayload' => []
        ]);
        $this->assertArrayHasKey('update__installed_version', $otaExpected);
        $this->assertArrayHasKey('update__latest_version', $otaExpected);
        $this->assertArrayHasKey('update__state', $otaExpected);
        $this->assertArrayNotHasKey('update__progress', $otaExpected);
        $this->assertArrayNotHasKey('update__remaining', $otaExpected);

        [$nonOTAExpected] = $method->invoke(null, [
            'SupportsOTA' => false,
            'LastPayload' => [
                'update' => [
                    'installed_version' => 1,
                    'latest_version'    => 2
                ]
            ],
            'LatestPayload' => []
        ]);
        $this->assertArrayNotHasKey('update__installed_version', $nonOTAExpected);
        $this->assertArrayNotHasKey('update__latest_version', $nonOTAExpected);

        [$currentExpected] = $method->invoke(null, [
            'SupportsOTA'   => false,
            'LastPayload'   => [],
            'LatestPayload' => ['update' => ['progress' => 33.3]]
        ]);
        $this->assertArrayHasKey('update__progress', $currentExpected);
    }

    public function testSetDeviceOptionsUsesDeviceOptionsBridgeRequest(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => [
                'id'               => 'test_device',
                'restart_required' => false
            ]
        ]);

        $this->assertTrue($bridge->SetDeviceOptions('test_device', '{"transition":1,"filtered_attributes":["battery"]}'));
        $this->assertSame('/bridge/request/device/options', $bridge->lastTopic);
        $this->assertSame([
            'id'      => 'test_device',
            'options' => [
                'transition'          => 1,
                'filtered_attributes' => ['battery']
            ]
        ], $bridge->lastPayload);
        $this->assertSame(5000, $bridge->lastTimeout);
    }

    public function testSetDeviceOptionsRejectsInvalidJson(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $this->assertFalse(@$bridge->SetDeviceOptions('test_device', 'not json'));
        $this->assertSame('', $bridge->lastTopic);
    }

    public function testRequestOptionsUsesTolerantAvailabilityTimeout(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => []
        ]);

        $this->assertTrue($bridge->RequestOptions());
        $this->assertSame('/bridge/request/options', $bridge->lastTopic);
        $this->assertSame(20000, $bridge->lastTimeout);
    }

    public function testRequestOptionsCanUseShortAvailabilityTimeout(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => []
        ]);

        $this->assertTrue($bridge->RequestOptions(5000));
        $this->assertSame('/bridge/request/options', $bridge->lastTopic);
        $this->assertSame(5000, $bridge->lastTimeout);
    }

    public function testSetBlocklistUsesBridgeOptionsRequest(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => []
        ]);

        $this->assertTrue($bridge->SetBlocklist('["0x000b57fffec6a5b2"]'));
        $this->assertSame('/bridge/request/options', $bridge->lastTopic);
        $this->assertSame([
            'options' => [
                'blocklist' => ['0x000b57fffec6a5b2']
            ]
        ], $bridge->lastPayload);
        $this->assertSame(['0x000b57fffec6a5b2'], $bridge->readDiagnosticAttribute('ConfigBlocklist'));
    }

    public function testSetPasslistRejectsInvalidIeeeAddress(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $this->assertFalse(@$bridge->SetPasslist('["not-an-ieee-address"]'));
        $this->assertSame('', $bridge->lastTopic);
    }

    public function testNetworkSecurityFormShowsPopupForMissingIeeeAddress(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $bridge->RequestAction('AddBlocklistDevice', json_encode([
            'ieee_address'          => '',
            'selected_ieee_address' => ''
        ]));

        $this->assertSame('', $bridge->lastTopic);
        $this->assertTrue($bridge->updatedFields['NetworkSecurityError']['visible']);
        $this->assertSame(
            'Please select a known device or enter a valid IEEE address.',
            $bridge->updatedFields['NetworkSecurityErrorText']['caption']
        );
    }

    public function testNetworkSecurityAvailableDevicesUseConfiguredDeviceInstances(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $deviceID = IPS_CreateInstance(self::DEVICE_MODULE_ID);
        IPS_SetName($deviceID, 'Kitchen light');
        IPS_SetConfiguration($deviceID, json_encode([
            'MQTTBaseTopic' => 'zigbee2mqtt',
            'MQTTTopic'     => 'Kitchen/Light',
            'IEEE'          => '0x000b57fffec6a5b2'
        ]));
        IPS_ApplyChanges($deviceID);

        $method = new ReflectionMethod(Zigbee2MQTTBridge::class, 'BuildNetworkSecurityAvailableDeviceFormValues');
        $values = $method->invoke($bridge);

        $this->assertContains('0x000b57fffec6a5b2', array_column($values, 'ieee_address'));
        $this->assertStringContainsString('Kitchen/Light', implode("\n", array_column($values, 'device')));
    }

    public function testNetworkSecurityAvailableDevicesIgnoreDifferentSplitter(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $ownedDeviceID = IPS_CreateInstance(self::DEVICE_MODULE_ID);
        IPS_SetConfiguration($ownedDeviceID, json_encode([
            'MQTTBaseTopic' => 'zigbee2mqtt',
            'MQTTTopic'     => 'Owned/Light',
            'IEEE'          => '0x000b57fffec6a5b2'
        ]));
        IPS_ApplyChanges($ownedDeviceID);

        $foreignSplitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $foreignDeviceID = IPS_CreateInstance(self::DEVICE_MODULE_ID);
        IPS_SetConfiguration($foreignDeviceID, json_encode([
            'MQTTBaseTopic' => 'zigbee2mqtt',
            'MQTTTopic'     => 'Foreign/Light',
            'IEEE'          => '0x000b57fffec6a5b3'
        ]));
        IPS_ApplyChanges($foreignDeviceID);
        IPS_ConnectInstance($foreignDeviceID, $foreignSplitterID);

        $method = new ReflectionMethod(Zigbee2MQTTBridge::class, 'BuildNetworkSecurityAvailableDeviceFormValues');
        $values = $method->invoke($bridge);
        $addresses = array_column($values, 'ieee_address');

        $this->assertContains('0x000b57fffec6a5b2', $addresses);
        $this->assertNotContains('0x000b57fffec6a5b3', $addresses);
    }

    public function testRefreshNetworkSecurityAvailableDevicesUpdatesOpenForm(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $deviceID = IPS_CreateInstance(self::DEVICE_MODULE_ID);
        IPS_SetConfiguration($deviceID, json_encode([
            'MQTTBaseTopic' => 'zigbee2mqtt',
            'MQTTTopic'     => 'Kitchen/Light',
            'IEEE'          => '0x000b57fffec6a5b2'
        ]));
        IPS_ApplyChanges($deviceID);

        $bridge->RequestAction('RefreshNetworkSecurityAvailableDevices', true);

        $values = json_decode($bridge->updatedFields['NetworkSecurityAvailableDeviceList']['values'], true);
        $this->assertContains('0x000b57fffec6a5b2', array_column($values, 'ieee_address'));
        $this->assertSame(4, $bridge->updatedFields['NetworkSecurityAvailableDeviceList']['rowCount']);
    }

    public function testSelectNetworkSecurityDeviceUpdatesSelectedFields(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $availableDevices = $this->findFormField($form, 'NetworkSecurityAvailableDeviceList');
        $this->assertStringContainsString("'SelectNetworkSecurityDevice'", implode("\n", $availableDevices['onSelectionChanged'] ?? []));
        $this->assertSame(['device', 'ieee_address'], array_column($availableDevices['columns'], 'name'));
        $this->assertTrue($availableDevices['columns'][1]['quickFilter']);
        $this->assertStringContainsString("'AddBlocklistDevice'", json_encode($form, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString("'RequestPasslistChange'", json_encode($form, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString("'ConfirmPendingPasslistChange'", json_encode($form, JSON_THROW_ON_ERROR));

        $bridge->RequestAction('SelectNetworkSecurityDevice', json_encode([
            'device'       => 'Kitchen/Light',
            'ieee_address' => '0x000b57fffec6a5b2'
        ]));

        $this->assertSame('Kitchen/Light', $bridge->updatedFields['NetworkSecuritySelectedDevice']['value']);
        $this->assertSame('0x000b57fffec6a5b2', $bridge->updatedFields['NetworkSecuritySelectedIeeeAddress']['value']);
        $this->assertSame('', $bridge->updatedFields['NetworkSecurityIeeeAddress']['value']);
        $this->assertSame('', $bridge->lastTopic);
        $this->assertSame([], $bridge->lastPayload);
        $this->assertSame([], $bridge->readDiagnosticAttribute('ConfigBlocklist'));
        $this->assertSame([], $bridge->readDiagnosticAttribute('ConfigPasslist'));
        $this->assertSame([], $bridge->readDiagnosticAttribute('PendingPasslistChange'));
    }

    public function testBindWithOptionsUsesClustersAndSkipDisableReporting(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['from' => 'remote/1', 'to' => 'lamp']
        ]);

        $this->assertTrue($bridge->BindWithOptions('remote/1', 'lamp', 'genOnOff, genLevelCtrl', true));
        $this->assertSame('/bridge/request/device/bind', $bridge->lastTopic);
        $this->assertSame([
            'from'                   => 'remote/1',
            'to'                     => 'lamp',
            'clusters'               => ['genOnOff', 'genLevelCtrl'],
            'skip_disable_reporting' => true
        ], $bridge->lastPayload);
        $this->assertSame(15000, $bridge->lastTimeout);
    }

    public function testUnbindWithOptionsUsesBindingTimeout(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['from' => 'remote/1', 'to' => 'lamp']
        ]);

        $this->assertTrue($bridge->UnbindWithOptions('remote/left', 'lamp/right', 'genOnOff', false, '1', '3'));
        $this->assertSame('/bridge/request/device/unbind', $bridge->lastTopic);
        $this->assertSame([
            'from'          => 'remote/left',
            'to'            => 'lamp/right',
            'from_endpoint' => '1',
            'to_endpoint'   => '3',
            'clusters'      => ['genOnOff']
        ], $bridge->lastPayload);
        $this->assertSame(15000, $bridge->lastTimeout);
    }

    public function testConfigureReportingUsesReportingConfigureTopic(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['id' => 'lamp']
        ]);

        $this->assertTrue($bridge->ConfigureReporting('lamp', '1', 'genLevelCtrl', 'currentLevel', 5, 600, '10', '{"manufacturerCode":1234}'));
        $this->assertSame('/bridge/request/device/reporting/configure', $bridge->lastTopic);
        $this->assertSame([
            'id'                      => 'lamp',
            'cluster'                 => 'genLevelCtrl',
            'endpoint'                => 1,
            'attribute'               => 'currentLevel',
            'minimum_report_interval' => 5,
            'maximum_report_interval' => 600,
            'reportable_change'       => 10,
            'options'                 => ['manufacturerCode' => 1234]
        ], $bridge->lastPayload);
        $this->assertSame(10000, $bridge->lastTimeout);
    }

    public function testInterviewDeviceUsesMaintenanceTopicAndTimeout(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['id' => 'lamp']
        ]);

        $this->assertTrue($bridge->InterviewDevice('lamp'));
        $this->assertSame('/bridge/request/device/interview', $bridge->lastTopic);
        $this->assertSame(['id' => 'lamp'], $bridge->lastPayload);
        $this->assertSame(120000, $bridge->lastTimeout);
    }

    public function testConfigureDeviceUsesMaintenanceTopicAndTimeout(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['id' => 'lamp']
        ]);

        $this->assertTrue($bridge->ConfigureDevice('lamp'));
        $this->assertSame('/bridge/request/device/configure', $bridge->lastTopic);
        $this->assertSame(['id' => 'lamp'], $bridge->lastPayload);
        $this->assertSame(120000, $bridge->lastTimeout);
    }

    public function testRemoveDeviceKeepsLegacyRequestPayload(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['id' => 'lamp']
        ]);

        $this->assertTrue($bridge->RemoveDevice('lamp'));
        $this->assertSame('/bridge/request/device/remove', $bridge->lastTopic);
        $this->assertSame(['id' => 'lamp'], $bridge->lastPayload);
        $this->assertSame(11000, $bridge->lastTimeout);
    }

    public function testRemoveDeviceSupportsForceAndBlockOptions(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['id' => 'lamp']
        ]);

        $this->assertTrue($bridge->RemoveDevice('lamp', true, false));
        $this->assertSame(['id' => 'lamp', 'force' => true], $bridge->lastPayload);

        $this->assertTrue($bridge->RemoveDevice('lamp', false, true));
        $this->assertSame(['id' => 'lamp', 'block' => true], $bridge->lastPayload);

        $this->assertTrue($bridge->RemoveDevice('lamp', true, true));
        $this->assertSame(['id' => 'lamp', 'force' => true, 'block' => true], $bridge->lastPayload);
    }

    public function testReadReportingReturnsJsonData(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => [
                'id'      => 'lamp',
                'cluster' => 'genLevelCtrl'
            ]
        ]);

        $this->assertSame('{"id":"lamp","cluster":"genLevelCtrl"}', $bridge->ReadReporting('lamp', 'left', 'genLevelCtrl', 'currentLevel,currentFrequency', ''));
        $this->assertSame('/bridge/request/device/reporting/read', $bridge->lastTopic);
        $this->assertSame([
            'id'       => 'lamp',
            'cluster'  => 'genLevelCtrl',
            'endpoint' => 'left',
            'configs'  => [
                ['attribute' => 'currentLevel'],
                ['attribute' => 'currentFrequency']
            ]
        ], $bridge->lastPayload);
        $this->assertSame(10000, $bridge->lastTimeout);
    }

    public function testMqtt5BrokerDiagnosticsReadsOnlyTheConnectedGateway(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $bridge = $this->createBridgeTestDouble(true, $id);
        $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($this->findFormField($form, 'Mqtt5GatewayDiagnostics')['visible']);
        $this->assertFalse($this->findFormField($form, 'MQTTPublishExpiry')['visible']);

        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $gateway = IPS_CreateInstance('{7B0A22DD-3D1D-4812-A178-64F11B37A17D}');
        IPS_ConnectInstance($id, $gateway);
        $variables = [];
        foreach ([
            'Connection'          => 'Connected to the broker via MQTT 5.',
            'SubscriptionsResult' => '[{"Topic":"zigbee2mqtt/#","ReasonCode":1},{"Topic":"denied/#","ReasonCode":135},{"Topic":"invalid/#","ReasonCode":999}]',
            'PublicationResult'   => '{"PacketId":8,"ReasonCode":135}'
        ] as $ident => $value) {
            $variable = IPS_CreateVariable(VARIABLETYPE_STRING);
            IPS_SetParent($variable, $gateway);
            IPS_SetIdent($variable, $ident);
            SetValueString($variable, $value);
            $variables[$ident] = $variable;
        }
        $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($this->findFormField($form, 'Mqtt5GatewayDiagnostics')['visible']);
        $this->assertTrue($this->findFormField($form, 'MQTTPublishExpiry')['visible']);
        $this->assertStringContainsString('Connected to the broker', $this->findFormField($form, 'Mqtt5GatewayConnection')['caption']);
        $this->assertStringContainsString('0x87', $this->findFormField($form, 'Mqtt5GatewayPublication')['caption']);
        $this->assertStringContainsString('Rejected by broker', $this->findFormField($form, 'Mqtt5GatewayPublication')['caption']);
        $subscriptions = $this->findFormField($form, 'Mqtt5GatewaySubscriptions')['values'];
        $this->assertSame(['zigbee2mqtt/#', 'denied/#'], array_column($subscriptions, 'topic'));
        $this->assertSame(['Granted QoS 1', 'Rejected by broker'], array_column($subscriptions, 'result'));
        $this->assertFalse($this->findFormField($form, 'Mqtt5GatewayCapabilities')['visible']);
        $client = IPS\InstanceManager::getInstanceInterface($gateway);
        $client->brokerCapabilities = ['MaximumQoS' => 1, 'MaximumPacketSize' => 8192, 'ReceiveMaximum' => 4, 'RetainAvailable' => false];
        $bridge->SetProperty('MQTTPublishQoS', 2);
        $bridge->ApplyChanges();
        $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('8192 bytes', $this->findFormField($form, 'Mqtt5GatewayCapabilities')['caption']);
        $this->assertTrue($this->findFormField($form, 'Mqtt5GatewayQosWarning')['visible']);
        $this->assertStringContainsString('QoS 2', $this->findFormField($form, 'Mqtt5GatewayQosWarning')['caption']);
        $this->assertSame(2, $bridge->GetProperty('MQTTPublishQoS'));

        SetValueString($variables['PublicationResult'], '{"PacketId":9,"ReasonCode":16}');
        $bridge->RequestAction('RefreshMqtt5GatewayDiagnostics', true);
        $publication = $bridge->updatedFields['Mqtt5GatewayPublication']['caption'];
        $this->assertStringContainsString('0x10', $publication);
        $this->assertStringContainsString('No matching subscribers', $publication);
        $this->assertSame('', $bridge->lastTopic);

        IPS_DisconnectInstance($id);
        $bridge->RequestAction('RefreshMqtt5GatewayDiagnostics', true);
        $this->assertFalse($bridge->updatedFields['Mqtt5GatewayDiagnostics']['visible']);
        $this->assertSame('', $bridge->lastTopic);
    }

    public function testHealthCheckStoresDiagnosticResult(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => [
                'healthy' => true
            ]
        ]);

        $this->assertTrue($bridge->HealthCheck());
        $this->assertSame('/bridge/request/health_check', $bridge->lastTopic);
        $this->assertSame([], $bridge->lastPayload);
        $this->assertSame(10000, $bridge->lastTimeout);
        $this->assertTrue($bridge->readDiagnosticAttribute('DiagnosticHealth')['healthy']);
        $this->assertArrayHasKey('checked_at', $bridge->readDiagnosticAttribute('DiagnosticHealth'));
    }

    public function testHealthCheckFormShowsReadableMessageWhenZigbee2MqttIsOffline(): void
    {
        $bridge = $this->createBridgeTestDouble(false);

        $bridge->RequestAction('RunHealthCheck', true);

        $this->assertSame('/bridge/request/health_check', $bridge->lastTopic);
        $this->assertSame(10000, $bridge->lastTimeout);
        $this->assertTrue($bridge->updatedFields['DiagnosticMessage']['visible']);
        $this->assertSame('Zigbee2MQTT is not reachable', $bridge->updatedFields['DiagnosticMessageTitle']['caption']);
        $this->assertSame(
            'Zigbee2MQTT did not respond to the health check. Please check whether Zigbee2MQTT is running and connected to MQTT.',
            $bridge->updatedFields['DiagnosticMessageText']['caption']
        );
    }

    public function testCoordinatorCheckStoresMissingRouters(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => [
                'missing_routers' => [
                    [
                        'friendly_name' => 'router',
                        'ieee_address'  => '0x1234'
                    ]
                ]
            ]
        ]);

        $this->assertFalse($bridge->CoordinatorCheck());
        $this->assertSame('/bridge/request/coordinator_check', $bridge->lastTopic);
        $this->assertSame([], $bridge->lastPayload);
        $this->assertSame(10000, $bridge->lastTimeout);
        $this->assertSame('router', $bridge->readDiagnosticAttribute('DiagnosticCoordinator')['missing_routers'][0]['friendly_name']);
    }

    public function testCoordinatorCheckFormShowsReadableMessageWhenZigbee2MqttIsOffline(): void
    {
        $bridge = $this->createBridgeTestDouble(false);

        $bridge->RequestAction('RunCoordinatorCheck', true);

        $this->assertSame('/bridge/request/coordinator_check', $bridge->lastTopic);
        $this->assertSame(10000, $bridge->lastTimeout);
        $this->assertTrue($bridge->updatedFields['DiagnosticMessage']['visible']);
        $this->assertSame('Zigbee2MQTT is not reachable', $bridge->updatedFields['DiagnosticMessageTitle']['caption']);
        $this->assertSame(
            'Zigbee2MQTT did not respond to the coordinator check. Please check whether Zigbee2MQTT is running and connected to MQTT.',
            $bridge->updatedFields['DiagnosticMessageText']['caption']
        );
    }

    public function testReceiveDataCollectsBridgeDiagnostics(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');

        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/logging',
            'Payload' => bin2hex(json_encode([
                'level'     => 'warning',
                'message'   => 'Something needs attention',
                'namespace' => 'z2m'
            ]))
        ]));
        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/event',
            'Payload' => bin2hex(json_encode([
                'type' => 'device_joined',
                'data' => [
                    'friendly_name' => 'new_device'
                ]
            ]))
        ]));
        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/devices',
            'Payload' => bin2hex(json_encode([
                [
                    'friendly_name'       => 'unsupported',
                    'ieee_address'        => '0x1111',
                    'supported'           => false,
                    'interview_completed' => true,
                    'definition'          => null
                ],
                [
                    'friendly_name'       => 'interviewing',
                    'ieee_address'        => '0x2222',
                    'networkAddress'      => 12345,
                    'modelID'             => 'TS011F',
                    'powerSource'         => 'Mains',
                    'supported'           => true,
                    'interview_completed' => false,
                    'endpoints'           => [
                        '1' => [
                            'id'       => 1,
                            'bindings' => [
                                ['cluster' => 'genOnOff', 'target' => ['type' => 'group', 'id' => 1]]
                            ]
                        ]
                    ],
                    'definition'          => [
                        'model'  => 'SENSOR',
                        'vendor' => 'Vendor'
                    ]
                ]
            ]))
        ]));

        $this->assertSame('Something needs attention', $bridge->readDiagnosticAttribute('DiagnosticLogs')[0]['message']);
        $this->assertSame('device_joined', $bridge->readDiagnosticAttribute('DiagnosticEvents')[0]['type']);
        $this->assertSame('unsupported', $bridge->readDiagnosticAttribute('DiagnosticUnsupportedDevices')[0]['friendly_name']);
        $this->assertSame('interviewing', $bridge->readDiagnosticAttribute('DiagnosticInterviewDevices')[0]['friendly_name']);
        $this->assertContains('unsupported', array_column($bridge->readDiagnosticAttribute('NetworkDevices'), 'friendly_name'));
        $this->assertContains('0x1111', array_column($bridge->readDiagnosticAttribute('NetworkDevices'), 'ieee_address'));
        $this->assertContains('0x2222', array_column($bridge->readDiagnosticAttribute('NetworkDevices'), 'ieeeAddr'));
        $networkDevices = $bridge->readDiagnosticAttribute('NetworkDevices');
        $interviewingCacheRows = array_values(array_filter(
            $networkDevices,
            static fn (array $device): bool => ($device['friendly_name'] ?? '') === 'interviewing'
        ));
        $this->assertSame(12345, $interviewingCacheRows[0]['networkAddress']);
        $this->assertSame('TS011F', $interviewingCacheRows[0]['modelID']);

        $cachedEndpoints = json_decode($bridge->GetCachedDeviceEndpoints('interviewing'), true);
        $this->assertSame('genOnOff', $cachedEndpoints['1']['bindings'][0]['cluster']);
    }

    public function testReceiveDataStoresNetworkSecurityConfig(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');

        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/info',
            'Payload' => bin2hex(json_encode([
                'config' => [
                    'blocklist' => ['0x000b57fffec6a5b2'],
                    'passlist'  => ['0x000b57fffec6a5b3']
                ]
            ]))
        ]));

        $this->assertSame(['0x000b57fffec6a5b2'], $bridge->readDiagnosticAttribute('ConfigBlocklist'));
        $this->assertSame(['0x000b57fffec6a5b3'], $bridge->readDiagnosticAttribute('ConfigPasslist'));
    }

    public function testCreateBackupFileStoresDecodedZip(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'data' => [
                'zip' => base64_encode('ZIP-CONTENT')
            ]
        ]);

        $file = $bridge->CreateBackupFile();
        $this->assertFileExists($file);
        $this->assertSame('ZIP-CONTENT', file_get_contents($file));
        $expectedDirectory = str_replace('\\', '/', rtrim(IPS_GetKernelDir(), '/\\')) . '/IPSZigbee2MQTT/backups';
        $this->assertSame($expectedDirectory, str_replace('\\', '/', dirname($file)));
        $this->assertSame('/bridge/request/backup', $bridge->lastTopic);
        $this->assertSame([], $bridge->lastPayload);
        $this->assertSame(300000, $bridge->lastTimeout);
        @unlink($file);
    }

    public function testApplyChangesMovesLegacyBackupsIntoPrivateStorage(): void
    {
        $root = sys_get_temp_dir() . '/Z2MBackupTest-' . bin2hex(random_bytes(8));
        $legacy = $root . '/user/IPSZigbee2MQTT/backups';
        $private = $root . '/IPSZigbee2MQTT/backups';
        $existing = 'zigbee2mqtt-backup-20261127-123456.zip';
        $renamed = 'zigbee2mqtt-backup-20261127-123456-1.zip';
        $second = 'zigbee2mqtt-backup-20261127-123457.zip';
        $bridge = $this->createBridgeTestDouble(false, IPS_CreateInstance('{00160D82-9E2F-D1BD-6D0B-952F945332C5}'));
        $bridge->backupKernelDirectory = $root;
        mkdir($legacy, 0700, true);

        try {
            file_put_contents($legacy . '/' . $existing, 'FIRST');
            file_put_contents($legacy . '/' . $second, 'SECOND');
            file_put_contents($legacy . '/other.zip', 'UNRELATED');
            file_put_contents(dirname($private), 'BLOCKED');
            $bridge->ApplyChanges();
            $this->assertSame('FIRST', file_get_contents($legacy . '/' . $existing));
            $this->assertSame('SECOND', file_get_contents($legacy . '/' . $second));
            unlink(dirname($private));
            mkdir($private, 0700, true);
            file_put_contents($private . '/' . $existing, 'EXISTING');

            $bridge->ApplyChanges();
            $bridge->ApplyChanges();

            $this->assertFileDoesNotExist($legacy . '/' . $existing);
            $this->assertFileDoesNotExist($legacy . '/' . $second);
            $this->assertSame('UNRELATED', file_get_contents($legacy . '/other.zip'));
            $this->assertSame('EXISTING', file_get_contents($private . '/' . $existing));
            $this->assertSame('FIRST', file_get_contents($private . '/' . $renamed));
            $this->assertSame('SECOND', file_get_contents($private . '/' . $second));
            $this->assertCount(3, glob($private . '/*.zip'));
            $this->assertSame('', $bridge->lastTopic);
        } finally {
            foreach ([$legacy . '/' . $existing, $legacy . '/' . $second, $legacy . '/other.zip', $private . '/' . $existing, $private . '/' . $renamed, $private . '/' . $second] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (is_file(dirname($private))) {
                unlink(dirname($private));
            }
            foreach ([$legacy, dirname($legacy), $root . '/user', $private, dirname($private), $root] as $directory) {
                if (is_dir($directory)) {
                    rmdir($directory);
                }
            }
        }
    }

    public function testCreateBackupFileStreamsTemporaryBase64FileAndRemovesIt(): void
    {
        $temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'IPSZigbee2MQTT';
        @mkdir($temporaryDirectory, 0777, true);
        $temporaryFile = tempnam($temporaryDirectory, 'backup-test-');
        $this->assertIsString($temporaryFile);
        $content = str_repeat('STREAMED-ZIP-CONTENT', 1000);
        file_put_contents($temporaryFile, base64_encode($content));

        $bridge = $this->createBridgeTestDouble([
            'data' => [
                'zip_file' => $temporaryFile
            ]
        ]);

        $file = $bridge->CreateBackupFile();
        $this->assertFileExists($file);
        $this->assertSame($content, file_get_contents($file));
        $this->assertFileDoesNotExist($temporaryFile);
        @unlink($file);
    }

    public function testCreateBackupFileRejectsTemporaryFileOutsideTransactionDirectory(): void
    {
        $temporaryFile = tempnam(sys_get_temp_dir(), 'IPSZigbee2MQTT-test-');
        $this->assertIsString($temporaryFile);
        file_put_contents($temporaryFile, base64_encode('UNTRUSTED-ZIP-CONTENT'));

        $bridge = $this->createBridgeTestDouble([
            'data' => [
                'zip_file' => $temporaryFile
            ]
        ]);

        $this->assertSame('', $bridge->CreateBackupFile());
        $this->assertFileExists($temporaryFile);
        @unlink($temporaryFile);
    }

    public function testAddInstallCodeUsesInstallCodeRequest(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => [
                'value' => 'INSTALLCODE'
            ]
        ]);

        $this->assertTrue($bridge->AddInstallCode(' INSTALLCODE '));
        $this->assertSame('/bridge/request/install_code/add', $bridge->lastTopic);
        $this->assertSame(['value' => 'INSTALLCODE'], $bridge->lastPayload);
        $this->assertSame(5000, $bridge->lastTimeout);
        $this->assertTrue($bridge->lastSensitive);
    }

    public function testAddInstallCodeRejectsEmptyCode(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $this->assertFalse(@$bridge->AddInstallCode(''));
        $this->assertSame('', $bridge->lastTopic);
    }

    public function testAddInstallCodeDoesNotExposeSensitiveBridgeError(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'error' => 'SECRET-INSTALL-CODE could not be used'
        ]);
        $message = '';
        set_error_handler(static function (int $severity, string $error) use (&$message): bool
        {
            $message = $error;
            return true;
        }, E_USER_NOTICE);

        try {
            $this->assertFalse($bridge->AddInstallCode('SECRET-INSTALL-CODE'));
        } finally {
            restore_error_handler();
        }

        $this->assertSame('Zigbee2MQTT request failed on Topic /bridge/request/install_code/add', $message);
        $this->assertStringNotContainsString('SECRET-INSTALL-CODE', $message);
    }

    public function testInstallCodeCatalogStoresMaskedCodeAndSendsCode(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => []
        ]);

        $bridge->RequestAction('SaveInstallCode', json_encode([
            'id'    => '',
            'label' => 'Bosch thermostat',
            'code'  => 'SECRET-INSTALL-CODE'
        ]));

        $catalog = $bridge->readDiagnosticAttribute('InstallCodeCatalog');
        $this->assertCount(1, $catalog);
        $this->assertSame('Bosch thermostat', $catalog[0]['label']);
        $this->assertSame('SECRET-INSTALL-CODE', $catalog[0]['code']);
        $this->assertSame('/bridge/request/install_code/add', $bridge->lastTopic);
        $this->assertSame(['value' => 'SECRET-INSTALL-CODE'], $bridge->lastPayload);
        $this->assertTrue($bridge->lastSensitive);

        $values = json_decode($bridge->updatedFields['StoredInstallCodeList']['values'], true);
        $this->assertSame('***************CODE', $values[0]['masked_code']);
        $this->assertStringNotContainsString('SECRET', json_encode($values));
    }

    public function testInstallCodeCatalogEditKeepsStoredCodeWhenEditorIsEmpty(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => []
        ]);
        $bridge->writeDiagnosticAttribute('InstallCodeCatalog', [[
            'id'    => 'stored-code',
            'label' => 'Old label',
            'code'  => 'SECRET'
        ]]);

        $bridge->RequestAction('SaveInstallCode', json_encode([
            'id'    => 'stored-code',
            'label' => 'New label',
            'code'  => ''
        ]));

        $catalog = $bridge->readDiagnosticAttribute('InstallCodeCatalog');
        $this->assertSame('New label', $catalog[0]['label']);
        $this->assertSame('SECRET', $catalog[0]['code']);
        $this->assertSame(['value' => 'SECRET'], $bridge->lastPayload);
    }

    public function testStoredInstallCodeDeletionRequiresConfirmation(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->writeDiagnosticAttribute('InstallCodeCatalog', [[
            'id'    => 'stored-code',
            'label' => 'Bosch thermostat',
            'code'  => 'SECRET'
        ]]);

        $bridge->RequestAction('RequestDeleteStoredInstallCode', json_encode(['id' => 'stored-code']));
        $this->assertCount(1, $bridge->readDiagnosticAttribute('InstallCodeCatalog'));
        $this->assertTrue($bridge->updatedFields['InstallCodeDeleteWarning']['visible']);

        $bridge->RequestAction('ConfirmDeleteStoredInstallCode', true);
        $this->assertSame([], $bridge->readDiagnosticAttribute('InstallCodeCatalog'));
        $this->assertFalse($bridge->updatedFields['InstallCodeDeleteWarning']['visible']);
    }

    public function testTouchlinkScanStoresFoundDevices(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => [
                'found' => [
                    [
                        'ieee_address' => '0x1234',
                        'channel'      => 15
                    ]
                ]
            ]
        ]);

        $this->assertSame('{"found":[{"ieee_address":"0x1234","channel":15}]}', $bridge->TouchlinkScan());
        $this->assertSame('/bridge/request/touchlink/scan', $bridge->lastTopic);
        $this->assertSame([], $bridge->lastPayload);
        $this->assertSame(70000, $bridge->lastTimeout);
        $this->assertSame('0x1234', $bridge->readDiagnosticAttribute('TouchlinkDevices')[0]['ieee_address']);
    }

    public function testTouchlinkIdentifyUsesTargetPayload(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => []
        ]);

        $this->assertTrue($bridge->TouchlinkIdentify('0x1234', 15));
        $this->assertSame('/bridge/request/touchlink/identify', $bridge->lastTopic);
        $this->assertSame([
            'ieee_address' => '0x1234',
            'channel'      => 15
        ], $bridge->lastPayload);
        $this->assertSame(10000, $bridge->lastTimeout);
    }

    public function testTouchlinkFactoryResetSupportsTargetAndEmptyPayload(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => []
        ]);

        $this->assertTrue($bridge->TouchlinkFactoryReset('0x1234', 15));
        $this->assertSame('/bridge/request/touchlink/factory_reset', $bridge->lastTopic);
        $this->assertSame([
            'ieee_address' => '0x1234',
            'channel'      => 15
        ], $bridge->lastPayload);
        $this->assertSame(70000, $bridge->lastTimeout);

        $this->assertTrue($bridge->TouchlinkFactoryReset());
        $this->assertSame('/bridge/request/touchlink/factory_reset', $bridge->lastTopic);
        $this->assertSame([], $bridge->lastPayload);
        $this->assertSame(70000, $bridge->lastTimeout);
    }

    public function testAddDeviceToGroupUsesOptionalEndpoint(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['group' => 'lights']
        ]);

        $this->assertTrue($bridge->AddDeviceToGroup('lights', 'wall_switch', 'right'));
        $this->assertSame('/bridge/request/group/members/add', $bridge->lastTopic);
        $this->assertSame([
            'group'    => 'lights',
            'device'   => 'wall_switch',
            'endpoint' => 'right'
        ], $bridge->lastPayload);
    }

    public function testRemoveDeviceFromGroupUsesEndpointAndSkipReportingFlag(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['group' => 'lights']
        ]);

        $this->assertTrue($bridge->RemoveDeviceFromGroup('lights', 'wall_switch', '2', false));
        $this->assertSame('/bridge/request/group/members/remove', $bridge->lastTopic);
        $this->assertSame([
            'group'                  => 'lights',
            'device'                 => 'wall_switch',
            'skip_disable_reporting' => false,
            'endpoint'               => 2
        ], $bridge->lastPayload);
    }

    public function testRemoveDeviceFromAllGroupsUsesDevicePayload(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => ['device' => 'wall_switch']
        ]);

        $this->assertTrue($bridge->RemoveDeviceFromAllGroups('wall_switch', false));
        $this->assertSame('/bridge/request/group/members/remove_all', $bridge->lastTopic);
        $this->assertSame([
            'device'                 => 'wall_switch',
            'skip_disable_reporting' => false
        ], $bridge->lastPayload);
    }

    public function testSetGroupOptionsUsesGroupOptionsBridgeRequest(): void
    {
        $bridge = $this->createBridgeTestDouble([
            'status' => 'ok',
            'data'   => [
                'id'               => 'lights',
                'restart_required' => false
            ]
        ]);

        $this->assertTrue($bridge->SetGroupOptions('lights', '{"transition":1,"retain":false}'));
        $this->assertSame('/bridge/request/group/options', $bridge->lastTopic);
        $this->assertSame([
            'id'      => 'lights',
            'options' => [
                'transition' => 1,
                'retain'     => false
            ]
        ], $bridge->lastPayload);
    }

    public function testSetGroupOptionsRejectsInvalidJson(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $this->assertFalse(@$bridge->SetGroupOptions('lights', 'not json'));
        $this->assertSame('', $bridge->lastTopic);
    }

    public function testStoreSceneSendsSceneStoreCommand(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $this->assertTrue($bridge->StoreScene('livingroom/lights', 2, 'Evening'));
        $this->assertSame('/livingroom/lights/set', $bridge->lastTopic);
        $this->assertSame([
            'scene_store' => [
                'ID'   => 2,
                'name' => 'Evening'
            ]
        ], $bridge->lastPayload);
        $this->assertSame(0, $bridge->lastTimeout);
    }

    public function testAddSceneRejectsInvalidJson(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $this->assertFalse(@$bridge->AddScene('lights', 'not json'));
        $this->assertSame('', $bridge->lastTopic);
    }

    public function testRenameSceneSendsSceneRenameCommand(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $this->assertTrue($bridge->RenameScene('lights', 3, 'Dinner'));
        $this->assertSame('/lights/set', $bridge->lastTopic);
        $this->assertSame([
            'scene_rename' => [
                'ID'   => 3,
                'name' => 'Dinner'
            ]
        ], $bridge->lastPayload);
        $this->assertSame(0, $bridge->lastTimeout);
    }

    private function createBridgeTestDouble(array|bool $result, int $instanceID = 900001): Zigbee2MQTTBridge
    {
        $bridge = new class($instanceID, $result) extends Zigbee2MQTTBridge {
            public bool $parentActive = false;
            public string $backupKernelDirectory = '';
            public array $registeredMessages = [];
            public array $unregisteredMessages = [];
            protected function HasActiveParent(): bool
            {
                return $this->parentActive;
            }
            protected function GetBackupKernelDirectory(): string
            {
                return $this->backupKernelDirectory !== '' ? $this->backupKernelDirectory : parent::GetBackupKernelDirectory();
            }
            protected function RegisterMessage(int $SenderID, int $Message): bool
            {
                $this->registeredMessages[] = [$SenderID, $Message];
                return true;
            }
            protected function UnregisterMessage(int $SenderID, int $Message): bool
            {
                $this->unregisteredMessages[] = [$SenderID, $Message];
                return true;
            }
            public string $lastTopic = '';
            public array $lastPayload = [];
            public int $lastTimeout = -1;
            public bool $lastSensitive = false;
            public array $updatedFields = [];
            public array $formFieldCalls = [];
            public array $debugMessages = [];
            public bool $failFormUpdates = false;
            private string $testBaseTopic = '';
            private array $testValues = [];

            public function __construct(int $InstanceID, private array|bool $result)
            {
                parent::__construct($InstanceID);
            }

            protected function SendData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                $this->lastTopic = $Topic;
                $this->lastPayload = $Payload;
                $this->lastTimeout = $Timeout;
                $this->lastSensitive = false;

                return $this->result;
            }

            protected function SendAsyncMqttRequest(string $Topic, array $Payload): array|bool
            {
                return $this->SendData($Topic, $Payload, 0);
            }

            protected function SendSensitiveData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                $this->lastTopic = $Topic;
                $this->lastPayload = $Payload;
                $this->lastTimeout = $Timeout;
                $this->lastSensitive = true;

                return $this->result;
            }

            public function readDiagnosticAttribute(string $name): array
            {
                return $this->ReadAttributeArray($name);
            }

            public function writeDiagnosticAttribute(string $name, array $value): void
            {
                $this->WriteAttributeArray($name, $value);
            }

            public function setBaseTopicForTest(string $baseTopic): void
            {
                $this->testBaseTopic = $baseTopic;
            }

            public function readOTAFormRefreshTimerInterval(): int
            {
                return $this->GetTimerInterval('UpdateOTAFormFromMessages');
            }

            public function setCachedBridgeStatusForTest(bool $extensionLoaded, bool $extensionCurrent, string $lastSeen): void
            {
                $this->testValues['extension_loaded'] = $extensionLoaded;
                $this->testValues['extension_is_current'] = $extensionCurrent;
                $this->ConfigLastSeen = $lastSeen;
                $this->ConfigPermitJoin = true;
            }

            public function setVersionValuesForTest(string $extension, string $herdsman, string $version, bool $online): void
            {
                $this->testValues['extension_version'] = $extension;
                $this->testValues['zigbee_herdsman'] = $herdsman;
                $this->testValues['version'] = $version;
                $this->testValues['state'] = $online;
            }

            public function readPairingValue(string $ident): mixed
            {
                return $this->testValues[$ident] ?? null;
            }

            protected function ReadPropertyString(string $Name): string
            {
                if ($Name === self::MQTT_BASE_TOPIC && $this->testBaseTopic !== '') {
                    return $this->testBaseTopic;
                }

                return parent::ReadPropertyString($Name);
            }

            protected function GetValue(string $Ident): mixed
            {
                if (\array_key_exists($Ident, $this->testValues)) {
                    return $this->testValues[$Ident];
                }
                if (in_array($Ident, ['version', 'extension_version', 'zigbee_herdsman'], true)) {
                    return '';
                }
                if (in_array($Ident, ['state', 'extension_loaded', 'extension_is_current'], true)) {
                    return false;
                }
                if ($Ident === 'permit_join') {
                    return false;
                }
                if ($Ident === 'permit_join_end' || $Ident === 'permit_join_remaining') {
                    return 0;
                }
                if ($Ident === 'permit_join_target') {
                    return '';
                }

                return parent::GetValue($Ident);
            }

            protected function SetValue(string $Ident, mixed $Value): bool
            {
                if (in_array($Ident, ['raw', 'graphviz', 'plantuml'], true)) {
                    if (!is_string($Value)) {
                        throw new \TypeError('Network map string variable requires a string');
                    }
                    $this->testValues[$Ident] = $Value;
                    return true;
                }
                if (\in_array($Ident, ['permit_join', 'permit_join_end', 'permit_join_remaining', 'permit_join_target', 'extension_is_current', 'extension_loaded', 'extension_version', 'zigbee_herdsman', 'version', 'state'], true)) {
                    $this->testValues[$Ident] = $Value;
                    return true;
                }

                return parent::SetValue($Ident, $Value);
            }

            protected function GetStatus(): int
            {
                return IS_ACTIVE;
            }

            protected function RegisterPermitJoinTimer(): void
            {
            }

            protected function SetPermitJoinTimerInterval(int $milliseconds): void
            {
            }

            protected function getTime(): int
            {
                return time();
            }

            protected function SendDebug(string $Message, string $Data, int $Format): bool
            {
                $this->debugMessages[] = ['Message' => $Message, 'Data' => $Data, 'Format' => $Format];
                return true;
            }

            protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
            {
                if ($this->failFormUpdates) {
                    throw new \RuntimeException('InstanceInterface is not available');
                }
                $this->updatedFields[$Field][$Parameter] = $Value;
                $this->formFieldCalls[] = ['Field' => $Field, 'Parameter' => $Parameter, 'Value' => $Value];
                return true;
            }
        };
        $bridge->Create();
        return $bridge;
    }

    private function createConfiguredOTACapableDevice(Zigbee2MQTTBridge $bridge): int
    {
        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/devices',
            'Payload' => bin2hex(json_encode([
                [
                    'friendly_name' => 'Kitchen/Light',
                    'ieee_address'  => '0x000b57fffec6a5b2',
                    'definition'    => [
                        'model'        => 'OTA-LIGHT',
                        'supports_ota' => true
                    ]
                ]
            ]))
        ]));

        $deviceID = IPS_CreateInstance(self::DEVICE_MODULE_ID);
        IPS_SetConfiguration($deviceID, json_encode([
            'MQTTBaseTopic' => 'zigbee2mqtt',
            'MQTTTopic'     => 'Kitchen/Light',
            'IEEE'          => '0x000b57fffec6a5b2'
        ]));
        IPS_ApplyChanges($deviceID);
        return $deviceID;
    }

    private function createConfiguredVariableMaintenanceInstance(
        string $moduleID,
        string $baseTopic,
        string $mqttTopic,
        int $splitterID
    ): int {
        $instanceID = IPS_CreateInstance($moduleID);
        IPS_SetConfiguration($instanceID, json_encode([
            'MQTTBaseTopic' => $baseTopic,
            'MQTTTopic'     => $mqttTopic,
        ]));
        IPS_ApplyChanges($instanceID);
        if ($splitterID > 0) {
            IPS_ConnectInstance($instanceID, $splitterID);
        }

        return $instanceID;
    }

    private function createCustomProfileTestVariable(int $instanceID, string $ident, string $name): int
    {
        $variableID = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($variableID, $instanceID);
        IPS_SetIdent($variableID, $ident);
        IPS_SetName($variableID, $name);

        return $variableID;
    }

    private function readOTADeviceState(Zigbee2MQTTBridge $bridge): string
    {
        $method = new ReflectionMethod(Zigbee2MQTTBridge::class, 'BuildOTADeviceRows');
        return $method->invoke($bridge)[0]['state'];
    }

    private function findFormField(array $node, string $name): ?array
    {
        if (($node['name'] ?? null) === $name) {
            return $node;
        }

        foreach (['elements', 'actions', 'items', 'popup'] as $childKey) {
            $children = $node[$childKey] ?? null;
            if (!\is_array($children)) {
                continue;
            }
            if ($childKey === 'popup') {
                $result = $this->findFormField($children, $name);
                if ($result !== null) {
                    return $result;
                }
                continue;
            }
            foreach ($children as $child) {
                if (!\is_array($child)) {
                    continue;
                }
                $result = $this->findFormField($child, $name);
                if ($result !== null) {
                    return $result;
                }
            }
        }

        return null;
    }
}

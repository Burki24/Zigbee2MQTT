<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/fixtures/Mqtt5Gateways.php';

use PHPUnit\Framework\TestCase;
use Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper;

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

    public function testBridgeConflictPreviewOnlyChecksDraftOnCurrentGateway(): void
    {
        $gateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        IPS\InstanceManager::setStatus($gateway, IS_INACTIVE);
        foreach (['mine', 'home'] as $base) {
            $ids[$base] = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
            IPS_SetProperty($ids[$base], 'MQTTBaseTopic', $base);
            IPS_ApplyChanges($ids[$base]);
            IPS_ConnectInstance($ids[$base], $gateway);
        }
        $bridge = $this->createBridgeTestDouble(true, $ids['mine']);
        $bridge->setBaseTopicForTest('mine');
        $form = json_decode(file_get_contents(__DIR__ . '/../Bridge/form.json'), true);
        $this->assertStringContainsString('PreviewBridgeAssignment', array_column($form['elements'], 'onChange', 'name')['MQTTBaseTopic'] ?? '');
        foreach (['/home/' => true, 'Home' => false, 'home' => true, '/mine' => false, '/' => false] as $draft => $conflict) {
            $bridge->RequestAction('PreviewBridgeAssignment', $draft);
            $field = $bridge->updatedFields['BridgeAssignmentPreview'];
            $this->assertSame($conflict, $field['visible']);
            if ($conflict) {
                $this->assertStringContainsString('#' . $ids['home'], $field['caption']);
                $this->assertStringNotContainsString('#' . $ids['mine'], $field['caption']);
            }
        }
        $bridge->RequestAction('PreviewBridgeAssignment', 'home');
        IPS_DisconnectInstance($ids['mine']);
        $bridge->MessageSink(time(), $ids['mine'], FM_DISCONNECT, []);
        $this->assertFalse($bridge->updatedFields['BridgeAssignmentPreview']['visible']);
        $this->assertSame([], $bridge->logMessages);
        $this->assertSame('mine', IPS_GetProperty($ids['mine'], 'MQTTBaseTopic'));
    }

    public function testBridgeConflictLogsOnceAndFollowsGatewayAndSettingsChanges(): void
    {
        $gateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $otherGateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        // Die Zuordnung bleibt auch bei einem offline geschalteten Gateway maßgeblich.
        IPS\InstanceManager::setStatus($gateway, IS_INACTIVE);
        $ids = [IPS_CreateInstance(self::BRIDGE_MODULE_ID), IPS_CreateInstance(self::BRIDGE_MODULE_ID)];
        sort($ids, SORT_NUMERIC);
        [$first, $second] = $ids;
        foreach ($ids as $id) {
            IPS_SetProperty($id, 'MQTTBaseTopic', 'home');
            IPS_ApplyChanges($id);
            IPS_ConnectInstance($id, $id === $first ? $gateway : $otherGateway);
        }
        $owner = $this->createBridgeTestDouble(true, $first);
        $peer = $this->createBridgeTestDouble(true, $second);
        foreach ([$owner, $peer] as $bridge) {
            $bridge->setBaseTopicForTest('home');
            $bridge->ApplyChanges();
            $this->assertSame([], $bridge->logMessages);
        }
        $this->assertContains([$gateway, FM_CHILDADDED], $owner->registeredMessages);
        IPS_DisconnectInstance($second);
        IPS_ConnectInstance($second, $gateway);
        $peer->MessageSink(time(), $second, FM_CONNECT, []);
        $owner->MessageSink(time(), $gateway, FM_CHILDADDED, [$second]);
        $this->assertContains([$second, IM_CHANGESETTINGS], $owner->registeredMessages);
        $this->assertTrue($owner->updatedFields['BridgeAssignmentWarning']['visible']);
        $this->assertTrue($peer->updatedFields['BridgeAssignmentWarning']['visible']);
        IPS_SetName($second, 'Second floor');
        $owner->MessageSink(time(), $second, OM_CHANGENAME, []);
        $this->assertStringContainsString('Second floor', $owner->updatedFields['BridgeAssignmentWarning']['caption']);
        $owner->ApplyChanges();
        $owner->MessageSink(time(), 0, IPS_KERNELMESSAGE, [KR_READY]);
        $this->assertSame([], $peer->logMessages);
        $this->assertCount(1, $owner->logMessages);
        $this->assertSame(KL_WARNING, $owner->logMessages[0]['type']);
        $this->assertStringNotContainsString('Second floor', $owner->logMessages[0]['message']);
        IPS_SetProperty($second, 'MQTTBaseTopic', 'other');
        IPS_ApplyChanges($second);
        $owner->MessageSink(time(), $second, IM_CHANGESETTINGS, []);
        $this->assertFalse($owner->updatedFields['BridgeAssignmentWarning']['visible']);
        IPS_SetProperty($second, 'MQTTBaseTopic', 'home/');
        IPS_ApplyChanges($second);
        $owner->MessageSink(time(), $second, IM_CHANGESETTINGS, []);
        $this->assertCount(2, $owner->logMessages);
        IPS_DisconnectInstance($second);
        $owner->MessageSink(time(), $gateway, FM_CHILDREMOVED, [$second]);
        $this->assertFalse($owner->updatedFields['BridgeAssignmentWarning']['visible']);
        $this->assertContains([$second, IM_CHANGESETTINGS], $owner->unregisteredMessages);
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
        $bridge->setVersionValuesForTest('6.12', '11.1.0', '2.14.2', true);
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

    public function testWatchdogReportsOneAlarmAcrossFailureCausesAndConfirmsRecovery(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $visualization = IPS_CreateInstance('{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}');
        $visualizationModule = IPS\InstanceManager::getInstanceInterface($visualization);
        $readNotificationID = new ReflectionMethod($visualizationModule, 'ReadAttributeInteger');
        $notificationCount = static fn (): int => $readNotificationID->invoke($visualizationModule, 'LastNotificationsID');
        IPS_ConnectInstance($id, IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID));
        $bridge = $this->createBridgeTestDouble(true, $id);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->SetProperty('WatchdogEnabled', true);
        $bridge->SetProperty('WatchdogDelay', 15);
        $bridge->SetProperty('WatchdogVisualization', $visualization);
        $bridge->ApplyChanges();
        $value = static fn (string $ident): mixed => GetValue(IPS_GetObjectIDByIdent($ident, $id));
        $tick = static function (int $now) use ($bridge): void
        {
            $bridge->watchdogTime = $now;
            $bridge->RequestAction('CheckWatchdog', true);
        };
        $receive = static function (string $topic, array $payload) use ($bridge): void
        {
            $bridge->ReceiveData(json_encode(['Topic' => $topic, 'Payload' => bin2hex(json_encode($payload))]));
        };

        $bridge->parentActive = true;
        $tick(1000);
        $this->assertSame('/bridge/request/health_check', $bridge->lastTopic);
        $reply = ['transaction' => $bridge->lastPayload['transaction'], 'status' => 'ok', 'data' => ['healthy' => true]];
        $receive('other/bridge/response/health_check', $reply);
        $this->assertSame(0, $value('watchdog_last_contact'));
        $receive('zigbee2mqtt/bridge/response/health_check', $reply);
        $this->assertSame(1000, $value('watchdog_last_contact'));

        $receive('zigbee2mqtt/bridge/state', ['state' => 'offline']);
        $tick(1010);
        $this->assertFalse($value('watchdog_alarm'));
        $receive('zigbee2mqtt/bridge/state', ['state' => 'online']);
        $tick(1012);
        $reply['transaction'] = $bridge->lastPayload['transaction'];
        $receive('zigbee2mqtt/bridge/response/health_check', $reply);
        $this->assertSame('', $value('watchdog_log'));
        $this->assertSame(0, $notificationCount());

        $bridge->parentActive = false;
        $tick(1020);
        $tick(1035);
        $this->assertTrue($value('watchdog_alarm'));
        $this->assertStringContainsString('MQTT connection disconnected', $value('watchdog_log'));
        $this->assertSame(1, $notificationCount());

        $bridge->parentActive = true;
        $tick(1040);
        $receive('zigbee2mqtt/bridge/response/health_check', $reply);
        $this->assertTrue($value('watchdog_alarm'));
        $tick(1050);
        $this->assertStringContainsString('No valid health check response', $value('watchdog_log'));
        $this->assertTrue($value('watchdog_alarm'));
        $receive('zigbee2mqtt/bridge/state', ['state' => 'offline']);
        $this->assertStringContainsString('Zigbee2MQTT reports offline', $value('watchdog_log'));
        $this->assertTrue($value('watchdog_alarm'));
        $this->assertSame(1, $notificationCount());
        $tick(1070);
        $reply['transaction'] = $bridge->lastPayload['transaction'];
        $receive('zigbee2mqtt/bridge/response/health_check', $reply);
        $this->assertFalse($value('watchdog_alarm'));
        $this->assertSame(1070, $value('watchdog_last_contact'));
        $this->assertStringContainsString('back online after 50 s', $value('watchdog_log'));
        $this->assertCount(4, explode("\n", $value('watchdog_log')));
        $this->assertSame(2, $notificationCount());
    }

    public function testWatchdogRejectsLateAndOldScopeRepliesAndPreservesLogWhenDisabled(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_ConnectInstance($id, IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID));
        $bridge = $this->createBridgeTestDouble(true, $id);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->ApplyChanges();
        $bridge->RequestAction('CheckWatchdog', true);
        $this->assertFalse(@IPS_GetObjectIDByIdent('watchdog_status', $id));
        $this->assertSame('', $bridge->lastTopic);

        $bridge->SetProperty('WatchdogEnabled', true);
        $bridge->SetProperty('WatchdogDelay', 0);
        $bridge->ApplyChanges();
        $bridge->parentActive = true;
        $bridge->watchdogTime = 1000;
        $bridge->RequestAction('CheckWatchdog', true);
        $receive = static function (string $baseTopic, string $transaction, bool $healthy) use ($bridge): void
        {
            $bridge->ReceiveData(json_encode([
                'Topic'   => $baseTopic . '/bridge/response/health_check',
                'Payload' => bin2hex(json_encode(['transaction' => $transaction, 'status' => 'ok', 'data' => ['healthy' => $healthy]]))
            ]));
        };
        $value = static fn (string $ident): mixed => GetValue(IPS_GetObjectIDByIdent($ident, $id));
        $oldTransaction = $bridge->lastPayload['transaction'];
        $bridge->watchdogTime = 1010;
        $receive('zigbee2mqtt', $oldTransaction, true);
        $this->assertSame(0, $value('watchdog_last_contact'));
        $bridge->RequestAction('CheckWatchdog', true);
        $this->assertTrue($value('watchdog_alarm'));

        $bridge->setBaseTopicForTest('second-z2m');
        $bridge->ApplyChanges();
        $bridge->RequestAction('CheckWatchdog', true);
        $newTransaction = $bridge->lastPayload['transaction'];
        $receive('second-z2m', $oldTransaction, true);
        $this->assertSame(0, $value('watchdog_last_contact'));
        $receive('second-z2m', $newTransaction, false);
        $this->assertSame(1010, $value('watchdog_last_contact'));
        $this->assertTrue($value('watchdog_alarm'));
        $log = $value('watchdog_log');
        $this->assertStringContainsString('Zigbee2MQTT reports a problem', $log);

        $bridge->SetProperty('WatchdogEnabled', false);
        $bridge->ApplyChanges();
        $this->assertSame($log, $value('watchdog_log'));
        $this->assertFalse($value('watchdog_alarm'));
        $this->assertSame(0, $bridge->readWatchdogTimerInterval());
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
        $bridge->setVersionValuesForTest('6.19', '11.1.0', '2.14.2', true);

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
        $this->assertSame(6.19, $bridge->actualExtensionVersion);
        $summary = $this->findFormField($form, 'BridgeVersions')['caption'];
        $this->assertStringContainsString('Zigbee2MQTT: 2.14.2', $summary);
        $this->assertStringContainsString('Installed extension: 6.05', $summary);
        $this->assertSame('Offline - version information was last reported', $this->findFormField($form, 'BridgeConnectionStatus')['caption']);
        $this->assertStringContainsString('Bundled extension: 6.19', $summary);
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

    public function testBridgeInfoConfigIgnoresInvalidValuesAndUnrelatedTopics(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('test.z2m');
        foreach (['testXz2m/bridge/info', 'test.z2m/bridge/info/extra', 'test.z2m/bridge/info/'] as $topic) {
            $bridge->ReceiveData(json_encode([
                'Topic'   => $topic,
                'Payload' => json_encode(['config' => ['permit_join' => true, 'advanced' => ['last_seen' => 'disable']]])
            ]));
        }
        foreach ([null, 'false', 'true', 0, 1, [], ['invalid']] as $value) {
            $bridge->reportInfo(['config' => ['permit_join' => $value]]);
        }
        foreach ([null, false, true, 0, [], ['invalid'], '', " \t\n"] as $value) {
            $bridge->reportInfo(['config' => ['advanced' => ['last_seen' => $value]]]);
        }
        $this->assertSame([], $bridge->logMessages);
        $this->assertArrayNotHasKey('PermitJoinOption', $bridge->updatedFields);
        $this->assertArrayNotHasKey('SetLastSeen', $bridge->updatedFields);
        $this->assertFalse($bridge->ConfigPermitJoin);
        $this->assertSame('epoch', $bridge->ConfigLastSeen);
    }

    public function testBridgeInfoConfigWarnsOncePerPermanentJoinActivation(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('test.z2m');
        $bridge->reportInfo(['permit_join' => true, 'config' => ['permit_join' => false]]);
        $this->assertTrue($bridge->readPairingValue('permit_join'));
        $this->assertFalse($bridge->updatedFields['PermitJoinOption']['visible']);
        $this->assertSame([], $bridge->logMessages);

        $enabled = ['config' => ['permit_join' => true]];
        $bridge->reportInfo($enabled, true);
        $bridge->reportInfo(['permit_join' => false, 'config' => ['permit_join' => 0]]);
        $this->assertFalse($bridge->readPairingValue('permit_join'));
        $this->assertTrue($bridge->updatedFields['PermitJoinOption']['visible']);
        $bridge->reportInfo($enabled);
        $this->assertCount(1, $bridge->logMessages);
        $this->assertSame(KL_ERROR, $bridge->logMessages[0]['type']);
        $this->assertStringContainsString('permit_join', $bridge->logMessages[0]['message']);

        $bridge->reportInfo(['config' => ['permit_join' => false]]);
        $this->assertFalse($bridge->updatedFields['PermitJoinOption']['visible']);
        $bridge->reportInfo($enabled);
        $this->assertCount(2, $bridge->logMessages);
    }

    public function testBridgeInfoConfigWarnsOnlyOnChangedNonEpochValues(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('/test.z2m/sub/');
        $report = static fn (string $value) => $bridge->reportInfo(['config' => ['advanced' => ['last_seen' => $value]]]);

        $report(" epoch\t");
        $this->assertSame([], $bridge->logMessages);
        $this->assertFalse($bridge->updatedFields['SetLastSeen']['enabled']);
        $this->assertSame('last_seen setting is correct', $bridge->updatedFields['SetLastSeen']['caption']);

        $bridge->failFormUpdates = true;
        $report(' disable ');
        $bridge->failFormUpdates = false;
        $report('');
        $bridge->reportInfo(['config' => []]);
        $report('disable');
        $this->assertTrue($bridge->updatedFields['SetLastSeen']['enabled']);
        $this->assertSame('Set last_seen setting to epoch', $bridge->updatedFields['SetLastSeen']['caption']);
        $this->assertCount(1, $bridge->logMessages);
        $this->assertSame(KL_ERROR, $bridge->logMessages[0]['type']);
        $this->assertStringContainsString('test.z2m/sub/bridge/info', $bridge->logMessages[0]['message']);
        $this->assertStringContainsString('last_seen=disable', $bridge->logMessages[0]['message']);

        $report('ISO_8601');
        $this->assertCount(2, $bridge->logMessages);
        $this->assertStringContainsString('last_seen=ISO_8601', $bridge->logMessages[1]['message']);
        $report('epoch');
        $this->assertFalse($bridge->updatedFields['SetLastSeen']['enabled']);
        $this->assertCount(2, $bridge->logMessages);
        $report('ISO_8601');
        $this->assertCount(3, $bridge->logMessages);
    }

    public function testBridgeInfoConfigWarningsAreSpecificToTheMqttNetwork(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_ConnectInstance($id, IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID));
        $bridge = $this->createBridgeTestDouble(true, $id);
        $config = ['config' => ['permit_join' => true, 'advanced' => ['last_seen' => 'disable']]];
        $bridge->setBaseTopicForTest('first');
        $bridge->ApplyChanges();
        $bridge->reportInfo($config);
        $bridge->ApplyChanges();
        $bridge->reportInfo($config, true);
        $this->assertCount(2, $bridge->logMessages);

        $bridge->setBaseTopicForTest('second');
        $bridge->ApplyChanges();
        $bridge->reportInfo($config);
        $this->assertCount(4, $bridge->logMessages);
        $this->assertStringContainsString('second/bridge/info', $bridge->logMessages[3]['message']);

        IPS_DisconnectInstance($id);
        IPS_ConnectInstance($id, IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID));
        $bridge->MessageSink(time(), $id, FM_CONNECT, []);
        $bridge->reportInfo($config);
        $this->assertCount(6, $bridge->logMessages);
    }

    public function testBridgeInfoConfigLimitsUntrustedLogDetails(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('test.z2m');
        $bridge->reportInfo(['config' => ['advanced' => ['last_seen' => "bad\r\nvalue" . str_repeat('x', 500)]]]);
        $this->assertCount(1, $bridge->logMessages);
        $message = $bridge->logMessages[0]['message'];
        $this->assertStringContainsString('last_seen=bad', $message);
        $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $message);
        $this->assertStringNotContainsString(str_repeat('x', 250), $message);
    }

    public function testBridgeInfoCommitIsReadOnlyAndFollowsTheConfiguredNetwork(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_SetProperty($id, 'MQTTBaseTopic', 'home');
        IPS_ApplyChanges($id);
        $bridge = IPS\InstanceManager::getInstanceInterface($id);
        $commit = IPS_GetObjectIDByIdent('commit', $id);
        $this->assertIsInt($commit);
        $this->assertSame(VARIABLETYPE_STRING, IPS_GetVariable($commit)['VariableType']);
        $this->assertFalse(HasAction($commit));
        $this->assertSame('', GetValue($commit));

        $bridge->ReceiveData(json_encode([
            'Topic'   => 'home/bridge/info',
            'Retain'  => true,
            'Payload' => bin2hex(json_encode(['version' => '2.14.4-dev', 'commit' => "a1b2c3d4\n"]))
        ]));
        IPS_ApplyChanges($id);
        $this->assertSame($commit, IPS_GetObjectIDByIdent('commit', $id));
        $this->assertSame('a1b2c3d4', GetValue($commit));
        $this->assertSame('2.14.4-dev', GetValue(IPS_GetObjectIDByIdent('version', $id)));
        foreach (['other/bridge/info', 'home/bridge/info/extra', 'home/bridge/state'] as $topic) {
            $bridge->ReceiveData(json_encode(['Topic' => $topic, 'Payload' => '{"commit":"12345678"}']));
            $this->assertSame('a1b2c3d4', GetValue($commit));
        }

        $bridge->ReceiveData(json_encode(['Topic' => 'home/bridge/info', 'Payload' => '{"version":"2.14.4-dev","commit":"deadbeef"}']));
        $bridge->ReceiveData(json_encode(['Topic' => 'home/bridge/state', 'Payload' => '{"state":"offline"}']));
        $this->assertSame('deadbeef', GetValue($commit));
        IPS_SetProperty($id, 'MQTTBaseTopic', 'other');
        IPS_ApplyChanges($id);
        $this->assertSame('', GetValue($commit));
        $bridge->ReceiveData(json_encode(['Topic' => 'other/bridge/info', 'Payload' => '{"commit":"12345678"}']));
        $this->assertSame('12345678', GetValue($commit));
        IPS_ConnectInstance($id, IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID));
        $bridge->MessageSink(time(), $id, FM_CONNECT, []);
        $this->assertSame('', GetValue($commit));
    }

    public function testBridgeInfoCommitCannotSurviveMissingOrInvalidHash(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_SetProperty($id, 'MQTTBaseTopic', 'home');
        IPS_ApplyChanges($id);
        $bridge = IPS\InstanceManager::getInstanceInterface($id);
        $commit = IPS_GetObjectIDByIdent('commit', $id);
        $this->assertIsInt($commit);
        $send = static function (string $payload) use ($bridge): void
        {
            $bridge->ReceiveData(json_encode(['Topic' => 'home/bridge/info', 'Payload' => $payload]));
        };
        $hash = str_repeat('12abcdef', 5);
        foreach (['{"version":"2.14.4-dev"}', '{"commit":null}', '{"commit":"unknown"}', '{"commit":12345678}',
            '{"commit":["12345678"]}', '{"commit":"abcdef"}', '{"commit":"deadbeef/extra"}', ''] as $payload) {
            $send(json_encode(['version' => '2.14.4-dev', 'commit' => $hash]));
            $this->assertSame($hash, GetValue($commit));
            $send($payload);
            $this->assertSame('', GetValue($commit));
        }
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

    #[\PHPUnit\Framework\Attributes\DataProviderExternal(Mqtt5Gateways::class, 'clients')]
    public function testBridgeShowsGatewayAndReportedZigbee2MqttProtocolsIndependently(string $fixture, string $clientModule): void
    {
        $library = '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}';
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/' . $fixture, $library);
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqttClient', $library);
        $mqtt5 = IPS_CreateInstance($clientModule);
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
        $this->assertSame(6.19, $bridge->actualExtensionVersion);
        $this->assertFalse(GetValue(IPS_GetObjectIDByIdent('extension_is_current', $id)));
    }

    public function testUpgradeClearsRetiredHostMaintenance(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $bridge = new class($id) extends Zigbee2MQTTBridge {
            public array $unregisteredHooks = [];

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
                $this->SetBuffer('NativeMaintenanceJob', 'Current maintenance job');
                $this->SetBuffer('MaintenanceSetup', 'Pending pairing key');
                $this->SetBuffer('MaintenanceSetupDownload', 'Pending installer download');
                $this->RegisterAttributeArray('NativeMaintenanceKey', []);
                $this->RegisterAttributeArray('NativeServiceUpdateStatus', []);
                $this->WriteAttributeArray('NativeMaintenanceKey', ['key' => 'saved pairing key']);
                $this->WriteAttributeArray('NativeServiceUpdateStatus', ['caption' => 'old result']);
            }

            public function legacyRuntimeState(): array
            {
                return [
                    $this->GetTimerInterval('CheckNativeUpdatePublication'),
                    $this->GetBuffer('NativeStableOffer'),
                    $this->GetBuffer('NativeStableJob'),
                    $this->GetBuffer('NativeStableStatus'),
                    $this->GetBuffer('NativeMaintenanceJob'),
                    $this->GetBuffer('MaintenanceSetup'),
                    $this->GetBuffer('MaintenanceSetupDownload'),
                    $this->ReadAttributeArray('NativeMaintenanceKey'),
                    $this->ReadAttributeArray('NativeServiceUpdateStatus')
                ];
            }

            protected function UnregisterHook(string $HookPath): bool
            {
                $this->unregisteredHooks[] = $HookPath;
                return true;
            }
        };
        $bridge->Create();
        $bridge->restoreLegacyRuntimeState();

        $bridge->ApplyChanges();

        $this->assertSame([0, '', '', '', '', '', '', [], []], $bridge->legacyRuntimeState());
        $bridge->ApplyChanges();
        $this->assertSame(['symcon-z2m-setup-' . $id], $bridge->unregisteredHooks);

        $form = json_decode(file_get_contents(__DIR__ . '/../Bridge/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($this->findFormField($form, 'NativeStableStatus'));
        $this->assertNull($this->findFormField($form, 'NativeStableUpdateWizard'));
        $this->assertNull($this->findFormField($form, 'NativeDevWizard'));
        $this->assertNull($this->findFormField($form, 'NativeRestoreWizard'));
        $this->assertNull($this->findFormField($form, 'MaintenanceSetupWizard'));
        $this->assertNull($this->findFormField($form, 'NativeServiceUpdateWizard'));
    }

    public function testStableReleaseCheckOnlyReportsAvailableVersions(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $bridge = new class($id) extends Zigbee2MQTTBridge {
            public string|false $metadata = '{"tag_name":"v2.15.0","draft":false,"prerelease":false}';
            public int $requests = 0;

            protected function ReadZigbee2MQTTReleaseMetadata(): string|false
            {
                $this->requests++;
                return $this->metadata;
            }
        };
        $bridge->Create();
        $bridge->ApplyChanges();
        $form = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotNull($this->findFormField($form, 'CheckZigbee2MQTTStableRelease'));
        $this->assertSame(0, $bridge->requests);
        $version = IPS_GetObjectIDByIdent('version', $id);
        foreach ([
            '2.14.4'     => 'Zigbee2MQTT 2.15.0 is available. The Bridge last reported 2.14.4.',
            '2.15.0'     => 'The Bridge last reported Zigbee2MQTT 2.15.0, the latest stable release.',
            '2.14.4-dev' => 'Latest stable release is Zigbee2MQTT 2.15.0. The Bridge last reported 2.14.4-dev.',
            '2.16.0'     => 'Latest stable release is Zigbee2MQTT 2.15.0. The Bridge last reported 2.16.0.',
            ''           => 'Latest stable release is Zigbee2MQTT 2.15.0. An installed version has not yet been reported.'
        ] as $reported => $expected) {
            SetValue($version, $reported);
            $this->assertSame($expected, $bridge->UICheckZigbee2MQTTStableRelease());
        }
        foreach ([false, '{invalid', '{"tag_name":"2.16.0","draft":false,"prerelease":true}'] as $metadata) {
            $bridge->metadata = $metadata;
            $this->assertSame('The latest stable Zigbee2MQTT release could not be retrieved.', $bridge->UICheckZigbee2MQTTStableRelease());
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

    public function testCachedBridgeListResultsRespectDeviceDefinitionsAndProtectLegacyGroupCandidates(): void
    {
        $gateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $bridgeID = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_SetProperty($bridgeID, 'MQTTBaseTopic', 'lab');
        IPS_ApplyChanges($bridgeID);
        IPS_ConnectInstance($bridgeID, $gateway);
        $bridge = IPS\InstanceManager::getInstanceInterface($bridgeID);
        $owner = $this->createConfiguredVariableMaintenanceInstance(self::DEVICE_MODULE_ID, 'lab', 'Sensor', $gateway);
        $group = $this->createConfiguredVariableMaintenanceInstance(self::GROUP_MODULE_ID, 'lab', 'Group', $gateway);
        $device = IPS\InstanceManager::getInstanceInterface($owner);
        (new ReflectionMethod($device, 'WriteAttributeString'))->invoke($device, 'Model', 'TS0601_din_1');
        $device->BUFFER_MQTT_SUSPENDED = false;
        $device->ReceiveData(json_encode(['Topic' => 'lab/Sensor', 'Payload' => bin2hex(json_encode([
            'exposes' => [[
                'name'      => 'faults', 'property' => 'faults', 'type' => 'list', 'access' => 1,
                'item_type' => ['type' => 'enum', 'name' => 'fault', 'access' => 1, 'values' => ['surge']]
            ]],
            'faults' => []
        ]))]));
        $legacy = ['instanceCount' => 2];
        IPS\InstanceManager::getInstanceInterface($group)->lastPayload = ['state' => 'OFF'];
        foreach ([$owner, $group] as $id) {
            $variable = $this->createCustomProfileTestVariable($id, 'faults__0', 'Fault');
            $legacy['clearCandidates'][] = ['ident' => 'faults__0', 'instanceID' => $id, 'variableID' => $variable];
        }
        (new ReflectionMethod($bridge, 'WriteAttributeArray'))->invoke($bridge, 'StaleVariableScan', $legacy);
        $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $rows = array_column($this->findFormField($form, 'StaleVariableInstanceSummary')['values'], null, 'instance_id');
        $this->assertSame(0, $rows[$owner]['clear_count']);
        $this->assertSame(1, $rows[$owner]['review_count']);
        $this->assertSame(0, $rows[$group]['clear_count']);
        $this->assertSame(1, $rows[$group]['review_count']);
        $this->assertStringContainsString('clear candidates: 0, review candidates: 2', $this->findFormField($form, 'StaleVariableStatus')['caption']);
    }

    public function testReviewFilterCountsVisibleRowsAndKeepsScanHints(): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $bridge = IPS\InstanceManager::getInstanceInterface($id);
        $scan = [
            'instanceCount'    => 3,
            'reviewCandidates' => [
                ['instanceID' => 1, 'historyStatus' => 'Reported in MQTT state'],
                ['instanceID' => 2, 'historyStatus' => 'Reported in MQTT state'],
                ['instanceID' => 2, 'source' => 'mqtt', 'historyStatus' => 'Received within 30 days'],
                ['instanceID' => 2, 'listStatus' => 'unknown'],
                ['instanceID' => 2, 'missingPayload' => true],
            ],
            'errors' => [['instanceID' => 3, 'error' => 'No data']],
        ];
        (new ReflectionMethod($bridge, 'WriteAttributeArray'))->invoke($bridge, 'StaleVariableScan', $scan);
        foreach ([false, true, false] as $step => $show) {
            if ($step > 0) {
                $bridge->RequestAction('ShowReportedReviews', $show);
            }
            $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($show, $this->findFormField($form, 'ShowReportedReviews')['value']);
            $rows = array_column($this->findFormField($form, 'StaleVariableInstanceSummary')['values'], null, 'instance_id');
            $this->assertSame($show, isset($rows[1]));
            $this->assertSame($show ? 4 : 3, $rows[2]['review_count']);
            $this->assertSame(1, $rows[3]['hint_count']);
            $this->assertStringContainsString($show ? '5 of 5' : '3 of 5', $this->findFormField($form, 'StaleVariableStatus')['caption']);
        }
    }

    public function testMaintenanceProtectsPayloadOnlyVariablesUntilReportsResume(): void
    {
        $gateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $bridgeID = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_SetProperty($bridgeID, 'MQTTBaseTopic', 'lab');
        IPS_ApplyChanges($bridgeID);
        IPS_ConnectInstance($bridgeID, $gateway);
        $bridge = IPS\InstanceManager::getInstanceInterface($bridgeID);
        $owners = $variables = [];
        foreach ([self::DEVICE_MODULE_ID, self::GROUP_MODULE_ID] as $i => $module) {
            $id = $this->createConfiguredVariableMaintenanceInstance($module, 'lab', 'Unit' . $i, $gateway);
            $owner = IPS\InstanceManager::getInstanceInterface($id);
            $owners[$id] = $owner;
            (new ReflectionMethod($owner, 'WriteAttributeArray'))->invoke($owner, 'Exposes', [
                ['type' => 'numeric', 'property' => 'level', 'access' => 1]
            ]);
            $variables[$id] = $this->createCustomProfileTestVariable($id, 'mode__flag', 'Flag');
            $owner->lastPayload = ['level' => 0];
        }
        $options = (new ReflectionMethod($bridge, 'GetStaleVariableCleanupOptions'))->invoke($bridge);
        $previous = StaleVariableCleanupHelper::Scan($options);
        $this->assertSame([], $previous['clearCandidates']);
        $this->assertEqualsCanonicalizing(array_values($variables), array_column($previous['reviewCandidates'], 'variableID'));
        // Vor dem Update als löschbar gespeicherter Suchlauf.
        $previous['clearCandidates'] = $previous['reviewCandidates'];
        $previous['reviewCandidates'] = [];
        (new ReflectionMethod($bridge, 'WriteAttributeArray'))->invoke($bridge, 'StaleVariableScan', $previous);
        foreach ($owners as $id => $owner) {
            $variable = $variables[$id];
            $saved = ['clearCandidates' => array_values(array_filter($previous['clearCandidates'], static fn ($row) => $row['instanceID'] === $id))];
            (new ReflectionMethod($owner, 'WriteAttributeArray'))->invoke($owner, 'LocalStaleVariableScan', $saved);
            $owner->lastPayload = [];
            $owner->latestPayload = ['level' => 0];
            $local = (new ReflectionMethod($owner, 'ReadLocalStaleVariableScan'))->invoke($owner);
            foreach ([$local, StaleVariableCleanupHelper::ScanInstance($id, ['showPayloadOnlyReview' => false])] as $scan) {
                $this->assertSame([], $scan['clearCandidates']);
                $row = array_column($scan['reviewCandidates'], null, 'variableID')[$variable];
                $this->assertTrue(StaleVariableCleanupHelper::IsProtected($row));
                $this->assertStringContainsString('MQTT', $row['reason']);
                $values = (new ReflectionMethod($owner, 'BuildLocalStaleVariableCandidateFormValues'))->invoke($owner, [$row], false);
                $this->assertSame('Fehlender MQTT-Status', $values[0]['protection']);
                $this->assertStringContainsString('erneut suchen', $values[0]['reason']);
                $this->assertSame('', $values[0]['action']);
            }
            $result = StaleVariableCleanupHelper::DeleteSelected($saved, [$variable], [
                'protectArchivedVariables' => false, 'protectReferencedVariables' => false
            ]);
            $this->assertSame([], $result['deleted']);
            $this->assertTrue(IPS_VariableExists($variable));
        }
        $cached = (new ReflectionMethod($bridge, 'ReadStaleVariableScan'))->invoke($bridge);
        $this->assertSame([], $cached['clearCandidates']);
        $this->assertEqualsCanonicalizing(array_values($variables), array_column($cached['reviewCandidates'], 'variableID'));
        $protected = StaleVariableCleanupHelper::Scan($options);
        $this->assertSame([], $protected['clearCandidates']);
        $first = array_key_first($owners);
        $owners[$first]->lastPayload = ['mode' => ['flag' => false]];
        $restored = StaleVariableCleanupHelper::Scan($options);
        $this->assertSame([], $restored['clearCandidates']);
        $this->assertSame([], $restored['errors']);
        $review = array_column($restored['reviewCandidates'], null, 'variableID');
        $this->assertSame('payload', $review[$variables[$first]]['sources']);
        $this->assertArrayNotHasKey('missingPayload', $review[$variables[$first]]);
        $this->assertTrue($review[end($variables)]['missingPayload']);
        $this->assertSame([], StaleVariableCleanupHelper::DeleteSelected($previous, [$variables[$first]])['deleted']);
        $owners[$first]->lastPayload = ['level' => 0];
        $this->assertSame([], StaleVariableCleanupHelper::DeleteSelected($protected, [$variables[$first]])['deleted']);
        $fresh = StaleVariableCleanupHelper::Scan($options);
        $this->assertSame([], $fresh['clearCandidates']);
        $this->assertTrue(array_column($fresh['reviewCandidates'], 'protected', 'variableID')[$variables[$first]]);
    }

    public function testMaintenanceRefreshesReferencesAndPreservesArchiveProtection(): void
    {
        $gateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $owner = $this->createConfiguredVariableMaintenanceInstance(self::DEVICE_MODULE_ID, 'lab', 'Sensor', $gateway);
        $device = IPS\InstanceManager::getInstanceInterface($owner);
        $device->lastPayload = ['battery' => 80];
        $variable = $this->createCustomProfileTestVariable($owner, 'obsolete', 'Old value');
        $archive = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        $reader = IPS\InstanceManager::getInstanceInterface($gateway);
        (new ReflectionMethod($reader, 'RegisterReference'))->invoke($reader, $variable);
        $candidate = function () use ($owner, $variable): array
        {
            $scan = \Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper::ScanInstance($owner);
            $this->assertSame([], $scan['errors']);
            return array_column($scan['reviewCandidates'], null, 'variableID')[$variable];
        };
        $row = $candidate();
        $this->assertSame([$gateway], $row['references']);
        $this->assertTrue($row['protected']);
        $this->assertFalse($row['archived']);

        (new ReflectionMethod($reader, 'UnregisterReference'))->invoke($reader, $variable);
        $this->assertSame([], $candidate()['references']);
        $this->assertTrue($candidate()['protected']);
        AC_SetLoggingStatus($archive, $variable, true);
        $row = $candidate();
        $this->assertTrue($row['archived']);
        $this->assertTrue($row['protected']);
        $this->assertTrue(IPS_VariableExists($variable));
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

    public function testInstanceRefreshUsesItsGatewayAndBaseTopicAndReportsNewVariables(): void
    {
        $gateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $otherGateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $bridgeID = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_ConnectInstance($bridgeID, $gateway);
        $bridge = $this->createBridgeTestDouble(true, $bridgeID);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->parentActive = true;

        $owned = $this->createConfiguredVariableMaintenanceInstance(self::DEVICE_MODULE_ID, 'zigbee2mqtt', 'Radar', $gateway);
        $otherBase = $this->createConfiguredVariableMaintenanceInstance(self::DEVICE_MODULE_ID, 'other_z2m', 'Radar', $gateway);
        $otherConnection = $this->createConfiguredVariableMaintenanceInstance(self::DEVICE_MODULE_ID, 'zigbee2mqtt', 'Radar', $otherGateway);
        $group = $this->createConfiguredVariableMaintenanceInstance(self::GROUP_MODULE_ID, 'zigbee2mqtt', 'Testgruppe', $gateway);
        $skipped = $this->createConfiguredVariableMaintenanceInstance(self::DEVICE_MODULE_ID, 'zigbee2mqtt', '', $gateway);
        $device = new class($owned) extends Zigbee2MQTTDevice {
            public function disableVariableForTest(string $ident): void
            {
                $this->WriteAttributeArray(self::ATTRIBUTE_DISABLED_VARIABLES, [$ident]);
            }

            protected function LoadDeviceInfo(): array
            {
                return [
                    'ieeeAddr' => '0x00124b0000000001',
                    'exposes'  => [
                        ['type' => 'numeric', 'property' => 'temperature', 'access' => 1, 'unit' => '°C'],
                        ['type' => 'enum', 'property' => 'new_radar_probe', 'access' => 3, 'values' => ['new_radar_mode']],
                        ['type' => 'numeric', 'property' => 'disabled_probe', 'access' => 1]
                    ]
                ];
            }
        };
        $device->Create();
        $device->SetConfiguration(json_encode(['MQTTBaseTopic' => 'zigbee2mqtt', 'MQTTTopic' => 'Radar']));
        $device->ApplyChanges();
        $device->disableVariableForTest('disabled_probe');
        $stub = new ReflectionProperty(IPS\InstanceManager::class, 'interfaces');
        $interfaces = $stub->getValue();
        $interfaces[$owned] = $device;
        $stub->setValue(null, $interfaces);

        $existing = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        IPS_SetParent($existing, $owned);
        IPS_SetIdent($existing, 'temperature');
        IPS_SetName($existing, 'Mein Temperaturwert');
        SetValue($existing, 23);

        $bridge->RequestAction('UpdateDeviceInstances', true);
        $bridge->RequestAction('UpdateDeviceInstances', true);
        $this->assertSame(false, $bridge->updatedFields['UpdateDeviceInstances']['enabled']);
        $bridge->RequestAction('ProcessInstanceRefresh', true);
        $bridge->RequestAction('ProcessInstanceRefresh', true);

        $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $report = $this->findFormField($form, 'InstanceRefreshReport')['values'];
        $this->assertTrue($this->findFormField($form, 'UpdateDeviceInstances')['enabled']);
        $additions = $this->findFormField($form, 'InstanceRefreshAdditions');
        $this->assertNotNull($additions);
        $this->assertTrue($additions['visible']);
        $this->assertFalse($additions['add']);
        $this->assertFalse($additions['delete']);
        $this->assertCount(1, $additions['values']);
        $newID = IPS_GetObjectIDByIdent('new_radar_probe', $owned);
        $this->assertSame([
            'device'     => IPS_GetLocation($owned) . ' (' . $owned . ')',
            'variable'   => IPS_GetName($newID),
            'ident'      => 'new_radar_probe',
            'variableID' => (string) $newID
        ], $additions['values'][0]);
        $this->assertTrue($bridge->updatedFields['InstanceRefreshAdditions']['visible']);
        $this->assertSame($additions['values'], json_decode($bridge->updatedFields['InstanceRefreshAdditions']['values'], true, flags: JSON_THROW_ON_ERROR));
        $translations = $this->findFormField($form, 'InstanceRefreshTranslations')['values'];
        $this->assertSame($translations, json_decode($bridge->updatedFields['InstanceRefreshTranslations']['values'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertContains('New Radar Probe', array_column($translations, 'key'));
        $this->assertContains('New Radar Mode', array_column($translations, 'key'));
        $this->assertSame([$additions['values'][0]['device']], array_unique(array_column($translations, 'device')));
        $this->assertTrue($bridge->updatedFields['ExportInstanceTranslations']['visible']);
        $export = base64_decode(explode(',', $bridge->UIExportInstanceTranslations(), 2)[1], true);
        $this->assertSame(['New Radar Mode' => '', 'New Radar Probe' => ''], json_decode($export, true, flags: JSON_THROW_ON_ERROR)['translations']['de']);
        $this->assertCount(1, $report);
        $skippedRows = array_values(array_filter($report, static fn (array $row): bool => str_ends_with($row['device'], '(' . $skipped . ')')));
        $this->assertCount(1, $skippedRows);
        $this->assertNotContains('Temperature', array_column($translations, 'key'));
        $this->assertIsInt(IPS_GetObjectIDByIdent('new_radar_probe', $owned));
        $this->assertFalse(@IPS_GetObjectIDByIdent('disabled_probe', $owned));
        $this->assertSame($existing, IPS_GetObjectIDByIdent('temperature', $owned));
        $this->assertSame('Mein Temperaturwert', IPS_GetName($existing));
        $this->assertSame(23, GetValue($existing));
        foreach ([$otherBase, $otherConnection, $group] as $foreign) {
            $this->assertFalse(@IPS_GetObjectIDByIdent('new_radar_probe', $foreign));
            $this->assertStringNotContainsString('(' . $foreign . ')', json_encode($report));
        }

        IPS_SetName($newID, 'Changed after refresh');
        $reopened = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($additions['values'], $this->findFormField($reopened, 'InstanceRefreshAdditions')['values']);

        $bridge->RequestAction('UpdateDeviceInstances', true);
        $this->assertFalse($bridge->updatedFields['InstanceRefreshAdditions']['visible']);
        $this->assertSame('[]', $bridge->updatedFields['InstanceRefreshAdditions']['values']);
        $this->assertFalse($bridge->updatedFields['ExportInstanceTranslations']['visible']);
        $this->assertSame('', $bridge->UIExportInstanceTranslations());
        $bridge->RequestAction('ProcessInstanceRefresh', true);
        $bridge->RequestAction('ProcessInstanceRefresh', true);
        $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($this->findFormField($form, 'InstanceRefreshAdditions')['visible']);
        $this->assertSame([], $this->findFormField($form, 'InstanceRefreshAdditions')['values']);
        $translations = $this->findFormField($form, 'InstanceRefreshTranslations')['values'];
        $this->assertContains('New Radar Mode', array_column($translations, 'key'));
    }

    public function testVariableNameScanRecognizesTranslatedDeviceFieldsAndNeutralCountdowns(): void
    {
        [$bridge, $device] = $this->createVariableNameScanFixture();
        $labels = [
            'battery_voltage'                      => ['Battery Voltage', 'Batteriespannung'],
            'double_click'                         => ['Double Click', 'Doppelklick'],
            'external_temperature_problem'         => ['External Temperature Problem', 'Fehler bei der externen Temperaturmessung'],
            'local_temperature_internal'           => ['Local Temperature Internal', 'Lokale Temperatur (intern)'],
            'long_press'                           => ['Long Press', 'Langer Tastendruck'],
            'manual_calibration_compensation'      => ['Manual Calibration Compensation', 'Manuelle Kalibrierung: Zeitausgleich aktiv'],
            'manual_calibration_compensation_time' => ['Manual Calibration Compensation Time', 'Manuelle Kalibrierung: Ausgleichszeit'],
            'single_switch_mode'                   => ['Single Switch Mode', 'Ein-Tasten-Modus'],
            'switch_off'                           => ['Switch Off', 'Ausschalten'],
            'switch_on'                            => ['Switch On', 'Einschalten']
        ];
        foreach (['l4', 'l5'] as $channel) {
            $name = 'Countdown ' . strtoupper($channel);
            $labels['countdown_' . $channel] = [$name, $name];
        }
        foreach ([0, 1, 2] as $index) {
            foreach (['Id' => 'ID', 'X' => 'X-Koordinate', 'Y' => 'Y-Koordinate', 'Zone' => 'Zone'] as $key => $field) {
                $labels['targets__' . $index . '__' . strtolower($key)] = [
                    'Targets ' . $index . ' ' . $key, 'Zieleintrag ' . ($index + 1) . ': ' . $field
                ];
            }
        }
        $original = [];
        $expected = [];
        foreach ($labels as $ident => [$source, $target]) {
            $id = $this->createCustomProfileTestVariable($device, $ident, $source);
            $original[$id] = $source;
            if ($source !== $target) {
                $expected[$ident] = $target;
            }
        }
        $bridge->RequestAction('ScanVariableNames', true);
        $this->assertSame([], json_decode($bridge->updatedFields['VariableNameMissing']['values'], true));
        $this->assertSame('', $bridge->UIExportVariableNameTranslations());
        $rows = json_decode($bridge->updatedFields['VariableNameExact']['values'], true);
        $this->assertCount(22, $rows);
        $this->assertEquals($expected, array_column($rows, 'target', 'ident'));
        foreach ($original as $id => $name) {
            $this->assertSame($name, IPS_GetName($id));
        }
    }

    public function testVariableNameScanUsesOnlyLocalDeviceChildrenAndExportsMissingKeys(): void
    {
        [$bridge, $device, $gateway] = $this->createVariableNameScanFixture();
        $other = $this->createConfiguredVariableMaintenanceInstance(self::DEVICE_MODULE_ID, 'other', 'Light', $gateway);
        $foreign = $this->createConfiguredVariableMaintenanceInstance(self::DEVICE_MODULE_ID, 'zigbee2mqtt', 'Light', IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID));
        $group = $this->createConfiguredVariableMaintenanceInstance(self::GROUP_MODULE_ID, 'zigbee2mqtt', 'Group', $gateway);
        foreach ([$foreign, $other, $group] as $id) {
            $this->createCustomProfileTestVariable($id, 'level_config__dim_to_warm', 'Level Config Dim To Warm');
        }
        $this->createCustomProfileTestVariable($device, 'level_config__dim_to_warm', 'Level Config Dim To Warm');
        $this->createCustomProfileTestVariable($device, 'native_zones__0__enabled', 'Native Zones 0 Enabled');
        $this->createCustomProfileTestVariable($device, 'color_mode', 'Color_mode');
        $this->createCustomProfileTestVariable($device, 'update__state', 'Update  State');
        $this->createCustomProfileTestVariable($device, 'temperature', 'My Temperature');
        $this->createCustomProfileTestVariable($device, 'humidity', 'Temperature');
        $this->createCustomProfileTestVariable($device, 'position', 'Position');
        $this->createCustomProfileTestVariable($device, 'elapsed', 'Zeit seit der letzten Meldung');
        $this->createCustomProfileTestVariable($device, 'unlisted_probe', 'Unlisted Probe');
        $this->createCustomProfileTestVariable($device, 'another_probe', 'Another Probe');
        $second = $this->createConfiguredVariableMaintenanceInstance(self::DEVICE_MODULE_ID, 'zigbee2mqtt', 'Second', $gateway);
        $this->createCustomProfileTestVariable($second, 'another_probe', 'Another Probe');
        $this->assertSame('', $bridge->UIExportVariableNameTranslations());
        $bridge->RequestAction('ScanVariableNames', true);
        $this->assertSame('', $bridge->lastTopic);
        $form = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $exact = $this->findFormField($form, 'VariableNameExact');
        $this->assertTrue($exact['visible']);
        $this->assertSame('CheckBox', $exact['columns'][0]['edit']['type']);
        $this->assertSame([false, false], array_column($exact['values'], 'selected'));
        $this->assertEqualsCanonicalizing(['Warmdimmen', 'Zoneneintrag 1: Aktiviert'], array_column($exact['values'], 'target'));
        $legacy = $this->findFormField($form, 'VariableNameLegacy')['values'];
        $this->assertEqualsCanonicalizing(['Farbmodus', 'Update: Status'], array_column($legacy, 'target'));
        $this->assertSame($exact['values'], json_decode($bridge->updatedFields['VariableNameExact']['values'], true));
        $missing = $this->findFormField($form, 'VariableNameMissing')['values'];
        $this->assertCount(3, $missing);
        $download = $bridge->UIExportVariableNameTranslations();
        $template = json_decode(base64_decode(explode(',', $download)[1]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['translations' => ['de' => ['Another Probe' => '', 'Unlisted Probe' => '']]], $template);
        $this->assertSame('', $bridge->UIExportInstanceTranslations());
        $bridge->setBaseTopicForTest('other');
        $this->assertSame('', $bridge->UIExportVariableNameTranslations());
    }

    public function testVariableMaintenanceSeparatesScansIntoCollapsedPanels(): void
    {
        [$bridge] = $this->createVariableNameScanFixture();
        $form = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $maintenance = $this->findFormField($form, 'VariableMaintenance');
        $panels = $maintenance['items'];
        $expected = [
            'StaleVariablesPanel' => ['StaleVariableStatus', 'StaleVariableInstanceSummary', 'StaleVariableOpenInstance'],
            'CustomProfilesPanel' => ['CustomProfileStatus', 'CustomProfileList', 'CustomProfileOpenVariable'],
            'VariableNamesPanel'  => ['ScanVariableNames', 'VariableNameStatus', 'VariableNameExact', 'VariableNameLegacy', 'VariableNameMissing', 'ExportVariableNameTranslations']
        ];
        $this->assertSame(array_keys($expected), array_column($panels, 'name'));
        $this->assertCount(3, $panels);
        $translations = json_decode(file_get_contents(__DIR__ . '/../Bridge/locale.json'), true, flags: JSON_THROW_ON_ERROR)['translations']['de'];
        foreach ($panels as $panel) {
            $this->assertSame('ExpansionPanel', $panel['type']);
            $this->assertFalse($panel['expanded']);
            $this->assertNotEmpty($translations[$panel['caption']]);
            foreach ($expected[$panel['name']] as $field) {
                $this->assertNotNull($this->findFormField($panel, $field), $field);
            }
        }
    }

    public function testVariableNameScanIsGroupedUnderVariableMaintenance(): void
    {
        [$bridge] = $this->createVariableNameScanFixture();
        $form = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $variables = $this->findFormField($form, 'VariableMaintenance');
        $maintenance = $this->findFormField($form, 'BridgeMaintenance');
        foreach ([
            'ScanVariableNames', 'VariableNameStatus', 'VariableNameApplyHint',
            'VariableNameExact', 'ReviewAllExactNames', 'VariableNameLegacy', 'ReviewAllLegacyNames',
            'ReviewVariableNames', 'VariableNameMissing', 'ExportVariableNameTranslations'
        ] as $field) {
            $this->assertNotNull($this->findFormField($variables, $field), $field);
            $this->assertNull($this->findFormField($maintenance, $field), $field);
        }
        foreach (['UpdateDeviceInstances', 'InstanceRefreshNames', 'InstanceRefreshTranslations', 'ExportInstanceTranslations'] as $field) {
            $this->assertNotNull($this->findFormField($maintenance, $field), $field);
            $this->assertNull($this->findFormField($variables, $field), $field);
        }
    }

    public function testVariableNameScanOffersApplyAllOnlyForItsOwnNonEmptyList(): void
    {
        [$bridge, $device] = $this->createVariableNameScanFixture();
        $exact = $this->createCustomProfileTestVariable($device, 'level_config__dim_to_warm', 'Warmdimmen');
        $legacy = $this->createCustomProfileTestVariable($device, 'color_mode', 'Color_mode');
        foreach ([[false, true], [true, true], [true, false], [false, false]] as [$hasExact, $hasLegacy]) {
            IPS_SetName($exact, $hasExact ? 'Level Config Dim To Warm' : 'Warmdimmen');
            IPS_SetName($legacy, $hasLegacy ? 'Color_mode' : 'Farbmodus');
            $bridge->RequestAction('ScanVariableNames', true);
            $form = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
            $items = $this->findFormField($form, 'VariableNamesPanel')['items'];
            $names = array_column($items, 'name');
            foreach (['Exact' => $hasExact, 'Legacy' => $hasLegacy] as $kind => $visible) {
                $list = 'VariableName' . $kind;
                $button = 'ReviewAll' . $kind . 'Names';
                $this->assertSame($button, $names[array_search($list, $names, true) + 1]);
                $field = $this->findFormField($form, $button);
                $this->assertSame('Apply all', $field['caption']);
                $this->assertSame($visible, $field['visible']);
                $this->assertSame($visible, $bridge->updatedFields[$button]['visible']);
                $script = implode("\n", $field['onClick']);
                $this->assertStringContainsString('$' . $list, $script);
                $this->assertStringNotContainsString($kind === 'Exact' ? '$VariableNameLegacy' : '$VariableNameExact', $script);
                $this->assertStringContainsString("'ReviewVariableNames'", $script);
                $this->assertStringNotContainsString('ConfirmVariableNames', $script);
            }
            $this->assertSame($hasExact || $hasLegacy, $bridge->updatedFields['ReviewVariableNames']['visible']);
            $this->assertSame($hasExact || $hasLegacy, $bridge->updatedFields['VariableNameApplyHint']['visible']);
        }
    }

    public function testVariableNameScanBindsSelectionToOneConfirmationAndProtectsStaleNames(): void
    {
        [$bridge, $device] = $this->createVariableNameScanFixture();
        $warm = $this->createCustomProfileTestVariable($device, 'level_config__dim_to_warm', 'Level Config Dim To Warm');
        $legacy = $this->createCustomProfileTestVariable($device, 'color_mode', 'Color_mode');
        $changed = $this->createCustomProfileTestVariable($device, 'update__latest_source', 'Update Latest Source');
        $blocked = $this->createCustomProfileTestVariable($device, 'duration_presets', 'Duration Presets');
        $ignored = $this->createCustomProfileTestVariable($device, 'elapsed', 'Elapsed');
        SetValue($warm, 'unchanged');
        $before = IPS_GetVariable($warm);
        $bridge->RequestAction('ScanVariableNames', true);
        $tokens = [];
        foreach (['VariableNameExact', 'VariableNameLegacy'] as $list) {
            foreach (json_decode($bridge->updatedFields[$list]['values'], true) as $row) {
                $tokens[(int) $row['variableID']] = $row['token'];
            }
        }
        $selection = json_encode([$tokens[$warm], $tokens[$legacy], $tokens[$changed], $tokens[$blocked]]);
        $bridge->RequestAction('ReviewVariableNames', $selection);
        $this->assertCount(4, json_decode($bridge->updatedFields['VariableNamePreview']['values'], true));
        $nonce = $bridge->updatedFields['VariableNameNonce']['value'];
        $bridge->RequestAction('ConfirmVariableNames', 'wrong');
        $this->assertSame('Level Config Dim To Warm', IPS_GetName($warm));
        $bridge->RequestAction('ReviewVariableNames', $selection);
        $bridge->RequestAction('ConfirmVariableNames', $nonce);
        $this->assertSame('Color_mode', IPS_GetName($legacy));
        $nonce = $bridge->updatedFields['VariableNameNonce']['value'];
        IPS_SetName($changed, 'Custom');
        $this->createCustomProfileTestVariable($device, 'occupied', 'Dauervorgaben');
        $bridge->RequestAction('ConfirmVariableNames', $nonce);
        $this->assertSame('Warmdimmen', IPS_GetName($warm));
        $this->assertSame('Farbmodus', IPS_GetName($legacy));
        $this->assertSame('Custom', IPS_GetName($changed));
        $this->assertSame('Duration Presets', IPS_GetName($blocked));
        $this->assertSame('Elapsed', IPS_GetName($ignored));
        $this->assertSame($before, IPS_GetVariable($warm));
        $this->assertSame('unchanged', GetValue($warm));
        $this->assertSame($warm, IPS_GetObjectIDByIdent('level_config__dim_to_warm', $device));
        $this->assertFalse($bridge->updatedFields['VariableNameLegacy']['visible']);
        IPS_SetName($warm, 'Level Config Dim To Warm');
        $bridge->RequestAction('ConfirmVariableNames', $nonce);
        $this->assertSame('Level Config Dim To Warm', IPS_GetName($warm));
        $bridge->RequestAction('ReviewVariableNames', $selection);
        $this->assertFalse($bridge->updatedFields['VariableNameWarning']['visible']);
    }

    public function testVariableNameScanRejectsForeignRowsReassignmentAndStaleReports(): void
    {
        [$bridge, $device] = $this->createVariableNameScanFixture();
        $id = $this->createCustomProfileTestVariable($device, 'level_config__dim_to_warm', 'Level Config Dim To Warm');
        $bridge->RequestAction('ScanVariableNames', true);
        $row = json_decode($bridge->updatedFields['VariableNameExact']['values'], true)[0];
        $selection = json_encode([$row['token']]);
        foreach (['[]', 'invalid', json_encode([['target' => 'Fake']]), json_encode([$row['token'], 'forged']), json_encode([$row['token'], $row['token']])] as $bad) {
            $bridge->RequestAction('ReviewVariableNames', $bad);
            $this->assertFalse($bridge->updatedFields['VariableNameWarning']['visible']);
        }
        $bridge->RequestAction('ReviewVariableNames', $selection);
        $nonce = $bridge->updatedFields['VariableNameNonce']['value'];
        $bridge->RequestAction('ScanVariableNames', true);
        $bridge->RequestAction('ConfirmVariableNames', $nonce);
        $this->assertSame('Level Config Dim To Warm', IPS_GetName($id));
        $bridge->RequestAction('ReviewVariableNames', $selection);
        $this->assertFalse($bridge->updatedFields['VariableNameWarning']['visible']);
        $next = json_decode($bridge->updatedFields['VariableNameExact']['values'], true)[0];
        $bridge->RequestAction('ReviewVariableNames', json_encode([$next['token']]));
        $nonce = $bridge->updatedFields['VariableNameNonce']['value'];
        IPS_SetProperty($device, 'MQTTTopic', 'OtherLight');
        IPS_ApplyChanges($device);
        $bridge->RequestAction('ConfirmVariableNames', $nonce);
        $this->assertSame('Level Config Dim To Warm', IPS_GetName($id));
        $bridge->setBaseTopicForTest('empty');
        $bridge->RequestAction('ScanVariableNames', true);
        foreach (['VariableNameExact', 'VariableNameLegacy', 'VariableNameMissing', 'ExportVariableNameTranslations', 'ReviewVariableNames', 'ReviewAllExactNames'] as $name) {
            $this->assertFalse($bridge->updatedFields[$name]['visible']);
        }
    }

    public function testVariableNameScanAllowsCapitalizationChangesWithoutCollidingWithItself(): void
    {
        [$bridge, $device] = $this->createVariableNameScanFixture();
        $id = $this->createCustomProfileTestVariable($device, 'cli', 'Cli');
        $bridge->RequestAction('ScanVariableNames', true);
        $rows = json_decode($bridge->updatedFields['VariableNameExact']['values'], true);
        $this->assertSame('CLI', $rows[0]['target']);
        $bridge->RequestAction('ReviewVariableNames', json_encode([$rows[0]['token']]));
        $bridge->RequestAction('ConfirmVariableNames', $bridge->updatedFields['VariableNameNonce']['value']);
        $this->assertSame('CLI', IPS_GetName($id));
    }

    public function testVariableNameScanLargeSelectionKeepsOriginalRefreshAndRemovesAppliedSuggestions(): void
    {
        [$bridge, $device] = $this->createVariableNameScanFixture();
        $ids = [];
        for ($i = 1; $i <= 160; $i++) {
            $ids[$i] = $this->createCustomProfileTestVariable($device, 'software_zone_' . $i . '_count', 'Software Zone ' . $i . ' Count');
        }
        $bridge->writeDiagnosticAttribute('InstanceRefresh', [
            'total' => 1, 'pending' => [], 'results' => [[
                'device'       => 'Lamp', 'status' => 'ok',
                'translations' => [['type' => 'value', 'value' => 'Unknown Mode']],
                'names'        => [['id' => $ids[1], 'source' => 'Software Zone 1 Count', 'ident' => 'software_zone_1_count', 'target' => 'Softwarezone 1: Zielanzahl', 'token' => 'previous']]
            ]]
        ]);
        $export = $bridge->UIExportInstanceTranslations();
        $bridge->RequestAction('ScanVariableNames', true);
        $rows = json_decode($bridge->updatedFields['VariableNameExact']['values'], true);
        $this->assertCount(160, $rows);
        $this->assertSame('', $bridge->UIExportVariableNameTranslations());
        $bridge->RequestAction('ReviewVariableNames', json_encode(array_column($rows, 'token')));
        $this->assertSame('Software Zone 1 Count', IPS_GetName($ids[1]));
        $bridge->RequestAction('ConfirmVariableNames', $bridge->updatedFields['VariableNameNonce']['value']);
        foreach ($ids as $number => $id) {
            $this->assertSame('Softwarezone ' . $number . ': Zielanzahl', IPS_GetName($id));
        }
        $this->assertFalse($bridge->updatedFields['VariableNameExact']['visible']);
        $this->assertFalse($bridge->updatedFields['InstanceRefreshNames']['visible']);
        $this->assertSame($export, $bridge->UIExportInstanceTranslations());
    }

    public function testInstanceRefreshTranslatesOnlyConfirmedExistingDefaultNames(): void
    {
        $gateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $bridgeID = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_ConnectInstance($bridgeID, $gateway);
        $bridge = $this->createBridgeTestDouble(true, $bridgeID);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->parentActive = true;
        $owned = $this->createConfiguredVariableMaintenanceInstance(self::DEVICE_MODULE_ID, 'zigbee2mqtt', 'Light', $gateway);
        $device = new class($owned) extends Zigbee2MQTTDevice {
            protected function LoadDeviceInfo(): array
            {
                return ['model' => 'TestLight', 'exposes' => [
                    ['type' => 'composite', 'name' => 'level_config', 'property' => 'level_config', 'access' => 7, 'features' => [
                        ['type' => 'binary', 'name' => 'dim_to_warm', 'property' => 'dim_to_warm', 'access' => 7, 'value_on' => true, 'value_off' => false]
                    ]],
                    ['type' => 'numeric', 'property' => 'temperature', 'access' => 1, 'unit' => '°C']
                ]];
            }
        };
        $device->Create();
        $device->SetConfiguration(json_encode(['MQTTBaseTopic' => 'zigbee2mqtt', 'MQTTTopic' => 'Light']));
        $device->ApplyChanges();
        $stub = new ReflectionProperty(IPS\InstanceManager::class, 'interfaces');
        $interfaces = $stub->getValue();
        $interfaces[$owned] = $device;
        $stub->setValue(null, $interfaces);

        $refresh = static function () use ($bridge): array
        {
            $bridge->RequestAction('UpdateDeviceInstances', true);
            $bridge->RequestAction('ProcessInstanceRefresh', true);
            return json_decode($bridge->updatedFields['InstanceRefreshNames']['values'], true, flags: JSON_THROW_ON_ERROR);
        };
        $this->assertSame([], $refresh());
        $id = IPS_GetObjectIDByIdent('level_config__dim_to_warm', $owned);
        $custom = IPS_GetObjectIDByIdent('temperature', $owned);
        $this->assertSame('Warmdimmen', IPS_GetName($id));
        $old = 'Level Config Dim To Warm';
        IPS_SetName($id, $old);
        IPS_SetName($custom, 'Room Temperature');
        SetValue($id, true);
        $before = IPS_GetVariable($id);
        $rows = $refresh();
        $this->assertCount(1, $rows);
        $this->assertSame($old, IPS_GetName($id));
        $this->assertSame($old, $rows[0]['source']);
        $this->assertSame('Warmdimmen', $rows[0]['target']);
        $this->assertSame((string) $id, $rows[0]['variableID']);
        $this->assertSame('', $bridge->UIExportInstanceTranslations());
        $form = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($rows, $this->findFormField($form, 'InstanceRefreshNames')['values']);
        $review = static function (string $token) use ($bridge): string
        {
            $bridge->RequestAction('ReviewInstanceName', $token);
            return $bridge->updatedFields['InstanceNameNonce']['value'];
        };
        $row = $rows[0]['token'];
        $bridge->RequestAction('ConfirmInstanceName', $row);
        $this->assertSame($old, IPS_GetName($id));
        $nonce = $review($row);
        $this->assertTrue($bridge->updatedFields['InstanceNameWarning']['visible']);
        $this->assertStringContainsString('Warmdimmen', $bridge->updatedFields['InstanceNameWarningText']['caption']);
        $this->assertSame($old, IPS_GetName($id));
        IPS_SetName($id, 'My lamp');
        $bridge->RequestAction('ConfirmInstanceName', $nonce);
        $this->assertSame('My lamp', IPS_GetName($id));
        IPS_SetName($id, $old);
        $bridge->RequestAction('ConfirmInstanceName', $nonce);
        $this->assertSame($old, IPS_GetName($id));
        $nonce = $review($row);
        IPS_SetName($custom, 'Warmdimmen');
        $bridge->RequestAction('ConfirmInstanceName', $nonce);
        $this->assertSame($old, IPS_GetName($id));
        IPS_SetName($custom, 'Room Temperature');
        $nonce = $review($row);
        $bridge->setBaseTopicForTest('other');
        $bridge->RequestAction('ConfirmInstanceName', $nonce);
        $this->assertSame($old, IPS_GetName($id));
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $nonce = $review($row);
        $next = $refresh();
        $bridge->RequestAction('ConfirmInstanceName', $nonce);
        $this->assertSame($old, IPS_GetName($id));
        $this->assertNotSame($row, $next[0]['token']);
        $stale = $review($next[0]['token']);
        $nonce = $review($next[0]['token']);
        $bridge->RequestAction('ConfirmInstanceName', $stale);
        $this->assertSame($old, IPS_GetName($id));
        $bridge->RequestAction('ConfirmInstanceName', $nonce);
        $this->assertSame('Warmdimmen', IPS_GetName($id));
        $this->assertSame('Room Temperature', IPS_GetName($custom));
        $reopened = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($this->findFormField($reopened, 'InstanceRefreshNames')['visible']);
        $this->assertSame($id, IPS_GetObjectIDByIdent('level_config__dim_to_warm', $owned));
        $this->assertSame($before, IPS_GetVariable($id));
        $this->assertTrue(GetValue($id));
        $this->assertFalse($bridge->updatedFields['InstanceRefreshNames']['visible']);
        $this->assertSame([], $refresh());
    }

    public function testInstanceRefreshSeparatesAllNewVariablesFromErrorsAndReadsLegacyResults(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $results = [
            ['device' => 'First (10001)', 'status' => 'ok', 'variables' => [
                ['name' => 'Legacy', 'ident' => 'mode'],
                ['name' => 'Temperature', 'ident' => 'temperature', 'id' => 10002]
            ]],
            ['device' => 'Second (10003)', 'status' => 'error', 'variables' => [
                ['name' => 'Temperature', 'ident' => 'temperature', 'id' => 10004]
            ]]
        ];
        $bridge->writeDiagnosticAttribute('InstanceRefresh', [
            'total' => 4, 'results' => $results, 'interrupted' => true, 'pending' => []
        ]);
        $form = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $rows = $this->findFormField($form, 'InstanceRefreshAdditions')['values'];
        $this->assertSame(['First (10001)', 'First (10001)', 'Second (10003)'], array_column($rows, 'device'));
        $this->assertSame(['Legacy', 'Temperature', 'Temperature'], array_column($rows, 'variable'));
        $this->assertSame(['mode', 'temperature', 'temperature'], array_column($rows, 'ident'));
        $this->assertSame(['', '10002', '10004'], array_column($rows, 'variableID'));
        $this->assertCount(1, $this->findFormField($form, 'InstanceRefreshReport')['values']);

        $bridge->writeDiagnosticAttribute('InstanceRefresh', ['total' => 1, 'results' => [$results[0]], 'pending' => []]);
        $form = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($this->findFormField($form, 'InstanceRefreshAdditions')['visible']);
        $this->assertFalse($this->findFormField($form, 'InstanceRefreshReport')['visible']);
    }

    public function testInstanceRefreshTranslationDownloadIsAUniqueLocaleTemplateWithoutDeviceData(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $this->assertSame('', $bridge->UIExportInstanceTranslations());
        $report = ['total' => 2, 'pending' => [], 'results' => [
            ['device' => 'First (10001)', 'status' => 'ok', 'translations' => [
                ['type' => 'label', 'value' => 'Z / "Éco"'],
                ['type' => 'value', 'value' => 'Alpha']
            ]],
            ['device' => 'Second (10002)', 'status' => 'ok', 'translations' => [
                ['type' => 'label', 'value' => 'Alpha']
            ]]
        ]];
        $bridge->writeDiagnosticAttribute('InstanceRefresh', $report);
        $form = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $list = $this->findFormField($form, 'InstanceRefreshTranslations');
        $this->assertTrue($list['visible']);
        $this->assertSame(['First (10001)', 'First (10001)', 'Second (10002)'], array_column($list['values'], 'device'));
        $this->assertSame(['Z / "Éco"', 'Alpha', 'Alpha'], array_column($list['values'], 'key'));
        $this->assertNotSame($list['values'][1]['kind'], $list['values'][2]['kind']);
        $download = $this->findFormField($form, 'ExportInstanceTranslations');
        $this->assertTrue($download['visible']);
        $this->assertStringEndsWith('.json', $download['download']);
        $this->assertStringContainsString('Z2M_UIExportInstanceTranslations($id)', $download['onClick']);
        $data = $bridge->UIExportInstanceTranslations();
        $this->assertStringStartsWith('data:application/json;base64,', $data);
        $json = base64_decode(explode(',', $data, 2)[1], true);
        $this->assertSame(['translations' => ['de' => ['Alpha' => '', 'Z / "Éco"' => '']]], json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame($data, $bridge->UIExportInstanceTranslations());
        $report['language'] = 'fr';
        $bridge->writeDiagnosticAttribute('InstanceRefresh', $report);
        $json = base64_decode(explode(',', $bridge->UIExportInstanceTranslations(), 2)[1], true);
        $this->assertSame(['fr'], array_keys(json_decode($json, true, flags: JSON_THROW_ON_ERROR)['translations']));
        $bridge->writeDiagnosticAttribute('InstanceRefresh', ['total' => 0, 'pending' => [], 'results' => []]);
        $form = json_decode($bridge->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($this->findFormField($form, 'ExportInstanceTranslations')['visible']);
        $this->assertFalse($this->findFormField($form, 'InstanceRefreshTranslations')['visible']);
        $this->assertSame('', $bridge->UIExportInstanceTranslations());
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
        $this->assertSame('ota-device', json_decode($bridge->GetConfiguratorSnapshot(), true)['devices']['list'][0]['friendly_name']);
        $bridge->setBaseTopicForTest('different-network');
        $this->assertSame('[]', $bridge->GetConfiguratorSnapshot());
    }

    public function testInvalidInventoryLeavesDiagnosticsSubscriptionsAndTimestampsUntouched(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $this->createConfiguredOTACapableDevice($bridge);
        $source = $bridge->readDiagnosticAttribute('NetworkDeviceSource');
        $source['received'] = 100;
        $attributes = [
            'NetworkDeviceSource'          => $source,
            'DiagnosticUnsupportedDevices' => [['friendly_name' => 'Unsupported']],
            'DiagnosticInterviewDevices'   => [['friendly_name' => 'Interview']],
            'OTAMonitoredVariables'        => [IPS_CreateVariable(VARIABLETYPE_STRING)]
        ];
        foreach ($attributes as $name => $value) {
            $bridge->writeDiagnosticAttribute($name, $value);
        }
        $before = $bridge->GetConfiguratorSnapshot();
        $bridge->ReceiveData(json_encode([
            'Topic'   => 'zigbee2mqtt/bridge/devices',
            'Payload' => bin2hex('[{"friendly_name":"Other","ieee_address":"0xbb"},{}]')
        ], JSON_THROW_ON_ERROR));
        $this->assertSame($before, $bridge->GetConfiguratorSnapshot());
        foreach ($attributes as $name => $value) {
            $this->assertSame($value, $bridge->readDiagnosticAttribute($name));
        }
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
        $this->assertSame(12, json_decode($bridge->GetConfiguratorSnapshot(), true)['groups']['list'][0]['id']);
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

    #[\PHPUnit\Framework\Attributes\DataProviderExternal(Mqtt5Gateways::class, 'clients')]
    public function testMqtt5OTAStartReportsOnlyItsOwnBrokerOutcome(string $fixture, string $clientModule): void
    {
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/' . $fixture, '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $gatewayID = IPS_CreateInstance($clientModule);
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

    public function testClearBindsUsesTargetAndBindingTimeout(): void
    {
        foreach (['remote/left', '0x00158d0000000012'] as $target) {
            $bridge = $this->createBridgeTestDouble([
                'status' => 'ok',
                'data'   => ['target' => $target, 'ieee_list' => ['0xffffffffffffffff']]
            ]);

            $this->assertTrue($bridge->ClearBinds($target));
            $this->assertSame('/bridge/request/device/binds/clear', $bridge->lastTopic);
            $this->assertSame(['target' => $target], $bridge->lastPayload);
            $this->assertSame(15000, $bridge->lastTimeout);
        }
    }

    public function testClearBindsReturnsFalseAndReportsZigbee2MQTTError(): void
    {
        $error = "Failed to clear bindings (Status 'NOT_SUPPORTED')";
        $bridge = $this->createBridgeTestDouble([
            'status' => 'error',
            'data'   => [],
            'error'  => $error
        ]);
        $notice = '';
        set_error_handler(static function (int $severity, string $message) use (&$notice): bool
        {
            $notice = $message;
            return true;
        }, E_USER_NOTICE);

        try {
            $this->assertFalse($bridge->ClearBinds('remote/left'));
        } finally {
            restore_error_handler();
        }

        $this->assertSame($error, $notice);
    }

    public function testClearBindsReturnsFalseWhenRequestTimesOut(): void
    {
        $bridge = $this->createBridgeTestDouble(false);

        $this->assertFalse($bridge->ClearBinds('remote/left'));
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

    #[\PHPUnit\Framework\Attributes\DataProviderExternal(Mqtt5Gateways::class, 'clients')]
    public function testMqtt5BrokerDiagnosticsReadsOnlyTheConnectedGateway(string $fixture, string $clientModule): void
    {
        $id = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        $bridge = $this->createBridgeTestDouble(true, $id);
        $form = json_decode($bridge->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($this->findFormField($form, 'Mqtt5GatewayDiagnostics')['visible']);
        $this->assertFalse($this->findFormField($form, 'MQTTPublishExpiry')['visible']);

        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/' . $fixture, '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $gateway = IPS_CreateInstance($clientModule);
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

    public function testGroupTransitionRejectsInvalidValuesBeforePublish(): void
    {
        $bridge = $this->createBridgeTestDouble(['status' => 'ok']);
        foreach (['-1', 'true', '[]', '"-2"', '"abc"', '1e999'] as $value) {
            $this->assertFalse(@$bridge->SetGroupOptions('lights', '{"retain":true,"transition":' . $value . '}'));
            $this->assertSame('', $bridge->lastTopic);
        }
        foreach (['0', '0.5', '1e-1', 'null'] as $value) {
            $this->assertTrue($bridge->SetGroupOptions('lights', '{"transition":' . $value . '}'));
            $this->assertSame(json_decode($value), $bridge->lastPayload['options']['transition']);
        }
    }

    public function testSetGroupOptionsRejectsInvalidJson(): void
    {
        $bridge = $this->createBridgeTestDouble(true);

        $this->assertFalse(@$bridge->SetGroupOptions('lights', 'not json'));
        $this->assertSame('', $bridge->lastTopic);
    }

    public function testAmbiguousFriendlyNamesCannotBeAssignedOrUsedForScenesButCanBeRepaired(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        foreach (['Room/request', 'Room/request/request', 'Room/set/Lamp', 'Room/get'] as $name) {
            $this->assertFalse(@$bridge->CreateGroup($name));
            $this->assertFalse(@$bridge->RenameGroup('Lights', $name));
            $this->assertFalse(@$bridge->RenameDevice('Lamp', $name));
            $this->assertFalse(@$bridge->RecallScene('/' . $name . '/', 1));
            $this->assertFalse(@$bridge->StoreScene($name, 2, 'Evening'));
            $this->assertSame('', $bridge->lastTopic);
        }

        $this->assertTrue($bridge->RenameDevice('Room/request', 'Room/request/Lamp'));
        $this->assertSame('/bridge/request/device/rename', $bridge->lastTopic);
        $this->assertSame(['from' => 'Room/request', 'to' => 'Room/request/Lamp'], $bridge->lastPayload);
        $this->assertTrue($bridge->RenameGroup('Room/request', 'Room/Request'));
        $this->assertSame('/bridge/request/group/rename', $bridge->lastTopic);
        $this->assertTrue($bridge->CreateGroup('request'));
        $this->assertTrue($bridge->RecallScene('Room/request/Lamp', 1));
        $this->assertSame('/Room/request/Lamp/set', $bridge->lastTopic);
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

    public function testDeviceUpdateSceneTransitionIsOnlySentWhenDefiningTheScene(): void
    {
        $bridge = $this->createBridgeTestDouble(true);
        foreach (['Desk', 'Lights'] as $name) {
            foreach ([0, 0.5, 3] as $seconds) {
                $scene = ['ID' => 3, 'state' => 'ON', 'brightness' => 128, 'transition' => $seconds];
                $this->assertTrue($bridge->AddScene($name, json_encode($scene)));
                $this->assertSame(['scene_add' => $scene], $bridge->lastPayload);
                $this->assertTrue($bridge->RecallScene($name, 3));
                $this->assertSame('/' . $name . '/set', $bridge->lastTopic);
                $this->assertSame(['scene_recall' => 3], $bridge->lastPayload);
            }
        }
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

    private function createVariableNameScanFixture(): array
    {
        $gateway = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $bridgeID = IPS_CreateInstance(self::BRIDGE_MODULE_ID);
        IPS_ConnectInstance($bridgeID, $gateway);
        $bridge = $this->createBridgeTestDouble(true, $bridgeID);
        $bridge->setBaseTopicForTest('zigbee2mqtt');
        $bridge->parentActive = false;
        $device = $this->createConfiguredVariableMaintenanceInstance(self::DEVICE_MODULE_ID, 'zigbee2mqtt', 'Light', $gateway);
        return [$bridge, $device, $gateway];
    }

    private function createBridgeTestDouble(array|bool $result, int $instanceID = 900001): Zigbee2MQTTBridge
    {
        $bridge = new class($instanceID, $result) extends Zigbee2MQTTBridge {
            public bool $parentActive = false;
            public ?int $watchdogTime = null;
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
            public array $logMessages = [];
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

            public function readWatchdogTimerInterval(): int
            {
                return $this->GetTimerInterval('BridgeWatchdog');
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

            public function reportInfo(array $payload, bool $retained = false): void
            {
                $this->ReceiveData(json_encode([
                    'Topic'   => $this->MQTTBaseTopic() . '/bridge/info',
                    'Payload' => json_encode($payload),
                    'Retain'  => $retained
                ]));
            }

            protected function LogMessage(string $Message, int $Type): bool
            {
                $this->logMessages[] = ['message' => $Message, 'type' => $Type];
                return true;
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
                if (\in_array($Ident, ['permit_join', 'permit_join_end', 'permit_join_remaining', 'permit_join_target', 'extension_is_current', 'extension_loaded', 'extension_version', 'zigbee_herdsman', 'version', 'commit', 'state'], true)) {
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
                return $this->watchdogTime ?? time();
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

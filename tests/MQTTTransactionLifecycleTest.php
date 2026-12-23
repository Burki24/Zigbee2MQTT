<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/fixtures/Mqtt5Gateways.php';

use PHPUnit\Framework\TestCase;

/** Prueft den persistenten ID-Zaehler in allen MQTT-verwendenden Modultypen. */
class MQTTTransactionLifecycleTest extends TestCase
{
    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        parent::setUp();
    }

    #[\PHPUnit\Framework\Attributes\DataProviderExternal(Mqtt5Gateways::class, 'clients')]
    public function testAmbiguousFriendlyNamesBlockUnconfirmedCommandsOnBothModuleTypes(string $fixture, string $clientModule): void
    {
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/' . $fixture, '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $gateway = IPS_CreateInstance($clientModule);
        $transport = IPS\InstanceManager::getInstanceInterface($gateway);
        foreach (['{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}', '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}'] as $module) {
            $id = IPS_CreateInstance($module);
            IPS_SetProperty($id, 'MQTTBaseTopic', 'home/request');
            IPS_SetProperty($id, 'MQTTTopic', 'Room/request');
            IPS_ApplyChanges($id);
            IPS_ConnectInstance($id, $gateway);
            $instance = IPS\InstanceManager::getInstanceInterface($id);
            (new ReflectionMethod($instance, 'WriteAttributeArray'))->invoke($instance, 'Exposes', [['property' => 'state', 'access' => 5]]);
            $transport->publications = [];
            $this->assertFalse(@$instance->SendSetCommand(['state' => 'ON']));
            $this->assertFalse(@$instance->SendGetCommand());
            $this->assertFalse(@$instance->ReadValue('state'));
            $this->assertFalse(@$instance->Command('set/state', '{"state":"ON"}'));
            $this->assertFalse(@$instance->CommandExt('Room/request/get', '{}'));
            $this->assertFalse(@$instance->CommandExt('/Room/request/set/state', '{"state":"ON"}'));
            $this->assertFalse(@$instance->CommandExt('Room/set/Lamp/get', '{}'));
            $this->assertFalse(@$instance->CommandExt('SymconExtension/request/set', '{}'));
            $this->assertFalse(@$instance->CommandExt('bridge/request/group/add', '{"friendly_name":"Other/request"}'));
            $this->assertFalse(@$instance->CommandExt('bridge/request/device/rename', '{"from":"Lamp","to":"Other/request"}'));
            if ($instance instanceof Zigbee2MQTTDevice) {
                $this->assertSame('invalid', @$instance->RequestSet(['transaction' => 'user'])['status']);
                $this->assertSame('unavailable', @$instance->RequestGet(['state' => ''])['status']);
                $this->assertFalse(@$instance->Command('request/set', '{"state":"ON"}'));
                $this->assertSame(['home/request/Room/request/request/get'], array_column($transport->publications, 'Topic'));
                $this->assertSame(['transaction'], array_keys(json_decode(hex2bin($transport->publications[0]['Payload']), true)));
                $transport->publications = [];
            }
            $this->assertSame([], $transport->publications);
            $this->assertSame('Room/request', IPS_GetProperty($id, 'MQTTTopic'));
            $this->assertTrue($instance->CommandExt('bridge/request/health_check', '{}'));
            $this->assertTrue($instance->CommandExt('SymconExtension/request/getDeviceInfo/Room/request', '{}'));
            $this->assertTrue($instance->CommandExt('SymconExtension/lists/request/getGroups', '{}'));
            $this->assertTrue($instance->CommandExt('Room/request/Lamp/get', '{}'));
            $this->assertSame([
                'home/request/bridge/request/health_check',
                'home/request/SymconExtension/request/getDeviceInfo/Room/request',
                'home/request/SymconExtension/lists/request/getGroups',
                'home/request/Room/request/Lamp/get'
            ], array_column($transport->publications, 'Topic'));

            IPS_SetProperty($id, 'MQTTTopic', 'Room/Request');
            IPS_ApplyChanges($id);
            $transport->publications = [];
            $this->assertTrue($instance->SendGetCommand());
            $this->assertTrue($instance->SendSetCommand(['state' => 'OFF']));
            $this->assertSame(['home/request/Room/Request/get', 'home/request/Room/Request/set'], array_column($transport->publications, 'Topic'));
        }
    }

    public function testLegacyRequestSuffixRequiresOnlineStableBridgeOnMatchingConnectionAndBase(): void
    {
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $gateway = IPS_CreateInstance('{7B0A22DD-3D1D-4812-A178-64F11B37A17D}');
        IPS_ApplyChanges($gateway);
        $transport = IPS\InstanceManager::getInstanceInterface($gateway);
        $create = static function (string $module, string $topic = '') use ($gateway): int
        {
            $id = IPS_CreateInstance($module);
            IPS_SetProperty($id, 'MQTTBaseTopic', 'home');
            if ($topic !== '') {
                IPS_SetProperty($id, 'MQTTTopic', $topic);
            }
            IPS_ApplyChanges($id);
            IPS_ConnectInstance($id, $gateway);
            return $id;
        };
        $bridgeID = $create('{00160D82-9E2F-D1BD-6D0B-952F945332C5}');
        $bridge = IPS\InstanceManager::getInstanceInterface($bridgeID);
        $device = IPS\InstanceManager::getInstanceInterface($create('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}', 'Room/request'));
        $group = IPS\InstanceManager::getInstanceInterface($create('{11BF3773-E940-469B-9DD7-FB9ACD7199A2}', 'Lights/request'));
        $report = static function (string $suffix, array $data) use ($bridge): void
        {
            $bridge->ReceiveData(json_encode(['Topic' => 'home/bridge/' . $suffix, 'Payload' => bin2hex(json_encode($data))]));
        };
        $report('state', ['state' => 'online']);
        $report('info', ['version' => '2.14.4']);
        $transport->publications = [];
        $this->assertTrue($device->SendSetCommand(['state' => 'ON']));
        $this->assertSame('sent', $device->RequestGet(['state' => ''])['status']);
        $this->assertSame('sent', $device->RequestSet(['transaction' => 'value'])['status']);
        $this->assertTrue($device->CommandExt('Room/request/get', '{"state":""}'));
        $this->assertTrue($group->ReadValue('state'));
        $this->assertTrue($bridge->RecallScene('Lights/request', 3));
        $this->assertSame([
            'home/Room/request/set', 'home/Room/request/get', 'home/Room/request/set',
            'home/Room/request/get', 'home/Lights/request/get', 'home/Lights/request/set'
        ], array_column($transport->publications, 'Topic'));
        $this->assertSame(['transaction' => 'value'], json_decode(hex2bin($transport->publications[2]['Payload']), true));
        $transport->publications = [];
        $this->assertFalse(@$bridge->RecallScene('Lights/get/request', 3));
        $this->assertFalse(@$bridge->CreateGroup('New/request'));
        $this->assertFalse($bridge->UsesLegacyCommandTopics($gateway + 1, 'home'));
        $this->assertFalse($bridge->UsesLegacyCommandTopics($gateway, 'other'));
        $report('info', ['version' => '2.15.0']);
        $this->assertFalse(@$device->CommandExt('Room/request/get', '{}'));
        $this->assertSame('invalid', $device->RequestSet(['transaction' => 'value'])['status']);
        $report('info', ['version' => '2.14.4']);
        $this->assertTrue($bridge->UsesLegacyCommandTopics($gateway, 'home'));
        $report('state', ['state' => 'offline']);
        $report('state', ['state' => 'online']);
        $this->assertFalse(@$device->ReadValue('state'));
        $report('info', ['version' => '2.14.4']);
        $bridge->MessageSink(time(), $bridgeID, FM_DISCONNECT, []);
        $this->assertFalse(@$device->ReadValue('state'));
        foreach (['2.14.4-dev', '2.15.0', '2.15.0-rc.1', 'unknown', ''] as $version) {
            $report('info', ['version' => '2.14.4']);
            $report('info', ['version' => $version]);
            $this->assertFalse(@$device->SendSetCommand(['state' => 'OFF']));
            $this->assertFalse(@$group->ReadValue('state'));
            $this->assertFalse(@$bridge->RecallScene('Lights/request', 3));
        }
        $this->assertSame([], $transport->publications);
    }

    public function testEveryMqttModuleRegistersCounterAndRetainsItAcrossApplyChanges(): void
    {
        foreach ([
            '{00160D82-9E2F-D1BD-6D0B-952F945332C5}',
            '{D30BADA8-F261-4D9F-89A9-2E9961AF021F}',
            '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}',
            '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}',
        ] as $moduleID) {
            $id = IPS_CreateInstance($moduleID);
            $instance = IPS\InstanceManager::getInstanceInterface($id);
            $wide = PHP_INT_SIZE === 4;
            $counter = $wide ? 'TransactionIdHighWaterMarkDecimal' : 'TransactionIdHighWaterMark';
            $read = new ReflectionMethod($instance, $wide ? 'ReadAttributeString' : 'ReadAttributeInteger');
            $write = new ReflectionMethod($instance, $wide ? 'WriteAttributeString' : 'WriteAttributeInteger');
            $allocate = new ReflectionMethod($instance, 'AddTransaction');
            $this->assertSame($wide ? '' : 0, $read->invoke($instance, $counter), $moduleID);
            $write->invoke($instance, $counter, $wide ? '2000000000000000' : 2000000000000000);
            $payload = [];
            $first = $allocate->invokeArgs($instance, [&$payload, '/bridge/request/options', microtime(true) - 1]);
            $this->assertSame($wide ? '2000000000000001' : 2000000000000001, $first, $moduleID);

            IPS_ApplyChanges($id);
            $this->assertSame($first, $read->invoke($instance, $counter), $moduleID);
            $next = $allocate->invokeArgs($instance, [&$payload, '/bridge/request/options']);
            $this->assertSame($wide ? '2000000000000002' : 2000000000000002, $next, $moduleID);
            $this->assertSame($next, $payload['transaction'], $moduleID);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProviderExternal(Mqtt5Gateways::class, 'clients')]
    public function testMqtt5BridgePublishSettingsAreInheritedByDevicesAndGroupsOnTheSameInstallation(string $fixture, string $clientModule): void
    {
        $bridgeModule = '{00160D82-9E2F-D1BD-6D0B-952F945332C5}';
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/' . $fixture, '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $gateway = IPS_CreateInstance($clientModule);
        $foreignGateway = IPS_CreateInstance($clientModule);
        $create = static function (string $module, int $parent, string $base, string $topic = ''): int
        {
            $id = IPS_CreateInstance($module);
            IPS_SetProperty($id, 'MQTTBaseTopic', $base);
            if ($topic !== '') {
                IPS_SetProperty($id, 'MQTTTopic', $topic);
            }
            IPS_ApplyChanges($id);
            IPS_ConnectInstance($id, $parent);
            return $id;
        };
        $bridgeID = $create($bridgeModule, $gateway, 'test-z2m');
        $foreignBridgeID = $create($bridgeModule, $foreignGateway, 'test-z2m');
        $bridge = IPS\InstanceManager::getInstanceInterface($bridgeID);
        $device = IPS\InstanceManager::getInstanceInterface($create('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}', $gateway, 'test-z2m', 'fixture-device'));
        $group = IPS\InstanceManager::getInstanceInterface($create('{11BF3773-E940-469B-9DD7-FB9ACD7199A2}', $gateway, 'test-z2m', 'fixture-group'));
        $otherDevice = IPS\InstanceManager::getInstanceInterface($create('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}', $gateway, 'unassigned', 'fixture-device'));
        $transport = IPS\InstanceManager::getInstanceInterface($gateway);
        $this->assertSame(0, IPS_GetProperty($bridgeID, 'MQTTPublishQoS'));
        $this->assertSame(0, IPS_GetProperty($bridgeID, 'MQTTPublishExpiry'));
        $this->assertTrue($device->SendSetCommand(['state' => 'ON']));
        $this->assertSame(0, $transport->publications[array_key_last($transport->publications)]['QualityOfService']);
        $this->assertArrayNotHasKey('Properties', $transport->publications[array_key_last($transport->publications)]);

        foreach ([[$foreignBridgeID, $foreignGateway, 2, 60], [$bridgeID, $gateway, 1, 15]] as [$id, $parent, $qos, $expiry]) {
            // ApplyChanges fragt die Bridge-Optionen ab. Die Antwort kommt über das jeweilige Gateway.
            $client = IPS\InstanceManager::getInstanceInterface($parent);
            $client->onTrackedPublish = static function (string $reference, array $request) use ($id): void
            {
                IPS\InstanceManager::getInstanceInterface($id)->ReceiveData(json_encode([
                    'Topic'   => 'test-z2m/bridge/response/options',
                    'Payload' => bin2hex(json_encode(['transaction' => $request['transaction'], 'status' => 'ok', 'data' => []]))
                ]));
            };
            IPS_SetProperty($id, 'MQTTPublishQoS', $qos);
            IPS_SetProperty($id, 'MQTTPublishExpiry', $expiry);
            IPS_ApplyChanges($id);
            $client->onTrackedPublish = null;
        }
        $transport->publications = [];
        $this->assertTrue($bridge->CommandExt('bridge/request/health_check', '{}'));
        $this->assertTrue($device->SendSetCommand(['state' => 'ON']));
        $this->assertTrue($group->SendSetCommand(['state' => 'ON']));
        $this->assertTrue($otherDevice->SendSetCommand(['state' => 'ON']));
        $this->assertSame([1, 1, 1, 0], array_column($transport->publications, 'QualityOfService'));
        $this->assertSame([
            'test-z2m/bridge/request/health_check',
            'test-z2m/fixture-device/set',
            'test-z2m/fixture-group/set',
            'unassigned/fixture-device/set'
        ], array_column($transport->publications, 'Topic'));
        $this->assertSame([false, false, false, false], array_column($transport->publications, 'Retain'));
        foreach (array_slice($transport->publications, 0, 3) as $publication) {
            $this->assertSame(['MessageExpiryInterval' => 15], $publication['Properties']);
        }
        $this->assertSame('{"state":"ON"}', hex2bin($transport->publications[1]['Payload']));
        $this->assertArrayNotHasKey('Properties', $transport->publications[3]);
        $foreignDeviceID = $create('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}', $foreignGateway, 'test-z2m', 'fixture-device');
        $foreignTransport = IPS\InstanceManager::getInstanceInterface($foreignGateway);
        $configuration = IPS_GetConfiguration($foreignDeviceID);
        IPS_ApplyChanges($foreignDeviceID);
        IPS_ApplyChanges($foreignDeviceID);
        $this->assertSame($foreignGateway, IPS_GetInstance($foreignDeviceID)['ConnectionID']);
        $this->assertSame($configuration, IPS_GetConfiguration($foreignDeviceID));
        $foreignTransport->publications = [];
        $this->assertTrue(IPS\InstanceManager::getInstanceInterface($foreignDeviceID)->SendSetCommand(['state' => 'ON']));
        $this->assertSame([2], array_column($foreignTransport->publications, 'QualityOfService'));
        $this->assertSame(['MessageExpiryInterval' => 60], $foreignTransport->publications[0]['Properties']);
        $this->assertCount(4, $transport->publications);
        $transport->publications = [];
        $transport->failPublish = true;
        $this->assertFalse($bridge->HealthCheck());
        $this->assertSame([], $transport->publications);
        $this->assertSame([], (new ReflectionMethod($bridge, 'ReadTransactionData'))->invoke($bridge));
    }

    #[\PHPUnit\Framework\Attributes\DataProviderExternal(Mqtt5Gateways::class, 'clients')]
    public function testMqtt5WaitUsesOnlyTheConfirmationForThisPublication(string $fixture, string $clientModule): void
    {
        $library = '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}';
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/' . $fixture, $library);
        $gatewayID = IPS_CreateInstance($clientModule);
        $bridgeID = IPS_CreateInstance('{00160D82-9E2F-D1BD-6D0B-952F945332C5}');
        IPS_SetProperty($bridgeID, 'MQTTBaseTopic', 'ack-test');
        IPS_SetProperty($bridgeID, 'MQTTPublishQoS', 1);
        IPS_ApplyChanges($bridgeID);
        IPS_ConnectInstance($bridgeID, $gatewayID);
        $bridge = IPS\InstanceManager::getInstanceInterface($bridgeID);
        $gateway = IPS\InstanceManager::getInstanceInterface($gatewayID);
        $send = new ReflectionMethod($bridge, 'SendData');
        $receive = new ReflectionMethod($bridge, 'UpdateTransaction');
        $transactions = [];
        $denied = null;
        $messages = [];

        $gateway->onTrackedPublish = static function (string $reference, array $payload) use ($gateway, &$transactions): void
        {
            $transactions[] = $payload['transaction'];
            $id = count($transactions);
            $gateway->confirmations[$reference] = ['PacketId' => $id, 'ReasonCode' => $id === 1 ? 0 : 0x87];
        };
        $gateway->onConfirmationRead = static function () use ($bridge, $send, $receive, &$transactions, &$denied): void
        {
            $denied = $send->invoke($bridge, '/bridge/request/health_check', [], 250);
            $receive->invoke($bridge, ['transaction' => $transactions[0], 'status' => 'ok', 'data' => ['healthy' => true]]);
        };
        set_error_handler(static function (int $severity, string $message) use (&$messages): bool
        {
            $messages[] = $message;
            return true;
        }, E_USER_NOTICE | E_USER_WARNING);
        try {
            $this->assertTrue($bridge->HealthCheck());
            $this->assertFalse($denied);
            $this->assertCount(2, array_unique($transactions));
            $this->assertCount(1, $messages);
            $this->assertStringContainsString('0x87', $messages[0]);
            $this->assertSame([], (new ReflectionMethod($bridge, 'ReadTransactionData'))->invoke($bridge));

            $gateway->onTrackedPublish = static function (string $reference) use ($gateway): void
            {
                $gateway->confirmations[$reference] = ['PacketId' => 3, 'ReasonCode' => 0];
            };
            $this->assertFalse($send->invoke($bridge, '/bridge/request/health_check', [], 100));
            $this->assertStringContainsString('0x00', $messages[1]);
            $this->assertStringContainsString('Zigbee2MQTT', $messages[1]);
        } finally {
            restore_error_handler();
        }
    }
}

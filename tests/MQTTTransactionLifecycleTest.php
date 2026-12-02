<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';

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
            $read = new ReflectionMethod($instance, 'ReadAttributeInteger');
            $write = new ReflectionMethod($instance, 'WriteAttributeInteger');
            $allocate = new ReflectionMethod($instance, 'AddTransaction');
            $this->assertSame(0, $read->invoke($instance, 'TransactionIdHighWaterMark'), $moduleID);
            $write->invoke($instance, 'TransactionIdHighWaterMark', 2000000000000000);
            $payload = [];
            $first = $allocate->invokeArgs($instance, [&$payload, '/bridge/request/options', microtime(true) - 1]);
            $this->assertSame(2000000000000001, $first, $moduleID);

            IPS_ApplyChanges($id);
            $this->assertSame($first, $read->invoke($instance, 'TransactionIdHighWaterMark'), $moduleID);
            $next = $allocate->invokeArgs($instance, [&$payload, '/bridge/request/options']);
            $this->assertSame($first + 1, $next, $moduleID);
            $this->assertSame($next, $payload['transaction'], $moduleID);
        }
    }

    public function testMqtt5BridgePublishSettingsAreInheritedByDevicesAndGroupsOnTheSameInstallation(): void
    {
        $bridgeModule = '{00160D82-9E2F-D1BD-6D0B-952F945332C5}';
        $clientModule = '{7B0A22DD-3D1D-4812-A178-64F11B37A17D}';
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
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

        IPS_SetProperty($foreignBridgeID, 'MQTTPublishQoS', 2);
        IPS_SetProperty($foreignBridgeID, 'MQTTPublishExpiry', 60);
        IPS_ApplyChanges($foreignBridgeID);
        IPS_SetProperty($bridgeID, 'MQTTPublishQoS', 1);
        IPS_SetProperty($bridgeID, 'MQTTPublishExpiry', 15);
        IPS_ApplyChanges($bridgeID);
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
        $transport->publications = [];
        $transport->failPublish = true;
        $this->assertFalse($bridge->HealthCheck());
        $this->assertSame([], $transport->publications);
        $this->assertSame([], (new ReflectionMethod($bridge, 'ReadTransactionData'))->invoke($bridge));
    }
}

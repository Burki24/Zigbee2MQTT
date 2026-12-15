<?php

declare(strict_types=1);

require_once __DIR__ . '/DumpInclude.php';

/** Verfügbarkeit wird nur bei einer neuen Zuordnung aus der passenden Bridge übernommen. */
final class AvailabilityTest extends DumpInclude
{
    public function testBridgeFiltersAvailabilityAndKeepsNormalDeviceTrafficOut(): void
    {
        [$gateway, $bridge, $publish] = $this->network('my.home');
        $filter = '~' . $bridge->GetReceiveDataFilter() . '~';
        foreach (['my.home/floor/room/a/availability', 'my.home/bridge/devices'] as $topic) {
            $this->assertMatchesRegularExpression($filter, json_encode(['Topic' => $topic], JSON_UNESCAPED_SLASHES));
        }
        foreach (['myXhome/floor/room/a/availability', 'my.home/floor/room/a', 'my.home/x/availability/extra'] as $topic) {
            $this->assertDoesNotMatchRegularExpression($filter, json_encode(['Topic' => $topic], JSON_UNESCAPED_SLASHES));
        }
        $publish('floor/room/a/availability', 'online');
        $publish('bridge/devices', [
            ['friendly_name' => 'floor/room/a', 'ieee_address' => '0xABC'],
            ['friendly_name' => 'floor/room/a', 'ieee_address' => '0xdef']
        ]);
        $this->assertSame('', $bridge->GetCachedAvailability($gateway, 'my.home', 'floor/room/a', '0xabc'));
        $publish('bridge/devices', [
            ['friendly_name' => 'floor/room/a', 'ieee_address' => '0xABC'],
            ['friendly_name' => 'floor/room/b', 'ieee_address' => '0xabc']
        ]);
        $publish('floor/room/a/availability', 'online');
        $this->assertSame('', $bridge->GetCachedAvailability($gateway, 'my.home', 'floor/room/a', '0xabc'));
        $publish('floor/room/b/availability', 'online');
        $this->assertSame('', $bridge->GetCachedAvailability($gateway, 'my.home', 'floor/room/b', '0xabc'));
    }

    public function testConnectionAfterApplyReadsCachedStateAndPreservesSubsequentLiveMessages(): void
    {
        [$gateway, , $publish] = $this->network('home');
        $publish('floor/room/a/availability', 'online');
        $device = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        IPS_SetProperty($device, 'MQTTBaseTopic', 'home');
        IPS_SetProperty($device, 'MQTTTopic', 'floor/room/a');
        IPS_SetProperty($device, 'IEEE', '0xabc');
        IPS_ApplyChanges($device);
        $this->assertFalse(@IPS_GetObjectIDByIdent('device_status', $device));
        IPS_ConnectInstance($device, $gateway);
        $target = IPS\InstanceManager::getInstanceInterface($device);
        (new ReflectionMethod($target, 'WriteAttributeArray'))->invoke($target, 'Exposes', [['property' => 'temperature', 'access' => 1]]);
        $target->MessageSink(time(), $device, FM_CONNECT, []);
        $id = IPS_GetObjectIDByIdent('device_status', $device);
        $this->assertTrue(GetValue($id));
        $target->ReceiveData(json_encode(['Topic' => 'home/floor/room/a/availability', 'Payload' => bin2hex('offline')]));
        $target->MessageSink(time(), $device, FM_CONNECT, []);
        $this->assertFalse(GetValue($id));
    }

    public function testAssociationChangesReuseTheVariableAndRespectLiveUpdates(): void
    {
        [$gateway, $bridge, $publish] = $this->network('home');
        $publish('floor/room/a/availability', ['state' => 'online']);
        $publish('room/b/availability', 'offline');
        $this->assertSame('online', $bridge->GetCachedAvailability($gateway, 'home', 'floor/room/a', '0xabc'));
        $device = $this->device($gateway);
        $id = IPS_GetObjectIDByIdent('device_status', $device);
        $this->assertTrue(GetValue($id));
        $target = IPS\InstanceManager::getInstanceInterface($device);
        $target->BUFFER_MQTT_SUSPENDED = false;
        $live = static fn (string $state) => $target->ReceiveData(json_encode([
            'Topic' => 'home/floor/room/a/availability', 'Payload' => bin2hex($state)
        ]));
        $live('offline');
        IPS_ApplyChanges($device);
        $this->assertFalse(GetValue($id), 'Repeated ApplyChanges must not replay the older online value.');
        $live('online');
        IPS_SetProperty($device, 'IEEE', '0xdef');
        IPS_SetProperty($device, 'MQTTTopic', 'room/b');
        IPS_ApplyChanges($device);
        $this->assertFalse(GetValue($id));
        [, , $other] = $this->network('elsewhere', $gateway);
        $other('room/b/availability', 'online');
        IPS_SetProperty($device, 'MQTTBaseTopic', 'elsewhere');
        IPS_ApplyChanges($device);
        $this->assertTrue(GetValue($id));
        [$second, , $secondPublish] = $this->network('elsewhere');
        $secondPublish('room/b/availability', 'offline');
        IPS_DisconnectInstance($device);
        IPS_ConnectInstance($device, $second);
        IPS_ApplyChanges($device);
        $this->assertSame($id, IPS_GetObjectIDByIdent('device_status', $device));
        $this->assertFalse(GetValue($id));
    }

    public function testUnknownOrReusedTopicsCannotCopyAnotherDevicesState(): void
    {
        [$gateway, $bridge, $publish] = $this->network('home');
        $device = $this->device($gateway);
        $this->assertFalse(@IPS_GetObjectIDByIdent('device_status', $device));
        $publish('floor/room/a/availability', 'online');
        $other = $this->device($gateway, '0xFF');
        $this->assertFalse(@IPS_GetObjectIDByIdent('device_status', $other));
        IPS_SetProperty($other, 'IEEE', '0xABC');
        IPS_ApplyChanges($other);
        $this->assertTrue(GetValue(IPS_GetObjectIDByIdent('device_status', $other)));
        $this->assertSame('', $bridge->GetCachedAvailability($gateway + 1, 'home', 'floor/room/a', '0xabc'));
        $this->assertSame('', $bridge->GetCachedAvailability($gateway, 'remote', 'floor/room/a', '0xabc'));
        $publish('bridge/devices', [['friendly_name' => 'floor/room/a', 'ieee_address' => '0xff']]);
        $this->assertSame('', $bridge->GetCachedAvailability($gateway, 'home', 'floor/room/a', '0xff'));
        $this->assertSame('', $bridge->GetCachedAvailability($gateway, 'home', 'floor/room/a', '0xabc'));
        $publish('floor/room/a/availability', 'offline');
        $this->assertSame('offline', $bridge->GetCachedAvailability($gateway, 'home', 'floor/room/a', '0xff'));
        $publish('floor/room/a/availability', '');
        $this->assertSame('', $bridge->GetCachedAvailability($gateway, 'home', 'floor/room/a', '0xff'));
    }

    public function testInvalidExpiredAndDisconnectedDataCannotBeReplayed(): void
    {
        [$gateway, $bridge, $publish] = $this->network('home');
        $read = static fn () => $bridge->GetCachedAvailability($gateway, 'home', 'floor/room/a', '0xabc');
        foreach (['bad', ['state' => 'unknown'], ''] as $invalid) {
            $publish('floor/room/a/availability', 'online');
            $publish('floor/room/a/availability', $invalid);
            $this->assertSame('', $read());
        }
        $publish('floor/room/a/availability', 'online', ['MessageExpiryInterval' => 0]);
        $this->assertSame('', $read());
        $publish('floor/room/a/availability', 'online');
        $publish('floor/room/a', ['state' => 'OFF']);
        $this->assertSame('online', $read());
        $publish('bridge/state', ['state' => 'offline']);
        $this->assertSame('', $read());
        $publish('floor/room/a/availability', 'online');
        $bridge->MessageSink(time(), IPS_GetInstanceListByModuleID('{00160D82-9E2F-D1BD-6D0B-952F945332C5}')[0], FM_DISCONNECT, []);
        $this->assertSame('', $read());
    }

    public function testDeletedAndDisabledStatusVariablesRemainUntouched(): void
    {
        [$gateway, , $publish] = $this->network('home');
        $publish('floor/room/a/availability', 'online');
        $publish('room/b/availability', 'offline');
        foreach ([true, false] as $delete) {
            $device = $this->device($gateway);
            $id = IPS_GetObjectIDByIdent('device_status', $device);
            if ($delete) {
                IPS_DeleteVariable($id);
            } else {
                IPS_SetDisabled($id, true);
            }
            IPS_SetProperty($device, 'IEEE', '0xdef');
            IPS_SetProperty($device, 'MQTTTopic', 'room/b');
            IPS_ApplyChanges($device);
            if ($delete) {
                $this->assertFalse(@IPS_GetObjectIDByIdent('device_status', $device));
            } else {
                $this->assertTrue(GetValue($id));
            }
        }
    }
    private function network(string $base, int $gateway = 0): array
    {
        if ($gateway === 0) {
            if (!IPS_ModuleExists('{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}')) {
                IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqttClient', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
            }
            $gateway = IPS_CreateInstance('{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}');
            IPS_ApplyChanges($gateway);
        }
        $id = IPS_CreateInstance('{00160D82-9E2F-D1BD-6D0B-952F945332C5}');
        IPS_SetProperty($id, 'MQTTBaseTopic', $base);
        IPS_ApplyChanges($id);
        IPS_ConnectInstance($id, $gateway);
        $bridge = IPS\InstanceManager::getInstanceInterface($id);
        $publish = static function (string $suffix, mixed $payload, array $properties = []) use ($base, $bridge): void
        {
            $bridge->ReceiveData(json_encode([
                'Topic'      => $base . '/' . $suffix,
                'Payload'    => bin2hex(\is_string($payload) ? $payload : json_encode($payload)),
                'Properties' => $properties
            ], JSON_UNESCAPED_SLASHES));
        };
        $publish('bridge/devices', [
            ['friendly_name' => 'floor/room/a', 'ieee_address' => '0xABC'],
            ['friendly_name' => 'room/b', 'ieee_address' => '0xdef']
        ]);
        return [$gateway, $bridge, $publish];
    }

    private function device(int $gateway, string $address = '0xabc'): int
    {
        $device = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        IPS_SetProperty($device, 'MQTTBaseTopic', 'home');
        IPS_SetProperty($device, 'MQTTTopic', 'floor/room/a');
        IPS_SetProperty($device, 'IEEE', $address);
        IPS_ConnectInstance($device, $gateway);
        IPS_ApplyChanges($device);
        return $device;
    }
}

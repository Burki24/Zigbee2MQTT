<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs/autoload.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Wechsel der MQTT-Verbindung, der Zigbee2MQTT-Version und des Gerätebestands. */
#[Group('mqtt-reconnect')]
final class MQTTReconnectTest extends TestCase
{
    private const BRIDGE = '{00160D82-9E2F-D1BD-6D0B-952F945332C5}';
    private const DEVICE = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const GROUP = '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}';
    private const CLIENT = '{7B0A22DD-3D1D-4812-A178-64F11B37A17D}';
    private const A = '0x00000000000000aa';
    private const B = '0x00000000000000bb';
    private const DEV = '2.14.4-dev';
    private const STABLE = '2.14.4';
    private const GET = 'home/Desk/request/get';
    private const SET = 'home/Desk/request/set';
    private const SWITCH = ['name' => 'state', 'property' => 'state', 'type' => 'binary', 'value_on' => 'ON', 'value_off' => 'OFF', 'access' => 7];

    private int $gateway;
    private int $bridgeID;
    private int $deviceID;
    private DiscoveryMqtt5Client $client;
    private Zigbee2MQTTBridge $bridge;
    private Zigbee2MQTTDevice $device;

    protected function setUp(): void
    {
        parent::setUp();
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $this->gateway = $this->gateway();
        $this->client = IPS\InstanceManager::getInstanceInterface($this->gateway);
        $this->bridgeID = $this->instance(self::BRIDGE, ['MQTTPublishQoS' => 1]);
        $this->bridge = IPS\InstanceManager::getInstanceInterface($this->bridgeID);
        $this->bridge->MessageSink(time(), $this->bridgeID, FM_CONNECT, []);
        $this->deviceID = $this->instance(self::DEVICE, ['MQTTTopic' => 'Desk', 'IEEE' => self::A]);
        $this->device = IPS\InstanceManager::getInstanceInterface($this->deviceID);
        $this->receive($this->device, 'home/Desk', ['exposes' => [self::SWITCH], 'state' => 'OFF']);
        $this->client->publications = [];
    }

    public static function versions(): iterable
    {
        yield 'legacy' => ['1.42.0', true];
        yield 'stable' => [self::STABLE, true];
        yield 'stable tag' => ['v2.14.4', true];
        yield 'development' => [self::DEV, false];
        yield 'release candidate' => ['2.15.0-rc.1', false];
        yield 'above known threshold' => ['2.14.5', false];
        yield 'incomplete' => ['2.14', false];
        yield 'trailing newline' => ["2.14.4\n", false];
        yield 'unknown' => ['unknown', false];
        yield 'no version' => [null, false];
    }

    #[DataProvider('versions')]
    public function testOnlyKnownStableVersionsEnableLegacySuffixCommands(?string $version, bool $allowed): void
    {
        $this->online(self::STABLE);
        $this->assertTrue($this->legacy());
        $this->report('info', $version === null ? ['mqtt' => ['version' => 5]] : ['version' => $version]);
        $this->assertSame($allowed, $this->legacy());
        $this->assertSame($allowed, @$this->device->CommandExt('Room/request/set', '{"state":"ON"}'));
        $this->assertSame($allowed ? ['home/Room/request/set'] : [], $this->topics());
    }

    public function testBrokerProtocolDoesNotDetermineTheCommandParser(): void
    {
        $this->online(self::STABLE);
        $this->assertSame(5, $this->bridge->GetReportedMQTTProtocol());
        $this->assertTrue($this->legacy());
        $this->report('info', ['version' => self::DEV, 'mqtt' => ['version' => 4]]);
        $this->assertSame(4, $this->bridge->GetReportedMQTTProtocol());
        $this->assertFalse($this->legacy());
        $this->assertSame([], $this->topics());
    }

    public static function sessionChanges(): iterable
    {
        yield 'Zigbee2MQTT offline and online' => ['restart'];
        yield 'MQTT parent offline and active' => ['parent'];
        yield 'bridge detached and reattached' => ['bridge'];
        yield 'device detached and reattached' => ['device'];
    }

    #[DataProvider('sessionChanges')]
    public function testNewSessionNeedsANewProbeEvenWithTheSameVersionAndGateway(string $change): void
    {
        $this->warm();
        $this->interrupt($change);
        $this->online(self::DEV);
        $this->assertSame([], $this->topics(), 'Ein Wiederanlauf darf keine Aktion wiederholen.');
        $this->assertSame('ok', $this->device->RequestSet(['state' => 'TOGGLE'], 500)['status']);
        $this->assertSame([self::GET, self::SET], $this->topics());
        $this->assertSame(['transaction'], array_keys($this->payload(0)));
        $this->assertSame('TOGGLE', $this->payload(1)['state']);
    }

    #[DataProvider('sessionChanges')]
    public function testSessionChangeDuringProbeCannotReleaseTheWrite(string $change): void
    {
        $this->online(self::DEV);
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($change): void
        {
            if (array_keys($request) === ['transaction']) {
                $this->interrupt($change);
                $this->online(self::DEV);
                $this->reply('get', $request['transaction']);
            }
        };
        $this->assertSame('unavailable', (@$this->device->RequestSet(['state' => 'TOGGLE'], 100))['status']);
        $this->assertSame([self::GET], $this->topics());
    }

    public function testRestartDuringPublishedWriteCannotConfirmOrRepeatIt(): void
    {
        $this->warm();
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $this->interrupt('restart');
            $this->online(self::DEV);
            $this->reply('set', $request['transaction']);
        };
        $this->assertSame('unconfirmed', (@$this->device->RequestSet(['state' => 'TOGGLE'], 100))['status']);
        $this->assertSame([self::SET], $this->topics());
    }

    public function testNewVersionWithSameParserRequiresOneFreshProbe(): void
    {
        $this->warm();
        $this->report('info', ['version' => '2.15.0']);
        $this->assertSame('ok', $this->device->RequestSet(['state' => 'OFF'], 500)['status']);
        $this->report('info', ['version' => '2.15.0']);
        $this->assertSame('ok', $this->device->RequestGet(['state' => ''], 500)['status']);
        $this->assertSame([self::GET, self::SET, self::GET], $this->topics());
        $this->assertSame(['transaction'], array_keys($this->payload(0)));
        $this->assertArrayHasKey('state', $this->payload(2));
    }

    public function testReportsDuringParentOutageCannotAuthorizeTheNextSession(): void
    {
        $this->online(self::STABLE);
        $this->parentStatus(IS_INACTIVE);
        $this->online(self::STABLE);
        $this->parentStatus(IS_ACTIVE);
        $this->assertFalse($this->legacy());
        $this->online(self::STABLE);
        $this->assertTrue($this->legacy());
    }

    public function testParentStatusAloneInvalidatesTheDeviceProbe(): void
    {
        $this->device->MessageSink(time(), $this->deviceID, FM_CONNECT, []);
        $this->warm();
        $this->device->MessageSink(time(), $this->gateway, IM_CHANGESTATUS, [IS_INACTIVE]);
        $this->device->MessageSink(time(), $this->gateway, IM_CHANGESTATUS, [IS_ACTIVE]);
        $this->assertSame([], $this->topics());
        $this->assertSame('ok', $this->device->RequestSet(['state' => 'OFF'], 500)['status']);
        $this->assertSame([self::GET, self::SET], $this->topics());
    }

    public function testRetainedOfflineRevokesLegacyPermissionUntilFreshReportsArrive(): void
    {
        $this->online(self::STABLE);
        $this->report('state', ['state' => 'offline'], true);
        $this->assertFalse($this->legacy());
        $this->report('state', ['state' => 'online'], true);
        $this->assertFalse($this->legacy());
        $this->online(self::STABLE);
        $this->assertTrue($this->legacy());
    }

    public function testRetainedOnlineCannotUndoAnExplicitOfflineReport(): void
    {
        $this->warm();
        $this->interrupt('restart');
        $this->report('state', ['state' => 'online'], true);
        $this->report('info', ['version' => self::STABLE]);
        $this->assertFalse($this->legacy());
        $this->assertSame('unavailable', $this->device->RequestSet(['state' => 'TOGGLE'], 100)['status']);
        $this->assertSame([], $this->topics());
    }

    public function testReconnectingDuringProbeMustNotForwardTheActionToAnotherGateway(): void
    {
        $this->online(self::DEV);
        $other = $this->gateway();
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($other): void
        {
            $this->reply('get', $request['transaction']);
            $this->reconnect($this->deviceID, $other);
        };
        $result = @$this->device->RequestSet(['state' => 'TOGGLE'], 100);
        $this->assertSame('unavailable', $result['status']);
        $this->assertSame([self::GET], $this->topics());
        $this->assertSame([], IPS\InstanceManager::getInstanceInterface($other)->publications);
    }

    public function testRepeatedLiveInfoAndUnrelatedNetworkEventsKeepTheWorkingProbe(): void
    {
        $this->warm();
        $this->report('info', ['version' => self::DEV, 'permit_join' => false, 'mqtt' => ['version' => 5]]);
        $this->receive($this->bridge, 'other/bridge/state', ['state' => 'offline']);
        $this->receive($this->bridge, 'other/bridge/info', ['version' => self::STABLE]);
        $this->bridge->MessageSink(time(), $this->gateway(), IM_CHANGESTATUS, [IS_INACTIVE]);
        $this->assertSame('ok', $this->device->RequestSet(['state' => 'OFF'], 500)['status']);
        $this->assertSame([self::SET], $this->topics());
    }

    public function testUpgradeDiscardsANegativeProbeBeforeTheNextAutomation(): void
    {
        $this->online(self::STABLE);
        // Auf einer älteren Installation bleibt die leere Probe unbeantwortet.
        $this->assertSame('sent', (@$this->device->RequestGet(['state' => ''], 500))['status']);
        $topics = $this->topics();
        $this->assertContains($topics, [['home/Desk/get'], [self::GET, 'home/Desk/get']]);
        $this->assertSame(['state' => ''], $this->payload(array_key_last($topics)));
        $this->client->publications = [];
        $this->report('state', ['state' => 'offline']);
        $this->online(self::DEV);
        $this->respond();
        $result = $this->device->RequestSet(['state' => 'ON'], 500);
        $this->assertSame([self::GET, self::SET], $this->topics());
        $this->assertSame('ok', $result['status']);
    }

    public function testVersionChangeWithoutOfflineMessageCannotSendToTheLegacySibling(): void
    {
        $this->warm();
        $this->report('info', ['version' => self::STABLE]);
        $this->report('devices', [
            ['friendly_name' => 'Desk', 'ieee_address' => self::A, 'type' => 'Router'],
            ['friendly_name' => 'Desk/request', 'ieee_address' => self::B, 'type' => 'Router']
        ]);
        $this->client->onTrackedPublish = null;
        $result = @$this->device->RequestSet(['state' => 'TOGGLE'], 50);
        $this->assertSame(['home/Desk/set'], $this->topics());
        $this->assertSame(['state' => 'TOGGLE'], $this->payload(0));
        $this->assertSame('sent', $result['status']);
    }

    public function testDowngradeDuringProbeCannotAuthorizeThePendingWrite(): void
    {
        $this->online(self::DEV);
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            if (array_keys($request) === ['transaction']) {
                $this->report('state', ['state' => 'offline']);
                $this->online(self::STABLE);
                $this->reply('get', $request['transaction']);
            }
        };
        $result = @$this->device->RequestSet(['state' => 'TOGGLE'], 50);
        $this->assertSame([self::GET], $this->topics());
        $this->assertSame('unavailable', $result['status']);
    }

    public function testInactiveGatewayBlocksConfirmedRequestsWithoutReplayingOnRecovery(): void
    {
        $this->warm();
        $this->parentStatus(IS_INACTIVE);
        $this->assertSame('unavailable', $this->device->RequestSet(['state' => 'TOGGLE'], 500)['status']);
        $this->parentStatus(IS_ACTIVE);
        $this->online(self::DEV);
        $this->assertSame([], $this->topics());
    }

    public function testChangingGatewayDuringAWriteCannotConfirmItFromTheNewInstallation(): void
    {
        $this->warm();
        $other = $this->gateway();
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($other): void
        {
            $this->reconnect($this->deviceID, $other);
            $this->reply('set', $request['transaction']);
        };
        $result = @$this->device->RequestSet(['state' => 'TOGGLE'], 100);
        $this->assertSame([self::SET], $this->topics());
        $this->assertSame([], IPS\InstanceManager::getInstanceInterface($other)->publications);
        $this->assertSame('unconfirmed', $result['status']);
    }

    public static function cacheValues(): iterable
    {
        yield 'expired' => ['expired'];
        yield 'broken JSON' => ['invalid'];
        yield 'invalid expiration' => ['badExpiry'];
        yield 'lost buffer' => ['empty'];
        yield 'other gateway' => ['gateway'];
        yield 'other base' => ['base'];
        yield 'other device' => ['device'];
    }

    #[DataProvider('cacheValues')]
    public function testExpiredOrUnrelatedSupportIsNeverReused(string $change): void
    {
        $this->warm();
        $read = new ReflectionMethod($this->device, 'GetBuffer');
        $entry = json_decode($read->invoke($this->device, 'DeviceTransactionSupport'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($entry['supported']);
        $entry['expires'] = time() + 60;
        if ($change === 'expired') {
            $entry['expires'] = time() - 1;
        } elseif ($change === 'badExpiry') {
            $entry['expires'] = 'never';
        } elseif (isset($entry['scope'][$change])) {
            $entry['scope'][$change] = $change === 'gateway' ? $this->gateway() : 'elsewhere';
        }
        $buffer = match ($change) {
            'invalid' => '{',
            'empty'   => '',
            default   => json_encode($entry, JSON_THROW_ON_ERROR)
        };
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'DeviceTransactionSupport', $buffer);
        $this->assertSame('ok', $this->device->RequestSet(['state' => 'OFF'], 500)['status']);
        $this->assertSame([self::GET, self::SET], $this->topics());
        $this->assertSame(['transaction'], array_keys($this->payload(0)));
    }

    public function testOfflineBridgeCannotReceiveAConfirmedWriteFromThePreviousSession(): void
    {
        $this->warm();
        $this->report('state', ['state' => 'offline']);
        $this->client->onTrackedPublish = null;
        $result = @$this->device->RequestSet(['state' => 'TOGGLE'], 50);
        $this->online(self::DEV);
        $this->assertSame([], $this->topics());
        $this->assertSame('unavailable', $result['status']);
    }

    public function testRetainedStableVersionCannotOverrideLiveDevelopmentParserForGroupsOrScenes(): void
    {
        $groupID = $this->instance(self::GROUP, ['MQTTTopic' => 'Room/request', 'GroupId' => 12]);
        $group = IPS\InstanceManager::getInstanceInterface($groupID);
        $this->online(self::DEV);
        $this->report('info', ['version' => self::STABLE], true);
        $groupSent = @$group->SendSetCommand(['state' => 'TOGGLE']);
        $sceneSent = @$this->bridge->RecallScene('Room/request', 3);
        $this->assertSame([], $this->topics());
        $this->assertFalse($groupSent);
        $this->assertFalse($sceneSent);
    }

    public static function reconnectReports(): iterable
    {
        yield 'only retained state and version' => [true, true];
        yield 'live state and retained version' => [false, true];
        yield 'retained state and live version' => [true, false];
        yield 'live state and version' => [false, false];
    }

    #[DataProvider('reconnectReports')]
    public function testLegacyRoutingNeedsCurrentSessionEvidence(bool $stateRetained, bool $infoRetained): void
    {
        $this->online(self::STABLE);
        $this->assertTrue($this->legacy());
        $this->interrupt('parent');
        $this->assertFalse($this->legacy());
        $this->report('state', ['state' => 'online'], $stateRetained);
        $this->report('info', ['version' => self::STABLE], $infoRetained);
        $allowed = !$stateRetained && !$infoRetained;
        $result = @$this->device->CommandExt('Room/request/set', '{"state":"TOGGLE"}');
        $this->assertSame($allowed ? ['home/Room/request/set'] : [], $this->topics());
        $this->assertSame($allowed, $result);
        $this->assertSame($allowed, $this->legacy());
    }

    public function testDisplayedOnlineValueAloneCannotAuthorizeLegacyRoutingAfterReconnect(): void
    {
        $this->online(self::STABLE);
        $this->interrupt('bridge');
        $this->assertTrue(GetValue(IPS_GetObjectIDByIdent('state', $this->bridgeID)));
        $this->assertSame(self::STABLE, GetValue(IPS_GetObjectIDByIdent('version', $this->bridgeID)));
        $this->report('info', ['version' => self::STABLE]);
        $this->assertFalse($this->legacy());
        $this->report('state', ['state' => 'online']);
        $this->assertTrue($this->legacy());
    }

    public static function clearedTopics(): iterable
    {
        yield 'cleared info' => ['info'];
        yield 'cleared state' => ['state'];
    }

    #[DataProvider('clearedTopics')]
    public function testEmptyBridgeMessageRevokesAmbiguousCommandsWithoutDeletingDisplayValues(string $suffix): void
    {
        $this->online(self::STABLE);
        $this->assertTrue($this->legacy());
        $this->bridge->ReceiveData(json_encode([
            'Topic' => 'home/bridge/' . $suffix, 'Payload' => '', 'Retain' => false
        ], JSON_THROW_ON_ERROR));
        $this->assertSame(self::STABLE, GetValue(IPS_GetObjectIDByIdent('version', $this->bridgeID)));
        $sent = @$this->device->CommandExt('Room/request/set', '{"state":"TOGGLE"}');
        $this->assertSame([], $this->topics());
        $this->assertFalse($sent);
        $this->online(self::STABLE);
        $this->assertTrue($this->legacy());
    }

    public function testUnambiguousCommandsAndApplicationTransactionPropertyRemainUsableAfterReconnect(): void
    {
        $this->online(self::STABLE);
        $this->interrupt('parent');
        $this->report('info', ['version' => self::STABLE], true);
        $this->report('state', ['state' => 'online'], true);
        $this->assertTrue($this->device->WriteValueBoolean('state', true));
        $this->assertTrue($this->device->ReadValue('state'));
        $this->assertSame('sent', $this->device->RequestSet(['transaction' => 0])['status']);
        $this->assertSame(['home/Desk/set', 'home/Desk/get', 'home/Desk/set'], $this->topics());
        $this->assertSame(['state' => 'ON'], $this->payload(0));
        $this->assertSame(['state' => ''], $this->payload(1));
        $this->assertSame(['transaction' => 0], $this->payload(2));
        $this->assertFalse(GetValue(IPS_GetObjectIDByIdent('state', $this->deviceID)));
    }

    public static function networkChanges(): iterable
    {
        foreach (['gateway', 'base'] as $change) {
            foreach (['devices', 'endpoints', 'groups'] as $cache) {
                yield "$change / $cache" => [$change, $cache];
            }
        }
    }

    #[DataProvider('networkChanges')]
    public function testNetworkDataFollowsTheSameSourceAsTheConfigurator(string $change, string $cache): void
    {
        $this->online(self::STABLE);
        $this->inventory();
        $this->assertNotEmpty($this->cached($cache));
        $this->assertTrue($this->legacy());
        if ($change === 'gateway') {
            $this->reconnect($this->bridgeID, $this->gateway());
        } else {
            // ApplyChanges fragt bei aktivem Parent die Bridge-Optionen ab.
            $this->client->onTrackedPublish = function (string $reference, array $request): void
            {
                $this->receive($this->bridge, 'other/bridge/response/options', [
                    'transaction' => $request['transaction'], 'status' => 'ok', 'data' => []
                ]);
            };
            IPS_SetProperty($this->bridgeID, 'MQTTBaseTopic', 'other');
            IPS_ApplyChanges($this->bridgeID);
        }
        $this->assertSame([], json_decode($this->bridge->GetConfiguratorSnapshot(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(0, $this->bridge->GetReportedMQTTProtocol());
        $this->assertFalse($this->legacy());
        $this->assertSame($cache === 'groups' ? '' : [], $this->cached($cache));
    }

    public function testInventoryWithoutSourceIsForOfflineDisplayOnTheOriginalConnectionOnly(): void
    {
        $this->parentStatus(IS_INACTIVE);
        IPS_ApplyChanges($this->bridgeID);
        $devices = [['friendly_name' => 'Desk', 'ieee_address' => self::A, 'endpoints' => [11 => ['id' => 11]]]];
        (new ReflectionMethod($this->bridge, 'WriteAttributeArray'))->invoke($this->bridge, 'NetworkDevices', $devices);
        $this->assertSame($devices, $this->cached('devices'));
        $this->assertSame([], $this->cached('endpoints'));
        $this->assertSame('[]', $this->bridge->GetConfiguratorSnapshot());
        $this->parentStatus(IS_ACTIVE);
        $this->assertSame([], $this->cached('devices'));
        $other = $this->gateway();
        IPS\InstanceManager::setStatus($other, IS_INACTIVE);
        $this->reconnect($this->bridgeID, $other);
        IPS_ApplyChanges($this->bridgeID);
        $this->assertSame([], $this->cached('devices'));
    }

    public function testOfflineDisplayKeepsInventoryButDropsVolatileAvailability(): void
    {
        $this->online(self::DEV);
        $this->inventory();
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'online'], true);
        $this->assertSame('online', $this->availability());
        $this->interrupt('parent');
        $this->assertSame('', $this->availability());
        $this->assertSame('Desk', $this->cached('devices')[0]['friendly_name']);
        $this->assertSame([11 => ['id' => 11]], $this->cached('endpoints'));
        $this->assertSame('Lights', $this->cached('groups'));
        $this->assertSame([], $this->topics());
    }

    public function testNewOwnerCannotInheritAvailabilityReceivedBeforeTheNewInventory(): void
    {
        $this->inventory();
        $this->interrupt('parent');
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'online'], true);
        $this->report('devices', [['type' => 'Router', 'friendly_name' => 'Desk', 'ieee_address' => self::B]]);
        $this->assertSame('', $this->availability());
        $this->assertSame('', $this->availability(self::B));
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'offline']);
        $this->assertSame('offline', $this->availability(self::B));
        $this->assertSame('', $this->availability());
    }

    public static function invalidInventory(): iterable
    {
        yield 'unexpected subtopic' => ['devices/extra', [['friendly_name' => 'Other', 'ieee_address' => self::B]]];
        yield 'error object' => ['devices', ['status' => 'error', 'error' => 'Unavailable']];
        yield 'group subtopic' => ['groups/extra', [['id' => 12, 'friendly_name' => 'Other']]];
        yield 'other base' => ['other', []];
    }

    #[DataProvider('invalidInventory')]
    public function testUnrelatedReportsCannotReplaceTheInventoryOrAvailability(string $suffix, array $payload): void
    {
        $this->inventory();
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'online']);
        $before = $this->bridge->GetConfiguratorSnapshot();
        if ($suffix === 'other') {
            $this->receive($this->bridge, 'other/bridge/devices', $payload, true);
        } else {
            $this->report($suffix, $payload, true);
        }
        $this->assertSame($before, $this->bridge->GetConfiguratorSnapshot());
        $this->assertSame('online', $this->availability());
    }

    public static function malformedInventories(): iterable
    {
        foreach (['devices' => '{"friendly_name":"Other","ieee_address":"0xbb"}', 'groups' => '{"friendly_name":"Other","id":13}'] as $kind => $row) {
            foreach ([
                'empty object'      => '{}',
                'numeric object'    => ' {"0":' . $row . '}',
                'broken JSON'       => '[' . $row,
                'empty payload'     => '',
                'scalar'            => 'false',
                'empty entry'       => '[{}]',
                'nested list'       => '[[]]',
                'invalid last row'  => '[' . $row . ',null]',
                'invalid first row' => '[1,' . $row . ']',
                'partial list'      => '[' . $row . ',{"friendly_name":"Partial"}]'
            ] as $case => $json) {
                yield $kind . ' ' . $case => [$kind, $json];
            }
        }
        foreach ([
            'missing name'       => '{"ieee_address":"0xbb"}',
            'blank name'         => '{"friendly_name":"  ","ieee_address":"0xbb"}',
            'invalid name'       => '{"friendly_name":[],"ieee_address":"0xbb"}',
            'invalid address'    => '{"friendly_name":"Desk","ieee_address":false}',
            'empty address'      => '{"friendly_name":"Desk","ieee_address":""}',
            'conflicting IEEE'   => '{"friendly_name":"Desk","ieee_address":"0xaa","ieeeAddr":"0xbb"}',
            'conflicting names'  => '{"friendly_name":"Desk","friendlyName":"Lamp","ieee_address":"0xaa"}',
            'bad endpoints'      => '{"friendly_name":"Desk","ieee_address":"0xaa","endpoints":"error"}',
            'bad endpoint row'   => '{"friendly_name":"Desk","ieee_address":"0xaa","endpoints":{"11":false}}',
            'bad address format' => '{"friendly_name":"Desk","ieee_address":"bad-address"}',
            'bad definition'     => '{"friendly_name":"Desk","ieee_address":"0xaa","definition":{"model":[]}}'
        ] as $case => $row) {
            yield 'devices ' . $case => ['devices', '[' . $row . ']'];
        }
        foreach ([
            'missing name'     => '{"id":12}',
            'invalid name'     => '{"id":12,"friendly_name":false}',
            'blank name'       => '{"id":12,"friendly_name":""}',
            'missing ID'       => '{"friendly_name":"Lights"}',
            'boolean ID'       => '{"friendly_name":"Lights","id":true}',
            'fractional ID'    => '{"friendly_name":"Lights","id":12.5}',
            'invalid ID'       => '{"friendly_name":"Lights","id":"12x"}',
            'negative ID'      => '{"friendly_name":"Lights","id":-1}',
            'zero ID'          => '{"friendly_name":"Lights","id":0}',
            'reserved ID'      => '{"friendly_name":"Lights","id":65528}',
            'conflicting IDs'  => '{"friendly_name":"Lights","id":12,"ID":13}',
            'member map'       => '{"friendly_name":"Lights","id":12,"members":{"wrong":1}}',
            'invalid member'   => '{"friendly_name":"Lights","id":12,"members":[null]}',
            'invalid members'  => '{"friendly_name":"Lights","id":12,"members":"error"}'
        ] as $case => $row) {
            yield 'groups ' . $case => ['groups', '[' . $row . ']'];
        }
    }

    #[DataProvider('malformedInventories')]
    public function testMalformedInventoryPreservesTheEntireSnapshot(string $kind, string $json): void
    {
        $this->inventory();
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'online']);
        $before = $this->bridge->GetConfiguratorSnapshot();
        foreach ([false, true] as $retained) {
            $this->rawInventory($kind, $json, $retained);
            $this->assertSame($before, $this->bridge->GetConfiguratorSnapshot());
            $this->assertSame([11 => ['id' => 11]], $this->cached('endpoints'));
            $this->assertSame('online', $this->availability());
            $this->assertSame('Lights', $this->cached('groups'));
            $this->assertSame([], $this->topics());
        }
    }

    public function testMalformedInventoryCannotReleaseOrDisableExistingAutomations(): void
    {
        $this->inventory();
        $group = IPS\InstanceManager::getInstanceInterface($this->instance(self::GROUP, ['MQTTTopic' => 'Lights', 'GroupId' => 12]));
        $id = IPS_GetObjectIDByIdent('state', $this->deviceID);
        IPS_SetVariableCustomAction($id, IPS_CreateScript(0));
        $before = IPS_GetVariable($id);
        $this->client->publications = [];
        $this->rawInventory('devices', '{}');
        $this->rawInventory('groups', '{}', true);
        $this->assertTrue($this->device->SendSetCommand(['state' => 'ON']));
        $this->assertTrue($group->SendSetCommand(['state' => 'OFF']));
        $this->assertSame(['home/Desk/set', 'home/Lights/set'], $this->topics());
        $this->assertSame($before, IPS_GetVariable($id));
        $this->assertFalse(GetValue($id));

        $this->report('devices', [['ieee_address' => self::B, 'friendly_name' => 'Desk']]);
        $this->report('groups', [['id' => 13, 'friendly_name' => 'Lights']]);
        $this->rawInventory('devices', '{"0":{"friendly_name":"Desk","ieee_address":"' . self::A . '"}}');
        $this->rawInventory('groups', '[{"id":12,"friendly_name":"Lights"},false]');
        $this->client->publications = [];
        $this->assertFalse(@$this->device->SendSetCommand(['state' => 'ON']));
        $this->assertFalse(@$group->SendSetCommand(['state' => 'ON']));
        $this->receive($this->device, 'home/Desk', ['state' => 'ON']);
        $this->assertSame([], $this->topics());
        $this->assertSame($before, IPS_GetVariable($id));
        $this->assertFalse(GetValue($id));

        $this->inventory();
        $this->receive($this->device, 'home/Desk', ['state' => 'ON']);
        $this->assertTrue(GetValue($id));
        $this->assertSame($before['VariableCustomAction'], IPS_GetVariable($id)['VariableCustomAction']);
    }

    public function testDeviceUpdateRetainedInventoryCanInitializeANewConnection(): void
    {
        $row = ['type' => 'Router', 'friendly_name' => 'Desk', 'ieee_address' => self::A, 'interview_state' => 'SUCCESSFUL'];
        $first = $row + ['endpoints' => [1 => ['id' => 1]]];
        $second = $row + ['endpoints' => [2 => ['id' => 2]]];
        $this->report('devices', [$first], true);
        $this->assertSame($first['endpoints'], $this->cached('endpoints'));
        $this->report('devices', [$second]);
        $this->report('devices', [$first], true);
        $this->assertSame($second['endpoints'], $this->cached('endpoints'));
        $this->assertFalse($this->device->Command('1/set', '{"state":"ON"}'));
        $this->report('devices', []);
        $this->report('devices', [$first], true);
        $this->assertSame([], $this->cached('devices'));
        $this->interrupt('parent');
        $this->report('devices', [$second], true);
        $this->assertSame($second['endpoints'], $this->cached('endpoints'));
        $this->assertSame([], $this->topics());
    }

    public function testInventoryDistinguishesMissingFromExplicitlyEmptyLists(): void
    {
        $this->rawInventory('devices', '{}', true);
        $this->rawInventory('groups', '{}');
        $this->assertSame('[]', $this->bridge->GetConfiguratorSnapshot());
        $this->inventory();
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'online']);
        $this->rawInventory('groups', " \r\n[ ]\t", true);
        $this->assertSame('', $this->cached('groups'));
        $this->assertSame('online', $this->availability());
        $this->assertSame([11 => ['id' => 11]], $this->cached('endpoints'));
        $this->rawInventory('devices', ' [] ', true);
        $snapshot = json_decode($this->bridge->GetConfiguratorSnapshot(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $snapshot['devices']['list']);
        $this->assertSame([], $snapshot['groups']['list']);
        $this->assertSame('', $this->availability());
        $this->assertFalse(@$this->device->SendSetCommand(['state' => 'ON']));
        $this->assertSame([], $this->topics());
    }

    public function testInventoryPreservesCompactOTACacheWithoutOverwritingKnownOwners(): void
    {
        $ota = ['friendly_name' => 'Desk', 'supports_ota' => true];
        $this->report('devices', [$ota]);
        $this->assertTrue($this->cached('devices')[0]['supports_ota']);
        $this->assertSame('', $this->cached('devices')[0]['ieee_address']);
        $this->assertFalse(@$this->device->SendSetCommand(['state' => 'ON']));

        $this->inventory();
        $before = $this->bridge->GetConfiguratorSnapshot();
        $this->report('devices', [$ota]);
        $this->assertSame($before, $this->bridge->GetConfiguratorSnapshot());
        $this->report('devices', [$ota, ['friendly_name' => 'Other', 'ieee_address' => self::B]]);
        $this->assertSame($before, $this->bridge->GetConfiguratorSnapshot());
        $this->assertSame([], $this->topics());
    }

    public function testInventoryKeepsAmbiguousGroupOwnersBlockedUntilAValidReplacement(): void
    {
        $group = IPS\InstanceManager::getInstanceInterface($this->instance(self::GROUP, ['MQTTTopic' => 'Lights', 'GroupId' => 12]));
        $this->inventory();
        $this->client->publications = [];
        $this->report('groups', [['id' => 12, 'friendly_name' => 'Lights'], ['id' => 13, 'friendly_name' => 'Lights']]);
        $this->rawInventory('groups', '{"0":{"id":12,"friendly_name":"Lights"}}', true);
        $this->assertFalse(@$group->SendSetCommand(['state' => 'ON']));
        $this->assertSame([], $this->topics());
        $this->report('groups', [['id' => '12', 'friendly_name' => 'Lights'], ['id' => 65527, 'friendly_name' => 'Other']]);
        $this->assertSame('Other', $this->bridge->GetCachedBindingGroupName(65527));
        $this->assertTrue($group->SendSetCommand(['state' => 'ON']));
        $this->assertSame(['home/Lights/set'], $this->topics());
    }

    public function testInventoryAcceptsLegacyFieldsAndOptionalDeviceData(): void
    {
        $this->report('devices', [
            ['friendly_name' => 'Coordinator', 'ieee_address' => '0x1', 'type' => 'Coordinator'],
            ['friendlyName' => '0', 'ieeeAddr' => '0xABC', 'definition' => null, 'supported' => false],
            ['friendly_name' => 'Desk', 'ieee_address' => self::A, 'endpoints' => [11 => ['id' => 11]], 'unknown' => [1]]
        ], true);
        $this->report('groups', [
            ['ID' => '12', 'friendly_name' => 'Lights', 'devices' => [1, 2]],
            ['id' => 14, 'friendly_name' => '0', 'members' => [['ieee_address' => self::A, 'endpoint' => 11]]]
        ]);
        $this->assertSame(['0', 'Desk'], array_column($this->cached('devices'), 'friendly_name'));
        $this->assertSame('0xABC', $this->cached('devices')[0]['ieee_address']);
        $this->assertSame([11 => ['id' => 11]], $this->cached('endpoints'));
        $this->assertSame('Lights', $this->cached('groups'));
        $this->assertSame('0', $this->bridge->GetCachedBindingGroupName(14));
        $this->assertSame([], $this->topics());
    }

    public function testEmptyListsRemoveBothCachesAndInvalidateTheOldAvailability(): void
    {
        $this->inventory();
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'online']);
        $this->report('devices', []);
        $this->report('groups', []);
        $this->assertSame([], $this->cached('devices'));
        $this->assertSame([], $this->cached('endpoints'));
        $this->assertSame('', $this->cached('groups'));
        $this->assertSame('', $this->availability());
    }

    public static function stateSources(): iterable
    {
        yield 'broker retained' => [true];
        yield 'published again after startup' => [false];
    }

    #[DataProvider('stateSources')]
    public function testReplayedStateUpdatesExistingVariableButCannotConfirmACommand(bool $retained): void
    {
        $this->warm();
        $id = IPS_GetObjectIDByIdent('state', $this->deviceID);
        $action = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $action);
        $this->interrupt('device');
        $this->online(self::DEV);
        $this->receive($this->device, 'home/Desk', ['state' => 'ON'], $retained);
        $this->assertTrue(GetValue($id));
        $this->assertSame([], $this->topics());
        // Der Kernel-Stub speichert Sekunden. Die zweite gleiche Meldung muss messbar bleiben.
        $storage = new ReflectionProperty(IPS\VariableManager::class, 'variables');
        $variables = $storage->getValue();
        $variables[$id]['VariableUpdated'] = 100;
        $variables[$id]['VariableChanged'] = 90;
        $storage->setValue(null, $variables);
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($retained): void
        {
            if (array_keys($request) === ['transaction']) {
                $this->reply('get', $request['transaction']);
                return;
            }
            $this->receive($this->device, 'home/Desk', ['state' => 'ON'], $retained);
            $this->receive($this->device, 'home/Desk/response/set', [
                'transaction' => $request['transaction'], 'status' => 'ok', 'data' => []
            ], true);
        };
        $result = @$this->device->RequestSet(['state' => 'OFF'], 100);
        $this->assertSame('unconfirmed', $result['status']);
        $this->assertContains($this->topics(), [[self::SET], [self::GET, self::SET]]);
        $this->assertSame($id, IPS_GetObjectIDByIdent('state', $this->deviceID));
        $this->assertTrue(GetValue($id));
        $variable = IPS_GetVariable($id);
        $this->assertSame($action, $variable['VariableCustomAction']);
        $this->assertGreaterThan(100, $variable['VariableUpdated']);
        $this->assertSame(90, $variable['VariableChanged']);
    }

    public static function reconnectVersions(): iterable
    {
        yield '2.14.4' => [self::STABLE];
        yield '2.14.4-dev' => [self::DEV];
    }

    #[DataProvider('reconnectVersions')]
    public function testDeviceReconnectReportsNeverConfirmOrReplayAnAction(string $version): void
    {
        $this->enableWatchdog();
        $this->online($version);
        $this->inventory();
        $this->respond();
        $expected = $version === self::STABLE ? ['home/Desk/set'] : [self::GET, self::SET];
        $this->assertSame($version === self::STABLE ? 'sent' : 'ok', $this->device->RequestSet(['state' => 'TOGGLE'], 500)['status']);
        $id = IPS_GetObjectIDByIdent('state', $this->deviceID);
        $this->assertFalse(GetValue($id));

        $this->client->onTrackedPublish = null;
        $expected[] = 'home/bridge/request/health_check';
        $this->bridge->RequestAction('CheckWatchdog', true);
        // Reihenfolge der Converter-Abfragen ohne reale Wartezeit. Dazwischen darf der Bridge-Timer laufen.
        foreach (['offline', 'online', 'online'] as $state) {
            foreach ([$this->bridge, $this->device] as $receiver) {
                $this->receive($receiver, 'home/Desk/availability', ['state' => $state]);
            }
        }
        foreach ([['state' => 'ON'], ['brightness' => 127], ['color_temp' => 250]] as $report) {
            $this->receive($this->device, 'home/Desk', $report);
            $this->bridge->RequestAction('CheckWatchdog', true);
        }
        $this->assertSame('online', $this->availability());
        $this->assertTrue(GetValue($id));
        $this->assertSame($id, IPS_GetObjectIDByIdent('state', $this->deviceID));
        $this->assertSame($expected, $this->topics());
        $this->assertSame(0, GetValue(IPS_GetObjectIDByIdent('watchdog_last_contact', $this->bridgeID)));
    }

    public function testAvailabilityDuringParentOutageCannotPopulateTheRecoveredCache(): void
    {
        $this->inventory();
        $this->parentStatus(IS_INACTIVE);
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'online']);
        $this->parentStatus(IS_ACTIVE);
        $this->assertSame('', $this->availability());
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'offline']);
        $this->assertSame('offline', $this->availability());
        $this->assertSame([], $this->topics());
    }

    public function testAvailabilityAfterBridgeOfflineNeedsANewReport(): void
    {
        $this->online(self::STABLE);
        $this->inventory();
        $this->report('state', ['state' => 'offline']);
        $this->report('state', ['state' => 'online'], true);
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'online'], true);
        $this->online(self::STABLE);
        $this->assertSame('', $this->availability());
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'online'], true);
        $this->assertSame('online', $this->availability());
    }

    public function testWatchdogRetainedOnlineCannotCancelAPendingProbe(): void
    {
        $this->enableWatchdog();
        $this->bridge->RequestAction('CheckWatchdog', true);
        $this->report('state', ['state' => 'online'], true);
        $this->bridge->RequestAction('CheckWatchdog', true);
        $this->assertSame(['home/bridge/request/health_check'], $this->topics());
        $this->report('response/health_check', ['transaction' => $this->payload(0)['transaction'], 'status' => 'ok', 'data' => ['healthy' => true]]);
        $this->assertGreaterThan(0, GetValue(IPS_GetObjectIDByIdent('watchdog_last_contact', $this->bridgeID)));
    }

    public static function interruptedSessions(): iterable
    {
        yield 'short outage' => ['parent'];
        yield 'same splitter' => ['bridge'];
        yield 'version change' => ['version'];
        yield 'Zigbee2MQTT restart' => ['restart'];
    }

    #[DataProvider('interruptedSessions')]
    public function testWatchdogNeedsAFreshResponseAfterAChange(string $interrupt): void
    {
        $this->enableWatchdog();
        $this->online(self::STABLE);
        $this->client->publications = [];
        $contact = IPS_GetObjectIDByIdent('watchdog_last_contact', $this->bridgeID);
        $this->bridge->RequestAction('CheckWatchdog', true);
        $healthy = ['status' => 'ok', 'data' => ['healthy' => true]];
        $old = $this->payload(0)['transaction'];
        $this->changeSession($interrupt);
        $this->report('response/health_check', ['transaction' => $old] + $healthy);
        $this->assertSame(0, GetValue($contact));
        $this->bridge->RequestAction('CheckWatchdog', true);
        $this->assertSame(array_fill(0, 2, 'home/bridge/request/health_check'), $this->topics());
        $fresh = $this->payload(1)['transaction'];
        $this->assertNotSame($old, $fresh);
        $this->report('response/health_check', ['transaction' => $fresh] + $healthy, true);
        $this->assertSame(0, GetValue($contact));
        $this->report('response/health_check', ['transaction' => $fresh] + $healthy);
        $this->assertGreaterThan(0, GetValue($contact));
        $this->assertFalse(GetValue(IPS_GetObjectIDByIdent('watchdog_alarm', $this->bridgeID)));
    }

    public static function scanInterruptions(): iterable
    {
        yield from self::interruptedSessions();
        yield 'map reconnect' => ['map'];
        yield 'map parent status' => ['status'];
        yield 'map base topic' => ['base'];
        yield 'restart loses volatile state' => ['buffer'];
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[DataProvider('scanInterruptions')]
    public function testRawScanCannotSurviveAChangeOrRepeatItself(string $interrupt): void
    {
        if (!defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN')) {
            define('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN', 2);
        }
        $this->online(self::STABLE);
        $id = $this->instance('{C07834E7-9821-218C-C3EC-A4A87FFB8D7D}', []);
        $map = IPS\InstanceManager::getInstanceInterface($id);
        IPS_ApplyChanges($id);
        $read = new ReflectionMethod($map, 'ReadAttributeArray');
        $this->client->publications = [];
        $this->assertTrue($map->StartNetworkScan(false));
        $response = [
            'status'      => 'ok',
            'transaction' => $this->payload(0)['transaction'],
            'data'        => ['type' => 'raw', 'routes' => false, 'value' => ['nodes' => [], 'links' => []]]
        ];
        $this->online(self::STABLE);
        $this->report('info', ['version' => self::DEV], true);
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'offline']);
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'online']);
        $this->receive($map, 'home/bridge/response/networkmap', $response);
        $before = $map->ExportNetworkMapRaw();
        $this->assertFalse(json_decode($before, true, 512, JSON_THROW_ON_ERROR)['routes_included']);
        $this->assertTrue($map->StartNetworkScan(true));
        $this->assertGreaterThan($response['transaction'], $this->payload(1)['transaction']);
        $response['transaction'] = $this->payload(1)['transaction'];
        $response['data']['routes'] = true;
        $this->client->confirmations['publish-2'] = ['PacketId' => 2, 'ReasonCode' => 0];
        $map->RequestAction('UpdateScanStatus', true);
        $this->assertTrue($read->invoke($map, 'Scan')['running']);
        switch ($interrupt) {
            case 'map':
                $this->reconnect($id, $this->gateway);
                break;
            case 'status':
                $map->MessageSink(time(), $this->gateway, IM_CHANGESTATUS, [IS_INACTIVE]);
                $map->MessageSink(time(), $this->gateway, IM_CHANGESTATUS, [IS_ACTIVE]);
                $map->RequestAction('UpdateScanStatus', true);
                $this->assertFalse($read->invoke($map, 'Scan')['running']);
                break;
            case 'base':
                foreach (['other', 'home'] as $base) {
                    IPS_SetProperty($id, 'MQTTBaseTopic', $base);
                    IPS_ApplyChanges($id);
                }
                break;
            case 'buffer':
                (new ReflectionMethod($map, 'SetBuffer'))->invoke($map, 'ScanSession', '');
                break;
            default:
                $this->changeSession($interrupt);
        }
        $this->receive($map, 'home/bridge/response/networkmap', $response);
        $map->RequestAction('UpdateScanStatus', true);
        $this->assertSame($before, $map->ExportNetworkMapRaw());
        $this->assertFalse($read->invoke($map, 'Scan')['running']);
        $this->assertNotSame('', $read->invoke($map, 'Scan')['error']);
        $this->assertCount(2, $this->topics());
        $this->assertTrue($map->StartNetworkScan(false));
        $this->assertGreaterThan($response['transaction'], $this->payload(2)['transaction']);
        $this->receive($map, 'home/bridge/response/networkmap', $response);
        $this->assertTrue($read->invoke($map, 'Scan')['running']);
        $this->assertCount(3, $this->topics());
    }

    // Direkt aus JSON, damit {} und Objekte mit numerischen Schlüsseln erhalten bleiben.
    private function rawInventory(string $kind, string $json, bool $retained = false): void
    {
        $this->bridge->ReceiveData(json_encode([
            'Topic'   => 'home/bridge/' . $kind,
            'Payload' => bin2hex($json),
            'Retain'  => $retained
        ], JSON_THROW_ON_ERROR));
    }

    private function enableWatchdog(): void
    {
        IPS_DisconnectInstance($this->bridgeID);
        IPS_SetProperty($this->bridgeID, 'WatchdogEnabled', true);
        IPS_SetProperty($this->bridgeID, 'WatchdogDelay', 0);
        IPS_ApplyChanges($this->bridgeID);
        IPS_ConnectInstance($this->bridgeID, $this->gateway);
        $this->bridge->MessageSink(time(), $this->bridgeID, FM_CONNECT, []);
    }

    private function changeSession(string $interrupt): void
    {
        if ($interrupt !== 'version') {
            $this->interrupt($interrupt);
        }
        $this->online($interrupt === 'version' ? self::DEV : self::STABLE);
    }

    private function inventory(): void
    {
        $this->report('devices', [[
            'friendly_name' => 'Desk', 'ieee_address' => self::A, 'type' => 'Router', 'endpoints' => [11 => ['id' => 11]]
        ]], true);
        $this->report('groups', [['id' => 12, 'friendly_name' => 'Lights', 'members' => []]], true);
    }

    private function cached(string $cache): array|string
    {
        return match ($cache) {
            'devices'   => json_decode($this->bridge->GetCachedNetworkDevices(), true, flags: JSON_THROW_ON_ERROR),
            'endpoints' => json_decode($this->bridge->GetCachedDeviceEndpoints('Desk'), true, flags: JSON_THROW_ON_ERROR),
            'groups'    => $this->bridge->GetCachedBindingGroupName(12)
        };
    }

    private function availability(string $ieee = self::A): string
    {
        return $this->bridge->GetCachedAvailability($this->gateway, 'home', 'Desk', $ieee);
    }

    private function gateway(): int
    {
        $id = IPS_CreateInstance(self::CLIENT);
        IPS_ApplyChanges($id);
        return $id;
    }

    private function instance(string $module, array $properties): int
    {
        $id = IPS_CreateInstance($module);
        IPS_SetConfiguration($id, json_encode(['MQTTBaseTopic' => 'home'] + $properties, JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($id);
        IPS_ConnectInstance($id, $this->gateway);
        if ($module === self::DEVICE || $module === self::GROUP) {
            IPS\InstanceManager::getInstanceInterface($id)->BUFFER_MQTT_SUSPENDED = false;
        }
        return $id;
    }

    private function receive(object $receiver, string $topic, array $data, bool $retained = false): void
    {
        $receiver->ReceiveData(json_encode([
            'Topic'   => $topic,
            'Payload' => bin2hex(json_encode($data, JSON_THROW_ON_ERROR)),
            'Retain'  => $retained
        ], JSON_THROW_ON_ERROR));
    }

    private function report(string $suffix, array $data, bool $retained = false): void
    {
        $this->receive($this->bridge, 'home/bridge/' . $suffix, $data, $retained);
    }

    private function online(string $version): void
    {
        $this->report('state', ['state' => 'online']);
        $this->report('info', ['version' => $version, 'mqtt' => ['version' => 5]]);
    }

    private function legacy(): bool
    {
        return $this->bridge->UsesLegacyCommandTopics($this->gateway, 'home');
    }

    private function parentStatus(int $status): void
    {
        IPS\InstanceManager::setStatus($this->gateway, $status);
        $this->bridge->MessageSink(time(), $this->gateway, IM_CHANGESTATUS, [$status]);
    }

    private function reconnect(int $id, int $gateway): void
    {
        $instance = IPS\InstanceManager::getInstanceInterface($id);
        IPS_DisconnectInstance($id);
        $instance->MessageSink(time(), $id, FM_DISCONNECT, []);
        IPS_ConnectInstance($id, $gateway);
        $instance->MessageSink(time(), $id, FM_CONNECT, []);
    }

    private function interrupt(string $change): void
    {
        switch ($change) {
            case 'restart':
                $this->report('state', ['state' => 'offline']);
                break;
            case 'parent':
                $this->parentStatus(IS_INACTIVE);
                $this->parentStatus(IS_ACTIVE);
                break;
            case 'bridge':
                $this->reconnect($this->bridgeID, $this->gateway);
                break;
            case 'device':
                $this->reconnect($this->deviceID, $this->gateway);
                break;
            default:
                $this->fail('Unknown interruption');
        }
    }

    private function warm(): void
    {
        $this->online(self::DEV);
        $this->respond();
        $this->assertSame('ok', $this->device->RequestGet(['state' => ''], 500)['status']);
        $this->assertSame([self::GET, self::GET], $this->topics());
        $this->assertSame(['transaction'], array_keys($this->payload(0)));
        $this->assertNotSame($this->payload(0)['transaction'], $this->payload(1)['transaction']);
        $this->client->publications = [];
    }

    private function respond(): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $topic = end($this->client->publications)['Topic'];
            $this->assertContains($topic, [self::GET, self::SET]);
            $this->reply($topic === self::GET ? 'get' : 'set', $request['transaction']);
        };
    }

    private function reply(string $operation, int|string $transaction): void
    {
        $this->receive($this->device, 'home/Desk/response/' . $operation, [
            'transaction' => $transaction, 'status' => 'ok', 'data' => []
        ]);
    }

    private function topics(): array
    {
        return array_column($this->client->publications, 'Topic');
    }

    private function payload(int $index): array
    {
        return json_decode(hex2bin($this->client->publications[$index]['Payload']), true, flags: JSON_THROW_ON_ERROR);
    }
}

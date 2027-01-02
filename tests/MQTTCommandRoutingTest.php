<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs/autoload.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * MQTT-Routing an der Grenze zum Splitter. Alle Listen und Antworten sind synthetisch.
 * Die erwarteten Topics sind feste Beispiele, unabhängig vom Topic-Parser des Moduls.
 */
#[Group('mqtt-routing')]
final class MQTTCommandRoutingTest extends TestCase
{
    private const DEVICE = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const GROUP = '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}';
    private const BRIDGE = '{00160D82-9E2F-D1BD-6D0B-952F945332C5}';
    private const CONFIGURATOR = '{D30BADA8-F261-4D9F-89A9-2E9961AF021F}';
    private const CLIENT = '{7B0A22DD-3D1D-4812-A178-64F11B37A17D}';
    private const A = '0x00000000000000aa';
    private const B = '0x00000000000000bb';
    private const STATE = ['type' => 'binary', 'name' => 'state', 'property' => 'state', 'value_on' => 'ON', 'value_off' => 'OFF', 'access' => 7];

    private int $gateway;
    private DiscoveryMqtt5Client $client;
    private int $bridge;

    protected function setUp(): void
    {
        parent::setUp();
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $this->gateway = IPS_CreateInstance(self::CLIENT);
        IPS_ApplyChanges($this->gateway);
        $this->client = IPS\InstanceManager::getInstanceInterface($this->gateway);
        $this->bridge = $this->instance(self::BRIDGE, ['MQTTPublishQoS' => 1]);
        $this->report('state', ['state' => 'online']);
        $this->report('info', ['version' => '2.14.4-dev']);
        $this->client->publications = [];
    }

    public function testConfirmedRequestsNeverFollowAReassignedName(): void
    {
        $this->inventory([self::A => 'Desk']);
        $id = $this->target('Desk');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->answerAs($id, 'Desk');
        $this->assertSame('ok', $device->RequestSet(['state' => 'ON'], 250)['status']);
        $this->assertSame(['home/Desk/request/get', 'home/Desk/request/set'], $this->topics());
        $this->assertSame(['transaction'], array_keys($this->payload(0)));
        $this->assertNotSame($this->payload(0)['transaction'], $this->payload(1)['transaction']);

        // Auch der neue Besitzer könnte dieselbe Transaktions-ID korrekt bestätigen.
        $this->inventory([self::A => 'NewDesk', self::B => 'Desk']);
        $this->client->publications = [];
        $result = @$device->RequestSet(['state' => 'TOGGLE'], 250);
        $this->assertSame([], $this->topics());
        $this->assertContains($result['status'], ['invalid', 'unavailable']);
        $this->assertSame(self::A, IPS_GetProperty($id, 'IEEE'));
        $this->assertSame('Desk', IPS_GetProperty($id, 'MQTTTopic'));
    }

    public function testDowngradeDiscardsCachedSupportBeforeSendingToANameWithASibling(): void
    {
        $this->inventory([self::A => 'Room']);
        $id = $this->target('Room');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->answerAs($id, 'Room');
        $this->assertSame('ok', $device->RequestGet(['state' => ''], 250)['status']);
        $this->report('state', ['state' => 'offline']);
        $this->report('state', ['state' => 'online']);
        $this->report('info', ['version' => '2.14.4']);
        $this->inventory([self::A => 'Room', self::B => 'Room/request']);
        $this->client->publications = [];
        $result = $device->RequestSet(['state' => 'TOGGLE'], 250);
        $this->assertSame(['home/Room/set'], $this->topics());
        $this->assertSame(['state' => 'TOGGLE'], $this->payload(0));
        $this->assertSame('sent', $result['status']);
    }

    public function testRetainedVersionCannotReenableAmbiguousLegacyCommands(): void
    {
        $this->inventory([self::A => 'Room/request', self::B => 'Room']);
        $id = $this->target('Room/request');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->report('state', ['state' => 'offline']);
        $this->report('info', ['version' => '2.14.4'], true);
        $this->report('state', ['state' => 'online']);
        $this->client->publications = [];
        $before = \count(IPS\DebugServer::getDebugMessages($id));
        $sent = @$device->SendSetCommand(['state' => 'ON']);
        $this->assertRejectionDebug($id, $before, 'MQTT-Versand', 'Endung /request');
        $this->assertSame([], $this->topics());
        $this->assertFalse($sent);
        $this->report('info', ['version' => '2.14.4']);
        $this->assertTrue($device->SendSetCommand(['state' => 'ON']));
        $this->assertSame(['home/Room/request/set'], $this->topics());
    }

    public function testAnUnambiguousLegacyInstanceWithoutIeeeOrBridgeKeepsItsCommands(): void
    {
        $id = $this->instance(self::DEVICE, ['MQTTTopic' => 'Floor/request/Lamp'], 'other/get');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->client->publications = [];
        $this->assertTrue($device->SendSetCommand(['state' => 'TOGGLE']));
        $this->assertTrue($device->ReadValue('state'));
        $this->assertSame(['other/get/Floor/request/Lamp/set', 'other/get/Floor/request/Lamp/get'], $this->topics());
        $this->assertSame(['state' => 'TOGGLE'], $this->payload(0));
        $this->assertSame(['state' => ''], $this->payload(1));
    }

    public static function targets(): iterable
    {
        yield 'device' => [false];
        yield 'group' => [true];
    }

    #[DataProvider('targets')]
    public function testReusedTopicCannotUpdateAnExistingAutomation(bool $group): void
    {
        $this->inventory($group ? [] : [self::A => 'Desk'], $group ? [14 => 'Desk'] : []);
        $id = $this->target('Desk', $group);
        $this->receive($id, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'OFF']);
        $variable = IPS_GetObjectIDByIdent('state', $id);
        IPS_SetVariableCustomAction($variable, IPS_CreateScript(0));
        IPS_SetName($variable, 'Existing switch');
        $this->inventory(
            $group ? [] : [self::A => 'NewDesk', self::B => 'Desk'],
            $group ? [14 => 'NewDesk', 15 => 'Desk'] : []
        );
        $before = $this->backdate($variable);
        $this->receive($id, 'home/Desk', ['state' => 'ON']);
        $this->assertSame($before, IPS_GetVariable($variable));
        $this->assertFalse(GetValue($variable));
        $this->assertSame($variable, IPS_GetObjectIDByIdent('state', $id));
        $this->assertSame('Existing switch', IPS_GetName($variable));
        $this->assertSame('Desk', IPS_GetProperty($id, 'MQTTTopic'));
        $this->assertSame($group ? 14 : self::A, IPS_GetProperty($id, $group ? 'GroupId' : 'IEEE'));
    }

    #[DataProvider('targets')]
    public function testRepeatedReportsUpdateWithoutChangingTheSwitchOrItsAction(bool $group): void
    {
        $this->inventory($group ? [] : [self::A => 'Desk'], $group ? [14 => 'Desk'] : []);
        $id = $this->target('Desk', $group);
        $this->receive($id, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'ON']);
        $variable = IPS_GetObjectIDByIdent('state', $id);
        $action = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($variable, $action);
        $before = $this->backdate($variable);
        $this->receive($id, 'home/Desk', ['state' => 'ON']);
        $after = IPS_GetVariable($variable);
        $this->assertGreaterThan($before['VariableUpdated'], $after['VariableUpdated']);
        $this->assertSame($before['VariableChanged'], $after['VariableChanged']);
        $this->assertTrue(GetValue($variable));
        $this->receive($id, 'home/Desk', ['state' => 'OFF']);
        $this->assertFalse(GetValue($variable));
        $this->assertGreaterThan($before['VariableChanged'], IPS_GetVariable($variable)['VariableChanged']);
        $this->assertSame($action, IPS_GetVariable($variable)['VariableCustomAction']);
        $this->assertSame($variable, IPS_GetObjectIDByIdent('state', $id));
    }

    public function testGroupRouteFailureCannotConfirmOrRepeatAPublishedCommand(): void
    {
        $this->inventory([], [14 => 'Desk']);
        $id = $this->target('Desk', true);
        $this->receive($id, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'OFF']);
        $variable = IPS_GetObjectIDByIdent('state', $id);
        $before = $this->backdate($variable);
        $this->client->publications = [];
        $group = IPS\InstanceManager::getInstanceInterface($id);
        $this->assertTrue($group->SendSetCommand(['state' => 'ON']));
        $this->assertSame(['state' => 'ON'], $this->payload(0));
        $this->report('logging', ['level' => 'error', 'message' => 'Failed to send command to Desk: NWK_NO_ROUTE']);
        $this->assertFalse(GetValue($variable));
        $this->assertSame($before['VariableUpdated'], IPS_GetVariable($variable)['VariableUpdated']);
        $this->receive($id, 'home/Desk', ['state' => 'ON']);
        $this->assertTrue(GetValue($variable));
        $this->assertSame(['home/Desk/set'], $this->topics());
    }

    public static function availabilityNames(): iterable
    {
        foreach (self::targets() as $type => [$group]) {
            foreach (['availability', 'Desk/availability', 'Desk/Availability', 'Desk/availability/Light'] as $name) {
                yield $type . ' ' . $name => [$group, $name];
            }
        }
    }

    #[DataProvider('availabilityNames')]
    public function testStateIsNeverConsumedAsAvailability(bool $group, string $name): void
    {
        $id = $this->target($name, $group);
        $topic = 'home/' . $name;
        $this->receive($id, $topic . '/availability', ['state' => 'online']);
        $status = IPS_GetObjectIDByIdent('device_status', $id);
        $this->assertTrue(GetValue($status));
        $before = $this->backdate($status);
        $this->receive($id, $topic, ['exposes' => [self::STATE], 'state' => 'ON']);
        $this->assertSame($before, IPS_GetVariable($status));
        $this->assertTrue(GetValue(IPS_GetObjectIDByIdent('state', $id)));
        $this->receive($id, $topic . '/availability', ['state' => 'offline']);
        $this->assertFalse(GetValue($status));
    }

    public function testOrdinaryStateCannotMarkAnotherDeviceOffline(): void
    {
        $this->inventory([self::A => 'Desk']);
        $id = $this->target('Desk');
        $this->receive($id, 'home/Desk/availability', ['state' => 'online']);
        $status = IPS_GetObjectIDByIdent('device_status', $id);
        $before = $this->backdate($status);
        $this->inventory([self::A => 'Desk', self::B => 'Desk/availability']);
        $this->receive($id, 'home/Desk/availability', ['state' => 'ON', 'temperature' => 21.5]);
        $this->assertSame($before, IPS_GetVariable($status));
    }

    #[DataProvider('targets')]
    public function testZeroIsAValidStandaloneTopic(bool $group): void
    {
        $id = $this->target('0', $group);
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($id)['InstanceStatus']);
        $this->receive($id, 'home/0/availability', ['state' => 'online']);
        $this->assertTrue(GetValue(IPS_GetObjectIDByIdent('device_status', $id)));
    }

    public static function discoveryOrders(): iterable
    {
        foreach (self::targets() as $type => [$group]) {
            yield $type . ' replacement first' => [$group, [0, 1]];
            yield $type . ' original first' => [$group, [1, 0]];
            yield $type . ' original removed' => [$group, [0]];
            yield $type . ' rename only' => [$group, [1]];
        }
    }

    #[DataProvider('discoveryOrders')]
    public function testConfiguratorReservesKnownIdentityBeforeMatchingByName(bool $group, array $order): void
    {
        $id = $this->target('Desk', $group);
        $configID = $this->instance(self::CONFIGURATOR);
        $config = IPS\InstanceManager::getInstanceInterface($configID);
        $devices = [
            ['friendly_name' => 'Desk', 'ieeeAddr' => self::B, 'type' => 'Router'],
            ['friendly_name' => 'NewDesk', 'ieeeAddr' => self::A, 'type' => 'Router']
        ];
        $groups = [
            ['friendly_name' => 'Desk', 'id' => 15, 'members' => []],
            ['friendly_name' => 'NewDesk', 'id' => 14, 'members' => []]
        ];
        $now = time();
        $list = array_map(static fn (int $i) => $group ? $groups[$i] : $devices[$i], $order);
        $config->Multi_ConfiguratorCache = [
            'scope'   => [$this->gateway, 'home', $this->bridge], 'online' => true, 'checked' => $now,
            'devices' => ['received' => $now, 'list' => $group ? [] : $list],
            'groups'  => ['received' => $now, 'list' => $group ? $list : []]
        ];
        $form = json_decode($config->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $rows = $form['actions'][(int) $group]['items'][0]['values'];
        $key = $group ? 'ID' : 'ieee_address';
        $byIdentity = array_column($rows, 'instanceID', $key);
        if (in_array(0, $order, true)) {
            $this->assertSame(0, $byIdentity[$group ? 15 : self::B] ?? null, 'Replacement must not inherit the original instance.');
        }
        if (in_array(1, $order, true)) {
            $this->assertSame($id, $byIdentity[$group ? 14 : self::A] ?? null);
        }
        $this->assertSame('Desk', IPS_GetProperty($id, 'MQTTTopic'));
        $this->assertSame($group ? 14 : self::A, IPS_GetProperty($id, $group ? 'GroupId' : 'IEEE'));
    }

    public function testSameValueFromReplacementDoesNotFireAnUpdateOrCreateProperties(): void
    {
        $id = $this->target('Desk');
        $this->receive($id, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'ON']);
        $variable = IPS_GetObjectIDByIdent('state', $id);
        $this->inventory([self::B => 'Desk']);
        $before = $this->backdate($variable);
        $this->receive($id, 'home/Desk', ['state' => 'ON', 'temperature' => 21.5], true);
        $this->assertSame($before, IPS_GetVariable($variable));
        $this->assertFalse(@IPS_GetObjectIDByIdent('temperature', $id));
    }

    public function testMatchingDeviceRecoversWithoutChangingTheVariableOrItsAction(): void
    {
        $this->inventory([self::A => 'Desk']);
        $id = $this->target('Desk');
        $this->receive($id, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'OFF']);
        $variable = IPS_GetObjectIDByIdent('state', $id);
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($variable, $script);
        $this->inventory([self::B => 'Desk']);
        $this->inventory([self::A => 'Desk']);
        $this->client->publications = [];
        $before = $this->backdate($variable);
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->assertTrue($device->WriteValueBoolean('state', true));
        $this->assertSame(['home/Desk/set'], $this->topics());
        $this->assertSame(['state' => 'ON'], $this->payload(0));
        $this->assertSame($before, IPS_GetVariable($variable));
        $this->receive($id, 'home/Desk', ['state' => 'ON']);
        $this->assertTrue(GetValue($variable));
        $this->assertSame($variable, IPS_GetObjectIDByIdent('state', $id));
        $this->assertSame($script, IPS_GetVariable($variable)['VariableCustomAction']);
    }

    public static function baseAliases(): iterable
    {
        yield 'trailing slash' => ['home/'];
        yield 'leading slash' => ['/home'];
        yield 'both ends' => ['//home///'];
    }

    #[DataProvider('baseAliases')]
    public function testBaseAliasCannotBypassReassignedRecipients(string $base): void
    {
        $this->inventory([self::A => 'Desk'], [14 => 'Lights']);
        $id = $this->instance(self::DEVICE, ['MQTTTopic' => 'Desk', 'IEEE' => self::A], $base);
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $group = IPS\InstanceManager::getInstanceInterface($this->instance(self::GROUP, ['MQTTTopic' => 'Lights', 'GroupId' => 14], $base));
        $this->inventory([self::B => 'Desk'], [15 => 'Lights']);
        $this->client->publications = [];
        $this->assertFalse(@$device->SendSetCommand(['state' => 'ON']));
        $this->assertFalse(@$device->Command('right/set', '{"state":"ON"}'));
        $this->assertFalse(@$device->CommandExt('Desk/get', '{"state":""}'));
        $this->assertFalse(@$group->SendSetCommand(['state' => 'ON']));
        $this->assertFalse(@$group->CommandExt('Lights/set', '{"state":"OFF"}'));
        $this->assertSame('unavailable', $device->RequestSet(['state' => 'ON'], 250)['status']);
        $this->assertSame('unavailable', $device->RequestGet(['state' => ''], 250)['status']);
        $this->assertSame([], $this->topics());
        $this->assertSame($base, IPS_GetProperty($id, 'MQTTBaseTopic'));
    }

    public function testBaseAliasPreservesRepliesQosAndExistingAutomation(): void
    {
        $this->inventory([self::A => 'Desk']);
        $id = $this->instance(self::DEVICE, ['MQTTTopic' => 'Desk', 'IEEE' => self::A], 'home/');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $filter = '~' . $device->GetReceiveDataFilter() . '~';
        foreach (['home/Desk', 'home/Desk/availability', 'home/Desk/response/set'] as $topic) {
            $this->assertMatchesRegularExpression($filter, json_encode(['Topic' => $topic], JSON_UNESCAPED_SLASHES));
        }
        $this->receive($id, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'OFF']);
        $variable = @IPS_GetObjectIDByIdent('state', $id);
        $this->assertIsInt($variable);
        $action = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($variable, $action);
        $this->answerAs($id, 'Desk');
        $this->client->publications = [];
        $this->assertSame('ok', $device->RequestSet(['state' => 'ON'], 250)['status']);
        $this->assertSame(['home/Desk/request/get', 'home/Desk/request/set'], $this->topics());
        $this->assertSame([1, 1], array_column($this->client->publications, 'QualityOfService'));
        $before = $this->backdate($variable);
        $this->receive($id, 'home//Desk', ['state' => 'ON']);
        $this->receive($id, '/home/Desk', ['state' => 'ON']);
        $this->inventory([self::B => 'Desk']);
        $this->receive($id, 'home/Desk', ['state' => 'ON']);
        $this->assertSame($before, IPS_GetVariable($variable));
        $this->assertFalse(GetValue($variable));
        $this->inventory([self::A => 'Desk']);
        $this->receive($id, 'home/Desk', ['state' => 'ON']);
        $this->assertTrue(GetValue($variable));
        $this->assertSame($variable, IPS_GetObjectIDByIdent('state', $id));
        $this->assertSame($action, IPS_GetVariable($variable)['VariableCustomAction']);
        $this->report('state', ['state' => 'offline']);
        $this->client->publications = [];
        $this->assertSame('unavailable', $device->RequestSet(['state' => 'OFF'], 250)['status']);
        $this->assertSame([], $this->topics());
    }

    public function testBaseAliasOnBridgeUsesThePublishedNetworkOnly(): void
    {
        IPS_DisconnectInstance($this->bridge);
        IPS_SetProperty($this->bridge, 'MQTTBaseTopic', '/home/');
        IPS_ApplyChanges($this->bridge);
        IPS_ConnectInstance($this->bridge, $this->gateway);
        $this->report('state', ['state' => 'online']);
        $this->report('info', ['version' => '2.14.4']);
        $this->inventory([self::A => 'Desk/request']);
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $this->assertMatchesRegularExpression('~' . $bridge->GetReceiveDataFilter() . '~', '{"Topic":"home/bridge/devices"}');
        $this->receive($this->bridge, 'home/Desk/request/availability', ['state' => 'online']);
        $this->assertSame('online', $bridge->GetCachedAvailability($this->gateway, 'home/', 'Desk/request', self::A));
        $this->assertSame('', $bridge->GetCachedAvailability($this->gateway, 'Home', 'Desk/request', self::A));
        $this->receive($this->bridge, '/home//bridge/devices', []);
        $this->receive($this->bridge, '/home//bridge/state', ['state' => 'offline']);
        $device = IPS\InstanceManager::getInstanceInterface($this->target('Desk/request'));
        $this->client->publications = [];
        $this->assertSame('sent', $device->RequestGet(['state' => ''], 250)['status']);
        $this->assertSame(['home/Desk/request/get'], $this->topics());
        $this->inventory([self::B => 'Desk/request']);
        $this->assertFalse(@$device->SendSetCommand(['state' => 'ON']));
        $this->assertSame(['home/Desk/request/get'], $this->topics());
        $this->assertSame('/home/', IPS_GetProperty($this->bridge, 'MQTTBaseTopic'));
    }

    public function testBaseAliasProtectsLocalBindingsForScenesAndExplicitCommands(): void
    {
        $this->instance(self::DEVICE, ['MQTTTopic' => 'Desk', 'IEEE' => self::A], '/home');
        $this->instance(self::GROUP, ['MQTTTopic' => 'Lights', 'GroupId' => 14], 'home/');
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $this->client->publications = [];
        $this->assertFalse(@$bridge->CommandExt('bridge/request/group/add', '{"friendly_name":"Desk"}'));
        $this->inventory([self::B => 'Desk'], [15 => 'Lights']);
        $this->assertFalse(@$bridge->RecallScene('Desk', 1));
        $this->assertFalse(@$bridge->CommandExt('Lights/set', '{"state":"ON"}'));
        $this->assertSame([], $this->topics());
    }

    #[DataProvider('baseAliases')]
    public function testBaseAliasRejectsAmbiguousBridgesUntilResolved(string $base): void
    {
        $this->inventory([self::A => 'Desk']);
        $id = $this->target('Desk');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->receive($id, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'OFF']);
        $variable = IPS_GetObjectIDByIdent('state', $id);
        $second = $this->instance(self::BRIDGE, base: $base);
        $this->client->publications = [];
        $this->assertFalse(@$device->Command('set', '{"state":"ON"}'));
        $this->assertFalse(@$device->CommandExt('Desk/get', '{"state":""}'));
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $this->assertFalse(@$bridge->RecallScene('Desk', 1));
        $this->assertFalse(@$bridge->CommandExt('bridge/request/group/add', '{"friendly_name":"Other"}'));
        $this->assertSame('unavailable', $device->RequestGet(['state' => ''], 250)['status']);
        $this->receive($id, 'home/Desk', ['state' => 'ON']);
        $this->assertFalse(GetValue($variable));
        $this->assertSame([], $this->topics());
        IPS_DisconnectInstance($second);
        IPS_SetProperty($second, 'MQTTBaseTopic', 'Home');
        IPS_ApplyChanges($second);
        IPS_ConnectInstance($second, $this->gateway);
        $this->client->publications = [];
        $this->assertTrue($device->SendSetCommand(['state' => 'ON']));
        $this->assertSame(['home/Desk/set'], $this->topics());
    }

    public function testBridgeConflictWarnsBothBridgesDeviceAndGroupWithoutChangingValues(): void
    {
        $this->inventory([self::A => 'Desk'], [14 => 'Lights']);
        $device = $this->target('Desk');
        $group = $this->target('Lights', true);
        $warning = static function (int $id): array
        {
            $form = json_decode(IPS\InstanceManager::getInstanceInterface($id)->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
            return array_column($form['elements'], null, 'name')['BridgeAssignmentWarning'];
        };
        IPS_SetName($this->bridge, 'Office & Hall');
        $this->assertFalse($warning($device)['visible']);
        $this->receive($device, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'OFF']);
        $this->receive($group, 'home/Lights', ['exposes' => [self::STATE], 'state' => 'OFF']);
        $this->receive($device, 'home/Desk/availability', ['state' => 'online']);
        $variable = IPS_GetObjectIDByIdent('state', $device);
        $groupState = IPS_GetObjectIDByIdent('state', $group);
        $availability = IPS_GetObjectIDByIdent('device_status', $device);
        $before = $this->backdate($variable);
        $previousGroup = $this->backdate($groupState);
        $previousAvailability = $this->backdate($availability);
        $second = $this->instance(self::BRIDGE, base: '/home/');
        IPS_SetName($second, 'Second bridge');
        foreach ([$this->bridge, $second, $device, $group] as $id) {
            $field = $warning($id);
            $this->assertTrue($field['visible']);
            foreach (['Office & Hall', 'Second bridge', '#' . $this->bridge, '#' . $second, '#' . $this->gateway, 'home'] as $part) {
                $this->assertStringContainsString($part, $field['caption']);
            }
        }
        $this->receive($device, 'home/Desk', ['state' => 'OFF']);
        $this->receive($device, 'home/Desk', ['state' => 'ON'], true);
        $this->receive($group, 'home/Lights', ['state' => 'ON']);
        $this->receive($device, 'home/Desk/availability', ['state' => 'offline']);
        $this->assertFalse(GetValue($variable));
        $this->assertSame($before, IPS_GetVariable($variable));
        $this->assertSame($previousGroup, IPS_GetVariable($groupState));
        $this->assertSame($previousAvailability, IPS_GetVariable($availability));

        IPS_SetProperty($second, 'MQTTBaseTopic', 'Home');
        IPS_ApplyChanges($second);
        foreach ([$this->bridge, $second, $device, $group] as $id) {
            $this->assertFalse($warning($id)['visible']);
        }
        $this->receive($device, 'home/Desk', ['state' => 'ON']);
        $this->receive($group, 'home/Lights', ['state' => 'ON']);
        $this->assertTrue(GetValue($groupState));
        $this->assertTrue(GetValue($variable));
    }

    public function testBaseAliasConfiguratorKeepsTheOriginalInstances(): void
    {
        $device = $this->instance(self::DEVICE, ['MQTTTopic' => 'Desk', 'IEEE' => self::A], 'home/');
        $group = $this->instance(self::GROUP, ['MQTTTopic' => 'Lights', 'GroupId' => 14], '/home');
        $this->inventory([self::A => 'NewDesk', self::B => 'Desk'], [14 => 'NewLights', 15 => 'Lights']);
        $config = IPS\InstanceManager::getInstanceInterface($this->instance(self::CONFIGURATOR, base: '//home/'));
        $form = json_decode($config->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $devices = array_column($form['actions'][0]['items'][0]['values'], 'instanceID', 'ieee_address');
        $groups = array_column($form['actions'][1]['items'][0]['values'], 'instanceID', 'ID');
        $this->assertSame($device, $devices[self::A] ?? null);
        $this->assertSame($group, $groups[14] ?? null);
        $this->assertSame(0, $devices[self::B] ?? null);
        $this->assertSame(0, $groups[15] ?? null);
        $this->assertSame('Desk', IPS_GetProperty($device, 'MQTTTopic'));
        $this->assertSame('Lights', IPS_GetProperty($group, 'MQTTTopic'));
    }

    public function testBaseAliasAddedDuringProbeStopsTheActualWrite(): void
    {
        $this->inventory([self::A => 'Desk']);
        $id = $this->target('Desk');
        $this->client->publications = [];
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($id): void
        {
            $this->instance(self::BRIDGE, base: '/home/');
            $this->receive($id, 'home/Desk/response/get', [
                'transaction' => $request['transaction'], 'status' => 'ok', 'data' => []
            ]);
        };
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->assertSame('unavailable', $device->RequestSet(['state' => 'ON'], 250)['status']);
        $this->assertSame(['home/Desk/request/get'], $this->topics());
    }

    public function testBaseAliasPreservesNumericZeroAndRejectsAnEmptyBase(): void
    {
        $bridge = $this->instance(self::BRIDGE, base: '/0/');
        $this->receive($bridge, '0/bridge/devices', [['friendly_name' => 'Desk', 'ieee_address' => self::B, 'type' => 'Router']]);
        $id = $this->instance(self::DEVICE, ['MQTTTopic' => 'Desk', 'IEEE' => self::A], '0');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $empty = IPS\InstanceManager::getInstanceInterface($this->instance(self::DEVICE, ['MQTTTopic' => 'Desk', 'IEEE' => self::A], '///'));
        $this->client->publications = [];
        $this->assertFalse(@$device->SendSetCommand(['state' => 'ON']));
        $this->assertFalse(@$empty->SendSetCommand(['state' => 'ON']));
        $this->assertSame([], $this->topics());
        $this->receive($bridge, '0/bridge/devices', [['friendly_name' => 'Desk', 'ieee_address' => self::A, 'type' => 'Router']]);
        $this->receive($id, '0/Desk', ['exposes' => [self::STATE], 'state' => 'ON']);
        $this->assertTrue(GetValue(IPS_GetObjectIDByIdent('state', $id)));
        $this->assertTrue($device->SendSetCommand(['state' => 'OFF']));
        $this->assertSame(['0/Desk/set'], $this->topics());
    }

    public function testBaseAliasKeepsInternalLevelsAndBridgeFreeInstallationsSeparate(): void
    {
        $other = $this->instance(self::BRIDGE, base: 'floor/home');
        $this->receive($other, 'floor/home/bridge/devices', []);
        $id = $this->instance(self::DEVICE, ['MQTTTopic' => 'Desk', 'IEEE' => self::A], '/floor//home/');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->client->publications = [];
        $this->assertTrue($device->Command('right/set', '{"state":"ON"}'));
        $this->assertSame(['floor//home/Desk/right/set'], $this->topics());
        $bridge = $this->instance(self::BRIDGE, base: 'floor//home');
        $this->receive($bridge, 'floor//home/bridge/devices', []);
        $this->client->publications = [];
        $this->assertFalse(@$device->SendSetCommand(['state' => 'ON']));
        $this->assertSame([], $this->topics());
    }

    public static function gatewayBases(): iterable
    {
        yield 'same spelling' => ['home'];
        yield 'same effective base' => ['/home/'];
    }

    #[DataProvider('gatewayBases')]
    public function testForeignGatewayCannotChangeTheDestinationForTheSameBase(string $base): void
    {
        $this->inventory([self::B => 'Desk']);
        $other = IPS_CreateInstance(self::CLIENT);
        IPS_ApplyChanges($other);
        $bridge = $this->instance(self::BRIDGE, gateway: $other);
        $this->receive($bridge, 'home/bridge/devices', [['friendly_name' => 'Desk', 'ieee_address' => self::A, 'type' => 'Router']]);
        $id = $this->instance(self::DEVICE, ['MQTTTopic' => 'Desk', 'IEEE' => self::A], $base, gateway: $other);
        $otherClient = IPS\InstanceManager::getInstanceInterface($other);
        $otherClient->publications = [];
        $this->client->publications = [];
        $this->assertTrue(IPS\InstanceManager::getInstanceInterface($id)->SendSetCommand(['state' => 'ON']));
        $this->assertSame(['home/Desk/set'], array_column($otherClient->publications, 'Topic'));
        $this->receive($bridge, 'home/bridge/devices', []);
        $this->assertFalse(@IPS\InstanceManager::getInstanceInterface($id)->SendSetCommand(['state' => 'OFF']));
        $this->assertSame(['home/Desk/set'], array_column($otherClient->publications, 'Topic'));
        $this->assertSame([], $this->topics());
    }

    public function testConfirmedDeviceWriteCannotSwitchAGroupEvenIfItAcknowledges(): void
    {
        $this->inventory([self::A => 'Desk']);
        $id = $this->target('Desk');
        $this->answerAs($id, 'Desk');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->assertSame('ok', $device->RequestGet(['state' => ''], 250)['status']);
        $this->inventory([], [8 => 'Desk']);
        $this->client->publications = [];
        $result = @$device->RequestSet(['state' => 'OFF'], 250);
        $this->assertSame([], $this->topics());
        $this->assertContains($result['status'], ['invalid', 'unavailable']);
    }

    public function testInterviewEndpointChangeBlocksOldDeviceAndBindingRoutes(): void
    {
        $device = IPS\InstanceManager::getInstanceInterface($this->target('Desk'));
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $row = ['friendly_name' => 'Desk', 'ieee_address' => self::A, 'type' => 'Router'];
        $report = function (string $state, array $endpoints) use ($row): void
        {
            $this->report('devices', [$row + ['interview_state' => $state, 'endpoints' => $endpoints],
                ['friendly_name' => 'Lamp', 'ieee_address' => self::B, 'type' => 'Router']]);
        };
        $report('SUCCESSFUL', [1 => ['name' => 'left']]);
        $this->assertTrue($device->Command('1/set', '{"state":"ON"}'));
        $this->assertSame(['home/Desk/1/set'], $this->topics());
        $this->client->publications = [];
        foreach (['IN_PROGRESS', 'FAILED'] as $state) {
            $report($state, []);
            $this->assertFalse($device->Command('1/set', '{"state":"ON"}'));
            $this->assertFalse($device->CommandExt('bridge/request/device/bind', '{"from":"Desk","from_endpoint":"1","to":"Lamp"}'));
        }
        $report('SUCCESSFUL', []);
        $this->assertFalse($device->Command('1/set', '{"state":"ON"}'));
        $report('SUCCESSFUL', [2 => ['name' => 'left']]);
        $this->assertFalse($device->Command('1/set', '{"state":"ON"}'));
        $this->assertFalse($device->CommandExt(self::A . '/1/get', '{"state":""}'));
        $this->assertFalse($bridge->BindWithOptions('Desk', 'Lamp', 'genOnOff', false, '1'));
        $this->assertFalse($bridge->UnbindWithOptions('Lamp', 'Desk', 'genOnOff', false, '', '1'));
        $this->assertFalse($device->CommandExt('bridge/request/device/unbind', '{"from":"Lamp","to":"Desk","to_endpoint":1}'));
        $this->assertFalse($device->CommandExt('bridge/request/device/bind', '{"from":"Desk/1","to":"Lamp"}'));
        $this->assertFalse($device->CommandExt('bridge/request/device/reporting/configure', '{"id":"Desk","endpoint":1}'));
        $this->assertFalse($device->CommandExt('bridge/request/group/members/add', '{"group":"Room","device":"Desk","endpoint":1}'));
        $this->assertSame([], $this->topics());
        $this->assertTrue($device->Command('2/set', '{"state":"ON"}'));
        $this->assertTrue($device->Command('left/set', '{"state":"ON"}'));
        $this->assertTrue($device->CommandExt('bridge/request/device/bind', '{"from":"Desk","from_endpoint":"2","to":"Lamp"}'));
        $this->assertSame(['home/Desk/2/set', 'home/Desk/left/set', 'home/bridge/request/device/bind'], $this->topics());
        $this->assertSame([2], array_keys(json_decode($bridge->GetCachedDeviceEndpoints('Desk'), true)));
    }

    public function testExplicitEndpointTargetIsAllowedWhenItMatchesTheDevice(): void
    {
        $this->inventory([self::A => 'Desk']);
        $device = IPS\InstanceManager::getInstanceInterface($this->target('Desk'));
        $this->client->publications = [];
        $this->assertTrue($device->Command('right/set', '{"state":"ON"}'));
        $this->assertTrue($device->Command('left/set', '{"state_right":"OFF"}'));
        $this->assertSame(['home/Desk/right/set', 'home/Desk/left/set'], $this->topics());
        $this->assertSame(['state_right' => 'OFF'], $this->payload(1));
    }

    public static function rejectedInfoTargets(): iterable
    {
        yield 'changed IEEE' => [false, [self::B => 'Desk'], [], 'andere IEEE-Adresse'];
        yield 'changed group ID' => [true, [], [15 => 'Desk'], 'andere Gruppen-ID'];
        yield 'renamed device' => [false, [self::A => 'NewDesk'], [], 'anderes MQTT-Topic'];
        yield 'renamed group' => [true, [], [14 => 'NewDesk'], 'anderes MQTT-Topic'];
        yield 'missing device' => [false, [], [], 'fehlt in der Geräteliste'];
        yield 'missing group' => [true, [], [], 'fehlt in der Gruppenliste'];
        yield 'device replaced by group' => [false, [], [14 => 'Desk'], 'gehört zu einer Gruppe'];
        yield 'group replaced by device' => [true, [self::A => 'Desk'], [], 'gehört zu einem Gerät'];
        yield 'duplicate topic' => [false, [self::A => 'Desk'], [14 => 'Desk'], 'MQTT-Topic ist mehrdeutig'];
        yield 'ambiguous IEEE alias' => [false, [self::A => 'Desk', self::B => self::A], [], 'IEEE-Adresse ist mehrdeutig'];
        yield 'ambiguous group ID' => [true, [self::A => '14'], [14 => 'Desk'], 'Gruppen-ID ist mehrdeutig'];
    }

    #[DataProvider('rejectedInfoTargets')]
    public function testInfoRejectionExplainsTheMismatchWithoutPublishing(bool $group, array $devices, array $groups, string $reason): void
    {
        $id = $this->target('Desk', $group);
        $this->inventory($devices, $groups);
        $this->assertInfoRejection($id, $group, $reason);
    }

    public function testInfoRejectionExplainsAmbiguousNameWhenUsingIeee(): void
    {
        $id = $this->target(self::A);
        $this->inventory([self::A => 'Desk'], [14 => 'Desk']);
        $this->assertInfoRejection($id, false, 'Friendly Name ist mehrdeutig');
    }

    public function testInfoRejectionExplainsParentTopicWithoutDeviceList(): void
    {
        $id = $this->target('Desk/Lamp');
        $this->report('groups', [['friendly_name' => 'Desk', 'id' => 14, 'members' => []]]);
        $this->assertInfoRejection($id, false, 'übergeordnete MQTT-Topic');
    }

    public function testInfoRejectionExplainsAmbiguousBridge(): void
    {
        $id = $this->target('Desk');
        $this->instance(self::BRIDGE);
        $this->assertInfoRejection($id, false, 'Mehrere Bridges');
    }

    #[DataProvider('rejectedInfoTargets')]
    public function testRoutingDebugExplainsBlockedSwitchAndReports(bool $group, array $devices, array $groups, string $reason): void
    {
        $id = $this->target('Desk', $group);
        $instance = IPS\InstanceManager::getInstanceInterface($id);
        $this->receive($id, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'OFF']);
        $variable = IPS_GetObjectIDByIdent('state', $id);
        $this->inventory($devices, $groups);
        $this->client->publications = [];
        $before = \count(IPS\DebugServer::getDebugMessages($id));
        $instance->RequestAction('state', true);
        $this->assertRejectionDebug($id, $before, 'MQTT-Versand', $reason);
        $info = $group ? 'getGroupInfo' : 'getDeviceInfo';
        foreach (['Desk', 'Desk/availability', 'SymconExtension/response/' . $info . '/Desk'] as $topic) {
            $before = \count(IPS\DebugServer::getDebugMessages($id));
            $this->receive($id, 'home/' . $topic, ['state' => $topic === 'Desk/availability' ? 'offline' : 'ON', 'note' => 'private-data']);
            $this->assertRejectionDebug($id, $before, 'MQTT-Empfang', $reason);
        }
        $this->assertFalse(GetValue($variable));
        $this->assertFalse(@IPS_GetObjectIDByIdent('device_status', $id));
        $this->assertSame([], $this->topics());
    }

    public function testRoutingDebugForConfirmedAndExplicitCommandsAndRecovery(): void
    {
        $id = $this->target('Desk');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->inventory([self::B => 'Desk']);
        $this->client->publications = [];
        $before = \count(IPS\DebugServer::getDebugMessages($id));
        $this->assertSame('unavailable', $device->RequestSet(['state' => 'ON'], 250)['status']);
        $this->assertRejectionDebug($id, $before, 'MQTT-Versand', 'andere IEEE-Adresse');
        $before = \count(IPS\DebugServer::getDebugMessages($id));
        $this->assertFalse($device->CommandExt('Desk/set', '{"state":"ON"}'));
        $this->assertRejectionDebug($id, $before, 'MQTT-Versand', 'andere IEEE-Adresse');
        $this->assertSame([], $this->topics());

        $this->inventory([self::A => 'Desk']);
        $before = \count(IPS\DebugServer::getDebugMessages($id));
        $this->assertTrue($device->SendSetCommand(['state' => 'ON']));
        $this->receive($id, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'ON']);
        $this->assertTrue(GetValue(IPS_GetObjectIDByIdent('state', $id)));
        $messages = array_column(\array_slice(IPS\DebugServer::getDebugMessages($id), $before), 'Message');
        $this->assertNotContains('MQTT-Versand', $messages);
        $this->assertNotContains('MQTT-Empfang', $messages);
    }

    public static function unsafeTargets(): iterable
    {
        yield 'renamed device replaced' => [false, 'Desk', [self::A => 'NewDesk', self::B => 'Desk'], []];
        yield 'removed device replaced by group' => [false, 'Desk', [], [15 => 'Desk']];
        yield 'removed group replaced by device' => [true, 'Desk', [self::B => 'Desk'], []];
        yield 'renamed group replaced' => [true, 'Desk', [], [14 => 'NewDesk', 15 => 'Desk']];
        yield 'device fell back to parent group' => [false, 'Room/Lamp', [], [8 => 'Room']];
        yield 'group fell back to parent group' => [true, 'Room/Lamp', [], [8 => 'Room']];
        yield 'renamed child became endpoint' => [false, 'Desk/right', [self::A => 'NewDesk', self::B => 'Desk'], []];
        yield 'retired IEEE became a name' => [false, self::A, [self::B => self::A], []];
        yield 'group ID now resolves to a device' => [true, '14', [self::B => '14'], [14 => 'Lights']];
    }

    #[DataProvider('unsafeTargets')]
    public function testClassicCommandsRejectAChangedRecipient(bool $group, string $name, array $devices, array $groups): void
    {
        $id = $this->target($name, $group);
        $instance = IPS\InstanceManager::getInstanceInterface($id);
        $this->receive($id, 'home/' . $name, ['exposes' => [self::STATE], 'state' => 'OFF']);
        $this->inventory($devices, $groups);
        $this->client->publications = [];
        $sent = [
            @$instance->SendSetCommand(['state' => 'TOGGLE']),
            @$instance->SendGetCommand(),
            @$instance->ReadValue('state'),
            @$instance->Command('set', '{"state":"ON"}')
        ];
        $this->assertSame([], $this->topics());
        $this->assertSame([false, false, false, false], $sent);
    }

    #[DataProvider('targets')]
    public function testActionsCannotSwitchTheReplacementOrWriteALocalValue(bool $group): void
    {
        $id = $this->target('Desk', $group);
        $instance = IPS\InstanceManager::getInstanceInterface($id);
        $this->receive($id, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'OFF']);
        $variable = IPS_GetObjectIDByIdent('state', $id);
        $this->inventory($group ? [] : [self::B => 'Desk'], $group ? [15 => 'Desk'] : []);
        $before = $this->backdate($variable);
        $this->client->publications = [];
        @$instance->RequestAction('state', true);
        // Historisches true von WriteValue* bestätigt nur den Aufruf von RequestAction.
        $this->assertTrue(@$instance->WriteValueBoolean('state', true));
        $this->assertSame([], $this->topics());
        $this->assertSame($before, IPS_GetVariable($variable));
    }

    public function testDeviceCannotProbeOrReadAGroupUsingItsPreviousName(): void
    {
        $id = $this->target('Desk');
        $this->inventory([self::A => 'NewDesk'], [15 => 'Desk']);
        $this->answerAs($id, 'Desk');
        $this->client->publications = [];
        $result = @IPS\InstanceManager::getInstanceInterface($id)->RequestGet(['state' => ''], 250);
        $this->assertSame([], $this->topics());
        $this->assertContains($result['status'], ['invalid', 'unavailable']);
    }

    public function testRemovedChildDoesNotTurnASceneIntoAGroupCommand(): void
    {
        $this->target('Room/Lamp');
        $this->inventory([self::A => 'Room/Lamp'], [8 => 'Room']);
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $this->client->publications = [];
        $this->assertTrue($bridge->RecallScene('Room/Lamp', 3));
        $this->assertSame(['home/Room/Lamp/set'], $this->topics());
        $this->assertSame(['scene_recall' => 3], $this->payload(0));
        $this->inventory([], [8 => 'Room']);
        $this->client->publications = [];
        $sent = @$bridge->RecallScene('Room/Lamp', 3);
        $this->assertSame([], $this->topics());
        $this->assertFalse($sent);
    }

    public static function conflictingPaths(): iterable
    {
        yield 'group request is another stable target' => [true, 'request/set', 'Desk/request'];
        yield 'attribute in request' => [false, 'request/set/state', 'Desk/request'];
        yield 'endpoint in request' => [false, 'left/request/set', 'Desk/left/request'];
        yield 'exact name shadows endpoint' => [false, 'right/set', 'Desk/right'];
        yield 'redundant slashes' => [false, '/right/set/', 'Desk/right'];
    }

    #[DataProvider('conflictingPaths')]
    public function testRelativeCommandMustStayOnTheCallingInstance(bool $group, string $path, string $other): void
    {
        $this->report('info', ['version' => '2.14.4']);
        $this->inventory([self::B => $other] + ($group ? [] : [self::A => 'Desk']), $group ? [14 => 'Desk'] : []);
        $id = $this->target('Desk', $group);
        $instance = IPS\InstanceManager::getInstanceInterface($id);
        $this->client->publications = [];
        $before = \count(IPS\DebugServer::getDebugMessages($id));
        $sent = @$instance->Command($path, '{"state":"ON"}');
        $this->assertRejectionDebug($id, $before, 'MQTT-Versand', $group || $path === 'left/request/set' ? 'relativen Befehls' : 'Endpunkt-Topic');
        $this->assertSame([], $this->topics());
        $this->assertFalse($sent);
    }

    public function testExplicitDestinationsAndEndpointPayloadsRemainUnchanged(): void
    {
        $this->inventory([self::A => 'Desk', self::B => 'Floor/Other']);
        $device = IPS\InstanceManager::getInstanceInterface($this->target('Desk'));
        $this->client->publications = [];
        $this->assertTrue($device->Command('2/set', '{"state":"ON"}'));
        $this->assertTrue($device->Command('set', '{"state_left":"OFF","state_right":"ON"}'));
        $this->assertTrue($device->CommandExt('/Floor/Other/get', '{"state":""}'));
        $this->assertTrue($device->CommandExt(self::B . '/2/set', '{"state":"OFF"}'));
        $this->assertTrue($device->CommandExt('bridge/request/health_check', '{}'));
        $this->assertTrue($device->CommandExt('SymconExtension/lists/request/getGroups', '{}'));
        $this->assertSame([
            'home/Desk/2/set', 'home/Desk/set', 'home/Floor/Other/get', 'home/' . self::B . '/2/set',
            'home/bridge/request/health_check', 'home/SymconExtension/lists/request/getGroups'
        ], $this->topics());
        $this->assertSame(['state_left' => 'OFF', 'state_right' => 'ON'], $this->payload(1));
        $this->assertSame(['state' => ''], $this->payload(2));
        $this->assertSame(['state' => 'OFF'], $this->payload(3));
    }

    public function testExplicitTopicDoesNotFallBackToParentGroupAfterRemoval(): void
    {
        $id = $this->target('Room/Lamp');
        $this->inventory([], [8 => 'Room']);
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->client->publications = [];
        $sent = @$device->CommandExt('Room/Lamp/set', '{"state":"TOGGLE"}');
        $this->assertSame([], $this->topics());
        $this->assertFalse($sent);
    }

    public function testIeeeRequestAcceptsTheKnownFriendlyNameAsResponseTopic(): void
    {
        $this->inventory([self::A => 'NewDesk']);
        $id = $this->target(self::A);
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->answerAs($id, 'NewDesk');
        $this->client->publications = [];
        $result = $device->RequestSet(['state' => 'TOGGLE'], 250);
        $this->assertSame(['home/' . self::A . '/request/get', 'home/' . self::A . '/request/set'], $this->topics());
        $this->assertSame('ok', $result['status']);
        $this->assertSame('TOGGLE', $this->payload(1)['state']);
    }

    public function testOwnerChangeInsideProbeCannotAuthorizeThePendingWriteOrFallback(): void
    {
        $this->inventory([self::A => 'Desk']);
        $id = $this->target('Desk');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->client->publications = [];
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($id): void
        {
            $this->inventory([self::B => 'Desk']);
            $this->receive($id, 'home/Desk/response/get', $request + ['status' => 'ok', 'data' => []]);
        };
        $this->assertSame('unavailable', @$device->RequestSet(['state' => 'TOGGLE'], 250)['status']);
        $this->assertSame(['home/Desk/request/get'], $this->topics());
    }

    public function testEmptyListAndDuplicateOwnersBlockBothCommandsAndStateUntilRecovery(): void
    {
        $id = $this->target('Desk');
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->receive($id, 'home/Desk', ['exposes' => [self::STATE], 'state' => 'OFF']);
        $variable = IPS_GetObjectIDByIdent('state', $id);
        $before = $this->backdate($variable);
        $this->client->publications = [];
        foreach ([[], [self::A => 'Desk', self::B => 'Desk'], [self::B => 'Desk', self::A => 'Desk'], [self::A => 'NewDesk']] as $list) {
            $this->inventory($list);
            $this->assertFalse(@$device->CommandExt('Desk/set', '{"state":"ON"}'));
            $this->assertFalse(@$device->ReadValue('state'));
            $this->receive($id, 'home/Desk', ['state' => 'ON']);
            $this->assertSame($before, IPS_GetVariable($variable));
        }
        $this->assertSame([], $this->topics());
        $this->inventory([self::A => 'Desk']);
        $this->assertTrue($device->ReadValue('state'));
        $this->assertSame(['home/Desk/get'], $this->topics());
    }

    public function testFreeEndpointDoesNotInheritRemovedChildOrReassignedParent(): void
    {
        $this->target('Desk/right');
        $this->instance(self::DEVICE, ['MQTTTopic' => 'Desk', 'IEEE' => self::B]);
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $this->inventory([self::B => 'Desk']);
        $this->client->publications = [];
        $this->assertFalse(@$bridge->CommandExt('Desk/right/set', '{"state":"ON"}'));
        $this->assertTrue($bridge->CommandExt('Desk/left/set', '{"state":"ON"}'));
        $this->inventory([self::A => 'Desk']);
        $this->assertFalse(@$bridge->CommandExt('Desk/left/set', '{"state":"OFF"}'));
        $this->assertFalse(@$bridge->RecallScene('Desk', 1));
        $this->assertSame(['home/Desk/left/set'], $this->topics());
    }

    public function testIeeeFilterFollowsFreshNameAndIgnoresUnrelatedReplies(): void
    {
        $this->inventory([self::A => 'Old']);
        $id = $this->target(self::A);
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->inventory([self::A => 'Floor/New', self::B => 'Old']);
        $this->client->publications = [];
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($id, $device): void
        {
            $op = array_keys($request) === ['transaction'] ? 'get' : 'set';
            $topic = 'home/Floor/New/response/' . $op;
            $this->assertMatchesRegularExpression('~' . $device->GetReceiveDataFilter() . '~', json_encode(['Topic' => $topic], JSON_UNESCAPED_SLASHES));
            $this->receive($id, 'home/Old/response/' . $op, $request + ['status' => 'error']);
            $this->receive($id, $topic, $request + ['status' => 'ok', 'data' => []]);
        };
        $this->assertSame('ok', $device->RequestSet(['state' => 'OFF'], 250)['status']);
        $this->assertSame(['home/' . self::A . '/request/get', 'home/' . self::A . '/request/set'], $this->topics());
        $this->assertSame(self::A, IPS_GetProperty($id, 'MQTTTopic'));
    }

    public function testAnIeeeTopicAloneCannotFollowItsRetiredAddressToAnotherDevice(): void
    {
        $id = $this->instance(self::DEVICE, ['MQTTTopic' => self::A]);
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $this->inventory([self::B => self::A]);
        $this->client->publications = [];
        $this->assertFalse(@$device->SendSetCommand(['state' => 'ON']));
        $this->assertFalse(@$device->CommandExt(self::A . '/2/set', '{"state":"ON"}'));
        $this->receive($id, 'home/' . self::A, ['state' => 'ON', 'exposes' => [self::STATE]]);
        $this->assertFalse(@IPS_GetObjectIDByIdent('state', $id));
        $this->assertSame([], $this->topics());
    }

    public function testCollidingAvailabilityDoesNotBecomeAChildStateOrCachedParentStatus(): void
    {
        $this->inventory([self::A => 'Desk', self::B => 'Desk/availability']);
        $child = $this->instance(self::DEVICE, ['MQTTTopic' => 'Desk/availability', 'IEEE' => self::B]);
        $this->receive($child, 'home/Desk/availability', ['state' => 'ON', 'exposes' => [self::STATE]]);
        $state = IPS_GetObjectIDByIdent('state', $child);
        $before = $this->backdate($state);
        $offset = \count(IPS\DebugServer::getDebugMessages($child));
        $this->receive($child, 'home/Desk/availability', ['state' => 'offline']);
        $this->assertRejectionDebug($child, $offset, 'MQTT-Empfang', 'übergeordneten MQTT-Topics');
        $this->assertSame($before, IPS_GetVariable($state));
        $this->receive($this->bridge, 'home/Desk/availability', ['state' => 'offline']);
        $parent = $this->target('Desk');
        $offset = \count(IPS\DebugServer::getDebugMessages($parent));
        $this->receive($parent, 'home/Desk/availability', ['state' => 'offline']);
        $this->assertRejectionDebug($parent, $offset, 'MQTT-Empfang', 'Verfügbarkeits-Topic');
        $instance = IPS\InstanceManager::getInstanceInterface($parent);
        (new ReflectionMethod($instance, 'SynchronizeDeviceAvailability'))->invoke($instance);
        $this->assertFalse(@IPS_GetObjectIDByIdent('device_status', $parent));
    }

    public function testRelativeCustomSuffixDoesNotFollowAReassignedOwner(): void
    {
        $device = IPS\InstanceManager::getInstanceInterface($this->target('Desk'));
        $this->inventory([self::B => 'Desk']);
        $this->client->publications = [];
        $this->assertFalse(@$device->Command('custom', '{"action":"go"}'));
        $this->assertTrue($device->CommandExt('Other/custom', '{"action":"go"}'));
        $this->assertSame(['home/Other/custom'], $this->topics());
    }

    public static function unsafeNames(): iterable
    {
        foreach ([
            'bridge', 'bridge/Floor', 'CoOrDiNaToR', 'A/request ', 'A/get/Lamp', 'A/set', 'A/01',
            '/A', 'A/', 'A/+', 'A/#', "A\x01B", "A\u{2028}B", "A\u{2029}B", '   ',
            'SymconExtension/lists/response/getGroups'
        ] as $name) {
            yield 'name ' . json_encode($name, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) => ['device/rename', $name];
        }
        yield 'case-insensitive bridge operation' => ['device/RENAME', 'A/request'];
        yield 'group rename' => ['group/rename', 'A/request '];
        yield 'group creation' => ['group/add', 'bridge/Floor'];
    }

    #[DataProvider('unsafeNames')]
    public function testUnsafeNameCannotBeAssignedThroughFreeBridgeTopic(string $operation, string $name): void
    {
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $payload = $operation === 'group/add' ? ['friendly_name' => $name] : ['from' => 'Old', 'to' => $name];
        $sent = @$bridge->CommandExt('bridge/request/' . $operation, json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertSame([], $this->topics());
        $this->assertFalse($sent);
    }

    public static function collisions(): iterable
    {
        foreach (['request', 'response', 'availability'] as $suffix) {
            foreach (self::targets() as $existing => [$isGroup]) {
                foreach (self::targets() as $new => [$addGroup]) {
                    $pair = $existing . ' to ' . $new . ' ' . $suffix;
                    yield $pair . ' child first' => [$isGroup, $addGroup, 'Room/' . $suffix, 'Room'];
                    yield $pair . ' parent first' => [$isGroup, $addGroup, 'Room', 'Room/' . $suffix];
                }
            }
        }
    }

    #[DataProvider('collisions')]
    public function testNameAssignmentChecksBothDirections(bool $isGroup, bool $addGroup, string $existing, string $new): void
    {
        $this->inventory($isGroup ? [self::A => 'Old'] : [self::A => 'Old', self::B => $existing], $isGroup ? [15 => $existing] : []);
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $this->client->publications = [];
        $sent = $addGroup
            ? @$bridge->CommandExt('bridge/request/group/add', json_encode(['friendly_name' => $new], JSON_THROW_ON_ERROR))
            : @$bridge->CommandExt('bridge/request/device/rename', json_encode(['from' => 'Old', 'to' => $new], JSON_THROW_ON_ERROR));
        $this->assertSame([], $this->topics());
        $this->assertFalse($sent);
    }

    public function testNameAssignmentCoversTypedAndRelativeCommandsWithoutPublishing(): void
    {
        $this->inventory([self::A => 'Room', self::B => 'Desk'], [14 => 'Hall']);
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $device = IPS\InstanceManager::getInstanceInterface($this->target('bridge'));
        $group = IPS\InstanceManager::getInstanceInterface($this->target('Hall', true));
        $this->client->publications = [];
        $this->assertFalse(@$bridge->RenameDevice('Desk', 'Hall/response'));
        $this->assertFalse(@$bridge->RenameGroup('Hall', 'Room/availability'));
        $this->assertFalse(@$bridge->CreateGroup('Desk'));
        $this->assertFalse(@$device->Command('request/group/add', '{"friendly_name":"Room/availability"}'));
        $this->assertFalse(@$group->CommandExt('bridge/request/GROUP/RENAME', '{"from":14,"to":"Desk/response"}'));
        $this->assertSame([], $this->topics());
    }

    public function testNameAssignmentExcludesOnlyTheActualSourceOfARepair(): void
    {
        $this->inventory([self::A => 'Room/response', self::B => 'Desk'], [14 => 'Hall/request']);
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $this->client->publications = [];
        foreach ([
            ['device/rename', ['from' => 'Desk', 'to' => 'Room']],
            ['device/rename', ['from' => self::A, 'last' => true, 'to' => 'Room']],
            ['group/rename', ['from' => 'Room/response', 'to' => 'Room']],
            ['group/add', ['from' => 'Hall/request', 'friendly_name' => 'Hall']],
            ['group/add', ['friendly_name' => self::A]],
            ['group/add', ['friendly_name' => '14']]
        ] as [$operation, $payload]) {
            $this->assertFalse(@$bridge->CommandExt('bridge/request/' . $operation, json_encode($payload, JSON_THROW_ON_ERROR)));
        }
        $this->assertSame([], $this->topics());
        foreach ([
            ['device/rename', ['from' => self::A, 'to' => 'Room']],
            ['device/rename', ['from' => 'Room/response', 'to' => 'Room']],
            ['group/rename', ['from' => 14, 'to' => 'Hall']],
            ['group/rename', ['from' => 'Hall/request', 'to' => 'Hall']]
        ] as $index => [$operation, $payload]) {
            $this->assertTrue($bridge->CommandExt('bridge/request/' . $operation, json_encode($payload, JSON_THROW_ON_ERROR)));
            $this->assertSame($payload, $this->payload($index));
        }
    }

    public function testNameAssignmentCannotExemptTwoEntriesWithTheSameOldName(): void
    {
        $this->inventory([self::A => 'Room/response', self::B => 'Room/response']);
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $this->client->publications = [];
        $this->assertFalse(@$bridge->CommandExt('bridge/request/device/rename', '{"from":"Room/response","to":"Room"}'));
        $this->assertSame([], $this->topics());
    }

    public function testNameAssignmentUsesScopedLocalFallbackOnlyForMissingLists(): void
    {
        $this->target('Local', true);
        $this->instance(self::DEVICE, ['MQTTTopic' => 'Foreign'], 'other');
        $this->instance(self::GROUP, ['MQTTTopic' => 'Separate', 'GroupId' => 8], 'home', IPS_CreateInstance(self::CLIENT));
        $this->report('devices', [['ieee_address' => self::A, 'friendly_name' => 'Room', 'type' => 'Router']]);
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $this->client->publications = [];
        $this->assertFalse(@$bridge->CommandExt('bridge/request/group/add', '{"friendly_name":"Local/availability"}'));
        $this->assertFalse(@$bridge->CommandExt('bridge/request/group/add', '{"friendly_name":"Room/response"}'));
        $this->assertSame([], $this->topics());
        $this->report('groups', []);
        foreach (['Local', 'Foreign', 'Separate', 'room'] as $name) {
            $this->assertTrue($bridge->CommandExt('bridge/request/group/add', json_encode(['friendly_name' => $name . '/response'], JSON_THROW_ON_ERROR)));
        }
    }

    public function testNameAssignmentHandlesWhitespaceReservedPathsAndUnrelatedTopics(): void
    {
        $this->inventory([self::A => 'Room']);
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $this->client->publications = [];
        foreach ([null, 0, [], '', "\u{FEFF}bridge", "A/request\u{00A0}", "A\u{FDD0}", "A\u{FFFF}", 'Room/response ',
            'SymconExtension/request/lamp', 'SymconExtension/response', 'SymconExtension/lists/request/getDevices'] as $name) {
            $this->assertFalse(@$bridge->CommandExt('bridge/request/group/add', json_encode(['friendly_name' => $name], JSON_THROW_ON_ERROR)));
        }
        $this->assertSame([], $this->topics());
        $this->assertFalse(@$bridge->CommandExt('home/bridge/request/group/add', '{"friendly_name":"bridge"}'));
        $this->assertTrue($bridge->CommandExt('other/bridge/request/group/add', '{"friendly_name":"bridge"}'));
        $this->client->publications = [];
        $this->assertTrue($bridge->CommandExt('bridge/request/group/add', '{"friendly_name":"SymconExtension/other"}'));
        $this->assertTrue($bridge->CommandExt('bridge/request/group/add', '{"friendly_name":"Room/response/Lamp"}'));
        $this->assertTrue($bridge->CommandExt('custom/group/add', '{"friendly_name":"bridge"}'));
        $this->assertSame(['friendly_name' => 'bridge'], $this->payload(2));
    }

    public function testNameAssignmentWarningsShowBothSidesOnceAndKeepLocalProperties(): void
    {
        $this->inventory([self::A => 'Room', self::B => 'Other'], [14 => 'Room/response', 15 => 'Desk/availability']);
        $id = $this->target('Room');
        $this->target('Desk', true);
        $config = IPS\InstanceManager::getInstanceInterface($this->instance(self::CONFIGURATOR));
        $form = json_decode($config->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $labels = explode("\n", array_column($form['elements'], 'caption', 'name')['MQTTNameWarnings']);
        foreach (['Room', 'Room/response', 'Desk', 'Desk/availability'] as $name) {
            $this->assertCount(1, array_keys($labels, $name, true), $name);
        }
        $this->assertNotContains('Other', $labels);
        $this->assertSame('Room', IPS_GetProperty($id, 'MQTTTopic'));
        $this->assertSame(self::A, IPS_GetProperty($id, 'IEEE'));
    }

    public function testNameAssignmentWarningsDistinguishLocalGroupConflictsFromMirroredDevices(): void
    {
        $this->inventory([self::A => 'Desk', self::B => 'Hall']);
        $this->target('Desk');
        $this->target('Hall', true);
        $this->instance(self::DEVICE, ['MQTTTopic' => 'Room']);
        $this->instance(self::GROUP, ['MQTTTopic' => 'Room', 'GroupId' => 15]);
        $config = IPS\InstanceManager::getInstanceInterface($this->instance(self::CONFIGURATOR));
        $form = json_decode($config->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        $labels = explode("\n", array_column($form['elements'], 'caption', 'name')['MQTTNameWarnings']);
        $this->assertNotContains('Desk', $labels);
        $this->assertCount(1, array_keys($labels, 'Hall', true));
        $this->assertCount(1, array_keys($labels, 'Room', true));
    }

    public function testPublishedResponseBlocksOnlyTheCollidingClassicCommand(): void
    {
        $this->inventory([self::A => 'Room', self::B => 'Room/response']);
        $id = $this->target('Room');
        $this->answerAs($id, 'Room');
        $source = IPS\InstanceManager::getInstanceInterface($id);
        $this->assertSame('ok', $source->RequestSet(['state' => 'ON'], 250)['status']);
        $targetID = $this->instance(self::DEVICE, ['MQTTTopic' => 'Room/response', 'IEEE' => self::B]);
        $target = IPS\InstanceManager::getInstanceInterface($targetID);
        $other = IPS\InstanceManager::getInstanceInterface($this->instance(self::DEVICE, ['MQTTTopic' => 'Room/response'], 'other'));
        $this->client->publications = [];
        $this->assertTrue($other->SendSetCommand(['state' => 'OFF']));
        $this->assertSame(['other/Room/response/set'], $this->topics());
        $this->client->publications = [];
        $before = \count(IPS\DebugServer::getDebugMessages($targetID));
        $sent = @$target->SendSetCommand(['state' => 'OFF']);
        $this->assertRejectionDebug($targetID, $before, 'MQTT-Versand', 'Antwort-Topic');
        $this->assertSame([], $this->topics());
        $this->assertFalse($sent);
    }

    public function testStableResponseSuffixRetainsItsClassicCommands(): void
    {
        $this->report('info', ['version' => '2.14.4']);
        $this->inventory([self::A => 'Room/response', self::B => 'Room']);
        $device = IPS\InstanceManager::getInstanceInterface($this->target('Room/response'));
        $this->client->publications = [];
        $this->assertTrue($device->SendSetCommand(['state' => 'OFF']));
        $this->assertTrue($device->ReadValue('state'));
        $this->assertSame(['home/Room/response/set', 'home/Room/response/get'], $this->topics());
    }

    public function testSafeRenamesMayRepairOldNamesWithoutChangingCaseOrPath(): void
    {
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        foreach (['Bridge/Lamp', 'get', 'set/Lamp', 'request', 'response', '0', 'Room/Request', 'Room/request/Lamp', 'Küche/1/Lampe', 'Room/setting'] as $name) {
            $this->client->publications = [];
            $payload = ['from' => 'Old/request', 'to' => $name];
            $this->assertTrue($bridge->CommandExt('bridge/request/device/rename', json_encode($payload, JSON_THROW_ON_ERROR)), $name);
            $this->assertSame(['home/bridge/request/device/rename'], $this->topics());
            $this->assertSame($payload, $this->payload(0));
        }
    }

    private function assertInfoRejection(int $id, bool $group, string $reason): void
    {
        $this->client->publications = [];
        $before = \count(IPS\DebugServer::getDebugMessages($id));
        IPS\InstanceManager::getInstanceInterface($id)->RequestAction($group ? 'RefreshGroupInfo' : 'UpdateInfo', true);
        $this->assertSame([], $this->topics());
        $this->assertRejectionDebug($id, $before, 'LoadDeviceInfo', $reason);
    }

    private function assertRejectionDebug(int $id, int $before, string $category, string $reason): void
    {
        $messages = array_filter(
            \array_slice(IPS\DebugServer::getDebugMessages($id), $before),
            static fn (array $entry): bool => $entry['Message'] === $category
        );
        $this->assertCount(1, $messages);
        $data = reset($messages)['Data'];
        $this->assertStringContainsString($reason, $data);
        foreach (['Desk', self::A, self::B, 'private-data'] as $private) {
            $this->assertStringNotContainsString($private, $data);
        }
    }

    // Der Kernel-Stub hat nur Sekundenauflösung. Alte Zeitstempel machen auch
    // einen ungewollten Schreibzugriff mit identischem Wert ohne sleep() sichtbar.
    private function backdate(int $variable): array
    {
        $storage = new ReflectionProperty(IPS\VariableManager::class, 'variables');
        $all = $storage->getValue();
        $all[$variable]['VariableUpdated'] = 100;
        $all[$variable]['VariableChanged'] = 90;
        $storage->setValue(null, $all);
        return IPS_GetVariable($variable);
    }

    private function instance(string $module, array $properties = [], string $base = 'home', ?int $gateway = null): int
    {
        $id = IPS_CreateInstance($module);
        IPS_SetConfiguration($id, json_encode(['MQTTBaseTopic' => $base] + $properties, JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($id);
        IPS_ConnectInstance($id, $gateway ?? $this->gateway);
        if ($module === self::DEVICE || $module === self::GROUP) {
            IPS\InstanceManager::getInstanceInterface($id)->BUFFER_MQTT_SUSPENDED = false;
        }
        return $id;
    }

    private function target(string $name, bool $group = false): int
    {
        return $group
            ? $this->instance(self::GROUP, ['MQTTTopic' => $name, 'GroupId' => 14])
            : $this->instance(self::DEVICE, ['MQTTTopic' => $name, 'IEEE' => self::A]);
    }

    private function receive(int $id, string $topic, array $payload, bool $retained = false): void
    {
        IPS\InstanceManager::getInstanceInterface($id)->ReceiveData(json_encode([
            'Topic'   => $topic,
            'Payload' => bin2hex(json_encode($payload, JSON_THROW_ON_ERROR)),
            'Retain'  => $retained
        ], JSON_THROW_ON_ERROR));
    }

    private function report(string $suffix, array $payload, bool $retained = false): void
    {
        $this->receive($this->bridge, 'home/bridge/' . $suffix, $payload, $retained);
    }

    private function inventory(array $devices, array $groups = []): void
    {
        $rows = [];
        foreach ($devices as $ieee => $name) {
            $rows[] = ['friendly_name' => $name, 'ieee_address' => $ieee, 'type' => 'Router'];
        }
        $this->report('devices', $rows);
        $rows = [];
        foreach ($groups as $id => $name) {
            $rows[] = ['friendly_name' => $name, 'id' => $id, 'members' => []];
        }
        $this->report('groups', $rows);
    }

    private function topics(): array
    {
        return array_column($this->client->publications, 'Topic');
    }

    private function payload(int $index): array
    {
        return json_decode(hex2bin($this->client->publications[$index]['Payload']), true, flags: JSON_THROW_ON_ERROR);
    }

    // Zigbee2MQTT antwortet unter dem tatsächlichen Friendly Name, auch bei einer IEEE-Anfrage.
    private function answerAs(int $id, string $name): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($id, $name): void
        {
            $topic = $this->client->publications[array_key_last($this->client->publications)]['Topic'];
            $operation = str_ends_with($topic, '/get') ? 'get' : 'set';
            $this->receive($id, 'home/' . $name . '/response/' . $operation, [
                'transaction' => $request['transaction'], 'status' => 'ok', 'data' => []
            ]);
        };
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../Device/module.php';
require_once __DIR__ . '/ImouCompatibilityCases.php';
require_once __DIR__ . '/ConverterCompatibilityCases.php';
require_once __DIR__ . '/ConverterCommandCases.php';
require_once __DIR__ . '/DeviceUpdateCases.php';
require_once __DIR__ . '/UserCodeCases.php';
require_once __DIR__ . '/CompositeCommandCases.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper;

/** Nur der Geräteabruf ist synthetisch. Der MQTT-Client zeichnet auch Transaktionsproben auf. */
final class CompatibilityDevice extends Zigbee2MQTTDevice
{
    public array $definition = [];
    public array $writes = [];
    public ?array $debugLog = null;
    public array $notifications = [];

    public ?Closure $afterWrite = null;
    public ?Closure $duringInfoRequest = null;
    public bool $interruptAfterExposes = false;

    public array $directWrites = [];
    public string $lastTile = '';

    public ?string $downloadedIcon = null;
    public int $iconRequests = 0;

    public function replaceCompatibilityRecord(string $raw): void
    {
        $this->WriteAttributeString('DeviceCompatibility', $raw);
    }

    public function setModel(string $model): void
    {
        $this->WriteAttributeString('Model', $model);
    }

    public function restartWithEmptyBuffers(): void
    {
        foreach ($this->GetBufferList() as $name) {
            $this->SetBuffer($name, '');
        }
        $this->BUFFER_PROCESSING_MIGRATION = false;
        $this->ApplyChanges();
        $this->BUFFER_MQTT_SUSPENDED = false;
    }

    public function protect(int $variableID): void
    {
        $this->RegisterReference($variableID);
    }

    public function switches(): array
    {
        return $this->BuildMeteredSwitchTileData()['switches'];
    }

    public function tileType(): string
    {
        return $this->GetCustomTileType();
    }

    public function primary(): array
    {
        return $this->BuildSecurityTileData()['primary'];
    }

    public function refreshDefinition(): bool
    {
        return $this->UpdateDeviceInfo();
    }

    public function endpointDetails(): array
    {
        return $this->ReadAttributeArray(self::ATTRIBUTE_DEVICE_ENDPOINTS);
    }

    protected function LogMessage(string $Message, int $Type): bool
    {
        if ($Type === KL_NOTIFY) {
            $this->notifications[] = $Message;
        }
        return parent::LogMessage($Message, $Type);
    }

    protected function SendDebug(string $Message, string $Data, int $Format): bool
    {
        if ($this->debugLog !== null) {
            $this->debugLog[] = $Message . ' ' . $Data;
        }
        return parent::SendDebug($Message, $Data, $Format);
    }

    protected function DownloadDeviceIcon(string $url): ?string
    {
        $this->iconRequests++;
        return $this->downloadedIcon;
    }

    protected function UpdateCustomTileVisualizationValue(string $value): void
    {
        $this->lastTile = $value;
        parent::UpdateCustomTileVisualizationValue($value);
    }

    protected function WriteAttributeString(string $Name, string $Value): bool
    {
        if ($this->interruptAfterExposes && $Name === 'DeviceCompatibility' && str_contains($Value, '"pending":false')) {
            $this->interruptAfterExposes = false;
            return false;
        }
        return parent::WriteAttributeString($Name, $Value);
    }

    protected function LoadDeviceInfo(): array
    {
        $reply = $this->definition;
        if ($this->duringInfoRequest !== null) {
            ($this->duringInfoRequest)();
        }
        return $reply;
    }

    protected function SetValueDirect(string $ident, mixed $value): void
    {
        parent::SetValueDirect($ident, $value);
        $this->directWrites[] = $ident;
    }

    protected function SetValue(string $ident, mixed $value): bool
    {
        $ok = parent::SetValue($ident, $value);
        if ($ok) {
            $this->writes[] = $ident;
            if ($this->afterWrite !== null) {
                ($this->afterWrite)($ident);
            }
        }
        return $ok;
    }
}

#[Group('device-compatibility')]
final class DeviceCompatibilityTest extends TestCase
{
    use ImouCompatibilityCases;
    use ConverterCompatibilityCases;
    use ConverterCommandCases;
    use DeviceUpdateCases;
    use UserCodeCases;
    use CompositeCommandCases;

    private const IEEE = '0x00124b0000000001';
    private int $id;
    private int $gateway;
    private int $bridge;
    private CompatibilityDevice $device;
    private DiscoveryMqtt5Client $client;

    protected function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $this->gateway = IPS_CreateInstance('{7B0A22DD-3D1D-4812-A178-64F11B37A17D}');
        IPS_ApplyChanges($this->gateway);
        $this->client = IPS\InstanceManager::getInstanceInterface($this->gateway);
        $bridge = IPS_CreateInstance('{00160D82-9E2F-D1BD-6D0B-952F945332C5}');
        $this->bridge = $bridge;
        IPS_SetProperty($bridge, 'MQTTBaseTopic', 'lab');
        IPS_SetProperty($bridge, 'MQTTPublishQoS', 1);
        IPS_ApplyChanges($bridge);
        IPS_ConnectInstance($bridge, $this->gateway);
        $this->id = IPS\ObjectManager::registerObject(1);
        $module = IPS\ModuleLoader::getModule('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        IPS\InstanceManager::createInstance($this->id, array_replace($module, ['Class' => CompatibilityDevice::class]));
        $this->device = IPS\InstanceManager::getInstanceInterface($this->id);
        IPS_SetProperty($this->id, 'MQTTBaseTopic', 'lab');
        IPS_SetProperty($this->id, 'MQTTTopic', 'Desk');
        IPS_ApplyChanges($this->id);
        IPS_ConnectInstance($this->id, $this->gateway);
        $this->device->BUFFER_MQTT_SUSPENDED = false;
        $this->client->publications = [];
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $operation = array_keys($request) === ['transaction'] ? 'get' : 'set';
            $this->receive(['transaction' => $request['transaction'], 'status' => 'ok', 'data' => []], false, '/response/' . $operation);
        };
    }

    public static function sunricherModels(): iterable
    {
        yield 'Geräteformular' => ['SR-ZG9092A', false];
        yield 'Bridge' => ['SR-ZG9095B', true];
    }

    #[DataProvider('sunricherModels')]
    #[Group('ap9-regression')]
    public function testExistingBooleanKeepsItsDirectionAcrossMigrationAndRollback(string $model, bool $bridge): void
    {
        $this->install($model, self::childLock(true));
        $id = $this->variable('child_lock');
        foreach ([true, false, false, true] as $legacy) {
            $this->device->writes = [];
            $this->refresh(self::childLock($legacy), $bridge);
            $this->device->restartWithEmptyBuffers();
            $this->assertSame([], $this->device->writes);
            $this->assertSame($id, $this->variable('child_lock'));
            foreach (['UNLOCK' => true, 'LOCK' => false] as $token => $expected) {
                $this->receive(['child_lock' => $token]);
                $this->assertSame($expected, GetValue($id), $token);
            }
        }
        $this->assertSilent();
    }

    #[DataProvider('sunricherModels')]
    #[Group('ap9-regression')]
    public function testOldAutomationCannotReverseItsCommandAfterRefresh(string $model, bool $bridge): void
    {
        $this->install($model, self::childLock(true));
        $id = $this->variable('child_lock');
        RequestAction($id, true);
        $this->assertPublish(['child_lock' => 'UNLOCK']);
        $this->refresh(self::childLock(), $bridge);
        RequestAction($id, true);
        $this->assertPublish(['child_lock' => 'UNLOCK']);
        $this->device->WriteValueBoolean('child_lock', false);
        $this->assertPublish(['child_lock' => 'LOCK']);
    }

    #[Group('ap9-regression')]
    public function testUnknownHistoricalPolarityDoesNotAuthorizeBooleanWrite(): void
    {
        // Bestandsvariable ohne frühere Definition oder belegte Polarität.
        $id = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetParent($id, $this->id);
        IPS_SetIdent($id, 'child_lock');
        SetValue($id, true);
        $this->install('SR-ZG9092A', self::childLock());
        $this->assertSame($id, $this->variable('child_lock'));
        $this->assertTrue($this->device->WriteValueBoolean('child_lock', false));
        $this->assertSilent();
        $this->assertTrue(GetValue($id));
        $this->device->WriteValueString('child_lock', 'LOCK');
        $this->assertPublish(['child_lock' => 'LOCK']);
    }

    public function testFailedRefreshAndRepeatedReportsPreserveUserSettings(): void
    {
        $this->install('SR-ZG9095B', self::childLock());
        $id = $this->variable('child_lock');
        $action = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $action);
        $presentation = ['PRESENTATION' => VARIABLE_PRESENTATION_LEGACY, 'PROFILE' => '~Switch'];
        IPS_SetVariableCustomPresentation($id, $presentation);
        $this->receive(['child_lock' => 'LOCK']);
        $this->device->writes = [];
        unset($this->device->definition['exposes']);
        $this->assertSame('unavailable', $this->device->UpdateDeviceVariables($this->gateway, 'lab')['status']);
        $this->refresh(self::childLock(), true);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame([], $this->device->writes);
        $this->assertSame($id, $this->variable('child_lock'));
        $this->assertTrue(GetValue($id));
        $this->assertSame($presentation, IPS_GetVariable($id)['VariableCustomPresentation']);
        $this->assertSame($action, IPS_GetVariable($id)['VariableCustomAction']);
        $this->receive(['child_lock' => 'LOCK']);
        $this->receive(['child_lock' => 'LOCK']);
        $this->assertSame(['child_lock', 'child_lock'], $this->device->writes);
        $this->assertSilent();
    }

    public function testFloorSensorIsIndependentAndProgramPresetRemainsWritable(): void
    {
        $this->installMoes();
        $this->refresh(self::moes(true));
        $floor = $this->variable('floor_temperature');
        $air = $this->variable('local_temperature');
        $this->assertFalse(HasAction($floor));
        $this->receive(['floor_temperature' => 27, 'local_temperature' => 20]);
        $this->device->writes = [];
        foreach (['IN', 'AL', 'OU'] as $mode) {
            $this->receive(['sensor' => $mode]);
            RequestAction($this->variable('sensor'), $mode);
            $this->assertPublish(['sensor' => $mode]);
        }
        $this->receive(['floor_temperature' => null]);
        $this->assertSame(['sensor', 'sensor', 'sensor'], $this->device->writes);
        $this->assertEquals(27, GetValue($floor));
        $this->assertEquals(20, GetValue($air));
        RequestAction($this->variable('preset'), 'program');
        $this->assertPublish(['preset' => 'program']);
    }

    public function testOtherMoesVariantKeepsItsSchedule(): void
    {
        $this->installMoes(false);
        RequestAction($this->variable('program__weekdays_p1_hour'), 6);
        $this->assertPublish(['program' => ['weekdays_p1_hour' => 6]]);
        RequestAction($this->variable('max_temperature_limit'), 45);
        $this->assertPublish(['max_temperature_limit' => 45]);
    }

    #[Group('ap9-regression')]
    public function testAllObsoleteMoesActionsAreDisabledWithoutDeletingTheirObjects(): void
    {
        $this->installMoes();
        $keys = ['max_temperature_limit'];
        foreach (self::moes(false)[2]['features'] as $feature) {
            $keys[] = 'program__' . $feature['property'];
        }
        $ids = array_map($this->variable(...), $keys);
        $this->assertCount(37, array_filter($ids, 'HasAction'));
        $this->refresh(self::moes(true), true);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame($ids, array_map($this->variable(...), $keys));
        $this->assertSame([], array_values(array_filter($keys, fn ($key) => HasAction($this->variable($key)))));
        $this->refresh(self::moes(false));
        $this->assertSame($ids, array_map($this->variable(...), $keys));
        $this->assertCount(37, array_filter($ids, 'HasAction'));
    }

    #[Group('ap9-regression')]
    public function testCachedScheduleCannotRefreshRetiredFields(): void
    {
        $this->installMoes();
        $this->receive(['program' => ['weekdays_p1_hour' => 7], 'max_temperature_limit' => 45]);
        $this->refresh(self::moes(true));
        $this->device->writes = [];
        $this->receive(['program' => ['weekdays_p1_hour' => 9], 'max_temperature_limit' => 55, 'floor_temperature' => 26], true);
        $this->assertSame(['floor_temperature'], $this->device->writes);
        $this->assertEquals(7, GetValue($this->variable('program__weekdays_p1_hour')));
        $this->assertEquals(45, GetValue($this->variable('max_temperature_limit')));
    }

    public static function blockedRoutes(): iterable
    {
        foreach (['RequestAction', 'WriteValueInteger', 'SendSetCommand', 'Command', 'CommandExt', 'RequestSet', 'request/set'] as $route) {
            yield $route => [$route];
        }
    }

    #[Group('ap9-regression')]
    #[DataProvider('blockedRoutes')]
    public function testRetiredScheduleIsRejectedBeforeAnyPublication(string $route): void
    {
        $this->installMoes();
        $this->refresh(self::moes(true));
        $payload = ['sensor' => 'AL', 'program' => ['weekdays_p1_hour' => 6]];
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $result = match ($route) {
            'RequestAction'     => $this->device->RequestAction('program__weekdays_p1_hour', 6),
            'WriteValueInteger' => $this->device->WriteValueInteger('max_temperature_limit', 55),
            'SendSetCommand'    => $this->device->SendSetCommand($payload),
            'Command'           => $this->device->Command('set', $json),
            'CommandExt'        => $this->device->CommandExt('Desk/set', $json),
            'RequestSet'        => $this->device->RequestSet($payload, 500),
            'request/set'       => $this->device->Command('request/set', $json)
        };
        $this->assertSilent();
        $this->assertSame([], $this->device->writes);
        $this->assertSame(match ($route) {
            'RequestAction'     => null,
            'WriteValueInteger' => true,
            'RequestSet'        => ['status' => 'invalid', 'data' => []],
            default             => false
        }, $result);
    }

    public static function lockCommands(): iterable
    {
        yield 'verriegeln' => [true, 'LOCK'];
        yield 'entriegeln' => [false, 'UNLOCK'];
        yield 'explizit verriegeln' => ['LOCK', 'LOCK'];
        yield 'explizit entriegeln' => ['UNLOCK', 'UNLOCK'];
    }

    #[DataProvider('lockCommands')]
    #[Group('ap9-regression')]
    public function testNewYaleUsesLockTokensWithoutOptimisticConfirmation(bool|string $value, string $token): void
    {
        $this->installYale();
        $id = $this->variable('state');
        RequestAction($id, $value);
        $this->assertPublish(['state' => $token]);
        $this->assertSame(0, IPS_GetVariable($id)['VariableUpdated']);
        $this->assertSame(0, IPS_GetVariable($this->variable('lock_state'))['VariableUpdated']);
    }

    #[Group('ap9-regression')]
    public function testExistingYaleCannotStartUnlockingUntilExplicitlyEnabled(): void
    {
        $id = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetParent($id, $this->id);
        IPS_SetIdent($id, 'state');
        SetValue($id, true);
        $this->installYale();
        $this->assertSame($id, $this->variable('state'));
        $this->device->WriteValueBoolean('state', false);
        $this->assertSilent();
        $this->assertTrue(GetValue($id));
        $this->assertTrue($this->device->SendSetCommand(['state' => 'LOCK']));
        $this->assertPublish(['state' => 'LOCK']);
    }

    #[Group('ap9-regression')]
    public function testYaleRejectsTheBatteryEndpoint(): void
    {
        $this->installYale();
        $ok = $this->device->Command('196/set', '{"state":"UNLOCK"}');
        $this->assertSilent();
        $this->assertFalse($ok);
    }

    public function testYaleDistinguishesBlockedBoltFromUnlockAndRetainsRepeatedActions(): void
    {
        $this->installYale();
        $this->receive(['state' => 'LOCK', 'lock_state' => 'locked']);
        $this->assertTrue(GetValue($this->variable('state')));
        $this->receive(['state' => 'UNLOCK', 'lock_state' => 'not_fully_locked', 'alarm' => 'deadbolt_jammed']);
        $this->assertFalse(GetValue($this->variable('state')));
        $this->assertSame('not_fully_locked', GetValue($this->variable('lock_state')));
        $this->assertFalse(HasAction($this->variable('lock_state')));
        $this->device->writes = [];
        $this->receive(['action' => 'auto_lock']);
        $this->receive(['action' => 'auto_lock']);
        $this->assertSame(['action', 'action'], $this->device->writes);
        $this->assertSilent();
    }

    #[Group('ap9-regression')]
    public function testYaleActionIsLastEvenWhenListedFirst(): void
    {
        $this->installYale();
        $this->receive(['action' => 'auto_lock', 'state' => 'LOCK', 'lock_state' => 'locked']);
        $this->assertSame(['lock_state', 'state', 'action'], $this->device->writes);
    }

    #[Group('ap9-regression')]
    public function testRetainedYaleActionCannotReplayAnEvent(): void
    {
        $this->installYale();
        $this->receive(['action' => 'unlock', 'lock_state' => 'unlocked', 'state' => 'UNLOCK'], true);
        $this->assertSame(['lock_state', 'state'], $this->device->writes);
        $this->assertSame(0, IPS_GetVariable($this->variable('action'))['VariableUpdated']);
    }

    public function testYaleTimeoutNeverRetriesOrUpdatesTheBolt(): void
    {
        $this->installYale();
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            if (array_keys($request) === ['transaction']) {
                $this->receive($request + ['status' => 'ok', 'data' => []], false, '/response/get');
            }
        };
        $result = $this->device->RequestSet(['state' => 'LOCK'], 50);
        $this->assertSame(['lab/Desk/request/get', 'lab/Desk/request/set'], array_column($this->client->publications, 'Topic'));
        $this->assertSame('unconfirmed', $result['status']);
        $this->assertSame([], $this->device->writes);
    }

    public static function sonoffFirmware(): iterable
    {
        foreach (['S60ZBTPF', 'S60ZBTPG'] as $model) {
            foreach ([['2.1.3', false], ['2.1.4', true], ['2.1.10', true], [null, true], [null, false], ['unknown', false]] as [$firmware, $exposed]) {
                yield $model . ' ' . ($firmware ?? 'missing') . ($exposed ? ' exposed' : ' absent') => [$model, $firmware, $exposed];
            }
        }
    }

    #[DataProvider('sonoffFirmware')]
    public function testPlugUsesActualExposeWithoutGuessingFromCache(string $model, ?string $firmware, bool $exposed): void
    {
        $this->install($model, self::plug($exposed), $firmware === null ? [] : ['softwareBuildID' => $firmware]);
        $this->receive(['child_lock' => 'LOCK'], true);
        if ($exposed) {
            $id = $this->variable('child_lock');
            $this->assertTrue(GetValue($id));
            RequestAction($id, false);
            $this->assertPublish(['child_lock' => 'UNLOCK']);
        } else {
            $this->assertFalse(@IPS_GetObjectIDByIdent('child_lock', $this->id));
        }
        RequestAction($this->variable('state'), false);
        $this->assertPublish(['state' => 'OFF']);
    }

    #[Group('ap9-regression')]
    public function testFirmwareCannotOverrideExposedChildLock(): void
    {
        $this->install('S60ZBTPG', self::plug(true), ['softwareBuildID' => '2.1.3']);
        $this->device->WriteValueBoolean('child_lock', true);
        $this->assertPublish(['child_lock' => 'LOCK']);
        $fields = self::plug(true);
        $fields[1]['access'] = 1;
        $this->refresh($fields, true);
        $this->assertFalse(HasAction($this->variable('child_lock')));
        $this->assertFalse($this->device->SendSetCommand(['child_lock' => 'LOCK']));
        $this->assertSilent();
    }

    #[Group('ap9-regression')]
    public function testRetiredPlugLockRemainsHistoricalUntilItReturns(): void
    {
        $this->install('S60ZBTPF', self::plug(true), ['softwareBuildID' => '2.1.4']);
        $id = $this->variable('child_lock');
        $this->receive(['child_lock' => 'LOCK']);
        unset($this->device->definition['softwareBuildID']);
        $this->refresh(self::plug(false));
        $this->device->restartWithEmptyBuffers();
        $this->receive(['child_lock' => 'UNLOCK'], true);
        $this->assertSame($id, $this->variable('child_lock'));
        $this->assertFalse(HasAction($id));
        $this->assertTrue(GetValue($id));
        $this->assertSilent();
        RequestAction($this->variable('state'), true);
        $this->assertPublish(['state' => 'ON']);
        $this->refresh(self::plug(true));
        $this->assertSame($id, $this->variable('child_lock'));
        RequestAction($id, false);
        $this->assertPublish(['child_lock' => 'UNLOCK']);
    }

    public static function modernSwitches(): iterable
    {
        foreach ([
            'TS0601_switch_4_gang_1' => 4, 'TS0601_switch_4_gang_2' => 4,
            'TS0601_switch_5_gang'   => 5, 'TS0601_switch_6_gang' => 6,
            'TS0601_switch_8'        => 8, 'TS0601_switch_8_2' => 8,
            'TS0601_switch_10'       => 10, 'TS0601_switch_12' => 12, 'ZMS-206EU-3' => 3
        ] as $model => $channels) {
            yield $model => [$model, $channels];
        }
    }

    public static function legacySwitches(): iterable
    {
        yield '2' => ['TS0601_switch_2_gang', 2];
        yield '3' => ['TS0601_switch_3_gang', 3];
        yield '4' => ['TS0601_switch', 4];
    }

    #[DataProvider('modernSwitches')]
    #[DataProvider('legacySwitches')]
    public function testSingleChannelRoundTripAndEchoIsolation(string $model, int $channels): void
    {
        $keys = $this->installSwitch($model, $channels);
        foreach ($keys as $key) {
            $id = $this->variable($key);
            foreach (['ON' => true, 'OFF' => false] as $token => $value) {
                RequestAction($id, $value);
                $this->assertPublish([$key => $token]);
                $this->device->writes = [];
                $this->receive([$key => $token]);
                $this->assertSame([$key], $this->device->writes);
                $this->assertSame($value, GetValue($id));
            }
        }
        $this->device->writes = [];
        $this->receive(['state_l2_l1' => 'ON'], true);
        $this->assertSame([], $this->device->writes);
        $this->assertFalse(@IPS_GetObjectIDByIdent('state_l2_l1', $this->id));
        $this->receive(['state_l2_l1' => 'ON', 'state_l2' => 'OFF']);
        $this->receive(['state_l2' => 'OFF', 'state_l2_l1' => 'ON']);
        $this->assertSame(['state_l2', 'state_l2'], $this->device->writes);
        $this->assertFalse(GetValue($this->variable('state_l2')));
        $this->assertSilent();
    }

    #[DataProvider('modernSwitches')]
    #[DataProvider('legacySwitches')]
    public function testChannelPairsRemainOneUnmodifiedCommand(string $model, int $channels): void
    {
        $keys = $this->installSwitch($model, $channels);
        foreach ($keys as $first) {
            foreach (array_diff($keys, [$first]) as $second) {
                $payload = [$first => 'ON', $second => 'OFF'];
                $this->assertTrue($this->device->SendSetCommand($payload));
                $this->assertPublish($payload);
            }
        }
    }

    #[Group('ap9-zemismart')]
    public function testZemismartReportsKeepGlobalAndIndividualEventsIndependent(): void
    {
        $this->installSwitch('ZMS-206EU-3', 3);
        $global = $this->variable('state');
        $this->receive(['state' => 'ON']);
        $this->receive(['state' => 'ON'], true);
        $this->assertSame(['state', 'state'], $this->device->writes);
        $this->device->writes = [];
        foreach (['OFF', 'ON'] as $token) {
            $this->receive(['state_l1' => $token, 'state_l2' => $token, 'state_l3' => $token]);
            $this->assertTrue(GetValue($global));
        }
        $this->receive(['state_l1' => 'OFF']);
        $this->assertNotContains('state', $this->device->writes);
        $this->device->writes = [];
        $this->receive(['state' => 'OFF']);
        $this->assertSame(['state'], $this->device->writes);
        $this->assertTrue(GetValue($this->variable('state_l2')));
        $this->assertFalse(GetValue($global));
        $this->assertSame($global, $this->variable('state'));
        $this->assertSilent();
    }

    #[Group('ap9-zemismart')]
    public function testZemismartTileNeverInvertsCachedGlobalState(): void
    {
        $this->installSwitch('ZMS-206EU-3', 3);
        $this->receive(['state' => 'ON', 'state_l2' => 'OFF'], true);
        foreach (['{"ident":"state"}', '{}', 'invalid'] as $request) {
            $this->device->RequestAction('MeteredSwitchTile.Toggle', $request);
            $this->assertSilent();
        }
        $switches = $this->device->switches();
        $this->assertNull($switches['state']['value']);
        $this->assertSame(['ON', 'OFF'], array_keys($switches['state']['commands']));
        $this->assertFalse($switches['state_l2']['value']);
        $this->device->RequestAction('MeteredSwitchTile.Toggle', '{"ident":"state_l2"}');
        $this->assertPublish(['state_l2' => 'ON']);
    }

    #[Group('ap9-zemismart')]
    public function testZemismartTileRequiresExplicitGlobalDirectionAndCurrentAccess(): void
    {
        $this->installSwitch('ZMS-206EU-3', 3);
        foreach (['TOGGLE', 'false', true, 1, null, '{"state_l1":"ON"}'] as $invalid) {
            $this->device->RequestAction('MeteredSwitchTile.SetGlobal', $invalid);
            $this->assertSilent();
        }
        foreach (['OFF', 'ON'] as $token) {
            $this->device->RequestAction('MeteredSwitchTile.SetGlobal', $token);
            $this->assertPublish(['state' => $token]);
        }
        $this->device->RequestAction('state', true);
        $this->assertPublish(['state' => 'ON']);
        $this->assertTrue($this->device->WriteValueBoolean('state', false));
        $this->assertPublish(['state' => 'OFF']);
        $this->assertSame([], $this->device->writes);
        $exposes = $this->device->definition['exposes'];
        $exposes[0]['features'][0]['access'] = 1;
        $this->refresh($exposes);
        $this->device->RequestAction('MeteredSwitchTile.SetGlobal', 'ON');
        $this->assertFalse($this->device->switches()['state']['writable']);
        $this->assertSilent();
    }

    #[Group('ap9-zemismart')]
    public function testZemismartGlobalCommandRespectsCustomActionAndMissingDefinition(): void
    {
        $this->installSwitch('ZMS-206EU-3', 3);
        $global = $this->variable('state');
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($global, $script);
        $this->assertFalse($this->device->switches()['state']['writable']);
        $this->device->RequestAction('MeteredSwitchTile.SetGlobal', 'ON');
        $this->assertSame($script, IPS_GetVariable($global)['VariableCustomAction']);
        IPS_SetVariableCustomAction($global, 0);
        $this->device->replaceCompatibilityRecord('');
        $this->device->RequestAction('MeteredSwitchTile.SetGlobal', 'OFF');
        $this->device->RequestAction('MeteredSwitchTile.Toggle', '{"ident":"state"}');
        $this->assertFalse($this->device->switches()['state']['writable']);
        $this->assertSilent();
    }

    #[Group('ap9-zemismart')]
    public function testZemismartGlobalCommandCannotAddressAnotherSwitch(): void
    {
        $this->install('S60ZBTPF', self::plug(false));
        $this->device->RequestAction('MeteredSwitchTile.SetGlobal', 'ON');
        $this->assertSilent();
        $this->assertArrayNotHasKey('commands', $this->device->switches()['state']);
        $this->device->RequestAction('MeteredSwitchTile.Toggle', '{}');
        $this->assertPublish(['state' => 'ON']);
    }

    public static function unsafeSwitchCommands(): iterable
    {
        yield 'echo overrides OFF' => ['TS0601_switch_8', ['state_l1' => 'ON', 'state_l2' => 'OFF', 'state_l2_l1' => 'ON']];
        yield 'echo first' => ['TS0601_switch_8', ['state_l2_l1' => 'ON', 'state_l2' => 'OFF', 'state_l1' => 'ON']];
        yield 'partial command' => ['TS0601_switch_8', ['state_l1' => 'ON', 'state_l2' => 'OFF', 'state_l3_l2' => 'ON']];
        yield 'global first' => ['ZMS-206EU-3', ['state' => 'OFF', 'state_l2' => 'ON']];
        yield 'channel first' => ['ZMS-206EU-3', ['state_l2' => 'ON', 'state' => 'OFF']];
    }

    #[DataProvider('unsafeSwitchCommands')]
    #[Group('ap9-regression')]
    public function testContradictorySwitchCommandsAreRejectedAsAWhole(string $model, array $payload): void
    {
        $this->installSwitch($model, $model === 'ZMS-206EU-3' ? 3 : 8);
        $ok = $this->device->SendSetCommand($payload);
        $this->assertSilent();
        $this->assertFalse($ok);
    }

    #[Group('ap9-regression')]
    public function testUnknownEchoActionReturnsWithoutTypeErrorOrSideEffects(): void
    {
        $this->installSwitch('TS0601_switch_8', 8);
        try {
            $this->device->RequestAction('state_l2_l1', true);
        } catch (TypeError $error) {
            $this->fail('Undeclared endpoint must be rejected before variable registration. ' . $error->getMessage());
        }
        $this->assertSilent();
        $this->assertFalse(@IPS_GetObjectIDByIdent('state_l2_l1', $this->id));
    }

    public function testExplicitCompositeEndpointAndForeignTopicRemainUsable(): void
    {
        $this->installSwitch('TS0601_switch_8', 8, ['l2_l1']);
        $this->receive(['state_l2_l1' => 'ON']);
        $id = $this->variable('state_l2_l1');
        $this->assertTrue(GetValue($id));
        RequestAction($id, false);
        $this->assertPublish(['state_l2_l1' => 'OFF']);
        $this->assertTrue($this->device->Command('l2/set', '{"state":"ON"}'));
        $this->assertPublish(['state' => 'ON'], 'lab/Desk/l2/set');
        $this->assertTrue($this->device->CommandExt('Other/set', '{"state_l2_l1":"ON"}'));
        $this->assertPublish(['state_l2_l1' => 'ON'], 'lab/Other/set');
    }

    #[Group('ap9-regression')]
    public function testEndpointTopicAndPropertyMustAgree(): void
    {
        $this->installSwitch('TS0601_switch_8', 8);
        $ok = $this->device->Command('l1/set', '{"state_l2":"ON"}');
        $this->assertSilent();
        $this->assertFalse($ok);
    }

    #[Group('ap9-regression')]
    public function testStringOffCannotBecomeOn(): void
    {
        $this->installSwitch('TS0601_switch_8', 8);
        $this->assertTrue($this->device->WriteValueString('state_l2', 'OFF'));
        $this->assertPublish(['state_l2' => 'OFF']);
    }

    #[Group('ap9-regression')]
    public function testUndeclaredToggleCannotBecomeOn(): void
    {
        $this->installSwitch('TS0601_switch_8', 8);
        $this->device->WriteValueString('state_l2', 'TOGGLE');
        $this->assertSilent();
    }

    public function testFirstOpenAndRepeatedContactAreUpdatesOnly(): void
    {
        $this->install('ZD2-EN', self::door(true));
        $id = $this->variable('contact');
        $this->assertFalse(HasAction($id));
        $this->assertSame(0, IPS_GetVariable($id)['VariableUpdated']);
        $this->receive(['contact' => false]);
        $this->receive(['contact' => false]);
        $this->assertGreaterThan(0, IPS_GetVariable($id)['VariableUpdated']);
        $this->assertSame(0, IPS_GetVariable($id)['VariableChanged']);
        $this->receive(['contact' => null]);
        $this->receive(['tamper' => true]);
        $this->assertSame(['contact', 'contact', 'tamper'], $this->device->writes);
        $this->receive(['contact' => true]);
        $this->assertGreaterThan(0, IPS_GetVariable($id)['VariableChanged']);
        $this->assertFalse(@IPS_GetObjectIDByIdent('alarm', $this->id));
        $this->assertFalse($this->device->SendGetCommand());
        $this->assertSilent();
    }

    public static function contactReports(): iterable
    {
        yield 'open' => [['contact' => false]];
        yield 'closed' => [['contact' => true]];
        yield 'stale alarm first' => [['alarm' => false, 'contact' => false]];
        yield 'stale alarm last' => [['contact' => true, 'alarm' => true]];
        yield 'matching alarm first' => [['alarm' => true, 'contact' => false]];
    }

    #[DataProvider('contactReports')]
    #[Group('ap9-regression')]
    public function testContactNeverDrivesTheOldAlarm(array $payload): void
    {
        $this->install('ZD1-EN', self::door(false));
        $alarm = $this->variable('alarm');
        $this->receive(['alarm' => $payload['contact']]);
        $this->device->writes = [];
        $this->refresh(self::door(true), true);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame([], $this->device->writes);
        $this->assertSame($alarm, $this->variable('alarm'));
        $this->assertFalse(HasAction($alarm));
        $this->receive($payload);
        $this->receive($payload);
        $this->assertSame(['contact', 'contact'], $this->device->writes);
        $this->assertSame($payload['contact'], GetValue($this->variable('contact')));
        $this->assertSame($payload['contact'], GetValue($alarm));
        $this->assertSilent();
    }

    #[Group('ap9-regression')]
    public function testRetainedAndObsoleteFieldsCannotClearHistoricalAlarm(): void
    {
        $this->install('ZD1-EN', self::door(false));
        $this->receive(['alarm' => true]);
        $this->refresh(self::door(true));
        $this->device->writes = [];
        $this->receive(['contact' => true, 'alarm' => false], true);
        $this->receive(['alarm' => false]);
        $this->assertNotContains('alarm', $this->device->writes);
        $this->assertTrue(GetValue($this->variable('alarm')));
    }

    #[Group('ap9-regression')]
    public function testInvalidContactOrAlarmCannotFabricateAnAllClear(): void
    {
        $this->install('ZD1-EN', self::door(false));
        $this->receive(['alarm' => true]);
        $this->device->writes = [];
        $this->receive(['alarm' => 'unknown']);
        $this->refresh(self::door(true));
        foreach (['OPEN', 'CLOSED', 'unknown', 0, 1, null] as $value) {
            $this->receive(['contact' => $value]);
        }
        $this->receive(['tamper' => true, 'battery_low' => true]);
        $this->assertSame(['tamper', 'battery_low'], $this->device->writes);
        $this->assertTrue(GetValue($this->variable('alarm')));
    }

    #[Group('ap9-regression')]
    public function testRollbackCannotHideAnAlarmBehindAStaleClosedContact(): void
    {
        $this->install('ZD1-EN', self::door(false));
        $this->refresh(self::door(true));
        $this->receive(['contact' => true]);
        $this->refresh(self::door(false));
        $this->receive(['alarm' => true]);
        $primary = $this->device->primary();
        $this->assertSame('alarm', $primary['ident']);
        $this->assertSame('alert', $primary['level']);
    }

    #[Group('ap9-regression')]
    public function testClosedContactCannotHideTamper(): void
    {
        $this->install('ZD2-EN', self::door(true));
        $this->receive(['contact' => true, 'tamper' => true]);
        $this->assertSame('alert', $this->device->primary()['level']);
    }

    public function testSirenAndIndependentAlarmDoNotFollowContact(): void
    {
        $this->install('ZR1-EN', self::door(false));
        $this->receive(['alarm' => true]);
        $this->receive(['contact' => true]);
        $this->assertSame(['alarm'], $this->device->writes);
        $this->assertTrue(GetValue($this->variable('alarm')));
        $this->assertFalse(@IPS_GetObjectIDByIdent('contact', $this->id));
    }

    public function testForeignContactCanHaveAnIndependentAlarm(): void
    {
        $this->install('ExternalSensor', [...self::door(true), self::binary('alarm')]);
        $this->receive(['alarm' => true, 'contact' => true]);
        $this->receive(['contact' => false]);
        $this->assertSame(['alarm', 'contact', 'contact'], $this->device->writes);
        $this->assertTrue(GetValue($this->variable('alarm')));
    }

    public function testDeviceIconFailureKeepsModelLinkAndRetriesOnlyOnDeviceRefresh(): void
    {
        $model = 'IconFixture-' . bin2hex(random_bytes(6));
        $this->device->definition = ['model' => $model, 'ieeeAddr' => self::IEEE, 'exposes' => [self::measurement('power', 'W', 1)]];
        $this->device->setModel('PreviousModel');
        $this->assertTrue($this->device->refreshDefinition());
        $this->assertStringContainsString($model . '.html', $this->device->GetConfigurationForm());
        $this->assertSame(1, $this->device->iconRequests);
        $power = $this->variable('power');
        $raw = base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA', true);
        $this->device->downloadedIcon = $raw;
        $file = rtrim(IPS_GetKernelDir(), '\\/') . '/user/IPSZigbee2MQTT/icons/' . hash('sha256', $model) . '.webp';
        try {
            $this->assertTrue($this->device->refreshDefinition());
            $this->assertSame(2, $this->device->iconRequests);
            $this->assertFileExists($file);
            $this->assertSame($raw, file_get_contents($file));
            $form = json_decode($this->device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('data:image/webp;base64,' . base64_encode($raw), json_encode($form, JSON_UNESCAPED_SLASHES));
            $this->assertTrue($this->device->refreshDefinition());
            $this->assertSame(2, $this->device->iconRequests);
            $this->assertSame($power, $this->variable('power'));
            $this->device->definition['model'] = 'Unconfirmed';
            $this->device->definition['exposes'] = [];
            $this->assertFalse($this->device->refreshDefinition());
            $this->assertStringContainsString($model . '.html', $this->device->GetConfigurationForm());
            $this->assertSame(2, $this->device->iconRequests);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testInterviewIncompleteDeviceRepliesCannotRetireVariablesOrReplaceEndpoints(): void
    {
        $items = [self::binary('state', 'ON', 'OFF', 7), self::measurement('power', 'W', 1)];
        $original = [1 => ['id' => '1', 'bindings' => [['cluster' => 'genOnOff']]]];
        $this->install('TestMeter', $items, ['endpoints' => $original, 'interview_state' => 'SUCCESSFUL']);
        $power = $this->variable('power');
        $this->device->definition['exposes'] = [$items[0]];
        $this->device->definition['endpoints'] = [];
        foreach (['PENDING', 'IN_PROGRESS', 'FAILED', 'SUCCESSFUL'] as $state) {
            $this->device->definition['interview_state'] = $state;
            $this->assertFalse($this->device->refreshDefinition(), $state);
            $this->assertNotSame('ok', $this->device->UpdateDeviceVariables($this->gateway, 'lab')['status'], $state);
            $this->assertSame($items, $this->device->GetVariableMaintenanceInputs()['Exposes']);
            $this->assertSame($original, $this->device->endpointDetails());
            $this->assertSame($power, $this->variable('power'));
            $this->assertNotDeletable('power');
        }
        $this->device->definition['endpoints'] = $original;
        $this->device->definition['exposes'] = $items;
        $this->assertTrue($this->device->refreshDefinition());
        $this->assertSame($power, $this->variable('power'));
        $this->assertSame([], $this->device->writes);
        $this->assertSilent();
    }

    public function testInterviewCacheAndExtensionMustAgreeBeforeMovingToAnotherEndpoint(): void
    {
        $items = [self::measurement('power', 'W', 1)];
        $old = [1 => ['id' => '1', 'bindings' => [['cluster' => 'genOnOff']]]];
        $new = [2 => ['id' => '2', 'bindings' => []]];
        $this->install('TestMeter', $items, ['endpoints' => $old]);
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $publish = static function (array $status, array $endpoints) use ($bridge): void
        {
            $data = $status + ['friendly_name' => 'Desk', 'ieee_address' => self::IEEE, 'type' => 'Router', 'endpoints' => $endpoints];
            $bridge->ReceiveData(json_encode(['Topic' => 'lab/bridge/devices', 'Payload' => bin2hex(json_encode([$data]))]));
        };
        $publish(['interviewing' => true], $new);
        $this->device->definition['endpoints'] = $new;
        $this->assertFalse($this->device->refreshDefinition());
        $this->device->RequestAction('RefreshBindingReportingInfo', true);
        $this->assertSame($old, $this->device->endpointDetails());
        $publish(['interview_completed' => false], []);
        $this->assertFalse($this->device->refreshDefinition());
        $publish(['interview_state' => 'SUCCESSFUL'], $new);
        $this->device->definition['endpoints'] = $old;
        $this->assertFalse($this->device->refreshDefinition());
        $this->device->RequestAction('RefreshBindingReportingInfo', true);
        $this->assertSame($new, $this->device->endpointDetails());
        $this->device->definition['endpoints'] = $new;
        $this->assertTrue($this->device->refreshDefinition());
        unset($this->device->definition['endpoints']);
        $this->assertFalse($this->device->refreshDefinition());
        $this->assertSame($new, $this->device->endpointDetails());
        $this->assertNotDeletable('power');
        $this->assertSilent();
    }

    public function testInterviewFreshEndpointDoesNotInheritObsoleteBindingsFromCache(): void
    {
        $bridge = IPS\InstanceManager::getInstanceInterface($this->bridge);
        $old = [1 => ['bindings' => [['cluster' => 'genOnOff']], 'configured_reportings' => [['attribute' => 'onOff']]]];
        $inventory = [['friendly_name' => 'Desk', 'ieee_address' => self::IEEE, 'type' => 'Router',
            'interview_state'          => 'SUCCESSFUL', 'endpoints' => $old]];
        $bridge->ReceiveData(json_encode(['Topic' => 'lab/bridge/devices', 'Payload' => bin2hex(json_encode($inventory))]));
        $fresh = [1 => ['id' => '1', 'bindings' => [], 'configured_reportings' => []]];
        $this->install('TestMeter', [self::measurement('power', 'W', 1)], ['interview_state' => 'SUCCESSFUL', 'endpoints' => $fresh]);
        $this->assertSame($fresh, $this->device->endpointDetails());
        $this->device->definition['endpoints'] = [1 => ['id' => '2']];
        $this->assertFalse($this->device->refreshDefinition());
        $this->device->definition['endpoints'] = [['id' => '1'], ['id' => '1']];
        $this->assertFalse($this->device->refreshDefinition());
        $this->assertSame($fresh, $this->device->endpointDetails());
        $this->assertSilent();
    }

    public static function interviewOrders(): iterable
    {
        yield 'late form reply' => [true];
        yield 'late bulk reply' => [false];
    }

    #[DataProvider('interviewOrders')]
    public function testInterviewNewerDefinitionWinsAcrossBothRefreshPaths(bool $formFirst): void
    {
        $this->install('TestMeter', [self::measurement('power', 'W', 1)], [
            'interview_state' => 'SUCCESSFUL', 'endpoints' => [1 => ['id' => '1']]
        ]);
        $id = $this->variable('power');
        $this->device->definition['exposes'] = [self::measurement('obsolete', 'W', 1)];
        $new = [self::measurement('power', 'W', 1), self::measurement('energy', 'kWh', 1)];
        $this->device->duringInfoRequest = function () use ($formFirst, $new): void
        {
            $this->device->duringInfoRequest = null;
            $this->device->definition['endpoints'] = [2 => ['id' => '2']];
            $this->refresh($new, $formFirst);
        };
        if ($formFirst) {
            $this->assertFalse($this->device->refreshDefinition());
        } else {
            $this->assertNotSame('ok', $this->device->UpdateDeviceVariables($this->gateway, 'lab')['status']);
        }
        $this->assertSame($new, $this->device->GetVariableMaintenanceInputs()['Exposes']);
        $this->assertSame([2 => ['id' => '2']], $this->device->endpointDetails());
        $this->assertSame($id, $this->variable('power'));
        $this->assertFalse(@IPS_GetObjectIDByIdent('obsolete', $this->id));
        $this->assertNotDeletable('power');
        $this->assertSilent();
    }

    public function testMismatchedBridgeReplyDoesNotReplaceDeviceDefinition(): void
    {
        IPS_SetProperty($this->id, 'IEEE', self::IEEE);
        IPS_ApplyChanges($this->id);
        $this->device->BUFFER_MQTT_SUSPENDED = false;
        $this->install('ZD1-EN', self::door(false));
        $alarm = $this->variable('alarm');
        $this->device->definition['ieeeAddr'] = '0x00124b0000000002';
        $this->device->definition['exposes'] = self::door(true);
        $this->assertSame('address_mismatch', $this->device->UpdateDeviceVariables($this->gateway, 'lab')['status']);
        $this->assertFalse(@IPS_GetObjectIDByIdent('contact', $this->id));
        $this->receive(['alarm' => true]);
        $this->assertTrue(GetValue($alarm));
        $this->assertSilent();
    }

    public function testSecondReportDuringAWriteCannotInterleaveContactAndTamper(): void
    {
        $this->install('ZD2-EN', self::door(true));
        $this->device->afterWrite = function (): void
        {
            $this->device->afterWrite = null;
            $this->receive(['contact' => true, 'tamper' => false]);
        };
        $this->receive(['contact' => false, 'tamper' => true]);
        $this->assertSame(['contact', 'tamper', 'contact', 'tamper'], $this->device->writes);
        $this->assertTrue(GetValue($this->variable('contact')));
        $this->assertFalse(GetValue($this->variable('tamper')));
    }

    #[Group('ap9-regression')]
    public function testDefinitionChangeDuringProbeCannotForwardRetiredChildLock(): void
    {
        $this->install('S60ZBTPG', self::plug(true), ['softwareBuildID' => '2.1.4']);
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            if (array_keys($request) === ['transaction']) {
                unset($this->device->definition['softwareBuildID']);
                $this->refresh(self::plug(false), true);
                $this->receive($request + ['status' => 'ok', 'data' => []], false, '/response/get');
            } else {
                $this->receive(['transaction' => $request['transaction'], 'status' => 'ok', 'data' => []], false, '/response/set');
            }
        };
        $result = $this->device->RequestSet(['child_lock' => 'UNLOCK'], 500);
        $this->assertSame(['lab/Desk/request/get'], array_column($this->client->publications, 'Topic'));
        $this->assertNotContains($result['status'], ['ok', 'sent']);
    }

    public function testArchiveAndReferenceSurviveRemovalAndBufferLoss(): void
    {
        $this->install('ZD1-EN', self::door(false));
        $alarm = $this->variable('alarm');
        $archive = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        AC_SetLoggingStatus($archive, $alarm, true);
        $this->device->protect($alarm);
        $this->receive(['alarm' => true]);
        $this->refresh(self::door(true));
        $this->assertNotDeletable('alarm');
        $this->device->restartWithEmptyBuffers();
        $this->assertNotDeletable('alarm');
        $this->assertSame($alarm, $this->variable('alarm'));
        $this->assertTrue(AC_GetLoggingStatus($archive, $alarm));
        $this->assertContains($alarm, IPS_GetReferenceList($this->id));
    }

    #[Group('ap9-regression')]
    public function testAlarmWithoutRegisteredReferencesIsProtectedEvenAfterCacheLoss(): void
    {
        $this->install('ZD1-EN', self::door(false));
        $alarm = $this->variable('alarm');
        $this->receive(['alarm' => false]);
        $this->refresh(self::door(true));
        $this->device->restartWithEmptyBuffers();
        $this->assertSame($alarm, $this->variable('alarm'));
        $this->assertNotDeletable('alarm');
    }

    #[Group('ap9-regression')]
    public function testPreexistingRawEchoVariableIsProtectedAndReadOnly(): void
    {
        $this->installSwitch('TS0601_switch_8', 8);
        $id = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($id, $this->id);
        IPS_SetIdent($id, 'state_l2_l1');
        $this->receive(['state_l2_l1' => 'ON']);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame($id, $this->variable('state_l2_l1'));
        $this->assertFalse(HasAction($id));
        $this->assertNotDeletable('state_l2_l1');
    }

    #[Group('ap9-regression')]
    public function testManuallyCreatedEchoHasNoDirectWritePath(): void
    {
        $this->installSwitch('TS0601_switch_8', 8);
        $id = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($id, $this->id);
        IPS_SetIdent($id, 'state_l2_l1');
        $this->device->RequestAction('state_l2_l1', true);
        $this->assertSilent();
    }

    #[Group('ap9-regression')]
    public function testEchoCannotBeCreatedFromVariableSelection(): void
    {
        $this->installSwitch('TS0601_switch_8', 8);
        $this->receive(['state_l2_l1' => 'OFF']);
        $this->device->RequestAction('RefreshVariableSelection', true);
        $this->device->RequestAction('ToggleVariableCreation', 'state_l2_l1');
        $this->assertFalse(@IPS_GetObjectIDByIdent('state_l2_l1', $this->id));
    }

    public function testManuallyDeselectedBatteryWarningIsNotRecreatedOnRefresh(): void
    {
        $this->install('ZD1-EN', self::door(false));
        $id = $this->variable('battery_low');
        $this->device->RequestAction('ToggleVariableCreation', 'battery_low');
        if (IPS_VariableExists($id)) {
            IPS_DeleteVariable($id);
        }
        $this->refresh(self::door(true));
        $this->receive(['battery_low' => true]);
        $this->assertFalse(@IPS_GetObjectIDByIdent('battery_low', $this->id));
    }

    public function testYalePartialReportCannotInventDetailedUnlock(): void
    {
        $this->installYale();
        $this->receive(['state' => 'UNLOCK', 'lock_state' => 'not_fully_locked']);
        $this->device->writes = [];
        $this->receive(['state' => 'UNLOCK']);
        $this->assertSame(['state'], $this->device->writes);
        $this->assertSame('not_fully_locked', GetValue($this->variable('lock_state')));
        $this->assertSilent();
    }

    #[Group('ap9-regression')]
    public function testMalformedLockReportCannotClearAConfirmedState(): void
    {
        $this->installYale();
        $this->receive(['state' => 'LOCK', 'lock_state' => 'locked']);
        $this->device->writes = [];
        $this->receive(['state' => 'unknown', 'lock_state' => 'missing']);
        $this->assertSame([], $this->device->writes);
        $this->assertTrue(GetValue($this->variable('state')));
        $this->assertSame('locked', GetValue($this->variable('lock_state')));
    }

    #[Group('ap9-regression')]
    public function testExplicitSwitchTokenIsNotALockCommand(): void
    {
        $this->installYale();
        $this->device->WriteValueString('state', 'OFF');
        $this->assertSilent();
    }

    #[Group('ap9-regression')]
    public function testUnreportedContactIsNeitherSafeNorOpen(): void
    {
        $this->install('ZD2-EN', self::door(true));
        $this->assertSame(0, IPS_GetVariable($this->variable('contact'))['VariableUpdated']);
        $this->assertNotContains($this->device->primary()['level'], ['alert', 'safe']);
    }

    public function testRejectedPartialWriteDoesNotRepeatSuccessfulChannels(): void
    {
        $this->installSwitch('TS0601_switch_8', 8);
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            if (array_keys($request) === ['transaction']) {
                $this->receive($request + ['status' => 'ok', 'data' => []], false, '/response/get');
                return;
            }
            $this->receive([
                'transaction' => $request['transaction'], 'status' => 'error', 'data' => [],
                'error'       => 'Rejected', 'error_details' => ['state_l2' => 'Rejected']
            ], false, '/response/set');
        };
        $response = $this->device->RequestSet(['state_l1' => 'ON', 'state_l2' => 'OFF'], 500);
        $this->assertSame('error', $response['status']);
        $this->assertSame(['state_l2' => 'Rejected'], $response['error_details']);
        $this->assertSame(['lab/Desk/request/get', 'lab/Desk/request/set'], array_column($this->client->publications, 'Topic'));
        $this->assertSame([], $this->device->writes);
    }

    public function testCorrectedChildLockRoundTripsBooleanAndExplicitTokens(): void
    {
        $this->install('SR-ZG9092A', self::childLock());
        $id = $this->variable('child_lock');
        foreach (['LOCK' => true, 'UNLOCK' => false] as $token => $value) {
            $this->receive(['child_lock' => $token]);
            $this->assertSame($value, GetValue($id));
            RequestAction($id, $value);
            $this->assertPublish(['child_lock' => $token]);
            $this->assertTrue($this->device->WriteValueString('child_lock', $token));
            $this->assertPublish(['child_lock' => $token]);
        }
    }

    public function testRequestSetReachesTheSameRecipientAfterTheProbe(): void
    {
        $this->install('SR-ZG9092A', self::childLock());
        $result = $this->device->RequestSet(['child_lock' => 'LOCK'], 500);
        $this->assertSame(['lab/Desk/request/get', 'lab/Desk/request/set'], array_column($this->client->publications, 'Topic'));
        $this->assertSame('ok', $result['status']);
    }

    #[Group('ap9-core')]
    public function testIncompleteMigrationBlocksBothPathsUntilSuccessfulRetry(): void
    {
        $this->install('SR-ZG9092A', self::childLock(true));
        $id = $this->variable('child_lock');
        $this->device->definition['exposes'] = self::childLock();
        $this->device->interruptAfterExposes = true;
        $this->assertSame('error', $this->device->UpdateDeviceVariables($this->gateway, 'lab')['status']);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame('unavailable', $this->device->RequestSet(['child_lock' => 'LOCK'], 500)['status']);
        $this->assertFalse($this->device->Command('set', '{"child_lock":"LOCK"}'));
        $this->assertSilent();
        $this->refresh(self::childLock(), true);
        $this->assertSame($id, $this->variable('child_lock'));
        RequestAction($id, true);
        $this->assertPublish(['child_lock' => 'UNLOCK']);
    }

    #[Group('ap9-core')]
    public function testCorruptedRecordCannotGrantBooleanWriteOrConsumeRetainedDefinition(): void
    {
        $this->install('SR-ZG9095B', self::childLock(true));
        $id = $this->variable('child_lock');
        $this->device->replaceCompatibilityRecord('{"version":1,"revision":"invalid"}');
        $this->device->restartWithEmptyBuffers();
        $this->device->debugLog = [];
        $this->receive(['exposes' => self::childLock(), 'child_lock' => 'LOCK'], true);
        $this->device->WriteValueBoolean('child_lock', true);
        $debug = implode("\n", $this->device->debugLog);
        $this->assertStringContainsString('MQTT-Empfang Nachricht abgelehnt. Die Gerätedefinition', $debug);
        $this->assertStringContainsString('MQTT-Versand Befehl abgelehnt. Die Gerätedefinition', $debug);
        $this->assertSame(0, IPS_GetVariable($id)['VariableUpdated']);
        $this->assertSame(self::childLock(true), $this->device->GetVariableMaintenanceInputs()['Exposes']);
        $this->assertSilent();
    }

    #[Group('ap9-core')]
    public function testInvalidRefreshAndRetainedMetadataCannotReactivateRetiredControl(): void
    {
        $this->install('S60ZBTPF', self::plug(true));
        $this->refresh(self::plug(false));
        $this->device->definition['exposes'] = [];
        $this->assertNotSame('ok', $this->device->UpdateDeviceVariables($this->gateway, 'lab')['status']);
        $this->receive(['exposes' => self::plug(true), 'child_lock' => 'LOCK', 'state' => 'ON'], true);
        $this->assertFalse(HasAction($this->variable('child_lock')));
        $this->assertTrue(GetValue($this->variable('state')));
        $this->assertSame(['state'], $this->device->writes);
        $this->assertFalse($this->device->CommandExt('Desk/set', '{"child_lock":"LOCK"}'));
        $this->assertSilent();
    }

    #[Group('ap9-core')]
    public function testMetadataRefreshPreservesRawCacheAndBooleanPolarity(): void
    {
        $this->install('SR-ZG9092A', self::childLock(true));
        $this->refresh(self::childLock());
        $this->receive(['child_lock' => 'UNLOCK', 'unrelated' => 'sentinel']);
        $data = $this->device->GetVariableMaintenanceInputs();
        $this->assertTrue(GetValue($this->variable('child_lock')));
        $this->assertSame('UNLOCK', $data['LastPayload']['child_lock']);
        $this->assertStringNotContainsString('sentinel', json_encode($data['DeviceCompatibility'], JSON_THROW_ON_ERROR));
        $this->refresh(self::childLock(), true);
        $this->assertSame($data['DeviceCompatibility'], $this->device->GetVariableMaintenanceInputs()['DeviceCompatibility']);
    }

    #[Group('ap9-core')]
    public function testForeignInstanceCannotBypassRetirementThroughCommandExt(): void
    {
        $this->installMoes();
        $this->refresh(self::moes(true));
        $other = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        IPS_SetProperty($other, 'MQTTBaseTopic', 'lab');
        IPS_SetProperty($other, 'MQTTTopic', 'Other');
        IPS_ApplyChanges($other);
        IPS_ConnectInstance($other, $this->gateway);
        $sender = IPS\InstanceManager::getInstanceInterface($other);
        $this->client->publications = [];
        $this->assertFalse($sender->CommandExt('Desk/set', '{"max_temperature_limit":50}'));
        $this->assertSilent();
        $this->assertTrue($sender->CommandExt('Desk/set', '{"sensor":"AL"}'));
        $this->assertPublish(['sensor' => 'AL']);
    }

    #[Group('ap9-core')]
    public function testOldMaintenanceSelectionCannotDeleteRetiredVariable(): void
    {
        $this->install('ZD1-EN', self::door(false));
        $alarm = $this->variable('alarm');
        $scan = ['clearCandidates' => [['variableID' => $alarm, 'instanceID' => $this->id]]];
        $this->refresh(self::door(true));
        $result = StaleVariableCleanupHelper::DeleteSelected($scan, [$alarm]);
        $this->assertSame([], $result['deleted']);
        $this->assertSame($alarm, $this->variable('alarm'));
    }

    #[Group('ap9-core')]
    public function testChangedGatewayScopeCannotReuseWritePermission(): void
    {
        $this->install('S60ZBTPG', self::plug(true));
        IPS_SetProperty($this->id, 'MQTTBaseTopic', 'lab2');
        IPS_ApplyChanges($this->id);
        $this->client->publications = [];
        $this->assertFalse($this->device->SendSetCommand(['child_lock' => 'UNLOCK']));
        $this->assertSilent();
    }

    #[Group('ap9-core')]
    public function testReadOnlyAndNonGettableFieldsAreRejectedBeforeProbe(): void
    {
        $this->install('ZD2-EN', self::door(true));
        $this->assertSame('invalid', $this->device->RequestGet(['contact' => ''], 500)['status']);
        $this->assertSame('invalid', $this->device->RequestSet(['contact' => true], 500)['status']);
        $this->assertFalse($this->device->ReadValue('contact'));
        $this->assertSilent();
    }

    #[Group('ap9-core')]
    public function testDetectedIeeeAliasCannotBypassRetirement(): void
    {
        $this->install('S60ZBTPF', self::plug(true));
        $this->refresh(self::plug(false));
        $this->assertFalse($this->device->CommandExt(self::IEEE . '/set', '{"child_lock":"LOCK"}'));
        $this->assertSilent();
        $this->assertTrue($this->device->CommandExt(self::IEEE . '/set', '{"state":"OFF"}'));
        $this->assertPublish(['state' => 'OFF'], 'lab/' . self::IEEE . '/set');
    }

    #[Group('ap9-core')]
    public function testMalformedScheduleRejectsWholeCommandButOnlyInvalidReportFields(): void
    {
        $this->installMoes(false);
        foreach (['weekdays_p1_hour' => '6', 'unexpected' => 6] as $property => $value) {
            $payload = ['sensor' => 'AL', 'program' => ['sunday_p1_hour' => 8, $property => $value]];
            $this->assertSame('invalid', $this->device->RequestSet($payload, 500)['status']);
            $this->assertFalse($this->device->SendSetCommand($payload));
        }
        $this->assertSilent();
        $this->receive(['program' => ['weekdays_p1_hour' => '6', 'sunday_p1_hour' => 8]]);
        $this->assertSame(['program__sunday_p1_hour'], $this->device->writes);
        $this->assertEquals(8, GetValue($this->variable('program__sunday_p1_hour')));
    }

    #[Group('ap9-core')]
    public function testInvalidMeasurementCannotOverwriteLastTemperature(): void
    {
        $this->install('BHT-002', self::moes(true));
        $this->receive(['floor_temperature' => 24.5]);
        $this->device->writes = [];
        $this->receive(['floor_temperature' => false, 'local_temperature' => 19]);
        $this->assertSame(['local_temperature'], $this->device->writes);
        $this->assertEquals(24.5, GetValue($this->variable('floor_temperature')));
    }

    #[Group('ap9-core')]
    public function testTypeChangeProtectsExistingVariableAndItsAction(): void
    {
        $this->install('External', self::plug(true));
        $id = $this->variable('child_lock');
        $this->receive(['child_lock' => 'LOCK']);
        $this->refresh([...self::plug(false), ['type' => 'text', 'property' => 'child_lock', 'name' => 'child_lock', 'access' => 7]], true);
        $this->assertSame($id, $this->variable('child_lock'));
        $this->assertFalse(HasAction($id));
        $this->receive(['child_lock' => 'anything']);
        $this->assertTrue(GetValue($id));
        $this->device->WriteValueBoolean('child_lock', false);
        $this->assertSilent();
    }

    #[Group('ap9-core')]
    public function testFormCannotReplaceDefinitionWithAnotherDevice(): void
    {
        IPS_SetProperty($this->id, 'IEEE', self::IEEE);
        IPS_ApplyChanges($this->id);
        $this->device->BUFFER_MQTT_SUSPENDED = false;
        $this->install('S60ZBTPG', self::plug(true));
        $this->refresh(self::plug(false));
        $this->device->definition['ieeeAddr'] = '0x00124b0000000002';
        $this->refresh(self::plug(true));
        $this->assertSame(self::plug(false), $this->device->GetVariableMaintenanceInputs()['Exposes']);
        $this->assertFalse($this->device->CommandExt('Desk/set', '{"child_lock":"LOCK"}'));
        $this->assertSilent();
    }

    public function testYaleConfirmationIsLocalAndBoundToTheOriginalVariable(): void
    {
        $id = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetParent($id, $this->id);
        IPS_SetIdent($id, 'state');
        $this->installYale();
        $token = $this->compatibilityConfirmation('ConfirmLockActions');
        $this->client->publications = [];
        $this->device->RequestAction('ConfirmLockActions', 'stale');
        $this->device->WriteValueBoolean('state', false);
        $this->assertSilent();
        $this->device->RequestAction('ConfirmLockActions', $token);
        $this->assertSame([], $this->device->writes);
        $this->assertSilent();
        $this->assertStringNotContainsString('ConfirmLockActions', $this->device->GetConfigurationForm());
        $this->device->restartWithEmptyBuffers();
        $this->installYale();
        $this->device->WriteValueBoolean('state', false);
        $this->assertPublish(['state' => 'UNLOCK']);
        IPS_SetIdent($id, 'oldState');
        $new = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetParent($new, $this->id);
        IPS_SetIdent($new, 'state');
        $this->device->RequestAction('ConfirmLockActions', $token);
        $this->device->WriteValueBoolean('state', false);
        $this->assertSilent();
    }

    public function testYaleRejectsInconsistentEndpointBeforeAnyProbe(): void
    {
        $this->installYale();
        $this->assertTrue($this->device->Command('1/set', '{"state":"LOCK"}'));
        $this->assertPublish(['state' => 'LOCK'], 'lab/Desk/1/set');
        $this->device->definition['endpoints'][1]['clusters']['input'] = ['genPowerCfg'];
        $this->refresh($this->device->definition['exposes'], true);
        $this->assertFalse($this->device->SendSetCommand(['state' => 'UNLOCK']));
        $this->assertNotSame('ok', $this->device->RequestSet(['state' => 'LOCK'], 500)['status']);
        $this->assertFalse($this->device->CommandExt('Desk/196/set', '{"state":"LOCK"}'));
        $this->assertSilent();
    }

    public function testYaleSecurityTileNeedsMatchingPairFromOneReport(): void
    {
        $this->installYale();
        $this->assertSame('info', $this->device->primary()['level']);
        $this->receive(['state' => 'LOCK', 'lock_state' => 'locked'], true);
        $this->assertNotSame('safe', $this->device->primary()['level']);
        $this->receive(['state' => 'LOCK', 'lock_state' => 'locked']);
        $this->assertSame('safe', $this->device->primary()['level']);
        $this->receive(['battery' => 80]);
        $this->assertSame('safe', $this->device->primary()['level']);
        $this->receive(['state' => 'LOCK']);
        $this->receive(['lock_state' => 'locked']);
        $this->assertNotSame('safe', $this->device->primary()['level']);
        $this->receive(['state' => 'UNLOCK', 'lock_state' => 'locked']);
        $this->assertSame('warning', $this->device->primary()['level']);
        $this->receive(['state' => 'LOCK', 'lock_state' => 'locked', 'alarm' => 'deadbolt_jammed']);
        $this->assertSame('alert', $this->device->primary()['level']);
        $this->receive(['state' => 'LOCK', 'lock_state' => 'locked', 'tamper' => true]);
        $this->assertSame('alert', $this->device->primary()['level']);
        $this->device->restartWithEmptyBuffers();
        $this->assertNotSame('safe', $this->device->primary()['level']);
    }

    public function testLockActionsRequireDeclaredValues(): void
    {
        $this->installYale();
        $this->receive(['action' => 'lock']);
        $this->receive(['action' => 'keypad_unlock']);
        $this->assertSame('lock', GetValue($this->variable('action')));
        $fields = $this->device->definition['exposes'];
        $fields[1]['values'][] = 'keypad_unlock';
        $this->refresh($fields);
        $this->receive(['action' => 'keypad_unlock'], true);
        $this->receive(['action' => 'keypad_unlock']);
        $this->assertSame('keypad_unlock', GetValue($this->variable('action')));
        $this->assertSame(['action', 'action'], $this->device->writes);
    }

    public function testSunricherChoiceDoesNotRewriteHistoryOrReverseOldScripts(): void
    {
        $id = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetParent($id, $this->id);
        IPS_SetIdent($id, 'child_lock');
        SetValue($id, true);
        $this->install('SR-ZG9092A', self::childLock());
        $token = $this->compatibilityConfirmation('ConfirmChildLockInverted');
        $this->client->publications = [];
        $this->device->RequestAction('ConfirmChildLockInverted', $token);
        $this->device->RequestAction('ConfirmChildLockRegular', $token);
        $this->assertSame([], $this->device->writes);
        $this->assertTrue(GetValue($id));
        $this->assertSilent();
        $this->device->restartWithEmptyBuffers();
        $this->client->publications = [];
        $this->device->WriteValueBoolean('child_lock', true);
        $this->assertPublish(['child_lock' => 'UNLOCK']);
        $this->receive(['child_lock' => 'LOCK']);
        $this->assertFalse(GetValue($id));
    }

    public function testYaleEarlierGeneratedEndpointNeverActivatesLockOrReceivesUpdates(): void
    {
        $old = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetParent($old, $this->id);
        IPS_SetIdent($old, 'state_1');
        $this->installYale();
        $this->device->WriteValueBoolean('state', false);
        $this->device->WriteValueBoolean('state_1', false);
        $this->assertFalse($this->device->Command('set', '{"state_196":"UNLOCK"}'));
        $this->assertSilent();
        $this->receive(['state_1' => 'UNLOCK', 'state' => 'LOCK', 'lock_state' => 'locked']);
        $this->assertSame(0, IPS_GetVariable($old)['VariableUpdated']);
        $this->assertTrue(GetValue($this->variable('state')));
        $this->assertNotDeletable('state_1');
        $this->compatibilityConfirmation('ConfirmLockActions');
    }

    public function testSunricherRegularChoiceKeepsLockMeaningAcrossRollback(): void
    {
        $id = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetParent($id, $this->id);
        IPS_SetIdent($id, 'child_lock');
        $this->install('SR-ZG9095B', self::childLock());
        $this->device->RequestAction('ConfirmChildLockRegular', $this->compatibilityConfirmation('ConfirmChildLockRegular'));
        $this->refresh(self::childLock(true), true);
        $this->client->publications = [];
        $this->assertSame([], $this->device->writes);
        $this->device->WriteValueBoolean('child_lock', true);
        $this->assertPublish(['child_lock' => 'LOCK']);
        $this->receive(['child_lock' => 'LOCK']);
        $this->assertTrue(GetValue($id));
    }

    public function testAdvertisedToggleIsForwardedUnchanged(): void
    {
        $this->installSwitch('TS0601_switch_3_gang', 3, [], true);
        $this->device->WriteValueString('state_l2', 'TOGGLE');
        $this->assertPublish(['state_l2' => 'TOGGLE']);
        $this->assertTrue($this->device->Command('set', '{"state_l2":"TOGGLE"}'));
        $this->assertPublish(['state_l2' => 'TOGGLE']);
        $this->device->WriteValueBoolean('state_l2', false);
        $this->assertPublish(['state_l2' => 'OFF']);
    }

    public function testYaleActionApprovalDoesNotSurviveAnotherIeeeOrOldForm(): void
    {
        $id = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetParent($id, $this->id);
        IPS_SetIdent($id, 'state');
        $this->installYale();
        $token = $this->compatibilityConfirmation('ConfirmLockActions');
        $this->device->RequestAction('ConfirmLockActions', $token);
        $this->device->definition['ieeeAddr'] = '0x00124b0000000002';
        $this->refresh($this->device->definition['exposes'], true);
        $this->assertNotSame($token, $this->compatibilityConfirmation('ConfirmLockActions'));
        $this->client->publications = [];
        $this->device->RequestAction('ConfirmLockActions', $token);
        $this->device->WriteValueBoolean('state', false);
        $this->assertSilent();
    }

    public function testYalePreservesExplicitRawTokensAndFiltersPrivateReports(): void
    {
        $this->installYale();
        $this->assertFalse($this->device->SendSetCommand(['state' => 'lock']));
        $this->assertFalse($this->device->Command('set', '{"state":"TOGGLE"}'));
        $this->device->WriteValueString('state', 'TOGGLE');
        $this->assertFalse($this->device->SendSetCommand(['state' => ['state' => 'LOCK', 'code' => []]]));
        $this->assertSilent();
        $this->receive(['state' => 'LOCK', 'lock_state' => 'locked', 'pin_code' => 'dummy-code', 'code' => 'dummy-code']);
        $this->assertStringNotContainsString('dummy-code', json_encode($this->device->GetVariableMaintenanceInputs(), JSON_THROW_ON_ERROR));
    }

    public function testYaleSafetyTileInvalidatesPartialOrDisconnectedReports(): void
    {
        $this->installYale();
        $this->receive(['lock_state' => 'locked', 'state' => 'LOCK']);
        $this->assertStringContainsString('Reported locked', $this->device->GetVisualizationTile());
        $this->receive(['state' => 'INVALID']);
        $this->assertNotSame('safe', $this->device->primary()['level']);
        $this->receive(['state' => 'UNLOCK', 'lock_state' => 'not_fully_locked']);
        $this->assertSame('warning', $this->device->primary()['level']);
        $this->receive(['state' => 'LOCK', 'lock_state' => 'locked']);
        $this->device->MessageSink(time(), $this->id, FM_DISCONNECT, []);
        $this->assertNotSame('safe', $this->device->primary()['level']);
    }

    public function testLockEndpointUsesClusterWithoutManufacturerOrFixedNumber(): void
    {
        $this->installYale();
        $this->device->definition['endpoints'][1]['clusters']['input'] = ['257'];
        $this->refresh($this->device->definition['exposes'], true);
        $this->device->WriteValueBoolean('state', true);
        $this->assertPublish(['state' => 'LOCK']);
        unset($this->device->definition['manufacturerName']);
        $this->device->definition['endpoints'] = [3 => ['clusters' => ['input' => ['257']]]];
        $this->refresh($this->device->definition['exposes'], true);
        $this->assertTrue($this->device->Command('3/set', '{"state":"UNLOCK"}'));
        $this->assertPublish(['state' => 'UNLOCK'], 'lab/Desk/3/set');
        $this->assertFalse($this->device->Command('1/set', '{"state":"UNLOCK"}'));
        $this->assertSilent();
    }

    public function testUnclearedYaleTamperIsNotHiddenByAnUnrelatedPair(): void
    {
        $this->installYale();
        $this->receive(['tamper' => true]);
        $this->receive(['state' => 'LOCK', 'lock_state' => 'locked']);
        $this->assertSame('alert', $this->device->primary()['level']);
        $this->receive(['state' => 'LOCK', 'lock_state' => 'locked', 'tamper' => false], true);
        $this->assertSame('alert', $this->device->primary()['level']);
        $this->receive(['state' => 'LOCK', 'lock_state' => 'locked', 'tamper' => false]);
        $this->assertSame('safe', $this->device->primary()['level']);
    }

    public function testFloorAndProgramExposesRemainIndependent(): void
    {
        $this->installMoes();
        $key = 'program__weekdays_p1_hour';
        $id = $this->variable($key);
        $this->assertTrue(HasAction($id));
        $this->refresh([...self::moes(false), self::moes(true)[2]], true);
        $this->assertTrue(HasAction($id));
        $this->device->WriteValueInteger($key, 9);
        $this->assertPublish(['program' => ['weekdays_p1_hour' => 9]]);
        $this->refresh(self::moes(false), true);
        $this->assertSame($id, $this->variable($key));
        $this->assertTrue(HasAction($id));
    }

    public function testUnknownDeviceKeepsBinaryMeaningAndSuspendsRetiredActions(): void
    {
        $key = 'relay';
        $regular = self::binary($key, 'START', 'STOP', 7);
        $reversed = self::binary($key, 'STOP', 'START', 7);
        $this->install('External', [$regular]);
        $id = $this->variable($key);
        $this->refresh([$reversed], true);
        $this->device->restartWithEmptyBuffers();
        $this->receive([$key => 'START']);
        $this->assertTrue(GetValue($id));
        RequestAction($id, false);
        $this->assertPublish([$key => 'STOP']);
        $this->refresh([self::binary('online')]);
        $this->assertFalse(HasAction($id));
        $this->receive([$key => 'STOP']);
        $this->assertTrue(GetValue($id));
        $this->assertFalse($this->device->SendSetCommand([$key => 'STOP']));
        $this->assertNotDeletable($key);
        $this->assertSilent();
        $this->refresh([$reversed], true);
        $this->assertSame($id, $this->variable($key));
        RequestAction($id, true);
        $this->assertPublish([$key => 'START']);
    }

    public function testLegacyRecordMigratesWithoutLosingPolarityOrRetiredKeys(): void
    {
        $this->install('SR-ZG9092A', self::childLock(true));
        $this->refresh(self::childLock());
        $id = $this->variable('child_lock');
        $record = $this->device->GetVariableMaintenanceInputs()['DeviceCompatibility'];
        unset($record['revision']);
        $record['version'] = 1;
        $record['retired']['legacy_output'] = $record['fields']['child_lock'];
        $record['revision'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
        $this->device->replaceCompatibilityRecord(json_encode($record, JSON_THROW_ON_ERROR));
        $this->device->restartWithEmptyBuffers();
        $this->assertSame(2, $this->device->GetVariableMaintenanceInputs()['DeviceCompatibility']['version']);
        $this->assertSame($id, $this->variable('child_lock'));
        $this->assertFalse($this->device->SendSetCommand(['legacy_output' => 'LOCK']));
        $this->assertSame([], $this->device->writes);
        $this->assertSilent();
        RequestAction($id, true);
        $this->assertPublish(['child_lock' => 'UNLOCK']);
    }

    public function testNamedChannelDoesNotReplaceRetiredGlobalSwitch(): void
    {
        $channel = ['type' => 'switch', 'endpoint' => 'relay', 'features' => [
            ['name' => 'state'] + self::binary('state_relay', 'ON', 'OFF', 3)
        ]];
        $this->install('External', [...self::plug(false), $channel]);
        $global = $this->variable('state');
        $this->receive(['state' => 'ON', 'state_relay' => 'OFF']);
        $this->device->RequestAction('MeteredSwitchTile.Toggle', '{"ident":"state"}');
        $this->assertSilent();
        $this->device->RequestAction('MeteredSwitchTile.SetGlobal', 'OFF');
        $this->assertPublish(['state' => 'OFF']);
        $this->refresh([$channel], true);
        $this->assertFalse(HasAction($global));
        $this->assertArrayNotHasKey('state', $this->device->switches());
        $this->device->RequestAction('MeteredSwitchTile.SetGlobal', 'OFF');
        $this->assertSilent();
        $this->device->RequestAction('MeteredSwitchTile.Toggle', '{"ident":"state_relay"}');
        $this->assertPublish(['state_relay' => 'ON']);
    }

    public function testSecurityTileNeedsLiveReportForTextualBinaryTokens(): void
    {
        $this->install('External', [self::binary('alarm', 'ALERT', 'CLEAR')]);
        $this->receive(['alarm' => 'CLEAR'], true);
        $this->assertNotSame('safe', $this->device->primary()['level']);
        $this->receive(['alarm' => 'CLEAR']);
        $this->assertSame('safe', $this->device->primary()['level']);
        $this->receive(['alarm' => 'ALERT']);
        $this->assertSame('alert', $this->device->primary()['level']);
    }

    public function testCompositeChildRemovalAndReadOnlyParentSuspendExistingActions(): void
    {
        $config = ['name' => 'config', 'type' => 'composite', 'property' => 'config', 'access' => 3, 'features' => [
            self::measurement('start', '', 3), self::measurement('end', '', 3)
        ]];
        $this->install('External', [$config]);
        $id = $this->variable('config__end');
        $this->assertTrue(HasAction($id));
        $short = $config;
        array_pop($short['features']);
        $this->refresh([$short], true);
        $this->assertFalse(HasAction($id));
        $this->assertNotDeletable('config__end');
        $this->assertFalse($this->device->SendSetCommand(['config' => ['end' => 7]]));
        $this->refresh([['access' => 1] + $config], true);
        $this->assertFalse(HasAction($id));
        $this->assertFalse(HasAction($this->variable('config__start')));
        $this->assertSilent();
        $this->refresh([$config], true);
        $this->assertSame($id, $this->variable('config__end'));
        $this->assertTrue(HasAction($id));
    }

    public function testCredentialsAreExcludedFromReportsHistoryAndExports(): void
    {
        $fields = [['type' => 'text', 'property' => 'arm_action', 'name' => 'arm_action', 'access' => 1]];
        $this->install('Neutral', $fields);
        foreach ([false, true] as $bulk) {
            $this->refresh($fields, $bulk);
            foreach ([false, true] as $retained) {
                $this->device->debugLog = [];
                $secret = 'synthetic-access-value';
                $this->receive([
                    'arm_action'       => 'armed', 'arm_code' => $secret, 'pin_code' => $secret, 'rfid_code' => $secret,
                    'samples'          => [['card_code' => $secret, 'error_code' => 17], ['armCode' => $secret]],
                    'nested__arm_code' => $secret, 'error_code' => 5
                ], $retained);
                $data = $this->device->GetVariableMaintenanceInputs();
                $this->assertSame('armed', GetValue($this->variable('arm_action')));
                $this->assertSame(5, $data['LatestPayload']['error_code']);
                $this->assertSame([['error_code' => 17], []], $data['LatestPayload']['samples']);
                $this->assertArrayNotHasKey('arm_code', $data['VariableHistory']['fields']);
                $this->assertStringNotContainsString($secret, json_encode($data, JSON_THROW_ON_ERROR));
                $this->assertStringNotContainsString($secret, implode(' ', $this->device->debugLog));
                $export = base64_decode(explode(',', $this->device->UIExportDebugData(), 2)[1], true);
                $this->assertStringContainsString('arm_action', $export);
                $this->assertStringNotContainsString($secret, $export);
            }
        }
        $this->assertSilent();
    }

    public function testLegacyPayloadCleanupPreservesUnrelatedValuesAndVariableIds(): void
    {
        $this->install('Neutral', [self::measurement('battery', '%', 1)]);
        $id = $this->variable('battery');
        $this->device->lastPayload = ['arm_code' => 'old-access-value', 'battery' => 75];
        $this->device->latestPayload = ['nested' => ['pin_code' => 'old-access-value', 'error_code' => 7]];
        $this->assertStringNotContainsString('old-access-value', json_encode($this->device->GetVariableMaintenanceData()));
        for ($i = 0; $i < 2; ++$i) {
            IPS_ApplyChanges($this->id);
            $this->assertSame(['battery' => 75], $this->device->lastPayload);
            $this->assertSame(['nested' => ['error_code' => 7]], $this->device->latestPayload);
            $this->assertSame($id, $this->variable('battery'));
        }
    }

    public function testPlainJsonAndEscapedKeysAreFilteredWithoutDeviceDefinition(): void
    {
        $this->device->debugLog = [];
        $this->device->ReceiveData(json_encode([
            'Topic'   => 'lab/Desk',
            'Payload' => '{"arm_\u0063ode":"synthetic-secret","error_code":13,"rows":[{"pinCode":1234,"n":0}]}'
        ], JSON_THROW_ON_ERROR));
        $this->assertSame(['error_code' => 13, 'rows' => [['n' => 0]]], $this->device->latestPayload);
        $this->assertStringNotContainsString('synthetic-secret', implode(' ', $this->device->debugLog));
    }

    public function testAmbiguousCodesRequireSecurityContext(): void
    {
        $this->install('Neutral', [self::measurement('battery', '%', 1)]);
        $ordinary = ['code' => 'IR', 'action_code' => 'scene', 'pin' => 7];
        $this->receive($ordinary);
        $this->assertSame($ordinary, $this->device->latestPayload);
        $this->receive(['action_transaction' => 0, 'action_code' => 'private', 'code' => 'private', 'pin' => 'private']);
        $this->assertSame(['action_transaction' => 0], $this->device->latestPayload);
        foreach ([['state' => 'LOCK'], ['action' => 'disarm']] as $context) {
            $this->receive($context + ['code' => 'private', 'action_code' => 'private', 'pin' => 123]);
            $this->assertSame($context, $this->device->latestPayload);
        }
    }

    private static function binary(string $property, mixed $on = true, mixed $off = false, int $access = 1): array
    {
        return ['type' => 'binary', 'name' => $property, 'property' => $property, 'access' => $access, 'value_on' => $on, 'value_off' => $off];
    }

    private function install(string $model, array $exposes, array $info = []): void
    {
        $this->device->setModel($model);
        $this->device->definition = $info + ['model' => $model, 'ieeeAddr' => self::IEEE];
        $this->refresh($exposes);
        $this->client->publications = [];
        $this->device->writes = [];
    }

    private function refresh(array $exposes, bool $viaBridge = false): void
    {
        $this->device->definition['exposes'] = $exposes;
        if ($viaBridge) {
            $this->assertSame('ok', $this->device->UpdateDeviceVariables($this->gateway, 'lab')['status']);
        } else {
            $this->device->RequestAction('UpdateInfo', true);
        }
    }

    private function receive(array $payload, bool $retained = false, string $suffix = ''): void
    {
        $this->device->ReceiveData(json_encode([
            'Topic'   => 'lab/Desk' . $suffix,
            'Retain'  => $retained,
            'Payload' => bin2hex(json_encode($payload, JSON_THROW_ON_ERROR))
        ], JSON_THROW_ON_ERROR));
    }

    private function variable(string $ident): int
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->id);
        $this->assertIsInt($id, $ident);
        return $id;
    }

    private function assertPublish(array $expected, string $topic = 'lab/Desk/set'): void
    {
        $this->assertSame([$topic], array_column($this->client->publications, 'Topic'));
        $this->assertSame($expected, json_decode(hex2bin($this->client->publications[0]['Payload']), true, flags: JSON_THROW_ON_ERROR));
        $this->client->publications = [];
    }

    private function assertSilent(): void
    {
        $this->assertSame([], $this->client->publications, 'Keine MQTT-Probe und kein Befehl erlaubt');
    }

    private static function moes(bool $floor): array
    {
        $sensor = ['type' => 'enum', 'name' => 'sensor', 'property' => 'sensor', 'values' => ['IN', 'AL', 'OU'], 'access' => 3];
        $climate = ['type' => 'climate', 'features' => [
            ['name' => 'local_temperature', 'property' => 'local_temperature', 'type' => 'numeric', 'unit' => '°C', 'access' => 1],
            ['name' => 'current_heating_setpoint', 'property' => 'current_heating_setpoint', 'type' => 'numeric', 'unit' => '°C', 'access' => 3],
            ['name' => 'preset', 'property' => 'preset', 'type' => 'enum', 'values' => ['hold', 'program'], 'access' => 3]
        ]];
        if ($floor) {
            return [$sensor, $climate, ['name' => 'floor_temperature', 'property' => 'floor_temperature', 'type' => 'numeric', 'unit' => '°C', 'access' => 1]];
        }
        $features = [];
        foreach (['weekdays', 'saturday', 'sunday'] as $day) {
            foreach (range(1, 4) as $period) {
                foreach (['hour' => 'h', 'minute' => 'm', 'temperature' => '°C'] as $field => $unit) {
                    $key = $day . '_p' . $period . '_' . $field;
                    $features[] = ['name' => $key, 'property' => $key, 'type' => 'numeric', 'unit' => $unit, 'access' => 3];
                }
            }
        }
        return [$sensor, $climate,
            ['name' => 'program', 'property' => 'program', 'type' => 'composite', 'access' => 3, 'features' => $features],
            ['name' => 'max_temperature_limit', 'property' => 'max_temperature_limit', 'type' => 'numeric', 'unit' => '°C', 'access' => 3]
        ];
    }

    private function installMoes(bool $floorVariant = true): void
    {
        $this->install('BHT-002', self::moes(false), ['manufacturerName' => $floorVariant ? '_TZE284_ye5jkfsb' : '_TZE200_ye5jkfsb']);
    }

    private function compatibilityConfirmation(string $action): string
    {
        $form = $this->device->GetConfigurationForm();
        $this->assertSame(1, preg_match("/'" . $action . "', '([a-f0-9]{64})'/", $form, $matches), $action);
        return $matches[1];
    }

    private function installYale(): void
    {
        $this->install('ZYA-C4-MOD-S', [
            ['type' => 'lock', 'features' => [
                self::binary('state', 'LOCK', 'UNLOCK', 7),
                ['type' => 'enum', 'name' => 'lock_state', 'property' => 'lock_state', 'values' => ['not_fully_locked', 'locked', 'unlocked'], 'access' => 1]
            ]],
            ['name' => 'action', 'property' => 'action', 'type' => 'enum', 'values' => ['lock', 'unlock', 'auto_lock'], 'access' => 1]
        ], ['manufacturerName' => 'Yale', 'modelID' => 'Cap', 'endpoints' => [
            1   => ['clusters' => ['input' => ['closuresDoorLock', 'genPowerCfg']]],
            196 => ['clusters' => ['input' => ['genPowerCfg']]]
        ]]);
    }

    private static function plug(bool $lock): array
    {
        $switch = ['type' => 'switch', 'features' => [self::binary('state', 'ON', 'OFF', 7)]];
        return $lock ? [$switch, ...self::childLock()] : [$switch];
    }

    private function installSwitch(string $model, int $channels, array $extra = [], bool $toggle = false): array
    {
        $features = $model === 'ZMS-206EU-3' ? self::plug(false) : [];
        $keys = [];
        foreach (array_merge(array_map(fn ($n) => 'l' . $n, range(1, $channels)), $extra) as $endpoint) {
            $key = 'state_' . $endpoint;
            $keys[] = $key;
            $features[] = ['type' => 'switch', 'endpoint' => $endpoint, 'features' => [
                ['name' => 'state', 'endpoint' => $endpoint] + ($toggle ? ['value_toggle' => 'TOGGLE'] : [])
                    + self::binary($key, 'ON', 'OFF', $model === 'ZMS-206EU-3' ? 7 : 3)
            ]];
        }
        $this->install($model, $features);
        return $keys;
    }

    private static function door(bool $contact): array
    {
        return [
            $contact ? self::binary('contact', false, true) : self::binary('alarm'),
            self::binary('tamper'), self::binary('battery_low')
        ];
    }

    private function assertNotDeletable(string $key): void
    {
        $scan = StaleVariableCleanupHelper::ScanInstance($this->id);
        $this->assertSame([], $scan['errors']);
        foreach (array_merge($scan['reviewCandidates'], $scan['clearCandidates']) as $row) {
            if ($row['ident'] === $key) {
                $this->assertTrue($row['protected'], $key . ' is a deletion candidate');
            }
        }
        $this->variable($key);
    }

    private static function childLock(bool $legacy = false): array
    {
        return [self::binary('child_lock', $legacy ? 'UNLOCK' : 'LOCK', $legacy ? 'LOCK' : 'UNLOCK', 7)];
    }
}

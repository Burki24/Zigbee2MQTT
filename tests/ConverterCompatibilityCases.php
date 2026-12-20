<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;

/** Synthetische Ausschnitte der Converter-Verträge. Keine Verbindung zu einem echten Broker. */
trait ConverterCompatibilityCases
{
    public function testHeimanAlarmLevelsAndSmokeResetAreIndependent(): void
    {
        $this->install('S1-TL', self::heimanSmoke());
        $this->assertSame('security', $this->device->tileType());
        $id = $this->variable('alarm_state');
        $this->assertFalse(HasAction($id));
        $this->assertFalse($this->device->SendSetCommand(['alarm_state' => 'normal']));
        $this->assertSame('invalid', $this->device->RequestSet(['smoke' => false])['status']);
        $this->assertSilent();
        $this->receive(['smoke' => false, 'temperature' => 21.5, 'humidity' => 47]);
        $this->assertEquals(21.5, GetValue($this->variable('temperature')));
        $this->assertEquals(47, GetValue($this->variable('humidity')));
        $labels = [];
        foreach (['prealarm', 'alarmed', 'critical_alarm'] as $level) {
            $this->receive(['alarm_state' => $level]);
            $this->assertSame($level, GetValue($id));
            $primary = $this->device->primary();
            $this->assertSame('alarm_state', $primary['ident'], $level);
            $this->assertSame('alert', $primary['level']);
            $labels[] = $primary['formatted'];
        }
        $this->assertCount(3, array_unique($labels));
        $this->receive(['test' => false, 'smoke' => false]);
        $this->assertSame('alert', $this->device->primary()['level']);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame('alert', $this->device->primary()['level']);
        $this->receive(['smoke' => true, 'alarm_state' => 'normal']);
        $this->assertSame('smoke', $this->device->primary()['ident']);
        $this->assertSame('alert', $this->device->primary()['level']);
        $this->receive(['smoke' => false]);
        $this->assertSame('safe', $this->device->primary()['level']);
        $this->assertSame($id, $this->variable('alarm_state'));
        $this->assertSilent();
    }

    public function testHeimanUnreportedOrUnknownLevelCannotIndicateAllClear(): void
    {
        $this->install('S1-TL', self::heimanSmoke());
        $this->assertSame('warning', $this->device->primary()['level']);
        $this->receive(['alarm_state' => 'unrecognized', 'smoke' => false]);
        $this->assertSame('warning', $this->device->primary()['level']);
        $this->receive(['alarm_state' => 'critical_alarm']);
        $this->receive(['alarm_state' => null]);
        $this->assertSame('alert', $this->device->primary()['level']);
        $this->assertSilent();
    }

    public function testHeatzyHistoryDoesNotResetWhenRelayCoolsDown(): void
    {
        $this->install('micro-duo', [
            ['type' => 'switch', 'endpoint' => 'relay', 'features' => [
                ['name' => 'state', 'endpoint' => 'relay'] + self::binary('state_relay', 'ON', 'OFF', 7)
            ]],
            ['name' => 'device_temperature', 'endpoint' => 'relay'] + self::measurement('device_temperature_relay', '°C'),
            self::measurement('overheat_threshold', '°C'), self::measurement('power_overload_threshold', 'W'),
            self::choices('last_alarm', ['power_overload', 'overheat'])
        ]);
        $this->receive(['device_temperature_relay' => 61, 'overheat_threshold' => 60, 'power_overload_threshold' => 900]);
        foreach (['power_overload', 'overheat', 'overheat'] as $alarm) {
            $this->receive(['last_alarm' => $alarm]);
            $this->assertSame($alarm, GetValue($this->variable('last_alarm')));
        }
        $this->receive(['device_temperature_relay' => 25, 'state_relay' => 'OFF']);
        $this->assertSame('overheat', GetValue($this->variable('last_alarm')));
        $this->assertSame(3, array_count_values($this->device->writes)['last_alarm']);
        $this->assertEquals(25, GetValue($this->variable('device_temperature_relay')));
        $this->assertEquals(60, GetValue($this->variable('overheat_threshold')));
        $this->assertEquals(900, GetValue($this->variable('power_overload_threshold')));
        foreach (['device_temperature_relay', 'overheat_threshold', 'power_overload_threshold', 'last_alarm'] as $key) {
            $this->assertFalse(HasAction($this->variable($key)));
        }
        $this->assertSilent();
        RequestAction($this->variable('state_relay'), true);
        $this->assertPublish(['state_relay' => 'ON']);
    }

    public function testThirdRealityAddsSixReadingsWithoutReadingResetCommand(): void
    {
        $meters = ['ac_frequency' => 'Hz', 'power' => 'W', 'power_factor' => '', 'energy' => 'kWh', 'current' => 'A', 'voltage' => 'V'];
        $features = [];
        foreach ($meters as $name => $unit) {
            $features[] = self::measurement($name, $unit, 1);
        }
        $this->install('3RSP02028BZ', [...$features, self::choices('reset_total_energy', ['Reset'], 7)]);
        $before = $this->variable('power');
        $this->receive(['power' => 37]);
        $this->assertTrue($this->device->SendGetCommand());
        $this->assertPublish(['reset_total_energy' => ''], 'lab/Desk/get');
        foreach ($features as $i => $item) {
            $features[$i]['access'] = 5;
        }
        $this->refresh([...$features, self::choices('reset_total_energy', ['Reset'], 3)]);
        $this->assertSame($before, $this->variable('power'));
        $this->assertEquals(37, GetValue($before));
        foreach (array_keys($meters) as $key) {
            $this->assertFalse(HasAction($this->variable($key)));
        }
        $this->assertTrue($this->device->SendGetCommand());
        $this->assertPublish(array_fill_keys(array_keys($meters), ''), 'lab/Desk/get');
        foreach (array_keys($meters) as $key) {
            $this->assertFalse($this->device->SendSetCommand([$key => 1]));
        }
        $this->assertSilent();
    }

    public static function ozModels(): iterable
    {
        foreach (range(1, 6) as $count) {
            yield 'MG-AU0' . $count => [$count];
        }
    }

    #[DataProvider('ozModels')]
    public function testOzGangStatesAndLedSettingsAreSeparate(int $count): void
    {
        $features = [self::binary('backlight_switch', 'ON', 'OFF', 3)];
        foreach (range(1, $count) as $n) {
            $endpoint = 'l' . $n;
            $features[] = ['type' => 'switch', 'endpoint' => $endpoint, 'features' => [
                ['name' => 'state', 'endpoint' => $endpoint] + self::binary('state_' . $endpoint, 'ON', 'OFF', 3)
            ]];
            foreach (['on', 'off'] as $state) {
                $features[] = self::choices($endpoint . '_' . $state . '_color', ['red', 'cyan'], 7);
                $features[] = self::measurement($endpoint . '_' . $state . '_brightness', '%', 7);
            }
        }
        $this->install('MG-AU0' . $count . 'ZLPV01-NoMeter', $features);
        foreach (range(1, $count) as $n) {
            $key = 'state_l' . $n;
            $this->receive([$key => 'ON']);
            RequestAction($this->variable($key), false);
            $this->assertPublish([$key => 'OFF']);
            RequestAction($this->variable('l' . $n . '_on_color'), 'cyan');
            $this->assertPublish(['l' . $n . '_on_color' => 'cyan']);
            RequestAction($this->variable('l' . $n . '_off_brightness'), 33);
            $this->assertPublish(['l' . $n . '_off_brightness' => 33]);
            $this->assertTrue(GetValue($this->variable($key)));
        }
        RequestAction($this->variable('backlight_switch'), true);
        $this->assertPublish(['backlight_switch' => 'ON']);
        $this->assertFalse(@IPS_GetObjectIDByIdent('state', $this->id));
    }

    public static function repeatedEvents(): iterable
    {
        yield 'Aqara' => ['KD-R01D', ['single', 'double', 'hold', 'release', 'start_rotating', 'rotation', 'stop_rotating', 'press_turn_left', 'press_turn_right']];
        yield 'Lutron' => ['Z3-1BRL', ['brightness']];
        yield 'Legrand' => ['067646', ['identify', 'open', 'close', 'stop']];
    }

    #[DataProvider('repeatedEvents')]
    public function testRepeatedConverterEventsAreNotCoalesced(string $model, array $events): void
    {
        $this->install($model, [self::choices('action', $events), self::measurement('battery', '%', 1)]);
        foreach ($events as $event) {
            $this->device->writes = [];
            $this->receive(['action' => $event]);
            $this->receive(['action' => $event]);
            $this->receive(['battery' => 45]);
            $this->assertSame($event, GetValue($this->variable('action')));
            $this->assertSame(['action', 'action', 'battery'], $this->device->writes);
        }
        $this->assertFalse(HasAction($this->variable('action')));
        $this->assertSilent();
    }

    public function testRepeatedConverterLutronBrightnessUsesBothWritePaths(): void
    {
        $this->install('Z3-1BRL', [self::choices('action', ['brightness']),
            ['value_min' => 0, 'value_max' => 254] + self::measurement('brightness', '', 1)]);
        $this->device->directWrites = [];
        foreach ([1, 2] as $i) {
            $this->receive(['action' => 'brightness', 'brightness' => 127]);
        }
        $this->assertSame(['action', 'action'], $this->device->writes);
        $this->assertSame(['brightness', 'brightness'], $this->device->directWrites);
        $this->assertFalse(@IPS_GetObjectIDByIdent('onoff_read_response', $this->id));
        $this->assertSilent();
    }

    public function testLegrandActionListChangePreservesExistingAutomation(): void
    {
        $buttons = ['identify', 'open', 'close', 'stop'];
        $this->install('067646', [self::choices('action', [...$buttons, 'moving', 'stopped'])]);
        $this->receive(['action' => 'moving']);
        $id = $this->variable('action');
        $this->device->writes = [];
        $this->refresh([self::choices('action', $buttons)]);
        $this->assertSame($id, $this->variable('action'));
        $this->assertSame('moving', GetValue($id));
        $this->assertSame([], $this->device->writes);
        $this->receive(['action' => 'stop']);
        $this->assertSame('stop', GetValue($id));
        $this->assertSilent();
    }

    public function testLegrandCoverEndStopPreservesReportedMovement(): void
    {
        $this->install('067776A', [self::binary('moving'), self::measurement('position', '%', 7),
            self::choices('action', ['opening', 'closing', 'stopped'])]);
        foreach ([['opening', 100], ['closing', 0]] as [$action, $position]) {
            $this->receive(['moving' => true, 'action' => $action]);
            $this->receive(['position' => $position]);
            $this->assertTrue(GetValue($this->variable('moving')));
            $this->receive(['moving' => false, 'action' => 'stopped']);
            $this->assertFalse(GetValue($this->variable('moving')));
            $this->assertSame('stopped', GetValue($this->variable('action')));
        }
        $this->assertSilent();
    }

    public function testRealtimeMeterEnergyDoesNotRefreshPhaseValues(): void
    {
        $this->install('TO-Q-SA1', [self::measurement('voltage', 'V', 1), self::measurement('current', 'A', 1),
            self::measurement('power', 'W', 1), self::measurement('energy', 'kWh', 1)]);
        $sample = ['voltage' => 230, 'current' => 1.5, 'power' => 345];
        $this->receive($sample);
        $this->device->writes = [];
        $this->device->directWrites = [];
        $this->receive(['energy' => 51]);
        $this->assertSame([], $this->device->directWrites);
        $this->assertSame(['energy'], $this->device->writes);
        foreach ($sample as $key => $value) {
            $this->assertEquals($value, GetValue($this->variable($key)));
        }
        $this->receive($sample);
        $this->assertSame(['energy', 'current', 'power'], $this->device->writes);
        $this->assertSame(['voltage'], $this->device->directWrites);
        $this->assertSilent();
    }

    public function testAvattoProposalNeverConvertsStoredBoostIntoValveState(): void
    {
        $legacy = [self::binary('boost_heating', 'ON', 'OFF', 3), self::binary('scale_protection', 'ON', 'OFF', 3)];
        $this->install('TS0601_thermostat_14', $legacy);
        $this->receive(['boost_heating' => 'ON', 'scale_protection' => 'OFF']);
        $boost = $this->variable('boost_heating');
        $scale = $this->variable('scale_protection');
        $this->device->writes = [];
        $this->refresh([self::binary('state', 'ON', 'OFF', 3)]);
        $this->assertSame($boost, $this->variable('boost_heating'));
        $this->assertSame($scale, $this->variable('scale_protection'));
        $this->assertFalse(HasAction($boost));
        $this->assertFalse(HasAction($scale));
        $state = $this->variable('state');
        $this->assertFalse(HasAction($state));
        $this->assertTrue(GetValue($boost));
        $this->assertSame([], $this->device->writes);
        $this->assertSilent();
        $this->device->restartWithEmptyBuffers();
        $this->receive(['boost_heating' => 'OFF', 'scale_protection' => 'ON'], true);
        $this->assertTrue(GetValue($boost));
        $this->assertFalse(GetValue($scale));
        $this->assertNotDeletable('boost_heating');
        $this->assertNotDeletable('scale_protection');
        $this->assertFalse($this->device->SendSetCommand(['boost_heating' => 'ON']));
        $this->assertFalse($this->device->Command('set', '{"scale_protection":"OFF"}'));
        $this->assertSame('invalid', $this->device->RequestSet(['state' => 'OFF'])['status']);
        $this->device->WriteValueBoolean('state', false);
        $this->assertSilent();
        $this->receive(['state' => 'ON']);
        $this->assertTrue(GetValue($state));
        $this->refresh($legacy);
        $this->assertSame($boost, $this->variable('boost_heating'));
        $this->assertTrue(HasAction($boost));
        $this->assertTrue(HasAction($scale));
        $this->assertFalse(HasAction($state));
        $this->assertSilent();
        RequestAction($boost, false);
        $this->assertPublish(['boost_heating' => 'OFF']);
    }

    public function testAvattoValveCannotBeSwitchedAfterFreshInstallOrRepeatedRefresh(): void
    {
        $features = [
            self::binary('state', 'ON', 'OFF', 3),
            ['type' => 'climate', 'features' => [self::choices('system_mode', ['heat', 'auto', 'off'], 3)]]
        ];
        $this->install('TS0601_thermostat_14', $features);
        $this->refresh($features, true);
        $this->assertFalse(HasAction($this->variable('state')));
        IPS_DeleteVariable($this->variable('state'));
        $this->device->RequestAction('ToggleVariableCreation', 'state');
        $this->assertFalse(HasAction($this->variable('state')));
        $this->assertFalse($this->device->CommandExt('Desk/set', '{"state":"OFF"}'));
        $this->assertSilent();
        RequestAction($this->variable('system_mode'), 'heat');
        $this->assertPublish(['system_mode' => 'heat']);
    }

    public function testReadOnlyConverterFieldsCannotBeWrittenByScripts(): void
    {
        $this->install('micro-duo', [self::measurement('overheat_threshold', '°C'), self::choices('last_alarm', ['power_overload', 'overheat'])]);
        $this->device->WriteValueInteger('overheat_threshold', 42);
        $this->assertSilent();
        $this->assertFalse($this->device->SendSetCommand(['last_alarm' => 'overheat']));
        $this->assertFalse($this->device->Command('set', '{"overheat_threshold":40}'));
        $this->assertFalse($this->device->CommandExt('Desk/set', '{"power_overload_threshold":90}'));
        $this->assertFalse($this->device->Command('relay/set', '{"device_temperature":40}'));
        $this->assertSame('invalid', $this->device->RequestSet(['state_relay' => 'OFF', 'overheat_threshold' => 42])['status']);
        $this->assertSilent();
        $this->assertTrue($this->device->SendGetCommand());
        $this->assertPublish(['overheat_threshold' => ''], 'lab/Desk/get');
        $this->assertSilent();
    }

    public function testMoesCountdownAndSwitchNeverSubstituteForOneAnother(): void
    {
        $this->install('ZM9LT1', [
            ['type' => 'switch', 'features' => [self::binary('state', 'ON', 'OFF', 7)]],
            ['value_min' => 0, 'value_max' => 43200, 'value_step' => 1] + self::measurement('countdown', 's', 7)
        ]);
        $this->receive(['state' => 'ON', 'countdown' => 10]);
        foreach ([43200, 0] as $seconds) {
            RequestAction($this->variable('countdown'), $seconds);
            $this->assertPublish(['countdown' => $seconds]);
        }
        $this->receive(['countdown' => 0]);
        $this->assertTrue(GetValue($this->variable('state')));
        RequestAction($this->variable('state'), false);
        $this->assertPublish(['state' => 'OFF']);
    }
    private static function measurement(string $property, string $unit, int $access = 5): array
    {
        return ['type' => 'numeric', 'property' => $property, 'name' => $property, 'access' => $access, 'unit' => $unit];
    }

    private static function choices(string $property, array $values, int $access = 1): array
    {
        return ['type' => 'enum', 'property' => $property, 'name' => $property, 'access' => $access, 'values' => $values];
    }

    private static function heimanSmoke(): array
    {
        return [
            self::binary('smoke'), self::binary('test'), self::binary('battery_low'),
            self::choices('alarm_state', ['normal', 'prealarm', 'alarmed', 'critical_alarm'], 5),
            self::measurement('temperature', '°C'), self::measurement('humidity', '%')
        ];
    }
}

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

    public function testEnOceanIdenticalPressesUpdateTwiceEvenWithoutARelease(): void
    {
        $this->install('PTM 215Z', [self::choices('action', ['press_1', 'release_1'])]);
        $action = $this->variable('action');
        $this->receive(['action' => 'press_1']);
        $this->assertSame('press_1', GetValue($action));
        $this->assertGreaterThan(0, IPS_GetVariable($action)['VariableChanged']);
        self::markConverterTimes($action);
        $this->receive(['action' => 'press_1']);
        $this->assertSame(['action', 'action'], $this->device->writes);
        $this->assertSame('press_1', GetValue($action));
        $this->assertGreaterThan(100, IPS_GetVariable($action)['VariableUpdated']);
        $this->assertSame(90, IPS_GetVariable($action)['VariableChanged']);
        $this->receive(['action' => 'release_1']);
        $this->assertSame('release_1', GetValue($action));
        $this->assertGreaterThan(90, IPS_GetVariable($action)['VariableChanged']);
        $this->assertSame(['action', 'action', 'action'], $this->device->writes);
        $this->assertSilent();
    }

    public static function enOceanDeliveries(): iterable
    {
        // Funkzähler 41, verspätete Kopie von 41, dann 42. Nur MQTT-Ausgaben gelangen zum Modul.
        yield 'copy dropped upstream' => [null, 2];
        yield 'copy published by older converter' => [['action' => 'press_1'], 3];
    }

    #[DataProvider('enOceanDeliveries')]
    public function testEnOceanOnlyDeliveredActionsReachAutomations(?array $lateDelivery, int $expected): void
    {
        $this->install('PTM 215Z', [self::choices('action', ['press_1']), self::measurement('linkquality', 'lqi', 1)]);
        $action = $this->variable('action');
        $this->receive(['action' => 'press_1']);
        self::markConverterTimes($action);
        if ($lateDelivery !== null) {
            $this->receive($lateDelivery);
        }
        // Eine reine Zustandsmeldung darf die noch im zusammengeführten Payload stehende Aktion nicht wiederholen.
        $this->receive(['linkquality' => 80]);
        $data = $this->device->GetVariableMaintenanceInputs();
        $this->assertSame('press_1', $data['LastPayload']['action']);
        $this->assertArrayNotHasKey('action', $data['LatestPayload']);
        $this->assertSame($lateDelivery !== null, IPS_GetVariable($action)['VariableUpdated'] > 100);
        $this->assertSame(90, IPS_GetVariable($action)['VariableChanged']);
        $this->receive(['action' => 'press_1']);
        $this->assertSame([...array_fill(0, $expected - 1, 'action'), 'linkquality', 'action'], $this->device->writes);
        $this->assertSame([], $this->device->directWrites);
        $this->assertSilent();
    }

    public static function ikeaMotionOrders(): iterable
    {
        yield 'converter order' => [['action' => 'motion', 'occupancy' => true, 'illuminance_above_threshold' => false], false];
        yield 'occupancy first' => [['occupancy' => true, 'illuminance_above_threshold' => false, 'action' => 'motion'], true];
    }

    #[DataProvider('ikeaMotionOrders')]
    public function testIkeaMotionKeepsReportOrderAndDoesNotReplayActionOnClear(array $report, bool $occupiedAtAction): void
    {
        $old = [self::binary('occupancy'), self::binary('illuminance_above_threshold')];
        $this->install('E1525/E1745', $old);
        $occupancy = $this->variable('occupancy');
        $this->receive(['occupancy' => false]);
        $this->refresh([...$old, self::choices('action', ['motion'])], true);
        $action = $this->variable('action');
        $this->assertSame($occupancy, $this->variable('occupancy'));
        $this->assertFalse(HasAction($action));
        $this->assertSame(0, IPS_GetVariable($action)['VariableUpdated']);
        $this->assertSame(['occupancy'], $this->device->writes);
        $this->device->writes = [];
        $seen = [];
        $this->device->afterWrite = static function (string $ident) use (&$seen, $action, $occupancy): void
        {
            if ($ident === 'action') {
                $seen[] = [GetValue($action), GetValue($occupancy)];
            }
        };
        $this->receive($report);
        $this->assertSame(array_keys($report), $this->device->writes);
        $this->assertSame([['motion', $occupiedAtAction]], $seen);
        $this->assertTrue(GetValue($occupancy));
        self::markConverterTimes($action, $occupancy);
        $this->receive($report);
        $this->assertSame([['motion', $occupiedAtAction], ['motion', true]], $seen);
        foreach ([$action, $occupancy] as $id) {
            $this->assertGreaterThan(100, IPS_GetVariable($id)['VariableUpdated']);
            $this->assertSame(90, IPS_GetVariable($id)['VariableChanged']);
        }
        self::markConverterTimes($action, $occupancy);
        $this->receive(['occupancy' => false]);
        $this->assertFalse(GetValue($occupancy));
        $this->assertGreaterThan(90, IPS_GetVariable($occupancy)['VariableChanged']);
        $this->assertSame('motion', GetValue($action));
        $this->assertSame(100, IPS_GetVariable($action)['VariableUpdated']);
        $this->assertSame(90, IPS_GetVariable($action)['VariableChanged']);
        $this->assertSame([...array_keys($report), ...array_keys($report), 'occupancy'], $this->device->writes);
        $this->assertSame([], $this->device->directWrites);
        $this->assertSilent();
    }

    public function testIkeaMotionPartialMessagesNeverSupplyTheOtherProperty(): void
    {
        $this->install('E1525/E1745', [self::binary('occupancy'), self::choices('action', ['motion'])]);
        $occupancy = $this->variable('occupancy');
        $action = $this->variable('action');
        $this->receive(['occupancy' => true]);
        $this->assertSame(0, IPS_GetVariable($action)['VariableUpdated']);
        $this->receive(['occupancy' => false]);
        self::markConverterTimes($occupancy);
        $this->receive(['action' => 'motion']);
        $this->assertFalse(GetValue($occupancy));
        $this->assertSame(100, IPS_GetVariable($occupancy)['VariableUpdated']);
        $this->assertSame(90, IPS_GetVariable($occupancy)['VariableChanged']);
        $this->assertSame('motion', GetValue($action));
        $this->assertSame(['occupancy', 'occupancy', 'action'], $this->device->writes);
        $this->assertSilent();
    }

    public function testAqaraMotionE1MissingOccupancyRemainsUnreportedOrKeepsLastValue(): void
    {
        $this->install('RTCGQ15LM', [self::binary('occupancy'), self::measurement('battery', '%', 1), self::measurement('illuminance', 'lx', 1)]);
        $occupancy = $this->variable('occupancy');
        $this->receive(['illuminance' => 42, 'battery' => 80]);
        $this->assertSame(0, IPS_GetVariable($occupancy)['VariableUpdated']);
        $this->assertSame(0, IPS_GetVariable($occupancy)['VariableChanged']);
        $this->receive(['occupancy' => true]);
        self::markConverterTimes($occupancy);
        $this->receive(['battery' => 78], true);
        $this->receive(['illuminance' => 0]);
        $this->assertTrue(GetValue($occupancy));
        $this->assertSame(100, IPS_GetVariable($occupancy)['VariableUpdated']);
        $this->assertSame(90, IPS_GetVariable($occupancy)['VariableChanged']);
        $this->assertSame(['illuminance', 'battery', 'occupancy', 'battery', 'illuminance'], $this->device->writes);
        $this->assertSilent();
    }

    public function testAqaraMotionFP300PirDoesNotSubstituteForPresence(): void
    {
        $this->install('PS-S04D', [self::binary('presence', true, false, 5), self::binary('pir_detection', true, false, 5)]);
        $presence = $this->variable('presence');
        $pir = $this->variable('pir_detection');
        $this->receive(['presence' => false, 'pir_detection' => true]);
        $this->assertFalse(GetValue($presence));
        $this->assertTrue(GetValue($pir));
        self::markConverterTimes($presence, $pir);
        $this->receive(['pir_detection' => true]);
        $this->assertSame(100, IPS_GetVariable($presence)['VariableUpdated']);
        $this->assertGreaterThan(100, IPS_GetVariable($pir)['VariableUpdated']);
        $this->assertSame(90, IPS_GetVariable($pir)['VariableChanged']);
        $this->receive(['presence' => true]);
        $this->receive(['pir_detection' => false]);
        $this->assertTrue(GetValue($presence));
        $this->assertFalse(GetValue($pir));
        $this->assertSame(['presence', 'pir_detection', 'pir_detection', 'presence', 'pir_detection'], $this->device->writes);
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

    public static function voltageReadings(): iterable
    {
        yield 'normal battery' => ['mV', 3000, 3.0];
        yield 'below old limit' => ['mV', 399, 0.399];
        yield 'at old limit' => ['mV', 400, 0.4];
        yield 'above old limit' => ['mV', 401, 0.401];
        yield 'zero' => ['mV', 0, 0.0];
        yield 'negative' => ['mV', -500, -0.5];
        yield 'scale once' => ['mV', 415000, 415.0];
        yield 'volts at old limit' => ['V', 400, 400.0];
        yield 'volts above old limit' => ['V', 415, 415.0];
        yield 'fractional volts' => [' V ', 400.5, 400.5];
    }

    #[DataProvider('voltageReadings')]
    public function testVoltageUsesDeclaredUnitOnEveryReport(string $unit, float $raw, float $expected): void
    {
        $this->install('Meter', [self::measurement('voltage', $unit, 1)]);
        $id = $this->variable('voltage');
        $this->device->directWrites = [];
        foreach ([false, false, true] as $retained) {
            $this->receive(['voltage' => $raw], $retained);
            $this->assertEqualsWithDelta($expected, GetValue($id), 1e-10);
        }
        $this->receive(['voltage' => null]);
        $this->receive(['battery' => 80]);
        $this->assertSame(['voltage', 'voltage', 'voltage'], $this->device->directWrites);
        $this->assertNotContains('voltage', $this->device->writes);
        $this->assertSame(' V', IPS_GetVariable($id)['VariablePresentation']['SUFFIX']);
        $this->assertSame($id, $this->variable('voltage'));
        $this->assertSilent();
    }

    public function testVoltageRefreshAndRestartKeepHistoryAndCustomPresentation(): void
    {
        $mv = self::measurement('voltage', 'mV', 1) + ['value_min' => 0, 'value_max' => 5000, 'value_step' => 1];
        $volt = self::measurement('voltage', 'V', 1);
        $this->install('Meter', [$mv]);
        $id = $this->variable('voltage');
        $this->assertEquals(5, IPS_GetVariable($id)['VariablePresentation']['MAX']);
        $custom = ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'SUFFIX' => ' custom'];
        IPS_SetVariableCustomPresentation($id, $custom);
        $archive = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        AC_SetLoggingStatus($archive, $id, true);
        $past = [['TimeStamp' => time() - 60, 'Value' => 400.0]];
        AC_AddLoggedValues($archive, $id, $past);
        $this->receive(['voltage' => 3000]);
        $this->device->directWrites = [];
        $this->refresh([$volt], true);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame([], $this->device->directWrites);
        $this->assertSame(3.0, GetValue($id));
        $this->receive(['voltage' => 415]);
        $this->assertSame(415.0, GetValue($id));
        $this->assertSame(415, $this->device->GetVariableMaintenanceInputs()['LastPayload']['voltage']);
        $this->refresh([$mv]);
        $this->assertSame(415.0, GetValue($id));
        $this->receive(['voltage' => 400]);
        $this->assertSame(0.4, GetValue($id));
        $this->assertSame(400, $this->device->GetVariableMaintenanceInputs()['LastPayload']['voltage']);
        $this->assertSame(['voltage', 'voltage'], $this->device->directWrites);
        $this->assertSame($id, $this->variable('voltage'));
        $this->assertSame($custom, IPS_GetVariable($id)['VariableCustomPresentation']);
        $this->assertTrue(AC_GetLoggingStatus($archive, $id));
        $this->assertSame($past, AC_GetLoggedValues($archive, $id, 0, $past[0]['TimeStamp'], 0));
        $this->assertSilent();
    }

    public function testVoltageFallbackDoesNotDependOnDefinitionOrderOrOtherFields(): void
    {
        $mv = self::measurement('voltage', 'mV', 1);
        $volt = self::measurement('voltage', 'V', 1);
        $missing = $mv;
        unset($missing['unit']);
        $this->install('Meter', [$volt]);
        $id = $this->variable('voltage');
        foreach ([[$missing], [$mv, $volt], [$volt, $mv], [$missing, $volt], [self::measurement('voltage', '?')]] as $definitions) {
            $this->refresh($definitions);
            $this->receive(['voltage' => 400]);
            $this->assertSame(400.0, GetValue($id));
            $this->receive(['voltage' => 3000]);
            $this->assertSame(3.0, GetValue($id));
        }
        $this->assertSilent();
    }

    public function testVoltageUsesCurrentMqttDefinitionWithoutReplayingEarlierReports(): void
    {
        $mv = self::measurement('voltage', 'mV', 1);
        $volt = self::measurement('voltage', 'V', 1);
        $this->install('Meter', [$volt]);
        $id = $this->variable('voltage');
        $this->receive(['voltage' => 415]);
        $this->device->directWrites = [];
        $this->receive(['exposes' => [$mv]]);
        $this->assertSame([], $this->device->directWrites);
        $this->assertSame(415.0, GetValue($id));
        $this->receive(['voltage' => 400]);
        $this->assertSame(0.4, GetValue($id));
        $this->receive(['exposes' => [$volt, $volt], 'voltage' => 415]);
        $this->assertSame(415.0, GetValue($id));
        $this->receive(['exposes' => [], 'voltage' => 3000]);
        $this->assertSame(3000.0, GetValue($id));
        $this->assertSame(['voltage', 'voltage', 'voltage'], $this->device->directWrites);
        $this->assertSilent();
    }

    public function testVoltageChannelUnitsAndCompositeValuesStayIndependent(): void
    {
        $this->install('Meter', [
            ['type' => 'switch', 'features' => [self::binary('state_1'), self::binary('state_2'), self::measurement('voltage', 'V', 1)]],
            ['type' => 'composite', 'property' => 'diagnostics', 'features' => [self::measurement('voltage', 'mV', 1)]],
            ['name' => 'voltage', 'endpoint' => '1'] + self::measurement('voltage_1', 'mV', 1),
            ['name' => 'voltage', 'endpoint' => '2'] + self::measurement('voltage_2', 'V', 1),
            self::measurement('battery_voltage', 'V', 1),
            self::measurement('valve_motor_running_voltage', 'mV', 1)
        ]);
        $sample = ['voltage' => 415, 'voltage_1' => 3000, 'voltage_2' => 420, 'battery_voltage' => 3.1, 'valve_motor_running_voltage' => 2500];
        $this->receive($sample);
        foreach ($sample as $key => $raw) {
            $this->assertEquals($raw, GetValue($this->variable($key)), $key);
        }
        $this->assertSame(['voltage_1', 'voltage_2', 'battery_voltage', 'valve_motor_running_voltage'], $this->device->writes);
        $archive = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        $id = $this->variable('voltage_1');
        AC_SetLoggingStatus($archive, $id, true);
        AC_AddLoggedValues($archive, $id, [['TimeStamp' => time() - 60, 'Value' => 2900]]);
        $this->device->RequestAction('MeteredSwitchTile.OpenArchive', '{"ident":"voltage_1","range":"day"}');
        $tile = json_decode($this->device->lastTile, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('mV', $tile['archive']['unit']);
        $this->assertSame(2900, $tile['archive']['points'][0]['value']);
        $values = $tile['values'];
        $this->assertSame('mV', $values['voltage_1']['unit']);
        $this->assertSame('3000.0 mV', $values['voltage_1']['formatted']);
        $this->assertSame('420.0 V', $values['voltage_2']['formatted']);
        $this->assertSame('415.0 V', $values['voltage']['formatted']);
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

    public function testAvattoMigrationNeverConvertsStoredBoostIntoValveState(): void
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
        $this->assertTrue(HasAction($state));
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
        $this->assertSame('invalid', $this->device->RequestSet(['state' => 'OFF', 'boost_heating' => 'ON'])['status']);
        $this->device->WriteValueBoolean('scale_protection', true);
        $this->assertSilent();
        RequestAction($state, true);
        $this->assertPublish(['state' => 'ON']);
        $this->device->WriteValueBoolean('state', false);
        $this->assertPublish(['state' => 'OFF']);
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

    public function testAvattoValveFollowsWritableExposeAfterRefreshAndRecreation(): void
    {
        $features = [
            self::binary('state', 'ON', 'OFF', 3),
            ['type' => 'climate', 'features' => [self::choices('system_mode', ['heat', 'auto', 'off'], 3)]]
        ];
        $this->install('TS0601_thermostat_14', $features);
        $this->refresh($features, true);
        $this->assertTrue(HasAction($this->variable('state')));
        IPS_DeleteVariable($this->variable('state'));
        $this->device->RequestAction('ToggleVariableCreation', 'state');
        $this->assertTrue(HasAction($this->variable('state')));
        $this->assertFalse($this->device->SendSetCommand(['state' => 'TOGGLE']));
        $this->assertSilent();
        $this->assertTrue($this->device->CommandExt('Desk/set', '{"state":"OFF"}'));
        $this->assertPublish(['state' => 'OFF']);
        RequestAction($this->variable('system_mode'), 'heat');
        $this->assertPublish(['system_mode' => 'heat']);
        $this->assertSame('ok', $this->device->RequestSet(['state' => 'ON'], 500)['status']);
        $this->assertSame(['lab/Desk/request/get', 'lab/Desk/request/set'], array_column($this->client->publications, 'Topic'));
        $payload = json_decode(hex2bin($this->client->publications[1]['Payload']), true, flags: JSON_THROW_ON_ERROR);
        unset($payload['transaction']);
        $this->assertSame(['state' => 'ON'], $payload);
    }

    public function testReadOnlyConverterFieldsCannotBeWrittenByScripts(): void
    {
        $this->install('micro-duo', [self::measurement('overheat_threshold', '°C'), self::choices('last_alarm', ['power_overload', 'overheat']),
            self::measurement('power_overload_threshold', 'W', 1), self::measurement('device_temperature', '°C', 1)]);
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

    /** Der Kernel-Stub speichert Sekunden. Feste Ausgangszeiten machen Wiederholungen ohne Wartezeit messbar. */
    private static function markConverterTimes(int ...$ids): void
    {
        $storage = new ReflectionProperty(IPS\VariableManager::class, 'variables');
        $variables = $storage->getValue();
        foreach ($ids as $id) {
            $variables[$id]['VariableUpdated'] = 100;
            $variables[$id]['VariableChanged'] = 90;
        }
        $storage->setValue(null, $variables);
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

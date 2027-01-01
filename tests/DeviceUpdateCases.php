<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;

trait DeviceUpdateCases
{
    public static function endpointUpdates(): iterable
    {
        foreach ([false, true] as $bulk) {
            foreach ([false, true] as $cacheFirst) {
                yield ($bulk ? 'bulk' : 'form') . ($cacheFirst ? ' cache first' : ' extension first') => [$bulk, $cacheFirst];
            }
        }
    }

    #[DataProvider('endpointUpdates')]
    public function testDeviceUpdateDoesNotResurrectOldDetailsAtTheSameEndpoint(bool $bulk, bool $cacheFirst): void
    {
        $fields = [self::measurement('power', 'W', 1)];
        $old = [1 => ['clusters'    => ['input' => ['genOnOff']], 'bindings' => [['cluster' => 'genOnOff']],
            'configured_reportings' => [['cluster' => 'genOnOff', 'attribute' => 'onOff']]]];
        $new = [1 => ['clusters' => ['input' => []], 'bindings' => [], 'configured_reportings' => []]];
        $this->publishEndpoints($old);
        $this->install('TestMeter', $fields, ['endpoints' => $old, 'interview_state' => 'SUCCESSFUL']);
        $power = $this->variable('power');
        if ($cacheFirst) {
            $this->publishEndpoints($new);
        }
        $this->device->definition['endpoints'] = $new;
        $this->refresh($fields, $bulk);
        $this->assertSame($new, $this->device->endpointDetails());
        $this->device->restartWithEmptyBuffers();
        $this->device->RequestAction('RefreshBindingReportingInfo', true);
        $this->assertSame($new, $this->device->endpointDetails());
        $this->publishEndpoints($new);
        $this->publishEndpoints($old, 'SUCCESSFUL', true);
        $this->device->RequestAction('RefreshBindingReportingInfo', true);
        $this->assertSame($new, $this->device->endpointDetails());
        $changed = [1 => ['clusters' => ['input' => ['genLevelCtrl']]]];
        $this->publishEndpoints($changed);
        $this->device->RequestAction('RefreshBindingReportingInfo', true);
        $this->assertSame($changed, $this->device->endpointDetails());
        $this->assertSame($power, $this->variable('power'));
        $this->assertSilent();
    }

    #[DataProvider('endpointUpdates')]
    public function testDeviceUpdateRequiresAgreementAfterEndpointRemoval(bool $bulk, bool $cacheFirst): void
    {
        $old = [1 => ['id' => 1], 2 => ['id' => 2]];
        $new = [1 => ['id' => 1]];
        $fields = [self::measurement('power', 'W', 1)];
        $this->publishEndpoints($old, 'SUCCESSFUL', true);
        $this->install('TestMeter', $fields, ['endpoints' => $old, 'interview_state' => 'SUCCESSFUL']);
        $id = $this->variable('power');
        if ($cacheFirst) {
            $this->publishEndpoints($new);
        } else {
            $this->device->definition['endpoints'] = $new;
        }
        if ($bulk) {
            $this->assertNotSame('ok', $this->device->UpdateDeviceVariables($this->gateway, 'lab')['status']);
        } else {
            $this->assertFalse($this->device->refreshDefinition());
        }
        $this->assertSame($old, $this->device->endpointDetails());
        $this->publishEndpoints($new);
        $this->device->definition['endpoints'] = $new;
        $this->refresh($fields, $bulk);
        $this->publishEndpoints($old, 'SUCCESSFUL', true);
        $this->device->RequestAction('RefreshBindingReportingInfo', true);
        $this->assertSame($new, $this->device->endpointDetails());
        $this->assertFalse($this->device->Command('2/set', '{"state":"ON"}'));
        $this->assertSame($id, $this->variable('power'));
        $this->assertSilent();
    }

    public function testDeviceUpdateLegacyCacheAndIncompleteInterviews(): void
    {
        $fields = [self::measurement('power', 'W', 1)];
        $endpoints = [1 => ['id' => 1, 'bindings' => [['cluster' => 'genOnOff']]]];
        $this->publishEndpoints($endpoints, '', true);
        $this->install('TestMeter', $fields, ['endpoints' => [1 => ['id' => 1]]]);
        $this->assertSame($endpoints[1]['bindings'], $this->device->endpointDetails()[1]['bindings']);
        $before = $this->device->endpointDetails();
        foreach (['IN_PROGRESS', 'FAILED'] as $state) {
            $this->publishEndpoints([2 => ['id' => 2]], $state);
            $this->publishEndpoints($endpoints, 'SUCCESSFUL', true);
            $this->device->RequestAction('RefreshBindingReportingInfo', true);
            $this->assertSame($before, $this->device->endpointDetails());
            $this->assertFalse($this->device->Command('1/set', '{"state":"ON"}'));
        }
        $this->assertSilent();
    }

    public function testDeviceUpdateCoverKeepsReportedDirectionAndHalfSeconds(): void
    {
        $key = 'manual_calibration_compensation_time';
        $fields = [
            ['type' => 'cover', 'features' => [
                self::choices('state', ['OPEN', 'CLOSE', 'STOP'], 3),
                self::measurement('position', '%', 7) + ['value_min' => 0, 'value_max' => 100]
            ]],
            self::choices('moving', ['stop', 'forward', 'reverse']),
            self::binary('motor_reversal', 'ON', 'OFF', 7),
            self::binary('manual_calibration_compensation', 'ON', 'OFF', 7),
            self::measurement($key, 's', 7) + ['value_min' => 0, 'value_max' => 120, 'value_step' => 0.5]
        ];
        $this->install('MINI-ZBRBS', $fields, ['options' => ['invert_cover' => false]]);
        $id = $this->variable($key);
        foreach ([false, true] as $invert) {
            $this->device->definition['options']['invert_cover'] = $invert;
            $this->refresh($fields, $invert);
            $this->assertSame($id, $this->variable($key));
            $this->receive(['motor_reversal' => $invert ? 'ON' : 'OFF']);
            $this->assertSame($invert, GetValue($this->variable('motor_reversal')));
            foreach ([[29, 'reverse', 'OPEN'], [71, 'forward', 'CLOSE'], [71, 'stop', 'STOP']] as [$position, $moving, $state]) {
                $this->receive(compact('position', 'moving', 'state'));
                $this->assertEquals($position, GetValue($this->variable('position')));
                $this->assertSame($moving, GetValue($this->variable('moving')));
                $this->assertSame($state, GetValue($this->variable('state')));
                RequestAction($this->variable('state'), $state);
                $this->assertPublish(['state' => $state]);
            }
        }
        foreach ([0, 0.5, 119.5, 120] as $seconds) {
            $this->receive([$key => $seconds]);
            $this->assertSame((float) $seconds, GetValue($id));
            RequestAction($id, (float) $seconds);
            $this->assertPublish([$key => $seconds]);
        }
        RequestAction($this->variable('motor_reversal'), false);
        $this->assertPublish(['motor_reversal' => 'OFF']);
    }

    public function testDeviceUpdatePairedCoverCommandsKeepBothExplicitValues(): void
    {
        $switch = 'manual_calibration_compensation';
        $time = 'manual_calibration_compensation_time';
        $this->install('MINI-ZBRBS', [
            self::binary($switch, 'ON', 'OFF', 7),
            self::measurement($time, 's', 7) + ['value_min' => 0, 'value_max' => 120, 'value_step' => 0.5]
        ]);
        foreach ([[], [$switch => 'OFF', $time => 0], [$switch => 'ON', $time => 2.5]] as $report) {
            if ($report !== []) {
                $this->receive($report);
            }
            $this->device->writes = [];
            foreach (['ON', 'OFF'] as $state) {
                RequestAction($this->variable($switch), $state === 'ON');
                $this->assertPublish([$switch => $state]);
                foreach ([0, 0.5, 119.5, 120] as $seconds) {
                    $pair = [$switch => $state, $time => $seconds];
                    foreach ([$pair, array_reverse($pair, true)] as $command) {
                        $this->assertTrue($this->device->SendSetCommand($command));
                        $this->assertPublish($command);
                    }
                }
            }
            $this->assertSame([], $this->device->writes);
        }
    }

    public static function definitionRefreshPaths(): iterable
    {
        yield 'single' => [false];
        yield 'bulk' => [true];
    }

    #[DataProvider('definitionRefreshPaths')]
    public function testDeviceUpdatePropertyRenameDoesNotRedirectReferences(bool $bulk): void
    {
        $old = ['type' => 'text', 'name' => 'MOTDETAT', 'property' => 'MOTDETAT', 'access' => 1];
        $new = array_replace($old, ['property' => 'mot_d_etat']);
        $this->install('TestMeter', [$old, $new]);
        $source = $this->variable('MOTDETAT');
        $target = $this->variable('mot_d_etat');
        $this->device->protect($source);
        SetValue($source, 'old');
        self::markConverterTimes($source, $target);
        $this->refresh([$new], $bulk);
        $this->device->restartWithEmptyBuffers();
        $this->assertNotDeletable('MOTDETAT');
        $this->assertSame($source, $this->variable('MOTDETAT'));
        $this->assertSame($target, $this->variable('mot_d_etat'));
        $this->assertSame(100, IPS_GetVariable($target)['VariableUpdated']);
        $this->receive(['mot_d_etat' => 'new']);
        $this->assertSame('new', GetValue($target));
        $this->assertSame('old', GetValue($source));
        $this->assertSame(100, IPS_GetVariable($source)['VariableUpdated']);
        $this->assertSilent();
    }

    #[DataProvider('definitionRefreshPaths')]
    public function testDeviceUpdatePreservesCustomPresentationAndRefreshesOnlyRequestedDefaults(bool $bulk): void
    {
        $field = self::choices('probe_mode', ['one', 'two'], 3);
        $this->install('TestDevice', [$field]);
        $id = $this->variable('probe_mode');
        $custom = IPS_GetVariable($id)['VariablePresentation'];
        $custom['ICON'] = 'star';
        IPS_SetVariableCustomPresentation($id, $custom);
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $script);
        IPS_SetName($id, 'My choice');
        SetValue($id, 'two');
        self::markConverterTimes($id);
        $field['values'][] = 'three';
        foreach ([[$bulk, $bulk ? 2 : 3], [false, 3], [true, 3]] as [$viaBridge, $optionCount]) {
            $this->refresh([$field], $viaBridge);
            $this->assertSame($id, $this->variable('probe_mode'));
            $variable = IPS_GetVariable($id);
            $this->assertSame($custom, $variable['VariableCustomPresentation']);
            $this->assertSame($script, $variable['VariableCustomAction']);
            $this->assertSame('My choice', IPS_GetName($id));
            $this->assertSame('two', GetValue($id));
            $this->assertSame(100, $variable['VariableUpdated']);
            $this->assertSame(90, $variable['VariableChanged']);
            $this->assertCount($optionCount, json_decode($variable['VariablePresentation']['OPTIONS'], true, flags: JSON_THROW_ON_ERROR));
        }
        $this->assertSilent();
    }

    #[DataProvider('definitionRefreshPaths')]
    public function testDeviceUpdateTypeConflictPreservesIdentityUntilRollback(bool $bulk): void
    {
        $old = self::choices('probe_mode', ['one', 'two'], 3);
        $this->install('TestDevice', [$old]);
        $id = $this->variable('probe_mode');
        $this->device->protect($id);
        $custom = IPS_GetVariable($id)['VariablePresentation'];
        IPS_SetVariableCustomPresentation($id, $custom);
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $script);
        SetValue($id, 'two');
        self::markConverterTimes($id);
        $this->refresh([self::binary('probe_mode', 'ON', 'OFF', 3), self::binary('online')], $bulk);
        $this->assertSame($id, $this->variable('probe_mode'));
        $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
        $this->receive(['probe_mode' => 'ON', 'online' => true]);
        $this->assertTrue(GetValue($this->variable('online')));
        $this->device->restartWithEmptyBuffers();
        $this->device->WriteValueString('probe_mode', 'one');
        $this->receive(['probe_mode' => 'OFF']);
        $this->assertSame($id, $this->variable('probe_mode'));
        $this->assertSame('two', GetValue($id));
        $this->assertSame(100, IPS_GetVariable($id)['VariableUpdated']);
        $this->assertSame($custom, IPS_GetVariable($id)['VariableCustomPresentation']);
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->assertSilent();
        $this->refresh([$old], $bulk);
        $this->assertSame($this->id, IPS_GetVariable($id)['VariableAction']);
        $this->receive(['probe_mode' => 'one']);
        $this->assertSame('one', GetValue($id));
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->assertSilent();
    }

    #[DataProvider('definitionRefreshPaths')]
    public function testDeviceUpdateFractionalStepCannotTruncatePreviousInteger(bool $bulk): void
    {
        $field = self::measurement('probe_limit', '', 3) + ['value_min' => 0, 'value_max' => 35, 'value_step' => 1];
        $this->install('TestDevice', [$field]);
        $id = $this->variable('probe_limit');
        SetValue($id, 9);
        self::markConverterTimes($id);
        $field['value_step'] = 0.5;
        $this->refresh([$field], $bulk);
        $this->receive(['probe_limit' => 7.5]);
        $this->assertSame($id, $this->variable('probe_limit'));
        $this->assertSame(9, GetValue($id));
        $this->assertSame(100, IPS_GetVariable($id)['VariableUpdated']);
        $this->assertFalse(HasAction($id));
        $this->assertSilent();
    }

    #[DataProvider('definitionRefreshPaths')]
    public function testDeviceUpdateRevokesOnlyModuleActionWhenWriteAccessIsLost(bool $bulk): void
    {
        $field = self::choices('probe_mode', ['one', 'two'], 3);
        $this->install('TestDevice', [$field]);
        $id = $this->variable('probe_mode');
        $this->assertSame($this->id, IPS_GetVariable($id)['VariableAction']);
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $script);
        $readOnly = array_replace($field, ['access' => 1]);
        $this->refresh([$readOnly], $bulk);
        $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->receive(['probe_mode' => 'one']);
        $this->assertSame('one', GetValue($id));
        $this->device->WriteValueString('probe_mode', 'two');
        $this->assertSilent();
        $this->refresh([$field], $bulk);
        $this->assertSame($this->id, IPS_GetVariable($id)['VariableAction']);
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->device->WriteValueString('probe_mode', 'two');
        $this->assertPublish(['probe_mode' => 'two']);
    }

    public function testDeviceUpdateBulkAccessChangesCannotGrantNewActions(): void
    {
        $read = self::binary('state_l1', 'ON', 'OFF', 1);
        $write = array_replace($read, ['access' => 3]);
        $this->install('TestSwitch', [$read]);
        $id = $this->variable('state_l1');
        $this->refresh([$write], true);
        $this->assertFalse(HasAction($id));
        $this->refresh([$write]);
        $this->assertTrue(HasAction($id));
        $this->refresh([$read], true);
        $this->assertFalse(HasAction($id));
        $this->device->WriteValueBoolean('state_l1', true);
        $this->assertSilent();
        $this->refresh([$write], true);
        $this->assertTrue(HasAction($id));
        RequestAction($id, true);
        $this->assertPublish(['state_l1' => 'ON']);
    }

    #[DataProvider('definitionRefreshPaths')]
    public function testNumericWriteChecksCurrentLimitsWithoutChangingReportedValue(bool $bulk): void
    {
        $key = 'unoccupied_delay';
        $field = self::measurement($key, 's', 7) + ['value_min' => 30, 'value_max' => 3600];
        $this->install('M1P-E', [$field]);
        $id = $this->variable($key);
        $this->receive([$key => 3000]);
        RequestAction($id, 3600);
        $this->assertPublish([$key => 3600]);

        $field['value_max'] = 1800;
        $this->refresh([$field], $bulk);
        $this->assertSame($id, $this->variable($key));
        $this->assertSame($bulk ? 3600.0 : 1800.0, IPS_GetVariable($id)['VariablePresentation']['MAX']);
        $this->assertEquals(3000, GetValue($id));
        $this->receive([$key => 3001]);
        $this->device->writes = [];
        foreach ([29, 1801, 3600] as $value) {
            RequestAction($id, $value);
            $this->device->WriteValueInteger($key, $value);
            $this->assertFalse($this->device->SendSetCommand([$key => $value]));
            $this->assertSame('invalid', $this->device->RequestSet([$key => $value])['status']);
        }
        $this->assertFalse($this->device->Command('set', '{"unoccupied_delay":29}'));
        $this->assertFalse($this->device->CommandExt('Desk/set', '{"unoccupied_delay":1801}'));
        $this->assertSilent();
        $this->assertSame([], $this->device->writes);
        $this->assertEquals(3001, GetValue($id));
        foreach ([30, 1800] as $value) {
            RequestAction($id, $value);
            $this->assertPublish([$key => $value]);
        }
        $this->assertTrue($this->device->ReadValue($key));
        $this->assertPublish([$key => ''], 'lab/Desk/get');
    }

    public function testNumericWriteChecksStepsAndRejectsTheWholeCommand(): void
    {
        $limit = self::measurement('probe_limit', '°C', 7) + ['value_min' => -0.3, 'value_max' => 2, 'value_step' => 0.2];
        $offset = self::commandField('offset', 'numeric', ['value_step' => 0.25]);
        $this->install('Neutral', [$limit, self::commandObject('adjust', [$offset]), self::measurement('duration', 's', 3) + ['value_min' => 1]]);
        $this->device->WriteValueFloat('probe_limit', 0.2);
        foreach ([0.2, 2, -0.5, '0.1', false, null, INF, NAN] as $value) {
            $this->assertFalse($this->device->SendSetCommand(['duration' => 1.5, 'probe_limit' => $value]));
        }
        $this->assertFalse($this->device->SendSetCommand(['adjust' => ['offset' => 0.3]]));
        $this->assertSilent();
        $payload = ['duration' => 1.5, 'probe_limit' => 0.3, 'adjust' => ['offset' => -0.25], 'custom' => 99];
        $this->assertTrue($this->device->SendSetCommand($payload));
        $this->assertPublish($payload);
    }

    public function testNumericWriteOnlyFieldKeepsItsValueAfterRejection(): void
    {
        $key = 'probe_limit';
        $field = self::measurement($key, 's', 2) + ['value_min' => 1, 'value_step' => 2];
        $this->install('Neutral', [$field]);
        $this->device->RequestAction($key, 3);
        $this->assertPublish([$key => 3]);
        $id = $this->variable($key);
        $this->assertEquals(3, GetValue($id));
        $this->device->directWrites = [];
        $this->device->RequestAction($key, 4);
        $field['value_step'] = 0;
        $this->refresh([$field], true);
        $this->assertFalse($this->device->SendSetCommand([$key => 5]));
        $this->assertSilent();
        $this->assertSame([], $this->device->directWrites);
        $this->assertEquals(3, GetValue($id));
    }

    public function testNumericWriteUsesSavedExposesBeforeFirstRefresh(): void
    {
        $key = 'probe_limit';
        $field = self::measurement($key, 's', 7) + ['value_max' => 20];
        $this->install('Neutral', [$field, self::commandObject('adjust', [$field])]);
        $record = $this->device->GetVariableMaintenanceInputs()['DeviceCompatibility'];
        $expected = $record['fields'];
        unset($record['revision'], $record['numericWriteRanges'], $record['fields'][$key]['writeRange'],
            $record['fields']['adjust']['children'][$key]['writeRange']);
        $record['revision'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
        $this->device->replaceCompatibilityRecord(json_encode($record, JSON_THROW_ON_ERROR));
        $this->device->restartWithEmptyBuffers();
        $this->assertSame($expected, $this->device->GetVariableMaintenanceInputs()['DeviceCompatibility']['fields']);
        $this->assertFalse($this->device->SendSetCommand([$key => 21]));
        $this->assertFalse($this->device->SendSetCommand(['adjust' => [$key => 21]]));
        $this->assertSilent();
        $this->assertTrue($this->device->SendSetCommand([$key => 19.5]));
        $this->assertPublish([$key => 19.5]);
    }

    public function testNumericWriteRechecksDefinitionAfterRequestProbe(): void
    {
        $field = self::measurement('probe_limit', 's', 7) + ['value_max' => 40];
        $this->install('Neutral', [$field]);
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($field): void
        {
            $field['value_max'] = 20;
            $this->refresh([$field], true);
            $this->receive($request + ['status' => 'ok', 'data' => []], false, '/response/get');
        };
        $this->assertNotContains($this->device->RequestSet(['probe_limit' => 30], 500)['status'], ['ok', 'sent']);
        $this->assertSame(['lab/Desk/request/get'], array_column($this->client->publications, 'Topic'));
    }

    public function testNumericWriteUsesTheSelectedEndpointAndLatestStep(): void
    {
        $fields = [];
        foreach (['l1' => 10, 'l2' => 20] as $channel => $max) {
            $fields[] = ['name' => 'limit', 'endpoint' => $channel, 'value_max' => $max]
                + self::measurement('limit_' . $channel, 'W', 7);
        }
        $this->install('Neutral', $fields);
        $this->assertFalse($this->device->Command('l1/set', '{"limit":15}'));
        $this->assertSilent();
        $this->assertTrue($this->device->Command('l2/set', '{"limit":15}'));
        $this->assertPublish(['limit' => 15], 'lab/Desk/l2/set');
        $fields[1]['value_step'] = 2;
        $this->refresh($fields, true);
        $this->assertFalse($this->device->Command('l2/set', '{"limit":15}'));
        $this->assertSilent();
        $this->assertTrue($this->device->Command('l2/set', '{"limit":16}'));
        $this->assertPublish(['limit' => 16], 'lab/Desk/l2/set');
    }

    public function testNumericWriteUsesDeviceUnitsAndDeclaredPresetValues(): void
    {
        $this->install('Neutral', [['type' => 'light', 'features' => [
            self::measurement('brightness', '', 7) + ['value_min' => 0, 'value_max' => 254],
            self::measurement('color_temp', 'mired', 7) + [
                'value_min' => 153,
                'value_max' => 454,
                'presets'   => [['name' => 'previous', 'value' => 65535]]
            ]
        ]]]);
        $this->device->RequestAction('brightness', 100);
        $this->assertPublish(['brightness' => 254]);
        $this->device->RequestAction('color_temp_kelvin', 4000);
        $this->assertPublish(['color_temp' => 250]);
        $this->assertFalse($this->device->SendSetCommand(['brightness' => 255]));
        $this->assertFalse($this->device->SendSetCommand(['color_temp' => 65534]));
        $this->assertSilent();
        $this->assertTrue($this->device->SendSetCommand(['color_temp' => 65535]));
        $this->assertPublish(['color_temp' => 65535]);
    }

    public function testDeviceUpdateNumericRangeAndHistorySurviveBulkAndSingleRefresh(): void
    {
        $field = self::measurement('probe_limit', '°C', 3) + ['value_min' => 0, 'value_max' => 30, 'value_step' => 0.5];
        $this->install('TestMeter', [$field]);
        $id = $this->variable('probe_limit');
        $archive = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        AC_SetLoggingStatus($archive, $id, true);
        $past = [['TimeStamp' => time() - 60, 'Value' => 18.5]];
        AC_AddLoggedValues($archive, $id, $past);
        $custom = ['PRESENTATION' => VARIABLE_PRESENTATION_SLIDER, 'MIN' => 5.0, 'MAX' => 25.0];
        IPS_SetVariableCustomPresentation($id, $custom);
        $field['value_max'] = 35;
        $this->refresh([$field], true);
        $this->assertSame(30.0, IPS_GetVariable($id)['VariablePresentation']['MAX']);
        $this->refresh([$field]);
        $this->assertSame(35.0, IPS_GetVariable($id)['VariablePresentation']['MAX']);
        $this->assertSame($custom, IPS_GetVariable($id)['VariableCustomPresentation']);
        $this->assertSame($id, $this->variable('probe_limit'));
        $this->assertSame($past, AC_GetLoggedValues($archive, $id, 0, $past[0]['TimeStamp'], 0));
        $this->assertSilent();
    }

    public function testDeviceUpdateLegacyIntegerVoltageKeepsIdentityWhenExposeAppears(): void
    {
        $this->install('TestMeter', [self::measurement('power', 'W', 1)]);
        $id = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        IPS_SetParent($id, $this->id);
        IPS_SetIdent($id, 'voltage');
        $this->receive(['voltage' => 2750]);
        $this->assertSame(2, GetValue($id));
        self::markConverterTimes($id);
        $this->refresh([self::measurement('voltage', 'mV', 1)]);
        $this->device->restartWithEmptyBuffers();
        $this->receive(['voltage' => 3100]);
        $this->assertSame($id, $this->variable('voltage'));
        $this->assertSame(2, GetValue($id));
        $this->assertSame(100, IPS_GetVariable($id)['VariableUpdated']);
        $this->assertSame(3100, $this->device->GetVariableMaintenanceInputs()['LastPayload']['voltage']);
        $this->assertSilent();
    }

    public function testManualVoltageReplacementKeepsOldIdAndWaitsForANewMeasurement(): void
    {
        $this->install('TestMeter', [self::measurement('power', 'W', 1)]);
        $old = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        IPS_SetParent($old, $this->id);
        IPS_SetIdent($old, 'voltage');
        $this->receive(['voltage' => 2750]);
        $this->refresh([self::measurement('voltage', 'mV', 1)]);
        $this->device->restartWithEmptyBuffers();
        self::markConverterTimes($old);
        IPS_SetIdent($old, 'voltage_legacy_integer');
        $this->device->RequestAction('ToggleVariableCreation', 'voltage');
        $new = $this->variable('voltage');
        $this->assertNotSame($old, $new);
        $this->assertSame(VARIABLETYPE_FLOAT, IPS_GetVariable($new)['VariableType']);
        $this->assertSame('V', trim(IPS_GetVariable($new)['VariablePresentation']['SUFFIX']));
        $this->assertSame(0, IPS_GetVariable($new)['VariableUpdated']);
        $this->assertSame(0, IPS_GetVariable($new)['VariableAction']);
        $this->device->restartWithEmptyBuffers();
        $this->receive(['voltage' => 2875]);
        $this->assertSame(2.875, GetValue($new));
        $this->assertSame($old, $this->variable('voltage_legacy_integer'));
        $this->assertSame(2, GetValue($old));
        $this->assertSame(100, IPS_GetVariable($old)['VariableUpdated']);
        $this->assertSilent();
    }

    public function testDeviceUpdateLightPreservesExplicitTransition(): void
    {
        $this->install('WZ5_dim_2', [['type' => 'light', 'features' => [
            self::binary('state', 'ON', 'OFF', 7), self::measurement('brightness', '', 7)
        ]]]);
        foreach ([['state' => 'ON'], ['state' => 'OFF'], ['brightness' => 128]] as $change) {
            foreach ([0, 0.5, 3] as $time) {
                $command = $change + ['transition' => $time];
                $this->assertTrue($this->device->SendSetCommand($command));
                $this->assertPublish($command);
            }
        }
    }

    public function testDeviceUpdateYijaKeepsAllLogicalChannelsSeparate(): void
    {
        $fields = [self::choices('action', ['scene_1', 'scene_4', 'group_1', 'group_9'])];
        $properties = [];
        foreach (['l1', 'l2', 'l3', 'l4'] as $channel) {
            foreach (['state', 'curtain_switch', 'dimmer_switch'] as $name) {
                $key = $name . '_' . $channel;
                $feature = ['name' => $name, 'endpoint' => $channel] + self::binary($key, 'ON', 'OFF', 3);
                $fields[] = $name === 'state' ? ['type' => 'switch', 'endpoint' => $channel, 'features' => [$feature]] : $feature;
                $properties[] = $key;
            }
        }
        $this->publishEndpoints([1 => ['id' => 1]]);
        $this->install('YIJA-M8-Pro EN-fyo3jcz7', $fields, ['endpoints' => [1 => ['id' => 1]], 'interview_state' => 'SUCCESSFUL']);
        $ids = array_map(fn ($key) => $this->variable($key), $properties);
        $this->assertCount(12, array_unique($ids));
        foreach ($properties as $i => $key) {
            $this->device->writes = [];
            $this->receive([$key => 'ON']);
            $this->assertTrue(GetValue($ids[$i]));
            $this->assertSame([$key], $this->device->writes);
            RequestAction($ids[$i], false);
            $this->assertPublish([$key => 'OFF']);
        }
        $this->device->writes = [];
        foreach (['scene_1', 'group_9', 'scene_4', 'group_1'] as $event) {
            $this->receive(['action' => $event]);
            $this->assertSame($event, GetValue($this->variable('action')));
        }
        $this->assertSame(array_fill(0, 4, 'action'), $this->device->writes);
        $this->assertSilent();
    }

    public function testButtonActionAcceptsRepeatedUndeclaredValues(): void
    {
        $this->install('Generic button', [self::choices('action', ['single', 'double'])]);
        $id = $this->variable('action');
        foreach (['single', 'on', 'off', 'New_Hold', '0'] as $value) {
            $this->receive(['action' => $value]);
            $this->assertSame($value, GetValue($id));
            self::markConverterTimes($id);
            $this->receive(['action' => $value]);
            $this->assertGreaterThan(100, IPS_GetVariable($id)['VariableUpdated']);
            $this->assertSame(90, IPS_GetVariable($id)['VariableChanged']);
        }
        $this->assertSame(array_fill(0, 10, 'action'), $this->device->writes);
        $this->assertFalse(HasAction($id));
        $this->assertSilent();
    }

    public function testButtonActionLearnsTranslatedOptionsAcrossRefreshAndRestart(): void
    {
        $field = self::choices('action', ['single', 'double']);
        $this->install('Generic button', [$field]);
        $id = $this->variable('action');
        $expected = ['single' => 'Einmal', 'double' => 'Zweimal'];
        $this->assertSame($expected, $this->buttonActionOptions($id));
        $custom = IPS_GetVariable($id)['VariablePresentation'];
        $custom['ICON'] = 'star';
        IPS_SetVariableCustomPresentation($id, $custom);
        IPS_SetName($id, 'Living room button');
        foreach (['tripple' => 'Dreimal', 'release_2' => 'Freigabe 2', 'new_gesture' => 'New Gesture'] as $value => $caption) {
            $this->receive(['action' => $value]);
            $expected[$value] = $caption;
            $this->assertSame($expected, $this->buttonActionOptions($id));
            $this->assertSame($value, GetValue($id));
        }
        $this->receive(['action' => 'tripple']);
        self::markConverterTimes($id);
        $this->refresh([$field], true);
        $this->assertSame($expected, $this->buttonActionOptions($id));
        $updated = $field;
        $updated['values'][] = 'tripple';
        $this->refresh([$updated]);
        $this->assertSame($expected, $this->buttonActionOptions($id));
        $this->refresh([$field]);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame($id, $this->variable('action'));
        $this->assertSame($expected, $this->buttonActionOptions($id));
        $this->assertSame($custom, IPS_GetVariable($id)['VariableCustomPresentation']);
        $this->assertSame('Living room button', IPS_GetName($id));
        $this->assertSame('tripple', GetValue($id));
        $this->assertSame(100, IPS_GetVariable($id)['VariableUpdated']);
        $this->assertSame(array_fill(0, 4, 'action'), $this->device->writes);
        $this->assertFalse($this->device->SendSetCommand(['action' => 'tripple']));
        $this->assertSilent();
    }

    public function testButtonActionKeepsCommandsAndReplacementDevicesSeparate(): void
    {
        $field = self::choices('action', ['single']);
        $this->install('First button', [$field]);
        $id = $this->variable('action');
        $this->receive(['action' => 'double']);
        $this->assertSame(['single' => 'Einmal', 'double' => 'Zweimal'], $this->buttonActionOptions($id));
        $this->refresh([self::choices('action', ['single'], 3)]);
        $this->receive(['action' => 'tripple']);
        $this->assertSame(['action'], $this->device->writes);
        $this->assertFalse($this->device->SendSetCommand(['action' => 'double']));
        $this->device->definition['ieeeAddr'] = '0x00124b0000000002';
        $this->refresh([$field]);
        $this->assertSame(['single' => 'Einmal'], $this->buttonActionOptions($id));
        $this->assertSilent();
    }

    public function testButtonActionAlsoLearnsForReadOnlyText(): void
    {
        $this->install('Text button', [['name' => 'action', 'property' => 'action', 'type' => 'text', 'access' => 1]]);
        $id = $this->variable('action');
        $this->receive(['action' => 'press_1']);
        $this->assertSame('press_1', GetValue($id));
        $this->device->restartWithEmptyBuffers();
        $this->assertSame(['press_1' => 'Drücke 1'], $this->buttonActionOptions($id));
        $this->assertSilent();
    }

    public function testButtonActionNotifiesOnceAndIncludesMissingCaptionInBridgeReport(): void
    {
        $this->install('Generic button', [self::choices('action', ['single', 'double'])]);
        $this->device->notifications = [];
        $this->receive(['action' => 'tripple']);
        $this->receive(['action' => 'release_2']);
        $this->receive(['action' => '0']);
        $this->receive(['action' => 'old_gesture'], true);
        $this->assertSame([], $this->device->notifications);
        $this->receive(['action' => 'new_gesture']);
        $this->assertCount(1, $this->device->notifications);
        $this->assertStringContainsString('fehlt eine Übersetzung', $this->device->notifications[0]);
        $this->assertStringContainsString('new_gesture', $this->device->notifications[0]);
        $this->assertStringContainsString('New Gesture', $this->device->notifications[0]);
        $this->assertContains(['value' => 'New Gesture'], $this->device->missingTranslations);
        $this->receive(['action' => 'new_gesture']);
        $this->device->restartWithEmptyBuffers();
        $this->receive(['action' => 'new_gesture']);
        $this->assertCount(1, $this->device->notifications);
        $this->assertContains(['value' => 'New Gesture'], $this->device->missingTranslations);
        $result = $this->device->UpdateDeviceVariables($this->gateway, 'lab');
        $this->assertSame('ok', $result['status']);
        $this->assertSame([['type' => 'value', 'value' => 'New Gesture']], $result['translations']);
        $this->assertSilent();
    }

    public function testButtonActionDoesNotGrowDisplayForOversizedValues(): void
    {
        $this->install('Generic button', [self::choices('action', ['single'])]);
        $id = $this->variable('action');
        $value = str_repeat('x', 257);
        $this->receive(['action' => $value]);
        $this->assertSame($value, GetValue($id));
        $this->assertSame(['single' => 'Einmal'], $this->buttonActionOptions($id));
        $this->assertSilent();
    }

    public function testButtonActionIgnoresInvalidAndRetainedReports(): void
    {
        $this->install('Generic button', [self::choices('action', ['single']), self::choices('action_type', ['press'])]);
        $this->receive(['action' => 'single']);
        foreach (['', '  ', null, true, 5, [], ['value' => 'on']] as $value) {
            $this->receive(['action' => $value]);
        }
        $this->receive(['action' => 'on'], true);
        $this->receive(['action' => 'single'], true);
        $this->receive(['action_type' => 'off']);
        $this->assertSame(['single' => 'Einmal'], $this->buttonActionOptions($this->variable('action')));
        $this->assertSame(['action'], $this->device->writes);
        $this->assertSame('single', GetValue($this->variable('action')));
        $this->assertSilent();
    }

    public function testDeviceUpdateLegrandDelayedCopyAndDistinctPresses(): void
    {
        $this->install('ZLGP17/ZLGP18', [self::choices('action', ['press_once', 'press_twice'])]);
        $id = $this->variable('action');
        $this->receive(['action' => 'press_once']);
        self::markConverterTimes($id);
        $this->receive(['action' => 'press_once']);
        $this->assertGreaterThan(100, IPS_GetVariable($id)['VariableUpdated']);
        $this->assertSame(90, IPS_GetVariable($id)['VariableChanged']);
        $this->receive(['action' => 'press_once']);
        $this->receive(['action' => 'press_twice']);
        $this->assertSame('press_twice', GetValue($id));
        $this->assertSame(array_fill(0, 4, 'action'), $this->device->writes);
        $this->assertSilent();
    }

    public function testDeviceUpdateIkeaOnlyDeliveredActionsGenerateEvents(): void
    {
        $events = ['on', 'on', 'brightness_move_up', 'brightness_stop', 'off'];
        $this->install('E1743', [self::choices('action', array_values(array_unique($events)))], [
            'action_events' => ['on' => ['button' => 'on', 'eventType' => 'single_press']]
        ]);
        foreach ($events as $event) {
            $this->receive(['action' => $event]);
            $this->assertSame($event, GetValue($this->variable('action')));
        }
        $this->refresh($this->device->definition['exposes'], true);
        $this->assertSame(array_fill(0, 5, 'action'), $this->device->writes);
        $this->assertSilent();
    }

    #[DataProvider('definitionRefreshPaths')]
    public function testSonoffDelayValidityTracksOnlyExplicitReports(bool $bulk): void
    {
        $key = 'delayed_power_on_time';
        $valid = $key . '_valid';
        $field = self::measurement($key, 'seconds', 7) + ['value_min' => 0.5, 'value_max' => 3599.5, 'value_step' => 0.5];
        $fields = [$field, self::measurement('battery', '%')];
        $this->install($bulk ? 'Neutral' : 'MINI-ZBDIM', $fields);
        $id = $this->variable($key);
        $this->refresh($fields, $bulk);
        $this->receive(['battery' => 80]);
        $this->assertFalse(@IPS_GetObjectIDByIdent($valid, $this->id));
        $this->receive([$key => null]);
        $status = $this->variable($valid);
        $this->assertFalse(GetValue($status));
        $this->assertFalse(HasAction($status));
        $this->assertSame(0, IPS_GetVariable($id)['VariableUpdated']);
        $this->device->writes = [];
        $this->receive([$key => 1.5]);
        $this->assertSame([$key, $valid], $this->device->writes);
        $this->assertTrue(GetValue($status));
        self::markConverterTimes($id, $status);
        $this->receive(['battery' => 79, $valid => false]);
        $this->assertTrue(GetValue($status));
        $this->assertSame(100, IPS_GetVariable($status)['VariableUpdated']);
        foreach ([null, 0, 0.25, 1.25, 3600, '1.5', ['seconds' => 1.5]] as $invalid) {
            $this->receive([$key => 1.5]);
            $this->assertTrue(GetValue($status));
            self::markConverterTimes($id);
            $this->receive([$key => $invalid, $valid => true]);
            $this->assertFalse(GetValue($status));
            $this->assertSame(1.5, GetValue($id));
            $this->assertSame(100, IPS_GetVariable($id)['VariableUpdated']);
        }
        $this->assertFalse(@IPS_GetObjectIDByIdent($key . '__seconds', $this->id));
        $this->device->restartWithEmptyBuffers();
        $this->receive([$key => 1.5]);
        $this->assertGreaterThan(100, IPS_GetVariable($id)['VariableUpdated']);
        $this->assertSame(90, IPS_GetVariable($id)['VariableChanged']);
        $this->assertTrue(GetValue($status));
        $this->assertSame($id, $this->variable($key));
        $this->assertTrue(HasAction($id));
        $this->assertNotDeletable($valid);
        $this->device->RequestAction($valid, false);
        $this->device->WriteValueFloat($key, 0.0);
        $this->assertFalse($this->device->SendSetCommand([$key => 1.25]));
        $this->assertFalse($this->device->SendSetCommand([$valid => true]));
        $this->assertSilent();
        foreach ([0.5, 3599.5] as $delay) {
            RequestAction($id, $delay);
            $this->assertPublish([$key => $delay]);
        }
        $this->device->RequestAction('ToggleVariableCreation', $valid);
        IPS_DeleteVariable($status);
        $this->receive([$key => null]);
        $this->assertFalse(@IPS_GetObjectIDByIdent($valid, $this->id));
        $this->device->RequestAction('ToggleVariableCreation', $valid);
        $this->assertFalse(GetValue($this->variable($valid)));
        $this->assertFalse(HasAction($this->variable($valid)));
    }

    public function testSonoffDelayUsesSavedLimitsBeforeFirstRefresh(): void
    {
        $key = 'delayed_power_on_time';
        $this->install('MINI-ZBDIM', [self::measurement($key, 'seconds', 7) + ['value_min' => 0.5, 'value_max' => 3599.5]]);
        $record = $this->device->GetVariableMaintenanceInputs()['DeviceCompatibility'];
        unset($record['revision'], $record['fields'][$key]['delayRange']);
        $record['revision'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
        $this->device->replaceCompatibilityRecord(json_encode($record, JSON_THROW_ON_ERROR));
        $this->device->restartWithEmptyBuffers();
        $this->receive([$key => 0]);
        $this->assertFalse(GetValue($this->variable($key . '_valid')));
        $this->assertSame('invalid', $this->device->RequestSet([$key => 0])['status']);
        $this->assertFalse($this->device->SendSetCommand([$key => 3600]));
        $this->assertSilent();
        $this->receive([$key => 2]);
        $this->assertTrue(GetValue($this->variable($key . '_valid')));
        $this->device->WriteValueFloat($key, 2.0);
        $this->assertPublish([$key => 2]);
    }

    public function testSonoffDelayRespectsNativeValidityProperty(): void
    {
        $key = 'delayed_power_on_time';
        $valid = $key . '_valid';
        $this->install('Neutral', [self::measurement($key, 's', 7), self::binary($valid, 'YES', 'NO', 7)]);
        $this->receive([$valid => 'YES', $key => null]);
        $id = $this->variable($valid);
        $this->assertTrue(GetValue($id));
        $this->assertTrue(HasAction($id));
        RequestAction($id, false);
        $this->assertPublish([$valid => 'NO']);
    }

    #[DataProvider('definitionRefreshPaths')]
    public function testHiveBoostKeepsHeatingAndWaterModesSeparate(bool $bulk): void
    {
        // Synthetische Folge bis reale Boost-Meldungen vorliegen. Keine Zuordnung zu heat.
        foreach (['SLR1b', 'SLR2b'] as $model) {
            $dual = $model === 'SLR2b';
            $key = $dual ? 'system_mode_heat' : 'system_mode';
            $mode = self::choices($key, ['off', 'auto', 'heat'], 7);
            $mode['name'] = 'system_mode';
            $fields = [['type' => 'climate', 'features' => [$mode]]];
            if ($dual) {
                $fields[0]['endpoint'] = 'heat';
                $water = $mode;
                $water['property'] = 'system_mode_water';
                $water['values'][] = 'emergency_heating';
                $fields[] = ['type' => 'climate', 'endpoint' => 'water', 'features' => [$water]];
            }
            $this->install($model, $fields);
            $this->refresh($fields, $bulk);
            $this->receive([$key => 'off']);
            $id = $this->variable($key);
            self::markConverterTimes($id);
            $boost = [$key => 'emergency_heating'];
            $this->receive($boost + ($dual ? ['system_mode_water' => 'emergency_heating'] : []));
            $this->assertSame('off', GetValue($id));
            $this->assertSame(100, IPS_GetVariable($id)['VariableUpdated']);
            if ($dual) {
                $this->assertSame('emergency_heating', GetValue($this->variable('system_mode_water')));
            }
            $this->device->RequestAction($key, 'emergency_heating');
            $this->assertFalse($this->device->SendSetCommand($boost));
            $this->assertSilent();
            $this->receive([$key => 'auto']);
            $this->assertSame('auto', GetValue($id));
            RequestAction($id, 'heat');
            $this->assertPublish([$key => 'heat']);
        }
    }

    public function testDeviceUpdateDimmerKeepsDelaySeparateFromTransition(): void
    {
        $fields = [];
        foreach (['delayed_power_on_time', 'dimmer_transition_time'] as $key) {
            $fields[] = self::measurement($key, 's', 7) + ['value_min' => 0, 'value_step' => 0.5];
        }
        $this->install('MINI-ZBDIM', $fields);
        foreach ([0, 0.5] as $delay) {
            $this->receive(['delayed_power_on_time' => $delay, 'dimmer_transition_time' => 2]);
            RequestAction($this->variable('delayed_power_on_time'), (float) $delay);
            $this->assertPublish(['delayed_power_on_time' => $delay]);
            $this->assertEquals(2, GetValue($this->variable('dimmer_transition_time')));
        }
    }

    #[DataProvider('definitionRefreshPaths')]
    public function testAvattoValveLosesAndRegainsWriteAccess(bool $bulk): void
    {
        $write = self::binary('state', 'ON', 'OFF', 3);
        $this->install('TS0601_thermostat_14', [$write]);
        $id = $this->variable('state');
        $this->assertTrue(HasAction($id));
        $this->refresh([array_replace($write, ['access' => 1])], $bulk);
        $this->device->restartWithEmptyBuffers();
        $this->assertFalse(HasAction($id));
        $this->receive(['state' => 'ON']);
        $this->assertTrue(GetValue($id));
        $this->device->WriteValueBoolean('state', false);
        $this->assertFalse($this->device->CommandExt('Desk/set', '{"state":"OFF"}'));
        $this->assertSame('invalid', $this->device->RequestSet(['state' => 'OFF'])['status']);
        $this->assertSilent();
        $this->refresh([$write], $bulk);
        $this->assertSame($id, $this->variable('state'));
        $this->assertTrue(HasAction($id));
        RequestAction($id, false);
        $this->assertPublish(['state' => 'OFF']);
    }

    public function testAvattoPreviouslyReadOnlyValveKeepsIdentityOnExplicitRefresh(): void
    {
        $this->install('TS0601_thermostat_14', [self::binary('state', 'ON', 'OFF', 1)]);
        $id = $this->variable('state');
        $this->receive(['state' => 'ON']);
        $write = [self::binary('state', 'ON', 'OFF', 3)];
        $this->refresh($write, true);
        $this->assertFalse(HasAction($id));
        $this->refresh($write);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame($id, $this->variable('state'));
        $this->assertTrue(GetValue($id));
        $this->assertTrue(HasAction($id));
        $this->assertSilent();
        RequestAction($id, false);
        $this->assertPublish(['state' => 'OFF']);
    }

    public function testDeviceUpdateAvattoRollbackPreservesCustomActionsAndBlocksValve(): void
    {
        $old = [self::binary('boost_heating', 'ON', 'OFF', 3), self::binary('scale_protection', 'ON', 'OFF', 3)];
        $this->install('TS0601_thermostat_14', $old);
        $id = $this->variable('boost_heating');
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $script);
        $this->refresh([self::binary('state', 'ON', 'OFF', 3)], true);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame($id, $this->variable('boost_heating'));
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
        $this->assertFalse($this->device->SendSetCommand(['boost_heating' => 'ON']));
        $this->assertSilent();
        RequestAction($this->variable('state'), true);
        $this->assertPublish(['state' => 'ON']);

        $this->refresh($old, true);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame($id, $this->variable('boost_heating'));
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->assertSame($this->id, IPS_GetVariable($id)['VariableAction']);
        $this->assertFalse(HasAction($this->variable('state')));
        $this->assertFalse($this->device->CommandExt('Desk/set', '{"state":"ON"}'));
        $this->assertFalse($this->device->SendSetCommand(['state' => 'OFF']));
        $this->assertSame('invalid', $this->device->RequestSet(['state' => 'OFF'])['status']);
        $this->assertSilent();
    }

    public function testDeviceUpdateMeterPreservesTimesUntilEachReadingArrives(): void
    {
        $this->install('TO-Q-SA1', [self::measurement('voltage', 'V', 1), self::measurement('current', 'A', 1),
            self::measurement('power', 'W', 1), self::measurement('energy', 'kWh', 1)]);
        $sample = ['voltage' => 230, 'current' => 1.5, 'power' => 345];
        $this->receive($sample);
        $ids = array_map(fn ($key) => $this->variable($key), array_keys($sample));
        self::markConverterTimes(...$ids);
        $this->receive(['energy' => 11]);
        foreach ($ids as $id) {
            $this->assertSame(100, IPS_GetVariable($id)['VariableUpdated']);
        }
        $this->receive($sample + ['energy' => 12]);
        foreach ($ids as $id) {
            $this->assertGreaterThan(100, IPS_GetVariable($id)['VariableUpdated']);
            $this->assertSame(90, IPS_GetVariable($id)['VariableChanged']);
        }
        $this->assertSilent();
    }

    public static function historicalProperties(): iterable
    {
        yield 'indicator' => ['MINI-ZB1GP', 'indicator_mode', 'network_indicator'];
        yield 'calibration' => ['MINI-ZBRBS', 'calibration', 'motor_travel_calibration_action'];
    }

    #[DataProvider('historicalProperties')]
    public function testDeviceUpdateMaintenanceLeavesLegacyReferencesAlone(string $model, string $old, string $new): void
    {
        $this->install($model, [self::choices($old, ['on', 'off'], 3)]);
        $id = $this->variable($old);
        $this->device->protect($id);
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $script);
        $this->refresh([self::choices($new, ['on', 'off'], 3)]);
        $this->assertNotDeletable($old);
        $this->assertSame($id, $this->variable($old));
        $this->assertNotSame($id, $this->variable($new));
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->assertSame(0, IPS_GetVariable($this->variable($new))['VariableCustomAction']);
        $this->assertSilent();
    }

    public function testDeviceUpdateMaintenancePreservesReferencedIntegerVoltage(): void
    {
        $this->install('TestMeter', [self::measurement('power', 'W', 1)]);
        $id = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        IPS_SetParent($id, $this->id);
        IPS_SetIdent($id, 'voltage');
        SetValue($id, 3000);
        $this->device->protect($id);
        $this->assertNotDeletable('voltage');
        $this->assertSame($id, $this->variable('voltage'));
        $this->assertSame(3000, GetValue($id));
        $this->assertSilent();
    }

    public function testDeviceUpdateReorderedCacheIsNotANewBinding(): void
    {
        $old = [1 => ['id' => 1, 'bindings' => [['cluster' => 'genOnOff', 'target' => ['type' => 'group', 'id' => 3]]]]];
        $new = [1 => ['id' => 1, 'bindings' => []]];
        $this->publishEndpoints($old);
        $this->install('TestMeter', [self::measurement('power', 'W', 1)], ['endpoints' => $new, 'interview_state' => 'SUCCESSFUL']);
        $this->publishEndpoints([1 => ['bindings' => [['target' => ['id' => 3, 'type' => 'group'], 'cluster' => 'genOnOff']], 'id' => 1]]);
        $this->device->RequestAction('RefreshBindingReportingInfo', true);
        $this->assertSame($new, $this->device->endpointDetails());
        $this->publishEndpoints($new);
        $this->device->RequestAction('RefreshBindingReportingInfo', true);
        $this->publishEndpoints($old);
        $this->device->RequestAction('RefreshBindingReportingInfo', true);
        $this->assertSame($old, $this->device->endpointDetails());
        $this->assertSilent();
    }

    public function testDeviceUpdateFirstRetainedListCannotReplaceConfirmedDetails(): void
    {
        $new = [1 => ['id' => 1, 'bindings' => []]];
        $this->install('TestMeter', [self::measurement('power', 'W', 1)], ['endpoints' => $new, 'interview_state' => 'SUCCESSFUL']);
        $old = [1 => ['id' => 1, 'bindings' => [['cluster' => 'genOnOff']]]];
        $this->publishEndpoints($old, 'SUCCESSFUL', true);
        $this->device->RequestAction('RefreshBindingReportingInfo', true);
        $this->assertSame($new, $this->device->endpointDetails());
        $this->publishEndpoints($old);
        $this->device->RequestAction('RefreshBindingReportingInfo', true);
        $this->assertSame($old, $this->device->endpointDetails());
        $this->assertSilent();
    }

    private function buttonActionOptions(int $id): array
    {
        $display = IPS_GetVariable($id)['VariablePresentation'];
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, $display['PRESENTATION']);
        $options = json_decode($display['OPTIONS'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(count($options), count(array_unique(array_column($options, 'Value'))));
        return array_column($options, 'Caption', 'Value');
    }
    private function publishEndpoints(array $endpoints, string $state = 'SUCCESSFUL', bool $retain = false): void
    {
        $device = ['friendly_name' => 'Desk', 'ieee_address' => self::IEEE, 'type' => 'Router', 'endpoints' => $endpoints];
        if ($state !== '') {
            $device['interview_state'] = $state;
        }
        IPS\InstanceManager::getInstanceInterface($this->bridge)->ReceiveData(json_encode([
            'Topic' => 'lab/bridge/devices', 'Retain' => $retain, 'Payload' => bin2hex(json_encode([$device]))
        ]));
    }
}

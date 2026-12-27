<?php

declare(strict_types=1);

/** Isolierte Converter-Ausschnitte. Der MQTT-Client erfasst auch unerwünschte Proben. */
trait ConverterCommandCases
{
    public function testWholeListActionSendsExactlyOneArrayWithoutChangingReportedPositions(): void
    {
        $list = ['name'  => 'samples', 'property' => 'samples', 'type' => 'list', 'access' => 7,
            'length_min' => 1, 'length_max' => 3, 'unit' => '°C',
            'item_type'  => ['type' => 'numeric', 'value_min' => -1, 'value_max' => 2, 'value_step' => 0.1]];
        $this->install('Neutral', [$list]);
        $this->receive(['samples' => [0.1, 0.2]]);
        $id = $this->variable('samples');
        $slot = $this->variable('samples__0');
        $this->assertSame(VARIABLETYPE_STRING, IPS_GetVariable($id)['VariableType']);
        $this->assertTrue(HasAction($id));
        $this->assertFalse(HasAction($slot));
        $this->device->writes = [];
        RequestAction($id, '[1.2, 1.2, -1]');
        $this->assertPublish(['samples' => [1.2, 1.2, -1]]);
        $this->assertSame(0.1, GetValue($slot));
        $this->assertSame('[0.1,0.2]', GetValue($id));
        $this->assertSame([], $this->device->writes);
        $this->assertSame([0.1, 0.2], $this->device->GetVariableMaintenanceInputs()['LastPayload']['samples']);
        $this->device->RequestAction('samples', [0, 2]);
        $this->assertPublish(['samples' => [0, 2]]);
        foreach (['', '[', 'null', 'true', '5', '{}', '{"0":1}', '[]', '[1,2,0,1]', '[0.5,2.1]', '[-1.1]', '[0.15]', '["1"]', '[null]', '[false]', '[1e999]', 1, [1 => 2]] as $invalid) {
            $this->device->RequestAction('samples', $invalid);
            $this->assertSilent();
        }
        $this->device->RequestAction('samples__0', 1);
        $this->device->RequestAction('samples__other', 1);
        $this->assertSilent();
    }

    public function testWholeListActionValidatesNestedFieldsAndNeverFillsGapsFromPreviousReports(): void
    {
        $list = ['name' => 'entries', 'property' => 'entries', 'type' => 'list', 'access' => 3,
            'item_type' => ['type' => 'composite', 'features' => [
                ['property' => 'mode', 'type' => 'enum', 'access' => 3, 'values' => ['eco', 'auto']],
                ['property' => 'config', 'type' => 'composite', 'features' => [
                    ['property' => 'name', 'type' => 'text'],
                    ['property'     => 'flags', 'type' => 'list', 'length_min' => 1, 'length_max' => 2,
                        'item_type' => ['type' => 'binary', 'value_on' => 'Y', 'value_off' => 'N']]
                ]]
            ]]];
        $this->install('Neutral', [$list]);
        $row = ['mode' => 'eco', 'config' => ['name' => 'A', 'flags' => ['Y', 'N']]];
        $this->receive(['entries' => [$row]]);
        $this->device->WriteValueString('entries', json_encode([$row, $row], JSON_THROW_ON_ERROR));
        $this->assertPublish(['entries' => [$row, $row]]);
        foreach ([['mode' => 'eco'], ['extra'                               => 1] + $row, ['mode' => 'Eco'] + $row, ['mode' => null] + $row,
            ['config' => ['name' => 2, 'flags' => ['N']]] + $row, ['config' => ['name' => 'A', 'flags' => [true]]] + $row,
            ['config' => ['name' => 'A', 'flags' => []]] + $row, ['config'  => ['name' => 'A', 'flags' => ['Y', 'N', 'Y']]] + $row] as $invalid) {
            $this->device->RequestAction('entries', json_encode([$row, $invalid], JSON_THROW_ON_ERROR));
            $this->assertSilent();
        }
        $this->device->RequestAction('entries__0__config__flags__1', 'Y');
        $this->assertSilent();
        $this->device->RequestAction('entries', '[]');
        $this->assertPublish(['entries' => []]);
    }

    public function testWholeListActionFollowsAccessAcrossRefreshRestartAndRemoval(): void
    {
        $list = ['name' => 'values', 'property' => 'values', 'type' => 'list', 'access' => 3,
            'item_type' => ['type' => 'text', 'access' => 3]];
        $this->install('Neutral', [$list]);
        $this->receive(['values' => ['old']]);
        $id = $this->variable('values');
        $position = $this->variable('values__0');
        IPS_SetName($id, 'My list');
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($position, $script);
        foreach ([
            [['access' => 1] + $list],
            [['item_type' => ['type' => 'text', 'access' => 1]] + $list],
            [['item_type' => ['type' => 'numeric', 'value_step' => 0]] + $list],
            [['item_type' => ['type' => 'unknown']] + $list],
            [$list, $list],
            [self::binary('other')]
        ] as $exposes) {
            $this->refresh($exposes);
            $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
            $this->device->RequestAction('values', '["new"]');
            $this->device->RequestAction('values__0', 'new');
            $this->assertSilent();
            $this->refresh([$list]);
            $this->assertSame($id, $this->variable('values'));
            $this->assertTrue(HasAction($id));
            RequestAction($id, '["new"]');
            $this->assertPublish(['values' => ['new']]);
        }
        $this->device->restartWithEmptyBuffers();
        $this->client->publications = [];
        RequestAction($id, '["after restart"]');
        $this->assertPublish(['values' => ['after restart']]);
        $this->assertSame('My list', IPS_GetName($id));
        $this->assertSame('["old"]', GetValue($id));
        $this->assertSame($position, $this->variable('values__0'));
        $this->assertSame('old', GetValue($position));
        $this->assertSame($script, IPS_GetVariable($position)['VariableCustomAction']);
    }

    public function testWholeListActionUsesOnlyWritableFieldsAndRespectsCompositeParents(): void
    {
        $list = ['type' => 'list', 'name' => 'rows', 'property' => 'rows', 'access' => 3,
            'item_type' => ['type' => 'composite', 'features' => [
                ['type' => 'text', 'property' => 'label', 'access' => 3],
                ['type' => 'numeric', 'property' => 'counter', 'access' => 1]
            ]]];
        $parent = ['type' => 'composite', 'name' => 'settings', 'property' => 'settings', 'access' => 3, 'features' => [$list]];
        $this->install('Neutral', [$parent]);
        $id = $this->variable('settings__rows');
        $this->receive(['settings' => ['rows' => [['label' => 'A', 'counter' => 1]]]]);
        $this->assertSame('[{"label":"A","counter":1}]', GetValue($id));
        RequestAction($id, GetValue($id));
        $this->assertSilent();
        $this->assertTrue(HasAction($id));
        RequestAction($id, '[{"label":"A"}]');
        $this->assertPublish(['settings' => ['rows' => [['label' => 'A']]]]);
        foreach (['[{"label":"A","counter":1}]', '[{"counter":1}]', '[{}]', '[[]]'] as $invalid) {
            RequestAction($id, $invalid);
            $this->assertSilent();
        }
        $this->refresh([['access' => 1] + $parent]);
        $this->assertFalse(HasAction($id));
        $this->device->RequestAction('settings__rows', '[{"label":"B"}]');
        $this->device->RequestAction('settings__rows__0__label', 'B');
        $this->assertSilent();
    }

    public function testWholeListActionSupportsWriteOnlyAndGroupedExposesWithoutAnyReport(): void
    {
        $list = ['type' => 'list', 'name' => 'commands', 'property' => 'commands', 'access' => 2,
            'item_type' => ['type' => 'list', 'access' => 2, 'length_min' => 1,
                'item_type'        => ['type' => 'binary', 'value_on' => 1, 'value_off' => 0]]];
        $this->install('Neutral', [['type' => 'switch', 'features' => [$list]]]);
        $id = $this->variable('commands');
        $this->assertTrue(HasAction($id));
        RequestAction($id, '[[1,0],[1]]');
        $this->assertPublish(['commands' => [[1, 0], [1]]]);
        $this->assertSame('[[1,0],[1]]', GetValue($id));
        $this->assertFalse(@IPS_GetObjectIDByIdent('commands__0__0', $this->id));
        foreach (['[[]]', '[[true]]', '[[2]]', '[{}]', '[[0],{"0":1}]'] as $invalid) {
            RequestAction($id, $invalid);
            $this->assertSilent();
            $this->assertSame('[[1,0],[1]]', GetValue($id));
        }
    }

    public function testWholeListActionCannotGainPermissionsFromAReportOrStaleDefinition(): void
    {
        $list = ['name' => 'labels', 'property' => 'labels', 'type' => 'list', 'access' => 3,
            'item_type' => ['type' => 'text', 'access' => 3]];
        $read = ['item_type' => ['type' => 'text', 'access' => 1]] + $list;
        $this->install('Neutral', [$read]);
        $id = $this->variable('labels');
        $this->assertFalse(HasAction($id));
        $this->receive(['exposes' => [$list], 'labels' => ['first']]);
        $this->assertFalse(HasAction($id));
        $this->device->RequestAction('labels', '["second"]');
        $this->assertSilent();
        $this->refresh([$list, $list]);
        $this->receive(['exposes' => [$list]]);
        $this->assertFalse(HasAction($id));
        $this->refresh([$list], true);
        $this->assertFalse(HasAction($id));
        $this->refresh([$list]);
        $this->assertTrue(HasAction($id));
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $script);
        $this->refresh([self::binary('other')], true);
        $this->refresh([$read], true);
        $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->device->RequestAction('labels', '["third"]');
        $this->assertSilent();
        $this->refresh([$list], true);
        $this->assertSame($this->id, IPS_GetVariable($id)['VariableAction']);
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->device->RequestAction('labels', '["fourth"]');
        $this->assertPublish(['labels' => ['fourth']]);
    }

    public function testWholeListActionPreservesAnIncompatibleMainVariableAndTheNativeZoneEditor(): void
    {
        $old = ['type' => 'numeric', 'property' => 'samples', 'name' => 'samples', 'access' => 3];
        $this->install('Neutral', [$old]);
        $this->receive(['samples' => 12]);
        $id = $this->variable('samples');
        $list = ['type' => 'list', 'item_type' => ['type' => 'numeric']] + $old;
        $this->refresh([$list]);
        $this->assertSame($id, $this->variable('samples'));
        $this->assertSame(12, GetValue($id));
        $this->assertFalse(HasAction($id));
        $this->device->RequestAction('samples', '[1]');
        $this->assertSilent();
        $this->refresh([$old]);
        $this->assertSame($id, $this->variable('samples'));
        $this->assertTrue(HasAction($id));
        $this->install('FP400', [['property' => 'native_zones', 'name' => 'native_zones'] + $list]);
        $this->assertFalse(HasAction($this->variable('native_zones')));
        $this->device->RequestAction('native_zones', '[]');
        $this->assertSilent();
    }

    public function testTongouRejectsAllWriteRoutesBeforeAnyPublication(): void
    {
        $this->installTongou();
        $id = $this->variable('backlight_mode');
        $this->assertFalse(HasAction($id));
        $this->receive(['backlight_mode' => 'OFF']);
        $this->device->writes = [];
        $this->device->RequestAction('backlight_mode', true);
        $this->assertTrue($this->device->WriteValueBoolean('backlight_mode', true));
        $this->assertTrue($this->device->WriteValueString('backlight_mode', 'ON'));
        $this->assertSilent();
        $mixed = ['indicator_mode' => 'on', 'backlight_mode' => 'ON'];
        $json = json_encode($mixed);
        $this->assertFalse($this->device->SendSetCommand($mixed));
        $this->assertFalse($this->device->Command('set', $json));
        $this->assertFalse($this->device->Command('request/set', $json));
        $this->assertSame('invalid', $this->device->RequestSet($mixed)['status']);
        $this->assertFalse($this->device->Command('set/backlight_mode', '{}'));
        foreach (['Desk/set', self::IEEE . '/set', 'Desk/1/set'] as $topic) {
            $this->assertFalse($this->device->CommandExt($topic, $json), $topic);
        }
        $this->assertFalse(GetValue($id));
        $this->assertSame([], $this->device->writes);
        $this->assertSilent();
    }

    public function testTongouReadsAndIndicatorSurviveRestartAndRetirement(): void
    {
        $this->installTongou();
        $id = $this->variable('backlight_mode');
        $action = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $action);
        $this->receive(['backlight_mode' => 'ON']);
        $this->receive(['backlight_mode' => 'ON'], true);
        $this->assertSame(['backlight_mode', 'backlight_mode'], $this->device->writes);
        $this->assertTrue(GetValue($id));
        $this->assertTrue($this->device->ReadValue('backlight_mode'));
        $this->assertPublish(['backlight_mode' => ''], 'lab/Desk/get');
        $this->assertTrue($this->device->SendGetCommand());
        $this->assertPublish(['indicator_mode' => '', 'backlight_mode' => ''], 'lab/Desk/get');
        $this->device->WriteValueString('indicator_mode', 'off/on');
        $this->assertPublish(['indicator_mode' => 'off/on']);
        $this->refresh(self::tongou(false), true);
        $this->device->restartWithEmptyBuffers();
        $this->assertFalse($this->device->ReadValue('backlight_mode'));
        $this->assertFalse($this->device->SendSetCommand(['backlight_mode' => 'OFF']));
        $this->refresh(self::tongou());
        $this->assertSame($id, $this->variable('backlight_mode'));
        $this->assertSame($action, IPS_GetVariable($id)['VariableCustomAction']);
        $this->assertTrue(GetValue($id));
        $this->device->WriteValueBoolean('backlight_mode', false);
        $this->assertSilent();
    }

    public function testTongouOwnerChecksForeignSenderAndIgnoresRetainedPermission(): void
    {
        $this->installTongou();
        $this->receive(['exposes' => [self::binary('backlight_mode', 'ON', 'OFF', 7)]], true);
        $this->assertFalse(HasAction($this->variable('backlight_mode')));
        $other = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        IPS_SetProperty($other, 'MQTTBaseTopic', 'lab');
        IPS_SetProperty($other, 'MQTTTopic', 'Other');
        IPS_ApplyChanges($other);
        IPS_ConnectInstance($other, $this->gateway);
        $sender = IPS\InstanceManager::getInstanceInterface($other);
        $this->client->publications = [];
        foreach (['Desk/set', self::IEEE . '/set'] as $topic) {
            $this->assertFalse($sender->CommandExt($topic, '{"backlight_mode":"ON"}'));
        }
        $this->assertSilent();
        $this->assertTrue($sender->CommandExt('Desk/set', '{"indicator_mode":"on"}'));
        $this->assertPublish(['indicator_mode' => 'on']);
        $this->assertTrue($this->device->CommandExt('Other/set', '{"backlight_mode":"ON"}'));
        $this->assertPublish(['backlight_mode' => 'ON'], 'lab/Other/set');
    }

    public function testTongouAliasIsProtectedOnlyAfterConfirmedDiagnostic(): void
    {
        $this->install('TS011F_with_threshold', self::tongou(false), ['manufacturerName' => '_TZ3000_cayepv1a']);
        $this->assertTrue($this->device->SendSetCommand(['backlight_mode' => 'on']));
        $this->assertPublish(['backlight_mode' => 'on']);
        $this->refresh(self::tongou(), true);
        $this->device->replaceCompatibilityRecord('');
        $this->device->restartWithEmptyBuffers();
        $this->assertFalse($this->device->SendSetCommand(['backlight_mode' => 'on']));
        $this->device->definition['exposes'] = [];
        $this->assertSame('error', $this->device->UpdateDeviceVariables($this->gateway, 'lab')['status']);
        $this->assertFalse($this->device->SendSetCommand(['backlight_mode' => 'ON']));
        $this->assertSilent();
        $this->assertSame('ok', $this->device->RequestSet(['indicator_mode' => 'on'], 500)['status']);
        $this->assertSame(['lab/Desk/request/get', 'lab/Desk/request/set'], array_column($this->client->publications, 'Topic'));
    }

    public function testWritableTuyaVariantAndFreeCommandsStayAvailable(): void
    {
        $features = [self::choices('backlight_mode', ['off', 'normal', 'inverted'], 7)];
        $this->install('TS011F_with_threshold', $features, ['manufacturerName' => '_TZ3000_3o7r0mno']);
        $this->device->restartWithEmptyBuffers();
        $this->device->WriteValueString('backlight_mode', 'normal');
        $this->assertPublish(['backlight_mode' => 'normal']);
        $this->assertTrue($this->device->SendSetCommand(['vendor_setting' => 17]));
        $this->assertPublish(['vendor_setting' => 17]);
    }

    public function testUnknownConverterRetainsFreeScriptValues(): void
    {
        $this->install('External', [self::binary('backlight_mode', 'ON', 'OFF', 5)]);
        $this->assertFalse($this->device->SendSetCommand(['backlight_mode' => 'ON', 'motion_sensitivity' => 'custom']));
        $this->assertSilent();
        $payload = ['motion_sensitivity' => 'custom', 'fault' => false];
        $this->assertTrue($this->device->SendSetCommand($payload));
        $this->assertPublish($payload);
    }

    public function testTongouBacklightFollowsAccessAcrossRefreshAndRestart(): void
    {
        $this->installTongou();
        $id = $this->variable('backlight_mode');
        $fields = self::tongou();
        $fields[1]['access'] = 7;
        $this->refresh($fields);
        $this->device->restartWithEmptyBuffers();
        $this->assertTrue(HasAction($id));
        $this->device->WriteValueBoolean('backlight_mode', true);
        $this->assertPublish(['backlight_mode' => 'ON']);
        $this->refresh(self::tongou(), true);
        $this->assertSame($id, $this->variable('backlight_mode'));
        $this->assertFalse(HasAction($id));
        $this->assertFalse($this->device->SendSetCommand(['backlight_mode' => 'OFF']));
        $this->assertSilent();
    }

    public function testPhilipsLevelsFollowTheCurrentMenu(): void
    {
        $key = 'motion_sensitivity';
        $three = ['low', 'medium', 'high'];
        $five = [...$three, 'very_high', 'max'];
        $this->install('9290019758', [self::choices($key, $three, 7)], ['modelID' => 'SML002']);
        $id = $this->variable($key);
        foreach ([$three, $five, $three] as $values) {
            $this->refresh([self::choices($key, $values, 7)]);
            $this->device->restartWithEmptyBuffers();
            $this->assertSame($id, $this->variable($key));
            $options = json_decode(IPS_GetVariable($id)['VariablePresentation']['OPTIONS'], true);
            $this->assertSame($values, array_column($options, 'Value'));
            $this->receive([$key => 'low']);
            $this->receive([$key => 'max']);
            $this->assertSame($values === $five ? 'max' : 'low', GetValue($id));
            foreach ($values as $level) {
                $this->device->WriteValueString($key, $level);
                $this->assertPublish([$key => $level]);
            }
            foreach (array_diff([...$five, 'MAX', 'turbo'], $values) as $invalid) {
                $this->assertSame('invalid', $this->device->RequestSet([$key => $invalid])['status']);
            }
            $this->assertFalse($this->device->CommandExt('Desk/set', '{"motion_sensitivity":4}'));
            $this->assertSilent();
        }
    }

    public function testPhilipsUsesOnlyTheDeclaredEndpoint(): void
    {
        $field = self::choices('motion_sensitivity', ['low', 'medium', 'high'], 7);
        $this->install('9290019758', [$field]);
        $message = '{"motion_sensitivity":"high"}';
        foreach (['2', 'ep2', 'default'] as $endpoint) {
            $this->assertFalse($this->device->Command($endpoint . '/set', $message));
        }
        $this->assertSilent();
        $this->refresh([$field + ['endpoint' => 'ep2']]);
        $this->assertTrue($this->device->Command('ep2/set', $message));
        $this->assertPublish(['motion_sensitivity' => 'high'], 'lab/Desk/ep2/set');
    }

    public function testAtlanticQuietFanGetFollowsAccessAndRemoteUpdatesStayBoolean(): void
    {
        $key = 'quiet_fan';
        $this->install('GW003-AS-IN-TE-FC', [self::binary($key, true, false, 3)]);
        $id = $this->variable($key);
        $this->assertFalse($this->device->SendGetCommand());
        $this->assertSame('invalid', $this->device->RequestGet([$key => ''])['status']);
        $this->assertSilent();
        $this->refresh([self::binary($key, true, false, 7)], true);
        $this->assertTrue($this->device->SendGetCommand());
        $this->assertPublish([$key => ''], 'lab/Desk/get');
        $this->device->WriteValueBoolean($key, false);
        $this->assertPublish([$key => false]);
        foreach ([true, false, false] as $state) {
            $this->receive([$key => $state]);
            $this->assertSame($state, GetValue($id));
        }
        $this->assertSame([$key, $key, $key], $this->device->writes);
        $this->refresh([self::binary($key, true, false, 3)]);
        $this->assertFalse($this->device->ReadValue($key));
        $this->assertSame($id, $this->variable($key));
        $this->assertSilent();
    }

    public function testSonoffZeroDelaySurvivesRefreshAndRemainsWritable(): void
    {
        $key = 'delayed_power_on_time';
        $field = self::measurement($key, 'seconds', 7) + ['value_min' => 0.5, 'value_max' => 3599.5, 'value_step' => 0.5];
        $this->install('MINI-ZBDIM', [$field]);
        $id = $this->variable($key);
        $field['value_min'] = 0;
        $this->refresh([$field]);
        $this->assertSame($id, $this->variable($key));
        $this->receive([$key => 0.5]);
        $this->receive([$key => 0]);
        $this->assertSame(0.0, GetValue($id));
        $this->assertTrue(GetValue($this->variable($key . '_valid')));
        $this->assertEquals(0, IPS_GetVariable($id)['VariablePresentation']['MIN']);
        $this->device->WriteValueFloat($key, 0.0);
        $this->assertPublish([$key => 0]);
    }

    public function testMotorFaultAndCalibrationUseDeclaredRightsAndTokens(): void
    {
        $this->install('GM25TEQ-TYZ-2/25', self::motor(false));
        $fields = self::motor(true);
        $fields[1]['value_on'] = 'OFF';
        $fields[1]['value_off'] = 'ON';
        $fields[2]['access'] = 7;
        $this->refresh($fields, true);
        $this->device->WriteValueBoolean('calibration', true);
        $this->assertPublish(['calibration' => 'OFF']);
        $this->assertTrue(HasAction($this->variable('fault')));
        $this->assertTrue($this->device->ReadValue('fault'));
        $this->assertPublish(['fault' => ''], 'lab/Desk/get');
        $this->assertTrue($this->device->SendSetCommand(['fault' => true]));
        $this->assertPublish(['fault' => true]);
    }

    public function testMoesFaultRollbackDuringProbeStopsCalibrationBeforePublish(): void
    {
        $this->install('GM25TEQ-TYZ-2/25', self::motor(true));
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            if (array_keys($request) === ['transaction']) {
                $this->refresh(self::motor(false), true);
                $this->receive($request + ['status' => 'ok', 'data' => []], false, '/response/get');
            }
        };
        $this->assertSame('unavailable', $this->device->RequestSet(['calibration' => 'ON'], 500)['status']);
        $this->assertSame(['lab/Desk/request/get'], array_column($this->client->publications, 'Topic'));
        $this->assertSame([], $this->device->writes);
    }

    public function testMoesFaultCannotTriggerOrAccompanyCalibration(): void
    {
        $this->install('GM25TEQ-TYZ-2/25', self::motor(true), ['manufacturerName' => '_TZE204_xtrnjaoz']);
        $id = $this->variable('calibration');
        $fault = $this->variable('fault');
        $this->assertFalse(HasAction($fault));
        $this->receive(['fault' => true, 'calibration' => 'OFF']);
        $this->receive(['fault' => true], true);
        $this->assertTrue(GetValue($fault));
        $this->assertFalse(GetValue($id));
        $this->device->WriteValueBoolean('fault', false);
        $this->assertFalse($this->device->SendSetCommand(['calibration' => 'ON', 'fault' => false]));
        $this->assertSame('invalid', $this->device->RequestSet(['fault' => false])['status']);
        $this->assertFalse($this->device->Command('1/set', '{"calibration":"ON"}'));
        $this->assertSilent();
        $this->device->WriteValueBoolean('calibration', true);
        $this->assertPublish(['calibration' => 'ON']);
        $this->refresh(self::motor(false), true);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
        $this->device->WriteValueBoolean('calibration', true);
        $this->assertFalse($this->device->SendSetCommand(['calibration' => 'ON']));
        $this->assertSilent();
        $this->refresh(self::motor(true));
        $this->assertSame($id, $this->variable('calibration'));
        $this->device->WriteValueBoolean('calibration', false);
        $this->assertPublish(['calibration' => 'OFF']);
    }

    private static function tongou(bool $backlight = true): array
    {
        $items = [self::choices('indicator_mode', ['off', 'off/on', 'on/off', 'on'], 7)];
        if ($backlight) {
            $items[] = self::binary('backlight_mode', 'ON', 'OFF', 5);
        }
        return $items;
    }

    private function installTongou(): void
    {
        $this->install('TS011F_with_threshold', self::tongou(), ['manufacturerName' => '_TZ3000_cayepv1a']);
    }

    private static function motor(bool $extended): array
    {
        $cover = ['type' => 'cover', 'features' => [self::measurement('position', '%', 3)]];
        return $extended ? [$cover, self::binary('calibration', 'ON', 'OFF', 3), self::binary('fault')] : [$cover];
    }
}

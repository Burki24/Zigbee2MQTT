<?php

declare(strict_types=1);

trait CompositeCommandCases
{
    #[\PHPUnit\Framework\Attributes\DataProvider('definitionRefreshPaths')]
    public function testCompositeCommandEmptyObjectAndMalformedDefinition(bool $bulk): void
    {
        $empty = self::commandObject('reset_counter', []);
        $this->install('Neutral', [self::measurement('battery', '%')]);
        $id = $this->variable('battery');
        $this->refresh([$empty, self::measurement('battery', '%')], $bulk);
        $this->receive(['battery' => 67]);
        $this->assertSame(67, GetValue($id));
        $this->assertFalse(@IPS_GetObjectIDByIdent('reset_counter', $this->id));
        foreach ([null, false, [], ['extra' => 1]] as $invalid) {
            $this->assertFalse($this->device->SendSetCommand(['reset_counter' => $invalid]));
        }
        $this->assertSilent();
        $this->assertTrue($this->device->Command('set', '{"reset_counter":{}}'));
        $this->assertSame('{"reset_counter":{}}', hex2bin($this->client->publications[0]['Payload']));
        $this->client->publications = [];
        $this->device->definition['exposes'] = [['access' => 3] + $empty];
        $this->assertFalse($this->device->refreshDefinition());
        unset($empty['features']);
        $this->device->definition['exposes'] = [$empty];
        $this->assertFalse($this->device->refreshDefinition());
        $this->assertSilent();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('definitionRefreshPaths')]
    public function testCompositeCommandCredentialsAreAtomic(bool $bulk): void
    {
        $this->install($bulk ? 'Neutral' : 'ZB-ZL01', self::accessCommands());
        $id = $this->variable('ephemeral_pin_code__userid');
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $script);
        $this->refresh(self::accessCommands(), $bulk);
        $this->assertSame($id, $this->variable('ephemeral_pin_code__userid'));
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
        $this->device->debugLog = [];
        foreach (['ephemeral_pin_code' => ['pincode', '009781', 1], 'card_code' => ['card_number', '010203AB', 501]] as $key => [$name, $secret, $slot]) {
            $value = ['start_time' => 1800000000, 'end_time' => 1800003600, 'userid' => $slot, 'valid_times' => 0, $name => $secret, 'timezone' => 1.25];
            $this->device->WriteValueString($key . '__' . $name, $secret);
            $this->assertFalse(HasAction($this->variable($key . '__' . $name)));
            foreach ([['userid' => $slot], ['timezone' => 1.3] + $value, ['userid' => 21] + $value,
                ['end_time' => 100] + $value, [$name   => ''] + $value, ['valid_times' => 256] + $value, ['extra' => true] + $value] as $bad) {
                $this->assertFalse($this->device->SendSetCommand([$key => $bad]));
                $this->assertSame('invalid', $this->device->RequestSet([$key => $bad])['status']);
            }
            $this->assertFalse($this->device->Command('set/' . $key, json_encode($value)));
            $this->assertFalse($this->device->CommandExt('Other/set', json_encode([$key => $value])));
            $this->assertFalse($this->device->SendSetCommand([$key => $value, 'state' => 'ON']));
            $this->assertSilent();
            $this->assertTrue($this->device->SendSetCommand([$key => $value]));
            $this->assertPublish([$key => $value]);
            $this->receive([$key => $value]);
            $this->assertStringNotContainsString($secret, json_encode($this->device->GetVariableMaintenanceInputs()));
            $this->assertStringNotContainsString($secret, implode(' ', $this->device->debugLog));
        }
    }

    public function testCompositeCommandLegacyPINAndTimedUnlock(): void
    {
        $pin = self::accessCommands()[3];
        array_splice($pin['features'], 2, 1);
        $unlock = ['access' => 7] + self::commandObject('unlock_door_with_timeout', [
            self::commandField('timeout'), self::commandField('pin_code', 'text')
        ]);
        $this->install('ZB-ZL01', [$pin, $unlock, self::commandObject('ephemeral_clear_all_pin_code', [])]);
        $this->device->debugLog = [];
        $value = ['start_time' => 1800000000, 'end_time' => 1800003600, 'userid' => 3, 'valid_times' => 1, 'pincode' => '005576'];
        $this->assertFalse($this->device->SendSetCommand(['ephemeral_pin_code' => $value + ['timezone' => 1]]));
        $this->assertFalse($this->device->SendSetCommand(['unlock_door_with_timeout' => ['timeout' => 0]]));
        $this->assertFalse($this->device->SendSetCommand(['unlock_door_with_timeout' => ['pin_code' => null, 'timeout' => 0]]));
        $this->assertSilent();
        $timed = ['unlock_door_with_timeout' => ['timeout' => 0, 'pin_code' => '005576']];
        $this->assertTrue($this->device->SendSetCommand($timed));
        $this->assertPublish($timed);
        $this->assertSame('ok', $this->device->RequestSet(['ephemeral_pin_code' => $value], 500)['status']);
        $this->assertSame(['lab/Desk/request/get', 'lab/Desk/request/set'], array_column($this->client->publications, 'Topic'));
        $this->assertSame($value, json_decode(hex2bin($this->client->publications[1]['Payload']), true)['ephemeral_pin_code']);
        $this->assertStringNotContainsString('005576', implode(' ', $this->device->debugLog));
    }

    public function testCompositeCommandRechecksReceiverAndLimitsAfterRefresh(): void
    {
        $fields = self::accessCommands();
        $this->install('Neutral', $fields);
        $payload = ['ephemeral_pin_code' => ['start_time' => 1800000000, 'end_time' => 1800003600,
            'userid'                                      => 3, 'valid_times' => 1, 'pincode' => '005576']];
        $this->assertFalse($this->device->CommandExt('Other/set', json_encode($payload)));
        $this->assertFalse($this->device->Command('set/ephemeral_clear_all_pin_code', '{}'));
        $this->assertFalse($this->device->CommandExt('Desk/set', '{"ephemeral_clear_all_pin_code":{}}'));
        $this->assertSilent();
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($fields): void
        {
            $fields[3]['features'][3]['value_max'] = 2;
            $this->refresh($fields, true);
            $this->receive($request + ['status' => 'ok', 'data' => []], false, '/response/get');
        };
        $this->assertNotContains($this->device->RequestSet($payload, 500)['status'], ['ok', 'sent']);
        $this->assertSame(['lab/Desk/request/get'], array_column($this->client->publications, 'Topic'));
        $this->client->publications = [];
        $this->assertFalse($this->device->SendSetCommand($payload));
        $fields[3]['features'][0]['endpoint'] = 'another';
        $this->refresh($fields);
        $this->assertFalse($this->device->SendSetCommand($payload));
        $this->assertSilent();
    }

    public function testCompositeCommandAccessFormUsesCurrentReceiverAndMasksInputs(): void
    {
        $fields = self::accessCommands();
        $this->install('Neutral', $fields);
        $this->device->debugLog = [];
        $form = $this->device->GetConfigurationForm();
        $this->assertSame(2, substr_count($form, 'PasswordTextBox'));
        foreach (['ephemeral_pin_code' => ['1', '009781'], 'card_code' => ['520', 'AB00AB01']] as $key => [$slot, $code]) {
            $this->assertStringContainsString('$Access_' . $key . 'Code', $form);
            $this->assertSame(1, preg_match("/'key' => '$key', 'revision' => '([a-f0-9]{64})'/", $form, $match));
            $args = ['key'   => $key, 'revision' => $match[1], 'slot' => $slot, 'code' => $code, 'timezone' => '1,25',
                'start_time' => '1800000000', 'end_time' => '1800003600', 'valid_times' => '0'];
            foreach ([['code' => ''], ['revision' => 'old'], ['start_time' => '0'], ['timezone' => '15']] as $bad) {
                $this->device->RequestAction('SetTemporaryAccess', json_encode($bad + $args));
            }
            $this->assertSilent();
            $this->device->RequestAction('SetTemporaryAccess', json_encode($args));
            $this->assertPublish([$key => ['userid' => (int) $slot, 'start_time' => 1800000000, 'end_time' => 1800003600,
                'valid_times'                       => 0, $key === 'card_code' ? 'card_number' : 'pincode' => $code, 'timezone' => 1.25]]);
            $this->assertStringNotContainsString($code, implode(' ', $this->device->debugLog));
        }
        $this->refresh([self::measurement('battery', '%')], true);
        $this->device->RequestAction('SetTemporaryAccess', json_encode($args));
        $this->assertSilent();
    }

    public function testCompositeCommandDeletionNeedsCurrentConfirmation(): void
    {
        $this->install('Neutral', self::accessCommands());
        $form = $this->device->GetConfigurationForm();
        foreach (['ephemeral_clear_pin_code' => '3', 'ephemeral_clear_all_pin_code' => 'ALL'] as $key => $slot) {
            $payload = [$key => $slot === 'ALL' ? new stdClass() : ['userid' => 3]];
            $this->assertFalse($this->device->SendSetCommand($payload));
            $this->assertSame('invalid', $this->device->RequestSet($payload)['status']);
            $this->assertSame(1, preg_match("/'key' => '$key', 'revision' => '([a-f0-9]{64})'/", $form, $match));
            $args = ['key' => $key, 'revision' => $match[1], 'slot' => $slot, 'confirm' => $slot];
            foreach ([['slot' => '0'], ['confirm' => ''], ['confirm' => '4'], ['revision' => 'stale']] as $bad) {
                $this->device->RequestAction('ClearTemporaryAccess', json_encode($bad + $args));
            }
            $this->assertSilent();
            $this->device->RequestAction('ClearTemporaryAccess', json_encode($args));
            $this->assertCount(1, $this->client->publications);
            $this->assertSame(json_encode($payload), hex2bin($this->client->publications[0]['Payload']));
            $this->client->publications = [];
        }
        $this->refresh([self::measurement('battery', '%')], true);
        $this->device->RequestAction('ClearTemporaryAccess', json_encode($args));
        $this->assertSilent();
    }

    public function testCompositeCommandPanelKeepsLegacyDelayAndScalarMode(): void
    {
        $this->install('Neutral', [self::measurement('battery', '%')]);
        $payload = ['arm_mode' => ['mode' => 'exit_delay', 'delay' => 30]];
        $this->assertTrue($this->device->SendSetCommand($payload));
        $this->assertPublish($payload);
        $this->refresh([self::choices('arm_mode', ['away', 'home'], 3)]);
        $id = $this->variable('arm_mode');
        $this->assertTrue(HasAction($id));
        RequestAction($id, 'away');
        $this->assertPublish(['arm_mode' => 'away']);
    }

    public function testCompositeCommandRetainsLivePanelTransactionBeforeAction(): void
    {
        $action = self::choices('action', ['disarm', 'arm_all_zones']);
        $this->install('Neutral', [$action, self::measurement('action_transaction', '', 1)]);
        $id = $this->variable('action_transaction');
        $this->receive(['action_transaction' => 5]);
        $this->refresh([$action, self::commandObject('arm_mode', [
            self::commandField('mode', 'enum', ['values' => ['disarm', 'arm_all_zones']]), self::commandField('transaction')
        ])], true);
        $this->device->debugLog = [];
        $this->device->writes = [];
        $this->receive(['action' => 'disarm', 'action_transaction' => 7, 'action_code' => '097861']);
        $this->assertSame(['action_transaction', 'action'], $this->device->writes);
        $this->assertSame($id, $this->variable('action_transaction'));
        $this->assertFalse(HasAction($id));
        $this->receive(['action' => 'disarm', 'action_transaction' => 8], true);
        $this->receive(['action_transaction' => 9]);
        $this->receive(['action' => 'disarm', 'action_transaction' => 256]);
        $this->assertSame(7, GetValue($id));
        $this->assertStringNotContainsString('097861', implode(' ', $this->device->debugLog));
        $this->assertStringNotContainsString('097861', json_encode($this->device->GetVariableMaintenanceInputs()));
        $this->assertSilent();
    }

    public function testCompositeCommandPanelRequiresModeAndConsistentTransaction(): void
    {
        $arm = self::commandObject('arm_mode', [
            self::commandField('mode', 'enum', ['values' => ['disarm', 'exit_delay', 'invalid_code']]),
            self::commandField('transaction'), self::commandField('seconds'), self::commandField('audible_notif')
        ]);
        $this->install('Neutral', [$arm]);
        $this->assertFalse(HasAction($this->variable('arm_mode__seconds')));
        $this->device->RequestAction('arm_mode__mode', 'disarm');
        foreach ([['seconds' => 1], ['transaction'                            => 7], ['mode' => 'invalid_code'], ['mode' => 'exit_delay', 'transaction' => 7],
            ['mode' => 'disarm', 'transaction' => 7, 'seconds' => 2], ['mode' => 'disarm', 'transaction' => 256]] as $bad) {
            $this->assertFalse($this->device->SendSetCommand(['arm_mode' => $bad]));
        }
        $this->assertSilent();
        foreach ([['mode' => 'exit_delay', 'seconds' => 12, 'audible_notif' => 0], ['mode' => 'invalid_code', 'transaction' => 0]] as $value) {
            $this->assertTrue($this->device->SendSetCommand(['arm_mode' => $value]));
            $this->assertPublish(['arm_mode' => $value]);
        }
    }

    public function testStandaloneBrightnessFractionalRangeAndCustomActionSurviveRefresh(): void
    {
        $field = self::measurement('brightness', '', 3) + ['value_min' => 1, 'value_max' => 4, 'value_step' => 0.5];
        $this->install('Neutral', [$field]);
        $id = $this->variable('brightness');
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $script);
        $this->receive(['brightness' => 2.5]);
        $this->assertSame(2.5, GetValue($id));
        $this->device->RequestAction('brightness', 2.5);
        $this->assertPublish(['brightness' => 2.5]);
        $this->device->RequestAction('brightness', 2.25);
        $this->refresh([['access' => 1] + $field], true);
        $this->device->RequestAction('brightness', 3.5);
        $this->receive(['brightness' => 3.5]);
        $this->assertSame(3.5, GetValue($id));
        $this->assertSame($id, $this->variable('brightness'));
        $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->assertSilent();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('definitionRefreshPaths')]
    public function testStandaloneBrightnessPreservesStepsAndLightScaling(bool $bulk): void
    {
        $feature = self::measurement('brightness', '', 3) + ['value_min' => 0, 'value_max' => 8, 'value_step' => 1];
        $this->install($bulk ? 'Neutral' : 'BVRF-C001-ZB', [$feature]);
        $id = $this->variable('brightness');
        $this->refresh([$feature], $bulk);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame($id, $this->variable('brightness'));
        $this->assertEquals(8, IPS_GetVariable($id)['VariablePresentation']['MAX']);
        foreach (range(0, 8) as $step) {
            $this->receive(['brightness' => $step]);
            $this->assertSame($step, GetValue($id));
            RequestAction($id, $step);
            $this->assertPublish(['brightness' => $step]);
        }
        foreach ([-1, 0.5, 9, 100] as $bad) {
            $this->device->RequestAction('brightness', $bad);
            $this->assertFalse($this->device->SendSetCommand(['brightness' => $bad]));
        }
        $this->assertSilent();
        $this->refresh([['type' => 'light', 'features' => [['value_max' => 254] + $feature]]]);
        $this->receive(['brightness' => 127]);
        $this->assertSame(50, GetValue($id));
        RequestAction($id, 100);
        $this->assertPublish(['brightness' => 254]);
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('definitionRefreshPaths')]
    public function testCredentialCommandsRequireOneCompleteObject(bool $bulk): void
    {
        $fields = self::credentialFields();
        $this->install($bulk ? 'Neutral' : 'IFR 7001', $fields);
        $id = $this->variable('credential_enroll__member_id');
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $script);
        $this->refresh($fields, $bulk);
        $this->device->restartWithEmptyBuffers();
        $this->assertSame($id, $this->variable('credential_enroll__member_id'));
        $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
        $this->assertFalse(HasAction($this->variable('credential_delete__credential_id')));
        $this->device->WriteValueInteger('credential_enroll__member_id', 3);
        $this->device->RequestAction('credential_delete__credential_id', 17);
        $this->assertSilent();

        $enroll = ['type' => 'pin', 'member_id' => 3];
        $delete = ['type' => 'fingerprint', 'member_id' => 999, 'credential_id' => 998, 'administrator' => false];
        $this->device->debugLog = [];
        foreach (['credential_enroll' => $enroll, 'credential_delete' => $delete] as $key => $value) {
            $this->assertFalse($this->device->Command('set/' . $key, json_encode($value)));
            $this->assertFalse($this->device->CommandExt('Other/set', json_encode([$key => $value])));
            $this->assertFalse($this->device->SendSetCommand([$key => $value, 'state' => 'ON']));
            foreach ([
                null, [], ['member_id' => 1], ['type' => 'pin'],
                ['type' => 'rfid'] + $value,
                ['member_id' => '3'] + $value,
                ['member_id' => 0] + $value,
                ['member_id' => 1000] + $value,
                ['administrator' => 1] + $value,
                ['administrator' => null] + $value,
                ['extra' => 1] + $value
            ] as $bad) {
                $this->assertFalse($this->device->SendSetCommand([$key => $bad]));
                $this->assertSame('invalid', $this->device->RequestSet([$key => $bad])['status']);
            }
            $this->assertSilent();
            $this->assertTrue($this->device->SendSetCommand([$key => $value]));
            $this->assertPublish([$key => $value]);
        }
        $this->assertFalse($this->device->SendSetCommand(['credential_enroll' => $delete]));
        $this->assertFalse($this->device->SendSetCommand(['credential_delete' => $enroll]));
        foreach ([0, 999, 1.5, '17'] as $bad) {
            $this->assertFalse($this->device->SendSetCommand(['credential_delete' => ['credential_id' => $bad] + $delete]));
        }
        $this->assertSilent();
        $this->assertStringNotContainsString('member_id', implode(' ', $this->device->debugLog));
        $value = $enroll + ['administrator' => true];
        $this->assertSame('ok', $this->device->RequestSet(['credential_enroll' => $value], 500)['status']);
        $this->assertSame(['lab/Desk/request/get', 'lab/Desk/request/set'], array_column($this->client->publications, 'Topic'));
        $this->assertSame($value, json_decode(hex2bin($this->client->publications[1]['Payload']), true)['credential_enroll']);
    }

    public function testCredentialCommandChecksCurrentDefinitionBeforePublish(): void
    {
        $fields = self::credentialFields();
        $this->install('Neutral', $fields);
        $payload = ['credential_enroll' => ['type' => 'pin', 'member_id' => 7]];
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($fields): void
        {
            $fields[0]['features'][1]['value_max'] = 5;
            $this->refresh($fields, true);
            $this->receive($request + ['status' => 'ok', 'data' => []], false, '/response/get');
        };
        $this->assertNotContains($this->device->RequestSet($payload, 500)['status'], ['ok', 'sent']);
        $this->assertSame(['lab/Desk/request/get'], array_column($this->client->publications, 'Topic'));
        $this->client->publications = [];
        foreach ([['access' => 1], ['endpoint' => 'right'], ['type' => 'text']] as $invalid) {
            $changed = $fields;
            $changed[0]['features'][1] = $invalid + $changed[0]['features'][1];
            $this->refresh($changed);
            $this->assertFalse($this->device->SendSetCommand($payload));
        }
        $fields[0]['features'][2] = self::binary('administrator', false, true, 2);
        $this->refresh($fields);
        $this->assertFalse($this->device->SendSetCommand($payload));
        $this->refresh(array_slice($fields, 1));
        $this->assertFalse($this->device->SendSetCommand($payload));
        $this->assertSilent();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('definitionRefreshPaths')]
    public function testCredentialResultValidityPrecedesStatusAndPreservesLastNumbers(bool $bulk): void
    {
        $fields = self::credentialFields();
        $this->install($bulk ? 'Neutral' : 'IFR 7001', $fields);
        $this->refresh($bulk ? array_reverse($fields) : $fields, $bulk);
        $this->receive(['credential_status' => 'success', 'credential_id' => 17, 'credential_code' => 0]);
        $this->assertSame('credential_status', end($this->device->writes));
        foreach (['credential_id' => 17, 'credential_code' => 0] as $key => $number) {
            $id = $this->variable($key);
            $flag = $this->variable($key . '_valid');
            $this->assertTrue(GetValue($flag));
            $this->assertFalse(HasAction($flag));
            self::markConverterTimes($id, $flag);
            $this->receive(['credential_status' => 'starting', $key . '_valid' => false]);
            $this->assertTrue(GetValue($flag));
            $this->assertSame(100, IPS_GetVariable($flag)['VariableUpdated']);
            $this->receive(['credential_status' => 'starting', $key => null, $key . '_valid' => true]);
            $this->assertSame('credential_status', end($this->device->writes));
            $this->assertFalse(GetValue($flag));
            $this->assertSame($number, GetValue($id));
            $this->assertSame(100, IPS_GetVariable($id)['VariableUpdated']);
            $this->assertFalse($this->device->SendSetCommand([$key . '_valid' => true]));
            foreach (['7', 1.5, -1, 999] as $invalid) {
                $this->receive([$key => $number]);
                $this->assertTrue(GetValue($flag));
                $this->receive([$key => $invalid]);
                $this->assertFalse(GetValue($flag));
                $this->assertSame($number, GetValue($id));
            }
        }
        $this->assertSilent();
    }

    public function testCredentialCommandChecksSavedLimitsAndRemovesLegacyActions(): void
    {
        $fields = self::credentialFields();
        $fields[0]['features'][1]['value_max'] = 5;
        $this->install('Neutral', $fields);
        $id = $this->variable('credential_enroll__member_id');
        IPS\VariableManager::setVariableAction($id, $this->id);
        $record = $this->device->GetVariableMaintenanceInputs()['DeviceCompatibility'];
        unset($record['revision'], $record['fields']['credential_enroll']['children']['member_id']['range']);
        $record['revision'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
        $this->device->replaceCompatibilityRecord(json_encode($record, JSON_THROW_ON_ERROR));
        $this->device->restartWithEmptyBuffers();
        $this->assertSame($id, $this->variable('credential_enroll__member_id'));
        $this->assertFalse(HasAction($id));
        $this->assertFalse($this->device->SendSetCommand(['credential_enroll' => ['type' => 'pin', 'member_id' => 6]]));
        $this->assertSilent();
        $allowed = ['credential_enroll' => ['type' => 'pin', 'member_id' => 5]];
        $this->assertTrue($this->device->SendSetCommand($allowed));
        $this->assertPublish($allowed);
    }

    public function testCredentialResultRequiresAnIndependentStatusExpose(): void
    {
        $fields = self::credentialFields();
        $this->install('Neutral', [$fields[1]]);
        $this->receive(['credential_id' => null]);
        $this->assertFalse(@IPS_GetObjectIDByIdent('credential_id_valid', $this->id));
        $this->refresh($fields);
        $this->receive(['credential_id' => null, 'credential_code' => null]);
        $this->assertFalse(GetValue($this->variable('credential_id_valid')));
        $this->assertFalse(GetValue($this->variable('credential_code_valid')));
        $this->receive(['credential_id' => 998, 'credential_code' => 255]);
        $this->receive(['credential_id' => 0]);
        $this->assertFalse(GetValue($this->variable('credential_id_valid')));
        $this->assertTrue(GetValue($this->variable('credential_code_valid')));
        $this->assertSame(998, GetValue($this->variable('credential_id')));
        $this->assertSilent();
    }

    private static function credentialFields(): array
    {
        $children = [
            self::choices('type', ['pin', 'fingerprint'], 2),
            self::commandField('member_id', 'numeric', ['value_min' => 1, 'value_max' => 999]),
            self::commandField('administrator', 'binary', ['value_on' => true, 'value_off' => false])
        ];
        $id = self::measurement('credential_id', '', 1) + ['value_min' => 1, 'value_max' => 998];
        return [
            self::commandObject('credential_enroll', $children),
            self::commandObject('credential_delete', [...$children, ['access' => 2] + $id]),
            $id,
            self::measurement('credential_code', '', 1) + ['value_min' => 0, 'value_max' => 255],
            self::choices('credential_status', ['starting', 'success'])
        ];
    }

    private static function commandField(string $property, string $type = 'numeric', array $options = []): array
    {
        return $options + ['name' => $property, 'property' => $property, 'access' => 2, 'type' => $type];
    }

    private static function commandObject(string $property, array $features): array
    {
        return self::commandField($property, 'composite', ['features' => $features]);
    }

    private static function accessCommands(): array
    {
        $fields = [self::measurement('battery', '%'), self::commandObject('ephemeral_clear_all_pin_code', []),
            self::commandObject('ephemeral_clear_pin_code', [self::commandField('userid', 'numeric', ['value_min' => 1, 'value_max' => 20])])];
        foreach (['ephemeral_pin_code' => 1, 'card_code' => 501] as $key => $first) {
            $fields[] = self::commandObject($key, [
                self::commandField('start_time'), self::commandField('end_time'),
                self::commandField('timezone', 'numeric', ['value_min' => -12, 'value_max' => 14, 'value_step' => 0.25]),
                self::commandField('userid', 'numeric', ['value_min' => $first, 'value_max' => $first + 19]),
                self::commandField('valid_times', 'numeric', ['value_min' => 0, 'value_max' => 255]),
                self::commandField($first === 1 ? 'pincode' : 'card_number', 'text')
            ]);
        }
        return $fields;
    }
}

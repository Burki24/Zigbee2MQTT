<?php

declare(strict_types=1);

trait UserCodeCases
{
    public function testUserCodeNeverPublishesPartialCommands(): void
    {
        $this->installUserCodes('YMZB-100');
        foreach (['pin_code' => 1, 'rfid_code' => 11] as $key => $user) {
            $this->device->WriteValueInteger($key . '__user', $user);
            $this->device->WriteValueString($key . '__' . $key, '009901');
            $this->assertSilent();
            foreach ([['user' => $user], [$key                    => '009901'], ['user' => $user, $key => null],
                ['user' => $user, $key => ''], ['user'            => $user, $key => false], ['user' => $user, $key => ' '],
                ['user' => $user, $key => '123'], ['user'         => $user, $key => '009901', 'extra' => true],
                ['user' => $user + 10, $key => '009901'], ['user' => (string) $user, $key => '009901']] as $value) {
                $payload = [$key => $value];
                $this->assertFalse($this->device->SendSetCommand($payload));
                $this->assertFalse($this->device->CommandExt('Desk/set', json_encode($payload)));
                $this->assertSame('invalid', $this->device->RequestSet($payload)['status']);
            }
            $this->assertFalse($this->device->Command('set/' . $key, json_encode(['user' => $user])));
            $this->assertFalse($this->device->CommandExt('Desk/set/' . $key, json_encode(['user' => $user])));
            $this->assertSilent();
        }
        $this->assertStringNotContainsString('009901', implode(' ', $this->device->debugLog));
    }

    public function testUserCodeRequiresBothPartsAndMasksDebug(): void
    {
        $this->installUserCodes();
        foreach (['pin_code' => [0, '009901'], 'rfid_code' => [19, '00ABcD']] as $key => [$user, $value]) {
            $payload = [$key => ['user' => $user, $key => $value]];
            $this->assertTrue($this->device->SendSetCommand($payload));
            $this->assertPublish($payload);
            $this->receive($payload);
            $this->assertStringNotContainsString($value, json_encode($this->device->GetVariableMaintenanceInputs()));
            $this->assertStringNotContainsString($value, implode(' ', $this->device->debugLog));
        }
        $this->assertStringContainsString('[redacted]', implode(' ', $this->device->debugLog));
        $this->assertSame([], $this->device->writes);
    }

    public function testUserCodeFieldsStayInactiveAfterRefreshAndRestart(): void
    {
        $this->installUserCodes();
        $ident = 'pin_code__user';
        $id = $this->variable($ident);
        $this->assertFalse(HasAction($id));
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $script);
        IPS\VariableManager::setVariableAction($id, $this->id);
        $this->device->restartWithEmptyBuffers();
        foreach ([true, false] as $bulk) {
            $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
            $this->refresh(self::userCodeFields(), $bulk);
            $this->assertSame($id, $this->variable($ident));
            $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
            $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
        }
        $this->assertSilent();
    }

    public function testUserCodeFormRequiresExplicitMatchingConfirmation(): void
    {
        $this->installUserCodes();
        $form = $this->device->GetConfigurationForm();
        $this->assertSame(2, substr_count($form, 'PasswordTextBox'));
        $this->assertStringContainsString('$PINValue', $form);
        $this->assertStringContainsString('$RFIDConfirm', $form);
        foreach (['pin_code' => ['0', '0001'], 'rfid_code' => ['10', '00A1']] as $key => [$user, $code]) {
            $this->assertSame(1, preg_match("/'key' => '$key', 'revision' => '([a-f0-9]{64})'/", $form, $match));
            $args = ['key' => $key, 'revision' => $match[1], 'user' => $user];
            foreach (['', null, false, ' ', 'invalid'] as $bad) {
                $this->device->RequestAction('SetUserCode', json_encode($args + ['code' => $bad]));
            }
            foreach (['', '1', false, null] as $bad) {
                $this->device->RequestAction('DeleteUserCode', json_encode($args + ['confirm' => $bad]));
            }
            $this->device->RequestAction('DeleteUserCode', json_encode(['user' => '', 'confirm' => ''] + $args));
            $this->device->RequestAction('DeleteUserCode', json_encode($args + ['code' => '', 'confirm' => $user]));
            $this->device->RequestAction('DeleteUserCode', json_encode(['revision' => 'stale'] + $args + ['confirm' => $user]));
            $this->assertSilent();
            $this->device->RequestAction('SetUserCode', json_encode($args + ['code' => $code]));
            $this->assertPublish([$key => ['user' => (int) $user, $key => $code]]);
            $this->device->RequestAction('DeleteUserCode', json_encode($args + ['confirm' => $user]));
            $this->assertPublish([$key => ['user' => (int) $user, $key => '']]);
            $this->assertStringNotContainsString('"' . $code . '"', implode(' ', $this->device->debugLog));
        }
        $this->refresh([self::binary('state')], true);
        $this->device->RequestAction('DeleteUserCode', json_encode($args + ['confirm' => $user]));
        $this->assertStringNotContainsString('PasswordTextBox', $this->device->GetConfigurationForm());
        $this->assertSilent();
    }

    public function testUserCodeHonoursExposeAndDestination(): void
    {
        $this->installUserCodes();
        $payload = ['pin_code' => ['user' => 3, 'pin_code' => '0123']];
        $this->assertFalse($this->device->CommandExt('Other/set', json_encode($payload)));
        $this->assertFalse($this->device->SendSetCommand($payload + ['state' => 'LOCK']));
        $exposes = self::userCodeFields();
        $exposes[1]['features'][0]['value_min'] = 4;
        $this->refresh($exposes, true);
        $this->assertFalse($this->device->SendSetCommand($payload));
        $exposes[1]['features'][1]['access'] = 1;
        $this->refresh($exposes);
        $payload['pin_code']['user'] = 4;
        $this->assertFalse($this->device->SendSetCommand($payload));
        $this->assertSilent();
    }

    public function testUserCodeTransactionRejectsPartialBeforeProbeAndSendsCompleteOnce(): void
    {
        $this->installUserCodes();
        $this->assertSame('invalid', $this->device->RequestSet(['pin_code' => null])['status']);
        $this->assertSilent();
        $payload = ['pin_code' => ['user' => 3, 'pin_code' => '003789']];
        $this->assertSame('ok', $this->device->RequestSet($payload)['status']);
        $this->assertSame(['lab/Desk/request/get', 'lab/Desk/request/set'], array_column($this->client->publications, 'Topic'));
        $sent = json_decode(hex2bin($this->client->publications[1]['Payload']), true);
        unset($sent['transaction']);
        $this->assertSame($payload, $sent);
        $this->assertStringNotContainsString('003789', implode(' ', $this->device->debugLog));
    }

    public function testUserCodeRejectsUnverifiedLockAndHidesIntegrationOption(): void
    {
        $this->install('Neutral', self::userCodeFields(), ['options' => ['integration_code' => '008891']]);
        $form = $this->device->GetConfigurationForm();
        $this->assertStringNotContainsString('008891', $form);
        $this->assertStringNotContainsString('PasswordTextBox', $form);
        $this->assertFalse($this->device->SendSetCommand(['pin_code' => ['user' => 3, 'pin_code' => '0012']]));
        $this->assertSilent();
    }
    private static function userCodeFields(): array
    {
        $fields = [['type' => 'lock', 'features' => [self::binary('state', 'LOCK', 'UNLOCK', 7)]]];
        foreach (['pin_code' => 0, 'rfid_code' => 10] as $key => $min) {
            $fields[] = ['name' => $key, 'property' => $key, 'type' => 'composite', 'access' => 2, 'features' => [
                ['name' => 'user', 'property' => 'user', 'type' => 'numeric', 'access' => 2, 'value_min' => $min, 'value_max' => $min + 9],
                ['name' => $key, 'property' => $key, 'type' => 'text', 'access' => 2]
            ]];
        }
        return $fields;
    }

    private function installUserCodes(string $model = 'Neutral'): void
    {
        $this->install($model, self::userCodeFields(), ['endpoints' => [1 => ['clusters' => ['input' => ['closuresDoorLock']]]]]);
        $this->device->debugLog = [];
    }
}

<?php

declare(strict_types=1);

trait ImouCompatibilityCases
{
    public function testImouRollbackStartsUnconfirmedAndNeverMirrorsContactBack(): void
    {
        $this->install('ZD1-EN', self::door(false));
        $this->receive(['alarm' => false]);
        $this->refresh(self::door(true));
        $this->receive(['contact' => true]);
        $this->assertSame('safe', $this->device->primary()['level']);
        $this->refresh(self::door(false));
        $this->assertNotContains($this->device->primary()['level'], ['alert', 'safe']);
        $this->device->writes = [];
        $this->receive(['alarm' => true, 'contact' => true]);
        $this->assertSame(['alarm'], $this->device->writes);
        $this->assertSame('alarm', $this->device->primary()['ident']);
        $this->assertSame('alert', $this->device->primary()['level']);
    }

    public function testImouIndependentAlarmWinsOverClosedContact(): void
    {
        $this->install('ZD1-EN', [...self::door(true), self::binary('alarm')]);
        $this->receive(['contact' => true, 'alarm' => true]);
        $this->assertSame(['contact', 'alarm'], $this->device->writes);
        $this->assertSame('alert', $this->device->primary()['level']);
        $this->device->writes = [];
        $this->receive(['contact' => true]);
        $this->assertSame(['contact'], $this->device->writes);
        $this->assertTrue(GetValue($this->variable('alarm')));
        $this->refresh(self::door(true));
        $this->device->writes = [];
        $this->receive(['contact' => true]);
        $this->assertSame(['contact'], $this->device->writes);
        $this->assertTrue(GetValue($this->variable('alarm')));
    }

    public function testImouRestartAndRetainCannotConfirmHistoricalAllClear(): void
    {
        $this->install('ZD1-EN', self::door(false));
        $this->receive(['alarm' => true]);
        $this->refresh(self::door(true));
        $this->device->restartWithEmptyBuffers();
        $this->device->writes = [];
        $this->receive(['contact' => true], true);
        $this->assertNotSame('safe', $this->device->primary()['level']);
        $this->assertTrue(GetValue($this->variable('alarm')));
        $this->receive(['contact' => true]);
        $this->assertSame('safe', $this->device->primary()['level']);
        $this->assertFalse(GetValue($this->variable('alarm')));
        $this->assertArrayNotHasKey('alarm', $this->device->GetVariableMaintenanceInputs()['LatestPayload']);
    }

    public function testImouConcurrentContactChangeCannotClearAnActiveAlarm(): void
    {
        $this->install('ZD1-EN', self::door(false));
        $this->receive(['alarm' => true]);
        $this->refresh(self::door(true));
        $this->device->writes = [];
        $this->device->afterWrite = function (): void
        {
            $this->device->afterWrite = null;
            SetValue($this->variable('contact'), false);
        };
        $this->receive(['contact' => true]);
        $this->assertSame(['contact'], $this->device->writes);
        $this->assertTrue(GetValue($this->variable('alarm')));
        $this->assertNotSame('safe', $this->device->primary()['level']);
        $this->receive(['contact' => true]);
        $this->assertSame(['contact', 'contact', 'alarm'], $this->device->writes);
        $this->assertFalse(GetValue($this->variable('alarm')));
    }

    public function testImouRefreshCannotTransferLegacyAlarmToAnotherVariable(): void
    {
        $this->install('ZD1-EN', self::door(false));
        $this->refresh(self::door(true));
        IPS_SetIdent($this->variable('alarm'), 'previous_alarm');
        $other = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetParent($other, $this->id);
        IPS_SetIdent($other, 'alarm');
        $this->refresh(self::door(true));
        $this->device->restartWithEmptyBuffers();
        $this->receive(['contact' => false]);
        $this->assertSame(['contact'], $this->device->writes);
        $this->assertSame(0, IPS_GetVariable($other)['VariableUpdated']);
    }

    public function testImouAlarmDoesNotFollowAContactAtAnotherEndpoint(): void
    {
        $alarm = self::door(false);
        $alarm[0]['endpoint'] = 'left';
        $this->install('ZD1-EN', $alarm);
        $this->receive(['alarm' => true]);
        $contact = self::door(true);
        $contact[0]['endpoint'] = 'right';
        $this->refresh($contact);
        $this->device->writes = [];
        $this->receive(['contact' => true]);
        $this->assertSame(['contact'], $this->device->writes);
        $this->assertTrue(GetValue($this->variable('alarm')));
    }

    public function testImouNewContactNeverCreatesOrAdoptsAnAlarm(): void
    {
        $this->install('ZD1-EN', self::door(true));
        $this->receive(['contact' => true, 'alarm' => false]);
        $this->assertFalse(@IPS_GetObjectIDByIdent('alarm', $this->id));
        $foreign = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetParent($foreign, $this->id);
        IPS_SetIdent($foreign, 'alarm');
        $this->refresh(self::door(true));
        $this->receive(['contact' => false]);
        $this->assertSame(['contact', 'contact'], $this->device->writes);
        $this->assertSame(0, IPS_GetVariable($foreign)['VariableUpdated']);
    }
}

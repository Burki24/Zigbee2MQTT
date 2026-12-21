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

    public function testDeviceUpdateAvattoRollbackPreservesCustomActionsAndBlocksValve(): void
    {
        $old = [self::binary('boost_heating', 'ON', 'OFF', 3), self::binary('scale_protection', 'ON', 'OFF', 3)];
        $this->install('TS0601_thermostat_14', $old);
        $id = $this->variable('boost_heating');
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($id, $script);
        foreach ([[self::binary('state', 'ON', 'OFF', 3)], $old] as $fields) {
            $this->refresh($fields, true);
            $this->device->restartWithEmptyBuffers();
            $this->assertSame($id, $this->variable('boost_heating'));
            $this->assertSame($script, IPS_GetVariable($id)['VariableCustomAction']);
            $this->assertFalse($this->device->CommandExt('Desk/set', '{"state":"ON"}'));
            $this->assertFalse($this->device->SendSetCommand(['state' => 'OFF']));
            $this->assertSame('invalid', $this->device->RequestSet(['state' => 'OFF'])['status']);
            $this->assertSilent();
        }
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

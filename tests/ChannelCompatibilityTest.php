<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/DeviceCompatibility.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Zigbee2MQTT\DeviceCompatibility;

#[Group('device-compatibility')]
final class ChannelCompatibilityTest extends TestCase
{
    public function testLegacyLockEndpointsAreProtectedWithoutAHistoryRecord(): void
    {
        $policy = ['model' => 'ZYA-C4-MOD-S', 'fields' => ['state' => [], 'lock_state' => []]];
        $this->assertTrue(DeviceCompatibility::ProtectedIdent($policy, 'state_1'));
        $this->assertTrue(DeviceCompatibility::ProtectedIdent($policy, 'lock_state_1'));
        $this->assertFalse(DeviceCompatibility::ProtectedIdent($policy, 'state'));
        $this->assertFalse(DeviceCompatibility::ProtectedIdent($policy, 'lock_state'));
    }

    public function testEndpointAliasCannotAddressTheSameChannelTwice(): void
    {
        $model = 'TS0601_switch_12';
        $fields = DeviceCompatibility::Features($model, [self::channel('l1'), self::channel('l10')]);
        $policy = compact('model', 'fields');
        $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['state' => 'ON'], 'l10'));
        $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['state_l10' => 'OFF'], 'l10'));
        $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['state_l10' => 'ON', 'state' => 'OFF'], 'l10'));
        $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['state' => 'OFF', 'state_l10' => 'ON'], 'l10'));
    }

    public function testGenericToggleExposeDoesNotProveConverterSupport(): void
    {
        foreach (['TS0601_switch_2_gang', 'TS0601_switch_12', 'ZMS-206EU-3'] as $model) {
            $fields = DeviceCompatibility::Features($model, [self::channel('l1'), self::channel('l2')]);
            $policy = compact('model', 'fields');
            $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['state_l1' => 'TOGGLE']));
            $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['state' => 'TOGGLE'], 'l1'));
            $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['state_l1' => 'OFF']));
        }
    }

    public function testOverqualifiedChannelCannotBeMixedWithValidSwitches(): void
    {
        $model = 'TS0601_switch_8';
        $fields = DeviceCompatibility::Features($model, [self::channel('l1'), self::channel('l2')]);
        $policy = compact('model', 'fields');
        $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['state_l2' => 'ON', 'state_l1_l2_l1' => 'OFF']));
        $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['custom_state_l1_l2_l1' => 'OFF']));
    }

    public function testEndpointAndChildPropertyCannotReassignAnotherChannel(): void
    {
        $channel = self::channel('l1');
        $channel['features'][0]['property'] = 'state_l2';
        $this->assertNull(DeviceCompatibility::Features('TS0601_switch_8', [$channel]));
        $channel['features'][0]['endpoint'] = 'l2';
        $this->assertNull(DeviceCompatibility::Features('TS0601_switch_8', [$channel]));
    }

    public function testConflictingFirmwareSuppressesOnlyChildLockWrites(): void
    {
        $fields = ['child_lock' => ['type' => 'binary', 'access' => 7, 'tokens' => ['LOCK', 'UNLOCK']]];
        foreach (['S60ZBTPF', 'S60ZBTPG'] as $model) {
            foreach ([['software_build_id' => '2.1.3'], ['softwareBuildID' => 'unknown'], ['softwareBuildID' => '2.1.4', 'software_build_id' => '2.1.3']] as $info) {
                $policy = ['model' => $model, 'fields' => DeviceCompatibility::ReconcileAccess($model, $fields, $info)];
                $this->assertTrue($policy['fields']['child_lock']['conflict']);
                $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['child_lock' => 'LOCK']));
                $this->assertNull(DeviceCompatibility::RejectReason($policy, 'get', ['child_lock' => '']));
                $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['state' => 'OFF']));
            }
            $this->assertSame($fields, DeviceCompatibility::ReconcileAccess($model, $fields, []));
            $this->assertSame($fields, DeviceCompatibility::ReconcileAccess($model, $fields, ['softwareBuildID' => '2.1.10']));
        }
    }

    public function testFloorSensorCannotBeWrittenEvenWithContradictoryMetadata(): void
    {
        $model = 'BHT-002';
        $fields = [
            'floor_temperature'     => ['type' => 'numeric', 'access' => 3],
            'max_temperature_limit' => ['type' => 'numeric', 'access' => 3],
            'program'               => ['type' => 'composite', 'access' => 3, 'children' => ['weekdays_p1_hour' => 3]]
        ];
        $floor = ['model' => $model, 'fields' => DeviceCompatibility::ReconcileAccess($model, $fields, ['manufacturerName' => '_TZE284_ye5jkfsb'])];
        $this->assertNotNull(DeviceCompatibility::RejectReason($floor, 'set', ['floor_temperature' => 21]));
        $this->assertNotNull(DeviceCompatibility::RejectReason($floor, 'set', ['program' => ['weekdays_p1_hour' => 6]]));
        $this->assertNotNull(DeviceCompatibility::RejectReason($floor, 'set', ['max_temperature_limit' => 50]));
        $this->assertNull(DeviceCompatibility::RejectReason($floor, 'set', ['preset' => 'program']));
        $ordinary = ['model' => $model, 'fields' => DeviceCompatibility::ReconcileAccess($model, $fields, ['manufacturerName' => '_TZE200_ye5jkfsb'])];
        $this->assertNull(DeviceCompatibility::RejectReason($ordinary, 'set', ['program' => ['weekdays_p1_hour' => 6]]));
    }
    private static function channel(string $endpoint): array
    {
        return [
            'type'     => 'switch', 'endpoint' => $endpoint,
            'features' => [[
                'property' => 'state_' . $endpoint, 'type' => 'binary', 'access' => 3,
                'value_on' => 'ON', 'value_off' => 'OFF', 'value_toggle' => 'TOGGLE'
            ]]
        ];
    }
}

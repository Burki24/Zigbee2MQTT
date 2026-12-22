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
        $policy = ['fields' => ['state' => ['lock' => true], 'lock_state' => []]];
        $this->assertTrue(DeviceCompatibility::ProtectedIdent($policy, 'state_1'));
        $this->assertTrue(DeviceCompatibility::ProtectedIdent($policy, 'lock_state_1'));
        $this->assertFalse(DeviceCompatibility::ProtectedIdent($policy, 'state'));
        $this->assertFalse(DeviceCompatibility::ProtectedIdent($policy, 'lock_state'));
    }

    public function testEndpointAliasCannotAddressTheSameChannelTwice(): void
    {
        $model = 'TS0601_switch_12';
        $fields = DeviceCompatibility::Features([self::channel('l1'), self::channel('l10')]);
        $policy = compact('model', 'fields');
        $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['state' => 'ON'], 'l10'));
        $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['state_l10' => 'OFF'], 'l10'));
        $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['state_l10' => 'ON', 'state' => 'OFF'], 'l10'));
        $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['state' => 'OFF', 'state_l10' => 'ON'], 'l10'));
    }

    public function testToggleRequiresDeclaredTokenForEveryModel(): void
    {
        foreach (['TS0601_switch_2_gang', 'TS0601_switch_12', 'ZMS-206EU-3'] as $model) {
            $fields = DeviceCompatibility::Features([self::channel('l1'), self::channel('l2')]);
            $policy = compact('model', 'fields');
            $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['state_l1' => 'TOGGLE']));
            $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['state' => 'TOGGLE'], 'l1'));
            array_pop($policy['fields']['state_l1']['tokens']);
            $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['state' => 'TOGGLE'], 'l1'));
            $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['state_l1' => 'OFF']));
        }
    }

    public function testOverqualifiedChannelCannotBeMixedWithValidSwitches(): void
    {
        $model = 'TS0601_switch_8';
        $fields = DeviceCompatibility::Features([self::channel('l1'), self::channel('l2')]);
        $policy = compact('model', 'fields');
        $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['state_l2' => 'ON', 'state_l1_l2_l1' => 'OFF']));
        $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['custom_state_l1_l2_l1' => 'OFF']));
    }

    public function testEndpointAndChildPropertyCannotReassignAnotherChannel(): void
    {
        $channel = self::channel('l1');
        $channel['features'][0]['property'] = 'state_l2';
        $this->assertNull(DeviceCompatibility::Features([$channel]));
        $channel['features'][0]['endpoint'] = 'l2';
        $this->assertNull(DeviceCompatibility::Features([$channel]));
    }

    public function testMissingAccessAndConflictingFieldsCannotAuthorizeCommands(): void
    {
        $channel = self::channel('relay');
        $other = $channel;
        unset($other['features'][0]['access']);
        $this->assertNull(DeviceCompatibility::Features([$other]));
        $other['features'][0]['access'] = 1;
        $this->assertNull(DeviceCompatibility::Features([$channel, $other]));
        $policy = ['fields' => DeviceCompatibility::Features([$channel])];
        $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['state' => 'ON'], 'relay'));
        $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['state' => 'ON'], 'other'));
    }

    public function testCompositeChildCannotExceedParentAccess(): void
    {
        $field = ['property' => 'program', 'type' => 'composite', 'access' => 3, 'features' => [
            ['property' => 'hour', 'type' => 'numeric', 'access' => 3],
            ['property' => 'minute', 'type' => 'numeric', 'access' => 1]
        ]];
        $policy = ['fields' => DeviceCompatibility::Features([$field])];
        $this->assertNull(DeviceCompatibility::RejectReason($policy, 'set', ['program' => ['hour' => 6]]));
        $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['program' => ['hour' => 6, 'minute' => 30]]));
        $field['access'] = 1;
        $policy = ['fields' => DeviceCompatibility::Features([$field])];
        $this->assertNotNull(DeviceCompatibility::RejectReason($policy, 'set', ['program' => ['hour' => 6]]));
    }

    private static function channel(string $endpoint): array
    {
        return [
            'type'     => 'switch', 'endpoint' => $endpoint,
            'features' => [[
                'name'     => 'state', 'property' => 'state_' . $endpoint, 'type' => 'binary', 'access' => 3,
                'value_on' => 'ON', 'value_off' => 'OFF', 'value_toggle' => 'TOGGLE'
            ]]
        ];
    }
}

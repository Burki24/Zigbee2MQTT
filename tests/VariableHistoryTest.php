<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';

use PHPUnit\Framework\TestCase;
use Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper as Cleanup;

class VariableHistoryTest extends TestCase
{
    private const DEVICE = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const GROUP = '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}';

    protected function setUp(): void
    {
        IPS\Kernel::reset();
        foreach (['..', 'stubs/CoreStubs', 'stubs/IOStubs'] as $path) {
            IPS\ModuleLoader::loadLibrary(__DIR__ . '/' . $path . '/library.json');
        }
    }

    public function testHistoryPeriodsAndFreshProtectionBeforeConfirmedDeletion(): void
    {
        foreach ([self::DEVICE, self::GROUP] as $module) {
            [$id, $owner, $old] = $this->fixture($module);
            $expose = ['type' => 'binary', 'name' => 'enabled', 'property' => 'enabled', 'access' => 1, 'value_on' => true, 'value_off' => false];
            $this->send($owner, ['exposes' => [$expose], 'enabled' => false]);
            $new = IPS_GetObjectIDByIdent('enabled', $id);
            $pair = json_encode(['old' => $old, 'new' => $new]);
            $this->assertTrue($this->action($owner, 'ScanLocalStaleVariables'));
            $this->assertFalse($this->action($owner, 'ConfirmVariableReplacement', $pair));
            foreach ([2 => 'Received within', 50 => 'Received 31', 91 => 'Last received over'] as $days => $label) {
                $this->age($owner, $days);
                $row = $this->row($id, $old);
                $this->assertStringStartsWith($label, $row['reason']);
                $this->assertSame($days > 90, $row['canReplace']);
            }
            $this->assertTrue($this->action($owner, 'ScanLocalStaleVariables'));
            $this->assertFalse($this->action($owner, 'ConfirmVariableReplacement', ['old' => $old, 'new' => $old]));
            $this->assertTrue($this->action($owner, 'ConfirmVariableReplacement', $pair));
            $this->assertTrue(IPS_VariableExists($old));
            $this->assertTrue($this->action($owner, 'RequestDeleteLocalStaleVariable', $old));
            $link = IPS_CreateLink();
            IPS_SetLinkTargetID($link, $old);
            $this->assertFalse($this->action($owner, 'ConfirmDeleteLocalStaleVariable'));
            IPS_DeleteLink($link);
            $this->assertTrue(IPS_VariableExists($old));
            $this->assertTrue($this->action($owner, 'ScanLocalStaleVariables'));
            $this->assertTrue($this->action($owner, 'ConfirmVariableReplacement', $pair));
            $this->assertTrue($this->action($owner, 'RequestDeleteLocalStaleVariable', $old));
            $this->assertTrue($this->action($owner, 'ConfirmDeleteLocalStaleVariable'));
            $this->assertFalse(IPS_VariableExists($old));
            $this->assertTrue(IPS_VariableExists($new));
        }
    }

    public function testMigrationUsesMetadataWithoutInventingAReportOrReplayingValues(): void
    {
        [$id, $owner, $old] = $this->fixture(self::DEVICE);
        $this->write($owner, 'VariableReportHistory', []);
        $this->write($owner, 'VariableCatalog', ['mode__flag' => ['source' => 'payload', 'lastValue' => 'private']]);
        SetValue($old, true);
        $owner->lastPayload = ['battery' => 80];
        IPS_ApplyChanges($id);
        $row = $this->row($id, $old);
        $this->assertSame('payload', $row['source']);
        $this->assertSame(0, $row['firstSeen']);
        $this->assertSame(0, $row['lastSeen']);
        $this->assertGreaterThan(0, $row['lastUpdated']);
        $this->assertFalse($row['canReplace']);
        $this->assertTrue(GetValue($old));
        $before = $owner->GetVariableMaintenanceInputs()['VariableHistory'];
        $this->assertStringNotContainsString('private', json_encode($before));
        IPS_ApplyChanges($id);
        $this->assertSame($before, $owner->GetVariableMaintenanceInputs()['VariableHistory']);
    }

    public function testEvidenceDoesNotMoveToAnotherEndpointOrGroup(): void
    {
        foreach ([self::DEVICE, self::GROUP] as $module) {
            [$id, $owner] = $this->fixture($module);
            $this->send($owner, ['mode' => ['flag' => true]]);
            $prior = $owner->GetVariableMaintenanceInputs()['VariableHistory'];
            $this->assertArrayHasKey('lastSeen', $prior['fields']['mode__flag']);
            if ($module === self::DEVICE) {
                IPS_SetProperty($id, 'IEEE', '0x0000000000000002');
            } else {
                IPS_SetProperty($id, 'GroupId', 12);
            }
            IPS_ApplyChanges($id);
            $new = $owner->GetVariableMaintenanceInputs()['VariableHistory'];
            $this->assertNotSame($prior['identity'], $new['identity']);
            $this->assertArrayNotHasKey('mode__flag', $new['fields']);
        }
    }

    public function testRepeatedReportsUpdateOnlyTheirOwnDailyEvidence(): void
    {
        [, $owner] = $this->fixture(self::DEVICE);
        $this->send($owner, ['mode' => ['flag' => false], 'linkquality' => 1]);
        $history = $owner->GetVariableMaintenanceInputs()['VariableHistory'];
        $stamp = time() - 172800;
        foreach (['mode__flag', 'linkquality'] as $key) {
            $history['fields'][$key]['firstSeen'] = $stamp;
            $history['fields'][$key]['lastSeen'] = $stamp;
        }
        $this->write($owner, 'VariableReportHistory', $history);
        $this->send($owner, ['linkquality' => 1]);
        $new = $owner->GetVariableMaintenanceInputs()['VariableHistory'];
        $this->assertSame($history['fields']['mode__flag'], $new['fields']['mode__flag']);
        $this->assertGreaterThan($stamp, $new['fields']['linkquality']['lastSeen']);
        $this->assertSame($stamp, $new['fields']['linkquality']['firstSeen']);
        $new['fields']['linkquality']['lastSeen'] -= 3600;
        $this->write($owner, 'VariableReportHistory', $new);
        $this->send($owner, ['linkquality' => 0]);
        $this->assertSame($new, $owner->GetVariableMaintenanceInputs()['VariableHistory']);
    }

    public function testFinalCheckRejectsNewEvidenceAndChangedOwnershipOrProtection(): void
    {
        foreach (['report', 'archive', 'reference', 'owner', 'expose', 'custom', 'child', 'successor', 'empty', 'newScan'] as $change) {
            [$id, $owner, $old] = $this->fixture(self::DEVICE);
            $feature = ['type' => 'numeric', 'property' => 'level', 'name' => 'level', 'access' => 1];
            $this->send($owner, ['exposes' => [$feature], 'level' => 0]);
            $new = IPS_GetObjectIDByIdent('level', $id);
            $history = $owner->GetVariableMaintenanceData()['VariableHistory'];
            $this->assertGreaterThan(0, $history['fields']['level']['lastExposeSeen']);
            $history['started'] -= 31 * 86400;
            $this->write($owner, 'VariableReportHistory', $history);
            $owner->RequestAction('ScanLocalStaleVariables', true);
            $owner->RequestAction('ConfirmVariableReplacement', json_encode(['old' => $old, 'new' => $new]));
            $this->assertTrue($this->action($owner, 'RequestDeleteLocalStaleVariable', $old), $change);
            $saved = (new ReflectionMethod($owner, 'ReadLocalStaleVariableScan'))->invoke($owner);
            switch ($change) {
                case 'report':
                    $this->send($owner, ['mode' => ['flag' => false]]);
                    $owner->lastPayload = ['linkquality' => 7];
                    break;
                case 'archive':
                    $archive = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
                    AC_SetLoggingStatus($archive, $old, true);
                    break;
                case 'reference':
                    (new ReflectionMethod($owner, 'RegisterReference'))->invoke($owner, $old);
                    break;
                case 'owner':
                    IPS_SetParent($old, 0);
                    break;
                case 'expose':
                    $this->write($owner, 'Exposes', [$feature, ['property' => 'mode__flag', 'type' => 'binary']]);
                    break;
                case 'custom':
                    IPS_SetVariableCustomAction($old, IPS_CreateScript(0));
                    break;
                case 'child':
                    IPS_SetParent(IPS_CreateVariable(0), $old);
                    break;
                case 'successor':
                    IPS_SetIdent($new, 'different');
                    break;
                case 'empty':
                    $owner->lastPayload = [];
                    break;
                case 'newScan':
                    $owner->RequestAction('ScanLocalStaleVariables', true);
                    break;
            }
            if ($change !== 'newScan') {
                $result = Cleanup::DeleteSelected($saved, [$old], ['protectArchivedVariables' => false, 'protectReferencedVariables' => false]);
                $this->assertSame([], $result['deleted'], $change);
            }
            $this->assertFalse($this->action($owner, 'ConfirmDeleteLocalStaleVariable'), $change);
            $this->assertTrue(IPS_VariableExists($old), $change);
        }
    }

    public function testHistorySurvivesCatalogRebuildAndAppearsInTheReviewForm(): void
    {
        foreach ([self::DEVICE, self::GROUP] as $module) {
            [$id, $owner, $old] = $this->fixture($module);
            $field = ['property' => 'mode__flag', 'type' => 'binary', 'access' => 1, 'value_on' => true, 'value_off' => false];
            $this->send($owner, ['exposes' => [$field], 'mode' => ['flag' => false]]);
            $prior = $owner->GetVariableMaintenanceInputs()['VariableHistory'];
            $owner->lastPayload = $owner->latestPayload = ['linkquality' => 0];
            $this->write($owner, 'Exposes', []);
            (new ReflectionMethod($owner, 'RebuildVariableCatalogFromCurrentData'))->invoke($owner);
            $this->assertSame($prior, $owner->GetVariableMaintenanceInputs()['VariableHistory']);
            $row = $this->row($id, $old);
            $this->assertGreaterThan(0, $row['lastExposeSeen']);
            $this->assertSame('expose', $row['source']);
            $values = (new ReflectionMethod($owner, 'BuildLocalStaleVariableCandidateFormValues'))->invoke($owner, [$row], false);
            $this->assertSame('Expose', $values[0]['source']);
            $this->assertSame('0', $values[0]['age']);
            $this->assertNotSame('-', $values[0]['last_expose']);
            $this->assertNotSame('-', $values[0]['last_seen']);
            $this->assertSame('', $values[0]['action']);
            $this->assertSame('Innerhalb der letzten 30 Tage empfangen', $values[0]['reason']);
            $this->assertStringContainsString('VariableReplacementPanel', $owner->GetConfigurationForm());
        }
    }

    public function testReviewFilterOnlyChangesTheDisplayedDeviceAndGroupRows(): void
    {
        foreach ([self::DEVICE, self::GROUP] as $module) {
            [$id, $owner, $old] = $this->fixture($module);
            $this->send($owner, ['mode' => ['flag' => false]]);
            $this->assertTrue($this->action($owner, 'ScanLocalStaleVariables'));
            $read = new ReflectionMethod($owner, 'ReadAttributeArray');
            $scan = $read->invoke($owner, 'LocalStaleVariableScan');
            $this->assertSame('Reported in MQTT state', array_column($scan['reviewCandidates'], null, 'variableID')[$old]['historyStatus']);
            $panel = new ReflectionMethod($owner, 'BuildLocalVariableMaintenancePanel');
            foreach ([false, true, false] as $step => $show) {
                if ($step > 0) {
                    $owner->RequestAction('ShowReportedReviews', $show);
                }
                $items = array_column($panel->invoke($owner, $scan)['items'], null, 'name');
                $this->assertSame($show, $items['ShowReportedReviews']['value']);
                $list = $items['LocalStaleVariableReviewCandidates'];
                $rows = array_column($list['values'], null, 'variable_id');
                $this->assertSame($show, isset($rows[$old]));
                if ($show) {
                    $this->assertSame('', $rows[$old]['action']);
                }
                $this->assertSame([], $items['LocalStaleVariableClearCandidates']['values']);
                $this->assertSame($scan, $read->invoke($owner, 'LocalStaleVariableScan'));
                $this->assertTrue(IPS_VariableExists($old));
            }
        }
    }

    public function testSparseReportsAndRestartsPreserveIndividualEvidence(): void
    {
        foreach ([self::DEVICE, self::GROUP] as $module) {
            [$id, $owner, $old] = $this->fixture($module);
            $this->send($owner, ['linkquality' => 0]);
            $this->assertTrue($this->row($id, $old)['protected']);
            $this->send($owner, ['mode' => ['flag' => false]], true);
            $this->assertSame(0, $this->row($id, $old)['lastSeen']);
            $this->send($owner, ['mode' => ['flag' => false]]);
            $entry = $this->row($id, $old);
            $this->assertGreaterThan(0, $entry['firstSeen']);
            $this->assertSame($entry['firstSeen'], $entry['lastSeen']);
            $owner->lastPayload = $owner->latestPayload = [];
            IPS_ApplyChanges($id);
            $owner->BUFFER_MQTT_SUSPENDED = false;
            $this->send($owner, ['mode' => ['other' => 1]]);
            $row = $this->row($id, $old);
            $this->assertSame($entry['firstSeen'], $row['firstSeen']);
            $this->assertTrue($row['protected']);
            $this->assertSame('mqtt', $row['source']);
            $this->assertSame([], Cleanup::DeleteSelected(['clearCandidates' => [$row]], [$old])['deleted']);
            $this->assertTrue(IPS_VariableExists($old));
        }
    }

    private function fixture(string $module): array
    {
        $id = IPS_CreateInstance($module);
        IPS_SetProperty($id, 'MQTTBaseTopic', 'lab');
        IPS_SetProperty($id, 'MQTTTopic', 'unit');
        IPS_ConnectInstance($id, IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}'));
        $owner = IPS\InstanceManager::getInstanceInterface($id);
        $old = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetParent($old, $id);
        IPS_SetIdent($old, 'mode__flag');
        IPS_ApplyChanges($id);
        $owner->BUFFER_MQTT_SUSPENDED = false;
        return [$id, $owner, $old];
    }

    private function send(object $owner, array $payload, bool $retain = false): void
    {
        $owner->ReceiveData(json_encode(['Topic' => 'lab/unit', 'Payload' => bin2hex(json_encode($payload)), 'Retain' => $retain]));
    }

    private function row(int $id, int $old): array
    {
        $scan = Cleanup::ScanInstance($id);
        $this->assertSame([], $scan['errors']);
        $this->assertNotContains($old, array_column($scan['clearCandidates'], 'variableID'));
        return array_column($scan['reviewCandidates'], null, 'variableID')[$old];
    }

    private function write(object $owner, string $key, array $value): void
    {
        (new ReflectionMethod($owner, 'WriteAttributeArray'))->invoke($owner, $key, $value);
    }

    private function age(object $owner, int $days): void
    {
        $history = $owner->GetVariableMaintenanceInputs()['VariableHistory'];
        $history['started'] = time() - 150 * 86400;
        $history['fields']['mode__flag']['lastSeen'] = time() - $days * 86400;
        $this->write($owner, 'VariableReportHistory', $history);
    }

    private function action(object $owner, string $action, mixed $value = true): bool
    {
        return (new ReflectionMethod($owner, 'HandleLocalVariableMaintenanceAction'))->invoke($owner, $action, $value);
    }
}

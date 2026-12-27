<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../Device/module.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper;

/** Auch wiederholte Schreibzugriffe mit gleichem Wert in derselben Sekunde erfassen. */
class DynamicListRecordingDevice extends Zigbee2MQTTDevice
{
    public array $writes = [];
    public bool $failReport = false;
    public ?string $failWrite = null;
    public ?Closure $beforeWrite = null;
    public int $markerFailures = 0;
    public int $timerFailures = 0;
    public ?Closure $afterWrite = null;
    public array $sent = [];
    public bool $legacyExport = false;

    public function GetVariableMaintenanceData(): array
    {
        return $this->legacyExport ? [] : parent::GetVariableMaintenanceData();
    }

    public function UIExportDebugData(): string
    {
        if (!$this->legacyExport) {
            return parent::UIExportDebugData();
        }
        $data = parent::GetVariableMaintenanceData();
        unset($data['DynamicLists']);
        $data['Model'] = $this->ReadAttributeString('Model');
        return 'data:application/json;base64,' . base64_encode(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function listState(string $path): ?array
    {
        return $this->GetDynamicListState($path);
    }

    protected function getTime(): int
    {
        return 1760000000;
    }

    protected function SetBuffer(string $Name, string $Data): bool
    {
        if ($Name === 'DynamicListStatusRetry' && $Data !== '' && $this->markerFailures > 0) {
            $this->markerFailures--;
            return false;
        }
        if ($Name === 'DynamicListReport' && $Data !== '' && $this->failReport) {
            throw new RuntimeException('Simulated buffer failure');
        }
        return parent::SetBuffer($Name, $Data);
    }

    protected function SetTimerInterval(string $Ident, int $Milliseconds): bool
    {
        if ($Ident === 'DynamicListStatusRetry' && $Milliseconds > 0 && $this->timerFailures > 0) {
            $this->timerFailures--;
            return false;
        }
        return parent::SetTimerInterval($Ident, $Milliseconds);
    }

    protected function SetValue(string $ident, mixed $value): bool
    {
        if ($this->beforeWrite !== null) {
            ($this->beforeWrite)($ident);
        }
        $this->writes[] = $ident;
        if ($this->failWrite === $ident) {
            return false;
        }
        $result = parent::SetValue($ident, $value);
        if ($result && $this->afterWrite !== null) {
            ($this->afterWrite)($ident);
        }
        return $result;
    }

    protected function WriteListSnapshot(string $path, int $id, string $json): bool
    {
        $this->writes[] = $path;
        return $this->failWrite !== $path && parent::WriteListSnapshot($path, $id, $json);
    }

    protected function SendDataToParent(string $Data): string
    {
        $this->sent[] = $Data;
        return '';
    }

    protected function SetValueDirect(string $ident, mixed $value): void
    {
        $this->writes[] = $ident;
        parent::SetValueDirect($ident, $value);
    }
}

class DynamicListTest extends TestCase
{
    private const DEVICE_MODULE = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const FAULTS = [
        'name'      => 'faults',
        'property'  => 'faults',
        'label'     => 'Fault list',
        'type'      => 'list',
        'access'    => 1,
        'category'  => 'diagnostic',
        'item_type' => ['name' => 'fault', 'type' => 'enum', 'access' => 1, 'values' => ['surge', 'overload', 'over_voltage', 'magnetism']]
    ];
    private const TARGET_A = ['id' => 1, 'x' => 12, 'y' => 20, 'z' => 30, 'dop' => -2];
    private const TARGET_B = ['id' => 2, 'x' => 45, 'y' => 60, 'z' => 70, 'dop' => 0];

    private int $id;
    private DynamicListRecordingDevice $device;

    protected function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        $this->id = IPS\ObjectManager::registerObject(1);
        IPS\InstanceManager::createInstance($this->id, array_replace(
            IPS\ModuleLoader::getModule(self::DEVICE_MODULE),
            ['Class' => DynamicListRecordingDevice::class]
        ));
        $this->device = IPS\InstanceManager::getInstanceInterface($this->id);
        IPS_SetProperty($this->id, 'MQTTBaseTopic', 'test');
        IPS_SetProperty($this->id, 'MQTTTopic', 'device');
        IPS_ApplyChanges($this->id);
        $this->device->BUFFER_MQTT_SUSPENDED = false;
    }

    public function testListSnapshotUsesOnlyCompleteLiveReportsAndKeepsTheOriginalStructure(): void
    {
        $this->configureComposite('Neutral', 'plan', ['hour', 'minute'], 3);
        $this->selectStatus('plan');
        $root = $this->variable('plan');
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($root, $script);
        $this->device->sent = [];
        $entries = [['hour' => 8, 'minute' => 30, 'extra' => (object) []], ['hour' => 18, 'minute' => 15]];
        $this->report(['plan' => $entries]);
        $this->assertSame('[{"hour":8,"minute":30,"extra":{}},{"hour":18,"minute":15}]', GetValue($root));
        foreach ([[], ['plan' => null], ['plan' => (object) []], ['plan' => [['hour' => 9]]],
            ['plan' => [['minute' => 0, 'hour' => 'bad']]]] as $payload) {
            $this->report($payload);
            $this->assertNotContains('plan', $this->device->writes);
        }
        $this->report(['plan' => []], true);
        $this->assertSame(json_encode($entries), GetValue($root));
        $this->assertSame('unknown', GetValue($this->variable('plan_report_status')));
        foreach ([array_reverse($entries), [$entries[1]], [], []] as $list) {
            $this->report(['plan' => $list]);
            $this->assertSame(json_encode($list), GetValue($root));
            $this->assertSame(1, count(array_keys($this->device->writes, 'plan', true)));
        }
        $this->assertSame($root, $this->variable('plan'));
        $this->assertSame($script, IPS_GetVariable($root)['VariableCustomAction']);
        $this->assertSame([], $this->device->sent);
    }

    public function testFailedListSnapshotCannotConfirmAReportOrBlockOtherLists(): void
    {
        $this->configure('Neutral', self::FAULTS, ['property' => 'alarms', 'name' => 'alarms'] + self::FAULTS);
        $this->selectStatus('faults');
        $this->selectStatus('alarms');
        $this->report(['faults' => ['overload']]);
        foreach (['faults__0', 'faults'] as $failure) {
            $this->device->failWrite = $failure;
            $this->report(['faults' => ['surge', 'overload'], 'alarms' => []]);
            $this->assertSame('["overload"]', GetValue($this->variable('faults')));
            $this->assertSame(1, GetValue($this->variable('faults_count')));
            $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
            $this->assertSame('[]', GetValue($this->variable('alarms')));
            $this->assertSame('reported', GetValue($this->variable('alarms_report_status')));
        }
        $this->device->failWrite = null;
        $this->device->failReport = true;
        $this->report(['faults' => []]);
        $this->assertSame('["overload"]', GetValue($this->variable('faults')));
        $this->assertNotContains('faults', $this->device->writes);
    }

    public function testTopicChangeDuringPositionWriteDoesNotPublishOldList(): void
    {
        $this->configure('Neutral', self::FAULTS);
        $this->selectStatus('faults');
        $this->report(['faults' => []]);
        $this->device->afterWrite = function (string $ident): void
        {
            if ($ident === 'faults__0') {
                IPS_SetProperty($this->id, 'MQTTTopic', 'other');
                IPS_ApplyChanges($this->id);
            }
        };
        $this->report(['faults' => ['overload']]);
        $this->assertSame('[]', GetValue($this->variable('faults')));
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
    }

    public function testListSnapshotIsOptionalAndNeverConvertsALegacyVariable(): void
    {
        $this->configure('Neutral', self::FAULTS);
        $this->selectStatus('faults');
        IPS_DeleteVariable($this->variable('faults'));
        $this->report(['faults' => ['overload']]);
        $this->assertFalse(@IPS_GetObjectIDByIdent('faults', $this->id));
        $this->assertSame('reported', GetValue($this->variable('faults_report_status')));
        $legacy = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        IPS_SetParent($legacy, $this->id);
        IPS_SetIdent($legacy, 'faults');
        SetValue($legacy, 42);
        $this->report(['faults' => []]);
        $this->assertSame(42, GetValue($legacy));
        $this->assertSame('reported', GetValue($this->variable('faults_report_status')));
    }

    public function testOptionalListStatusIsReadOnlyAndCompletesAfterLegacyValuesAndCount(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->device->sent = [];
        $rows = $this->selection();
        $this->assertSame('Fehlerliste – Meldungsstatus', $rows['faults_report_status']['label']);
        $this->assertSame('Fehlerliste – Anzahl', $rows['faults_count']['label']);
        $this->assertArrayNotHasKey('faults_overload', $rows);
        $this->assertArrayNotHasKey('faults_active', $rows);
        $this->assertFalse(@IPS_GetObjectIDByIdent('faults_report_status', $this->id));
        $this->selectStatus('faults');
        $status = $this->variable('faults_report_status');
        $count = $this->variable('faults_count');
        $this->assertSame('unknown', GetValue($status));
        $this->assertSame(VARIABLETYPE_STRING, IPS_GetVariable($status)['VariableType']);
        $this->assertSame(VARIABLETYPE_INTEGER, IPS_GetVariable($count)['VariableType']);
        $this->assertSame(0, IPS_GetVariable($status)['VariableAction']);
        $this->assertSame(0, IPS_GetVariable($count)['VariableAction']);
        $this->assertSame(['unknown', 'reported', 'incomplete', 'invalid'], array_column(
            json_decode(IPS_GetVariable($status)['VariablePresentation']['OPTIONS'], true),
            'Value'
        ));
        $this->device->RequestAction('faults_count', 7);
        $this->device->RequestAction('faults_report_status', 'reported');
        $this->report(['faults_count' => 7, 'faults_report_status' => 'reported']);
        $this->assertSame([], $this->device->writes);
        $this->assertSame('unknown', GetValue($status));
        $this->assertSame([], $this->device->sent);
        $completed = [];
        $this->device->afterWrite = function (string $ident) use (&$completed, $status, $count): void
        {
            if ($ident === 'faults_report_status') {
                $completed[] = [GetValue($status), GetValue($count), GetValue($this->variable('faults__0'))];
            }
        };
        $this->report(['faults' => ['surge', 'overload']]);
        $this->assertSame(['faults__0', 'faults__1', 'faults', 'faults_count', 'faults_report_status'], $this->device->writes);
        $this->report(['faults' => ['surge', 'overload']]);
        $this->assertSame(['faults__0', 'faults__1', 'faults', 'faults_report_status'], $this->device->writes);
        $this->report(['faults' => ['overload', 'surge']]);
        $this->assertSame(['faults__0', 'faults__1', 'faults', 'faults_report_status'], $this->device->writes);
        $this->report(['linkquality' => 82]);
        $this->assertNotContains('faults_report_status', $this->device->writes);
        $this->report(['faults' => []]);
        $this->assertSame(['faults', 'faults_count', 'faults_report_status'], $this->device->writes);
        $this->assertSame([
            ['reported', 2, 'surge'], ['reported', 2, 'surge'], ['reported', 2, 'overload'], ['reported', 0, 'overload']
        ], $completed);
        $this->assertFalse($this->device->listState('faults')['valid']);
        $this->assertSame([], $this->device->sent);
        $this->assertSame(['faults__0', 'faults__1'], $this->missingFields());
    }

    public function testStatusSelectionUsesOnlyObservedReportsAndInvalidatesAfterBufferLoss(): void
    {
        $this->configure('SPM01', self::FAULTS);
        $this->report(['faults' => ['overload']]);
        $this->selectStatus('faults');
        $status = $this->variable('faults_report_status');
        $count = $this->variable('faults_count');
        $this->assertSame('reported', GetValue($status));
        $this->assertSame(1, GetValue($count));
        $this->report(['faults' => []], true);
        $this->assertSame('unknown', GetValue($status));
        $this->assertSame(1, GetValue($count));
        $this->report(['faults' => null]);
        $this->assertSame('invalid', GetValue($status));
        $this->assertSame(1, GetValue($count));
        $this->report(['faults' => ['surge']]);
        $this->device->writes = [];
        IPS_ApplyChanges($this->id);
        $this->assertSame([], $this->device->writes);
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'DynamicListReport', '');
        IPS_ApplyChanges($this->id);
        IPS_ApplyChanges($this->id);
        $this->assertSame(['faults_report_status'], $this->device->writes);
        $this->assertSame('unknown', GetValue($status));
        $this->assertSame(1, GetValue($count));
        $this->report(['faults' => []]);
        IPS_SetProperty($this->id, 'MQTTTopic', 'other');
        IPS_ApplyChanges($this->id);
        $this->assertSame('unknown', GetValue($status));
        $this->assertSame(0, GetValue($count));
    }

    public function testOptionalAlarmStatusDoesNotTreatCachedDetailsAsAnAllClear(): void
    {
        $this->configureAlarms();
        $this->selectStatus('alarms');
        $status = $this->variable('alarms_report_status');
        $count = $this->variable('alarms_count');
        $this->report(['alarms' => ['overvoltage'], 'alarm_active' => true]);
        $this->assertSame(['alarms__0', 'alarm_active', 'alarms', 'alarms_count', 'alarms_report_status'], $this->device->writes);
        $this->assertSame('reported', GetValue($status));
        $this->report(['alarm_active' => false]);
        $this->assertSame(['alarm_active'], $this->device->writes);
        $this->assertSame('reported', GetValue($status));
        $this->assertSame(1, GetValue($count));
        $this->report(['alarms' => [], 'alarm_active' => true]);
        $this->assertSame('reported', GetValue($status));
        $this->assertSame(0, GetValue($count));
        $this->report(['alarms' => [], 'alarm_active' => false]);
        $this->assertSame('reported', GetValue($status));
        $this->assertSame(0, GetValue($count));
        $this->assertSame('overvoltage', GetValue($this->variable('alarms__0')));
    }

    public function testOptionalCompoundListStatusTracksMissingFieldsAndReportedPositions(): void
    {
        $this->configureComposite('VZM32-SN', 'mmwave_targets', ['id', 'x', 'y', 'z', 'dop']);
        $this->selectStatus('mmwave_targets');
        $this->report(['mmwave_targets' => [self::TARGET_A, self::TARGET_B]]);
        $this->assertSame(2, GetValue($this->variable('mmwave_targets_count')));
        $this->report(['mmwave_targets' => [array_diff_key(self::TARGET_B, ['dop' => true])]]);
        $this->assertSame('incomplete', GetValue($this->variable('mmwave_targets_report_status')));
        $this->assertSame(1, GetValue($this->variable('mmwave_targets_count')));
        $this->assertSame(-2.0, GetValue($this->variable('mmwave_targets__0__dop')));
        $this->assertSame(['mmwave_targets_count', 'mmwave_targets_report_status'], array_slice($this->device->writes, -2));
        $this->configureComposite('ZNCWWSQ01LM', 'schedule', ['days', 'hour', 'minute', 'size'], 3);
        $this->assertSame('unknown', GetValue($this->variable('mmwave_targets_report_status')));
        $this->assertArrayNotHasKey('mmwave_targets_count', $this->selection());
        $this->selectStatus('schedule');
        $this->report(['schedule' => [['days' => 'mon', 'hour' => 12, 'minute' => 5, 'size' => null]]]);
        $this->assertSame('incomplete', GetValue($this->variable('schedule_report_status')));
        $this->report(['schedule' => []]);
        $this->assertSame('reported', GetValue($this->variable('schedule_report_status')));
        $this->assertSame(0, GetValue($this->variable('schedule_count')));
    }

    public function testOptionalGradientAndWeatherStatusesDistinguishReportedAndInvalidLists(): void
    {
        $this->configure('Neutral', [
            'name'       => 'gradient', 'property' => 'gradient', 'type' => 'list', 'access' => 7,
            'length_min' => 2, 'length_max' => 3,
            'item_type'  => ['type' => 'text', 'name' => 'hex', 'access' => 7]
        ]);
        $this->selectStatus('gradient');
        $this->report(['gradient' => ['#012345', '#012345']]);
        $this->assertSame('reported', GetValue($this->variable('gradient_report_status')));
        $this->assertSame(2, GetValue($this->variable('gradient_count')));
        $this->report(['gradient' => ['#012345']]);
        $this->assertSame('invalid', GetValue($this->variable('gradient_report_status')));
        $this->assertSame(2, GetValue($this->variable('gradient_count')));
        $this->configure('HALO+', [
            'name'      => 'weather_alerts_interest', 'property' => 'weather_alerts_interest', 'type' => 'list', 'access' => 3,
            'item_type' => ['type' => 'enum', 'name' => 'alert', 'access' => 3, 'values' => ['TOR']]
        ]);
        $this->selectStatus('weather_alerts_interest');
        $this->report(['weather_alerts_interest' => ['TOR']]);
        $this->assertSame('reported', GetValue($this->variable('weather_alerts_interest_report_status')));
        $this->assertSame(1, GetValue($this->variable('weather_alerts_interest_count')));
        $this->report(['current_weather_alert' => 'TOR']);
        $this->assertNotContains('weather_alerts_interest_report_status', $this->device->writes);
    }

    public function testOptionalStatusRespectsSelectionAndNeverClaimsForeignVariables(): void
    {
        $this->configure('UnrelatedModel', self::FAULTS);
        $this->assertArrayHasKey('faults_count', $this->selection());
        $this->assertArrayHasKey('faults_report_status', $this->selection());
        $this->configure('TS0601_din_1', self::FAULTS, ['type' => 'numeric', 'property' => 'faults_count', 'name' => 'faults_count', 'access' => 1]);
        $this->report(['faults_count' => 12]);
        $this->assertSame(12, GetValue($this->variable('faults_count')));
        $ident = 'faults_report_status';
        $write = new ReflectionMethod($this->device, 'WriteAttributeArray');
        $write->invoke($this->device, 'FilteredAttributes', [$ident]);
        $this->assertSame('', $this->selection()[$ident]['action']);
        $this->device->RequestAction('ToggleVariableCreation', $ident);
        $this->assertFalse(@IPS_GetObjectIDByIdent($ident, $this->id));
        $write->invoke($this->device, 'FilteredAttributes', []);
        $this->device->RequestAction('ToggleVariableCreation', $ident);
        $id = $this->variable($ident);
        $this->report(['faults' => []]);
        $this->assertSame('reported', GetValue($id));
        $this->assertSame(12, GetValue($this->variable('faults_count')));
        $this->device->RequestAction('ToggleVariableCreation', $ident);
        IPS_DeleteVariable($id);
        $this->device->RequestAction('RefreshVariableSelection', true);
        $this->report(['faults' => []]);
        $this->assertFalse(@IPS_GetObjectIDByIdent($ident, $this->id));
        $foreign = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($foreign, $this->id);
        IPS_SetIdent($foreign, $ident);
        SetValue($foreign, 'custom');
        $this->report(['faults' => ['surge']]);
        $this->assertSame('custom', GetValue($foreign));
        $this->assertArrayNotHasKey($ident, $this->selection());
        $row = array_column($this->scanBoth()['reviewCandidates'], null, 'variableID')[$foreign];
        $this->assertArrayNotHasKey('listStatus', $row);
        $this->assertTrue($row['protected']);
    }

    public function testOptionalStatusRetriesOnlyCurrentValuesWithoutReplayingLegacyWrites(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->selectStatus('faults');
        $this->report(['faults' => ['overload']]);
        $status = $this->variable('faults_report_status');
        $count = $this->variable('faults_count');
        $this->device->failWrite = 'faults_count';
        $this->report(['faults' => []]);
        $this->assertSame('unknown', GetValue($status));
        $this->assertSame(1, GetValue($count));
        $this->device->writes = [];
        $this->device->failWrite = null;
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->assertSame(['faults_count', 'faults_report_status'], $this->device->writes);
        $this->assertSame('reported', GetValue($status));
        $this->assertSame(0, GetValue($count));
        $this->device->failWrite = 'faults_report_status';
        $this->report(['faults' => null]);
        $this->device->failWrite = null;
        $this->report(['faults' => ['surge']]);
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->assertSame(['faults__0', 'faults', 'faults_count', 'faults_report_status'], $this->device->writes);
        $this->assertSame('reported', GetValue($status));
        $this->device->failReport = true;
        $this->report(['faults' => []]);
        $this->assertSame('unknown', GetValue($status));
        $this->assertSame(1, GetValue($count));
    }

    public function testOptionalStatusNeverCompletesWithAnUnwrittenSlot(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->selectStatus('faults');
        $this->report(['faults' => ['overload']]);
        $this->device->failWrite = 'faults__0';
        $this->report(['faults' => ['surge', 'overload']]);
        $this->assertSame('overload', GetValue($this->variable('faults__0')));
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
        $this->assertSame(1, GetValue($this->variable('faults_count')));
        $this->device->failWrite = null;
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
        $this->report(['faults' => ['surge', 'overload']]);
        $this->assertSame('reported', GetValue($this->variable('faults_report_status')));
    }

    public function testSelectingOnlyStatusDoesNotCreateACountOrTrustOldPayloadAfterRestart(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->report(['faults' => ['surge']]);
        $this->selection();
        $this->device->RequestAction('ToggleVariableCreation', 'faults_report_status');
        $id = $this->variable('faults_report_status');
        $this->assertSame('reported', GetValue($id));
        $this->report(['faults' => []]);
        $this->assertSame(['faults', 'faults_report_status'], $this->device->writes);
        $this->assertFalse(@IPS_GetObjectIDByIdent('faults_count', $this->id));
        $this->device->lastPayload = ['faults' => ['overload']];
        IPS_ApplyChanges($this->id);
        $this->assertSame('unknown', GetValue($id));
        $this->report(['faults' => ['surge']]);
        $this->assertSame('reported', GetValue($id));
        $this->device->writes = [];
        $this->device->RequestAction('ToggleVariableCreation', 'faults_count');
        $this->assertSame(['faults_count'], $this->device->writes);
        $this->assertSame(1, GetValue($this->variable('faults_count')));
    }

    public function testSelectingOnlyCountDoesNotCreateAStatusOrResetTheCountOnInvalidData(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->selection();
        $this->device->RequestAction('ToggleVariableCreation', 'faults_count');
        $this->report(['faults' => ['surge', 'overload']]);
        $this->assertSame(['faults__0', 'faults__1', 'faults', 'faults_count'], $this->device->writes);
        $this->report(['faults' => ['overload', 'surge']]);
        $this->assertSame(['faults__0', 'faults__1', 'faults'], $this->device->writes);
        $this->report(['faults' => null]);
        $this->assertSame([], $this->device->writes);
        $this->assertSame(2, GetValue($this->variable('faults_count')));
        $this->assertFalse(@IPS_GetObjectIDByIdent('faults_report_status', $this->id));
    }

    public function testListStatusRecoversLocallyWhenThePublicationLockIsBusy(): void
    {
        $this->configure('TS0601_din_4', self::FAULTS);
        $this->selectStatus('faults');
        $this->report(['faults' => ['surge']]);
        $status = $this->variable('faults_report_status');
        $timer = new ReflectionMethod($this->device, 'GetTimerInterval');
        $this->device->sent = [];
        $lock = 'Z2M_ListStatus_' . $this->id;
        $this->assertTrue(IPS_SemaphoreEnter($lock, 0));
        try {
            $this->report(['faults' => []]);
            $this->assertSame('unknown', GetValue($status));
            $this->assertGreaterThan(0, $timer->invoke($this->device, 'DynamicListStatusRetry'));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->assertSame(0, $timer->invoke($this->device, 'DynamicListStatusRetry'));
        $this->assertSame(['faults', 'faults_report_status', 'faults_count', 'faults_report_status'], $this->device->writes);
        $this->assertSame('reported', GetValue($status));
        $this->assertSame(0, GetValue($this->variable('faults_count')));
        $this->assertSame([], $this->device->sent);
    }

    public function testTopicChangeDuringCountWriteCannotCompleteTheOldReport(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->selectStatus('faults');
        $this->report(['faults' => []]);
        $this->device->afterWrite = function (string $ident): void
        {
            if ($ident === 'faults_count') {
                IPS_SetProperty($this->id, 'MQTTTopic', 'other');
                IPS_ApplyChanges($this->id);
            }
        };
        $this->report(['faults' => ['surge']]);
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->assertSame(['faults__0', 'faults', 'faults_count', 'faults_report_status'], $this->device->writes);
    }

    public function testOverlappingReportsCompleteInOrderIncludingIdenticalUpdates(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->selectStatus('faults');
        $a = ['surge', 'overload'];
        $b = array_reverse($a);
        $events = [];
        $this->device->afterWrite = function (string $ident) use (&$events): void
        {
            if ($ident === 'faults__0' && Fiber::getCurrent() !== null && $events === []) {
                Fiber::suspend();
            }
            if ($ident === 'faults_report_status') {
                $events[] = [GetValue($this->variable('faults__0')), GetValue($this->variable('faults__1')),
                    GetValue($this->variable('faults_count')), GetValue($this->variable($ident)), GetValue($this->variable('faults'))];
            }
        };
        $first = new Fiber(fn () => $this->report(['faults' => $a]));
        $first->start();
        $this->assertTrue($first->isSuspended());
        $this->report(['faults' => $b]);
        $this->report(['faults' => $b]);
        $first->resume();
        $this->assertTrue($first->isTerminated());
        $this->assertSame([$a, $b, $b], array_map(static fn ($row) => array_slice($row, 0, 2), $events));
        $this->assertSame([2, 2, 2], array_column($events, 2));
        $this->assertSame([json_encode($a), json_encode($b), json_encode($b)], array_column($events, 4));
        $this->assertSame(['reported', 'reported', 'reported'], array_column($events, 3));
        $this->assertSame($b, $this->inputs()['LastPayload']['faults']);
        $this->assertSame($b[1], GetValue($this->variable('faults__1')));
    }

    public function testOverlappingReportsPreserveLegacyUpdatesWithoutOptionalStatus(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $writes = [];
        $this->device->afterWrite = function (string $ident) use (&$writes): void
        {
            $writes[] = [$ident, GetValue($this->variable($ident))];
            if (count($writes) === 1) {
                $this->report(['faults' => ['overload', 'surge']]);
            }
        };
        $this->report(['faults' => ['surge', 'overload']]);
        $this->assertSame([
            ['faults__0', 'surge'], ['faults__1', 'overload'],
            ['faults__0', 'overload'], ['faults__1', 'surge']
        ], $writes);
    }

    public function testPayloadLockTimeoutRevokesStatusWithoutMixingPositions(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS, [
            'name' => 'power', 'property' => 'power', 'type' => 'numeric', 'access' => 1, 'unit' => 'W'
        ]);
        $this->selectStatus('faults');
        $this->report(['faults' => ['surge']]);
        $lock = 'Z2M_ListPayload_' . $this->id;
        $this->assertTrue(IPS_SemaphoreEnter($lock, 0));
        try {
            $this->report(['faults' => ['overload'], 'power' => 42]);
            $this->assertSame(['faults_report_status', 'power'], $this->device->writes);
            $this->assertEquals(42, GetValue($this->variable('power')));
            $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
            $this->assertSame('surge', GetValue($this->variable('faults__0')));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
        $this->report(['faults' => ['overload']]);
        $this->assertSame('reported', GetValue($this->variable('faults_report_status')));
        $this->assertSame('overload', GetValue($this->variable('faults__0')));
    }

    public function testQueuedReportSurvivesEarlierWriteExceptionAndLockIsReleased(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->selectStatus('faults');
        $this->device->beforeWrite = function (string $ident): void
        {
            if ($ident === 'faults__0') {
                $this->device->beforeWrite = null;
                $this->report(['faults' => ['overload']]);
                throw new RuntimeException('Slot failure');
            }
        };
        try {
            $this->report(['faults' => ['surge']]);
            $this->fail('The original write exception must remain visible');
        } catch (RuntimeException $error) {
            $this->assertSame('Slot failure', $error->getMessage());
        }
        $this->assertSame('overload', GetValue($this->variable('faults__0')));
        $this->assertSame('reported', GetValue($this->variable('faults_report_status')));
        $this->report(['faults' => []]);
        $this->assertSame(0, GetValue($this->variable('faults_count')));
    }

    public function testQueuedReportFromPreviousTopicIsDiscarded(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->selectStatus('faults');
        $this->device->afterWrite = function (string $ident): void
        {
            if ($ident === 'faults__0') {
                $this->device->afterWrite = null;
                $this->report(['faults' => ['overload']]);
                IPS_SetProperty($this->id, 'MQTTTopic', 'other');
                IPS_ApplyChanges($this->id);
            }
        };
        $this->report(['faults' => ['surge']]);
        $this->assertSame('surge', GetValue($this->variable('faults__0')));
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
    }

    public function testTopicChangeInsideStatusWriteCannotPublishOldCompletion(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->selectStatus('faults');
        $this->report(['faults' => []]);
        $events = [];
        $this->device->beforeWrite = function (string $ident): void
        {
            if ($ident === 'faults_report_status') {
                $this->device->beforeWrite = null;
                IPS_SetProperty($this->id, 'MQTTTopic', 'other');
                IPS_ApplyChanges($this->id);
            }
        };
        $this->device->afterWrite = function (string $ident) use (&$events): void
        {
            if ($ident === 'faults_report_status') {
                $events[] = GetValue($this->variable($ident));
            }
        };
        $this->report(['faults' => ['surge']]);
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->assertSame(['unknown'], $events);
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
        $this->assertSame('unknown', $this->device->listState('faults')['status']);
    }

    public static function retrySetupFailures(): iterable
    {
        yield 'marker' => ['markerFailures'];
        yield 'timer' => ['timerFailures'];
    }

    #[DataProvider('retrySetupFailures')]
    public function testRestartRecoversFromRetrySetupFailure(string $failure): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->selectStatus('faults');
        $this->report(['faults' => ['surge']]);
        $this->device->$failure = 1;
        $this->device->failWrite = 'faults_report_status';
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'DynamicListReport', '');
        IPS_ApplyChanges($this->id);
        $timer = new ReflectionMethod($this->device, 'GetTimerInterval');
        $this->assertSame(2000, $timer->invoke($this->device, 'DynamicListStatusRetry'));
        $this->device->failWrite = null;
        $this->device->writes = [];
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->assertSame(['faults_report_status'], $this->device->writes);
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
        $this->assertSame(0, $timer->invoke($this->device, 'DynamicListStatusRetry'));
    }

    #[DataProvider('retrySetupFailures')]
    public function testPersistentRetrySetupFailureRecoversWithoutReplayingPositions(string $failure): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->selectStatus('faults');
        $this->report(['faults' => []]);
        $this->device->$failure = 100;
        $this->device->failWrite = 'faults_count';
        $this->report(['faults' => ['surge']]);
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
        $this->device->failWrite = null;
        $this->device->writes = [];
        if ($failure === 'markerFailures') {
            $this->device->RequestAction('RetryDynamicListStatus', true);
        } else {
            IPS_ApplyChanges($this->id);
        }
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->assertSame(['faults_count', 'faults_report_status'], $this->device->writes);
        $this->assertSame('reported', GetValue($this->variable('faults_report_status')));
        $this->assertSame(1, GetValue($this->variable('faults_count')));
    }

    public function testAlarmWriteFailureDoesNotInvalidateAnIndependentList(): void
    {
        $this->configureAlarms();
        $this->selectStatus('alarms');
        $this->report(['alarms' => ['overvoltage'], 'alarm_active' => true]);
        $this->device->failWrite = 'alarm_active';
        $this->report(['alarms' => [], 'alarm_active' => false]);
        $this->device->failWrite = null;
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->assertSame('reported', GetValue($this->variable('alarms_report_status')));
        $this->assertTrue(GetValue($this->variable('alarm_active')));
        $this->assertSame(0, GetValue($this->variable('alarms_count')));
        $this->assertSame(['alarm_active', 'alarms', 'alarms_count', 'alarms_report_status'], $this->device->writes);
        $this->report(['alarm_active' => false, 'alarms' => []]);
        $this->assertSame(['alarm_active', 'alarms', 'alarms_report_status'], $this->device->writes);
        $this->assertSame('reported', GetValue($this->variable('alarms_report_status')));
        $this->assertSame(0, GetValue($this->variable('alarms_count')));
    }

    public function testPendingRetryCannotCompleteDuringTheNextReport(): void
    {
        $this->configure('SPM02', self::FAULTS);
        $this->selectStatus('faults');
        $this->device->failWrite = 'faults_count';
        $this->report(['faults' => ['surge']]);
        $this->device->failWrite = null;
        $this->device->afterWrite = function (string $ident): void
        {
            if ($ident === 'faults__0') {
                $this->device->RequestAction('RetryDynamicListStatus', true);
            }
        };
        $this->report(['faults' => ['overload', 'surge']]);
        $this->assertSame(['faults__0', 'faults__1', 'faults', 'faults_count', 'faults_report_status'], $this->device->writes);
    }

    public function testForeignExposeCannotReplaceAnOwnedStatusAndUnknownModelKeepsItsOwnPayload(): void
    {
        $this->configure('SPM01', self::FAULTS);
        $this->selectStatus('faults');
        $status = $this->variable('faults_report_status');
        $feature = ['property' => 'faults_report_status', 'name' => 'faults_report_status', 'type' => 'numeric', 'access' => 3];
        $this->report(['exposes' => [self::FAULTS, $feature], 'faults_report_status' => 42, 'faults' => []]);
        $this->assertSame('reported', GetValue($status));
        $this->assertSame(0, IPS_GetVariable($status)['VariableAction']);
        $this->assertSame(VARIABLETYPE_STRING, IPS_GetVariable($status)['VariableType']);
        $this->assertArrayNotHasKey('faults_report_status', $this->inputs()['LastPayload']);
        $this->configure('UnrelatedModel', self::FAULTS);
        $this->assertSame('unknown', GetValue($status));
        $this->assertSame([], $this->scanBoth()['clearCandidates']);
        $this->report(['alarms_report_status' => 'other']);
        $this->assertSame('other', $this->inputs()['LastPayload']['alarms_report_status']);
    }

    public function testTuyaFaultSlotsKeepIdentityAndUserSettingsAcrossShrinkEmptyAndReturn(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->report(['faults' => ['surge', 'overload']]);
        $first = $this->variable('faults__0');
        $second = $this->variable('faults__1');
        $this->assertSame('surge', GetValue($first));
        $this->assertSame('overload', GetValue($second));
        IPS_SetName($second, 'Second fault');
        IPS_CreateVariableProfile('Test.Fault', VARIABLETYPE_STRING);
        IPS_SetVariableCustomProfile($second, 'Test.Fault');
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($second, $script);

        $this->report(['faults' => ['overload']]);
        $this->assertSame(['overload'], $this->inputs()['LastPayload']['faults']);
        $this->assertSame('overload', GetValue($first));
        $this->assertSame(['faults__0', 'faults'], $this->device->writes);
        $this->report(['faults' => []]);
        $this->assertSame([], $this->inputs()['LastPayload']['faults']);
        $this->assertSame(['faults'], $this->device->writes);
        $this->assertSame('overload', GetValue($first));
        $this->assertSame('overload', GetValue($second));

        $this->report(['faults' => ['surge', 'over_voltage']]);
        $this->assertSame($first, $this->variable('faults__0'));
        $this->assertSame($second, $this->variable('faults__1'));
        $this->assertSame('over_voltage', GetValue($second));
        $this->assertSame('Second fault', IPS_GetName($second));
        $variable = IPS_GetVariable($second);
        $this->assertSame(VARIABLETYPE_STRING, $variable['VariableType']);
        $this->assertSame('Test.Fault', $variable['VariableCustomProfile']);
        $this->assertSame($script, $variable['VariableCustomAction']);
        $root = $this->variable('faults');
        $this->assertSame('["surge","over_voltage"]', GetValue($root));
        $this->assertGreaterThan(0, IPS_GetVariable($root)['VariableUpdated']);
        $idents = array_map(static fn (int $id): string => IPS_GetObject($id)['ObjectIdent'], IPS_GetChildrenIDs($this->id));
        $this->assertSame([], array_intersect(['faults_count', 'faults_active', 'faults_valid', 'faults_overload'], $idents));
    }

    public function testAminaAlarmEndAndCachedDetailsRemainSeparate(): void
    {
        $this->configure('amina S', [
            'name'      => 'alarms', 'property' => 'alarms', 'type' => 'list', 'access' => 5,
            'item_type' => ['name' => 'alarm', 'type' => 'enum', 'access' => 5, 'values' => ['overvoltage']]
        ], [
            'name'   => 'alarm_active', 'property' => 'alarm_active', 'type' => 'binary',
            'access' => 1, 'value_on' => true, 'value_off' => false
        ]);
        $this->report(['alarm_active' => true, 'alarms' => ['overvoltage']]);
        $this->assertSame('reported', $this->device->listState('alarms')['status']);
        $active = $this->variable('alarm_active');
        $detail = $this->variable('alarms__0');
        $this->assertTrue(GetValue($active));

        $this->report(['alarm_active' => false]);
        $this->assertFalse(GetValue($active));
        $this->assertSame(['alarm_active'], $this->device->writes);
        $this->assertSame('reported', $this->device->listState('alarms')['status']);
        $this->assertSame(1, $this->device->listState('alarms')['count']);
        $this->assertArrayNotHasKey('alarms', $this->inputs()['LatestPayload']);
        $this->assertSame(['overvoltage'], $this->inputs()['LastPayload']['alarms']);
        $this->assertSame('overvoltage', GetValue($detail));
        $this->assertSame([], $this->reviewStatuses());

        // Ein erneut mitgelieferter Detailwert darf den Alarmstatus nicht einschalten.
        $this->report(['alarm_active' => false, 'alarms' => ['overvoltage']]);
        $this->assertFalse(GetValue($active));
        $this->assertSame($detail, $this->variable('alarms__0'));
        $this->assertSame(['alarm_active', 'alarms__0', 'alarms'], $this->device->writes);
        $this->assertSame('reported', $this->device->listState('alarms')['status']);
        $this->assertFalse($this->device->listState('alarms')['valid']);
        $this->assertSame([], $this->reviewStatuses());
        $this->report(['alarms' => ['overvoltage']]);
        $this->assertSame('reported', $this->device->listState('alarms')['status']);
        $this->report(['alarms' => [], 'alarm_active' => true]);
        $this->assertSame('reported', $this->device->listState('alarms')['status']);
        $this->report(['alarms' => [], 'alarm_active' => false]);
        $this->assertSame('reported', $this->device->listState('alarms')['status']);
        $this->assertSame(['alarms__0' => 'not_reported'], $this->reviewStatuses());
    }

    public function testInovelliTargetsFollowPositionsAndStopWritingOmittedCoordinates(): void
    {
        $this->configureComposite('VZM32-SN', 'mmwave_targets', ['id', 'x', 'y', 'z', 'dop']);
        $this->report(['mmwave_targets' => [self::TARGET_A, self::TARGET_B]]);
        $first = $this->variable('mmwave_targets__0__id');
        $second = $this->variable('mmwave_targets__1__id');
        $this->assertSame(1.0, GetValue($first));
        $this->report(['mmwave_targets' => [self::TARGET_B, self::TARGET_A]]);
        $this->assertSame(2.0, GetValue($first));
        $this->assertSame(1.0, GetValue($second));
        $this->assertSame(45.0, GetValue($this->variable('mmwave_targets__0__x')));
        $state = $this->device->listState('mmwave_targets');
        $this->assertSame([0, 1], array_column($state['mqttSlots'], 'id'));
        $this->assertSame('reported', $state['status']);
        $this->assertFalse($state['valid']);

        $this->report(['mmwave_targets' => [self::TARGET_B]]);
        $this->assertSame([self::TARGET_B], $this->inputs()['LastPayload']['mmwave_targets']);
        $this->assertCount(6, $this->device->writes);
        foreach (self::TARGET_A as $field => $value) {
            $ident = 'mmwave_targets__1__' . $field;
            $this->assertNotContains($ident, $this->device->writes);
            $this->assertSame((float) $value, GetValue($this->variable($ident)));
        }
        $this->report(['mmwave_targets' => []]);
        $this->assertSame(['mmwave_targets'], $this->device->writes);
        $this->assertSame($second, $this->variable('mmwave_targets__1__id'));
    }

    public function testFP400TargetWithoutZoneDoesNotInheritThePreviousZoneInThePayload(): void
    {
        $this->configureComposite('FP400', 'targets', ['id', 'x', 'y', 'zone']);
        $this->report(['targets' => [['id' => 1, 'x' => 20, 'y' => 35, 'zone' => 2]]]);
        $slot = $this->variable('targets__0__zone');
        $newTarget = ['id' => 3, 'x' => 10, 'y' => 40];
        $this->report(['targets' => [$newTarget]]);
        $this->assertSame([$newTarget], $this->inputs()['LastPayload']['targets']);
        $this->assertSame(3.0, GetValue($this->variable('targets__0__id')));
        $state = $this->device->listState('targets');
        $this->assertSame('incomplete', $state['status']);
        $this->assertSame([['id' => 0, 'fields' => ['id', 'x', 'y']]], $state['mqttSlots']);
        $this->assertNotContains('targets__0__zone', $this->device->writes);
        $this->assertSame(2.0, GetValue($slot));
        $this->assertSame(['targets__0__zone' => 'field_missing'], $this->reviewStatuses());

        $this->report(['targets' => [$newTarget + ['zone' => 0]]]);
        $this->assertSame($slot, $this->variable('targets__0__zone'));
        $this->assertSame(0.0, GetValue($slot));
        $this->assertSame('reported', $this->device->listState('targets')['status']);
        $this->assertContains('targets__0__zone', $this->device->writes);
        $this->assertSame([], $this->reviewStatuses());
    }

    public function testFeederScheduleDistinguishesMissingNullAndRestoredFields(): void
    {
        $this->configureComposite('ZNCWWSQ01LM', 'schedule', ['days', 'hour', 'minute', 'size'], 3);
        $morning = ['days' => 'everyday', 'hour' => 8, 'minute' => 0, 'size' => 2];
        $evening = ['days' => 'mon', 'hour' => 18, 'minute' => 30, 'size' => 1];
        $this->report(['schedule' => [$morning, $evening]]);
        $size = $this->variable('schedule__0__size');
        $later = $this->variable('schedule__1__hour');
        $partial = ['days' => 'mon', 'hour' => 18, 'minute' => 30];
        foreach ([$partial, $partial + ['size' => null]] as $entry) {
            $this->report(['schedule' => [$entry]]);
            $this->assertSame([$entry], $this->inputs()['LastPayload']['schedule']);
            $state = $this->device->listState('schedule');
            $this->assertSame('incomplete', $state['status']);
            $this->assertSame(['days', 'hour', 'minute'], $state['mqttSlots'][0]['fields']);
            $this->assertSame(['schedule__0__days', 'schedule__0__hour', 'schedule__0__minute'], $this->device->writes);
            $this->assertSame(2.0, GetValue($size));
            $this->assertSame(18.0, GetValue($later));
            $statuses = $this->reviewStatuses();
            $this->assertCount(5, $statuses);
            $this->assertSame('field_missing', $statuses['schedule__0__size']);
            $this->assertSame('not_reported', $statuses['schedule__1__hour']);
        }
        $this->report(['schedule' => [$evening, $morning]]);
        $this->assertSame(1.0, GetValue($size));
        $this->assertSame(8.0, GetValue($later));
        $this->assertSame([0, 1], $this->device->listState('schedule')['ids']);
        $this->assertSame([], $this->reviewStatuses());
    }

    public function testHueGradientPreservesOrderDuplicatesAndRepeatedUpdates(): void
    {
        $this->configure('929004440102', [
            'name'       => 'gradient', 'property' => 'gradient', 'type' => 'list', 'access' => 7,
            'length_min' => 1, 'length_max' => 9,
            'item_type'  => ['type' => 'text', 'name' => 'hex', 'access' => 7]
        ]);
        $this->report(['gradient' => ['#FF0000', '#00FF00', '#00FF00']]);
        $tail = $this->variable('gradient__2');
        $this->assertSame([0, 1, 2], $this->device->listState('gradient')['ids']);
        $this->assertSame('#00FF00', GetValue($this->variable('gradient__1')));
        $this->assertSame('#00FF00', GetValue($tail));
        $colors = ['#00FF00', '#FF0000'];
        $this->report(['gradient' => $colors]);
        $this->assertSame('#00FF00', GetValue($this->variable('gradient__0')));
        $this->assertSame('#FF0000', GetValue($this->variable('gradient__1')));
        $this->assertSame('#00FF00', GetValue($tail));
        $this->report(['gradient' => $colors]);
        $this->assertSame(['gradient__0', 'gradient__1', 'gradient'], $this->device->writes);
        $this->report(['color_mode' => 'xy']);
        $this->assertArrayNotHasKey('gradient', $this->inputs()['LatestPayload']);
        $this->assertSame($colors, $this->inputs()['LastPayload']['gradient']);
        $this->assertSame(2, $this->device->listState('gradient')['count']);
        $this->assertNotContains('gradient__0', $this->device->writes);
        $this->assertSame(['gradient__2' => 'not_reported'], $this->reviewStatuses());
        $this->report(['gradient' => ['red']]);
        $this->assertSame('reported', $this->device->listState('gradient')['status']);
        foreach ([[], [123], array_fill(0, 10, '#FF0000')] as $invalid) {
            $this->report(['gradient' => $invalid]);
            $this->assertSame('invalid', $this->device->listState('gradient')['status']);
        }
    }

    public static function incompleteFaultReports(): iterable
    {
        yield 'missing property' => [['linkquality' => 80], false];
        yield 'explicit null' => [['faults' => null], false];
        yield 'empty JSON object' => [['faults' => new stdClass()], false];
        yield 'retained empty list' => [['faults' => []], true];
    }

    #[DataProvider('incompleteFaultReports')]
    public function testIncompleteReportsNeverResetFaultVariables(array $payload, bool $retained): void
    {
        $this->configure('SPM01', self::FAULTS);
        $this->report(['faults' => ['overload']]);
        $this->assertSame('reported', $this->device->listState('faults')['status']);
        $slot = $this->variable('faults__0');
        $this->report($payload, $retained);
        $state = $this->device->listState('faults');
        $this->assertFalse($state['valid']);
        if (!array_key_exists('faults', $payload)) {
            $this->assertSame([0], $state['ids']);
        } else {
            $this->assertSame($retained ? 'unknown' : 'invalid', $state['status']);
            $this->assertNull($state['count']);
        }
        $this->assertSame($slot, $this->variable('faults__0'));
        $this->assertSame('overload', GetValue($slot));
        $this->assertNotContains('faults__0', $this->device->writes);
        $this->assertNotContains('faults', $this->device->writes);
        $this->assertSame('["overload"]', GetValue($this->variable('faults')));
        $this->report(['faults' => ['surge']]);
        $this->assertSame('surge', GetValue($slot));
    }

    public function testTextFaultsOnTuyaWaterValveRemainScalar(): void
    {
        $this->configure('TS0601_water_valve', [
            'name' => 'faults', 'property' => 'faults', 'type' => 'text', 'access' => 1
        ]);
        $this->report(['faults' => 'battery_alarm,cover_alarm']);
        $id = $this->variable('faults');
        $this->assertSame('battery_alarm,cover_alarm', GetValue($id));
        $this->report(['faults' => 'no_alarm']);
        $this->assertSame('no_alarm', GetValue($id));
        $this->assertSame('no_alarm', $this->inputs()['LastPayload']['faults']);
        $this->assertSame(['faults'], $this->device->writes);
        $this->assertArrayNotHasKey('faults', $this->inputs()['DynamicLists'] ?? []);
    }

    public function testHaloWeatherWarningDoesNotReplaceConfiguredInterests(): void
    {
        $this->configure('HALO+', [
            'name'      => 'weather_alerts_interest', 'property' => 'weather_alerts_interest',
            'type'      => 'list', 'access' => 3, 'category' => 'config',
            'item_type' => ['name' => 'alert', 'type' => 'enum', 'access' => 3, 'values' => ['SVR', 'TOR']]
        ]);
        $this->report(['weather_alerts_interest' => ['SVR', 'TOR']]);
        $slot = $this->variable('weather_alerts_interest__1');
        $this->report(['current_weather_alert' => 'SVR']);
        $this->assertArrayNotHasKey('weather_alerts_interest', $this->inputs()['LatestPayload']);
        $this->assertSame(['SVR', 'TOR'], $this->inputs()['LastPayload']['weather_alerts_interest']);
        $this->report(['weather_alerts_interest' => ['TOR']]);
        $this->assertSame(['weather_alerts_interest__0', 'weather_alerts_interest'], $this->device->writes);
        $this->assertSame('TOR', GetValue($slot));
        $this->assertSame('SVR', $this->inputs()['LastPayload']['current_weather_alert']);
        $this->assertSame('reported', $this->device->listState('weather_alerts_interest')['status']);
        $this->assertSame(['weather_alerts_interest__1' => 'not_reported'], $this->reviewStatuses());
    }

    public function testSberObjectWithListExposeKeepsNamedFields(): void
    {
        // Der Converter liefert ein Objekt mit dieser Schreibweise statt numerischer Positionen.
        $this->configure('SBDV-00205', [
            'name'      => 'rtc_status', 'property' => 'rtc_status', 'type' => 'list', 'access' => 5,
            'item_type' => ['name' => 'rtc_status_list', 'type' => 'composite', 'access' => 5, 'features' => []]
        ]);
        $this->report(['rtc_status' => ['unavailable' => true, 'data_not_vaild' => false]]);
        $id = $this->variable('rtc_status__unavailable');
        $this->report(['rtc_status' => ['data_not_vaild' => true]]);
        $this->assertSame(['unavailable' => true, 'data_not_vaild' => true], $this->inputs()['LastPayload']['rtc_status']);
        $this->assertSame(['rtc_status__data_not_vaild'], $this->device->writes);
        $this->assertSame($id, $this->variable('rtc_status__unavailable'));
        $this->assertArrayNotHasKey('rtc_status', $this->inputs()['DynamicLists'] ?? []);
    }

    public function testGreenPowerBytesRemainEventDataEvenWhenRepeated(): void
    {
        $this->configure('GenericGreenPower', [
            'name'      => 'payload', 'property' => 'payload', 'type' => 'list', 'access' => 1,
            'item_type' => ['type' => 'numeric', 'name' => 'payload', 'access' => 1]
        ]);
        $this->report(['payload' => [0, 255]]);
        $this->report(['payload' => [0, 255]]);
        $this->assertSame(['payload__0', 'payload__1', 'payload'], $this->device->writes);
        $this->report(['payload' => []]);
        $this->assertSame(['payload'], $this->device->writes);
        $this->assertSame(255.0, GetValue($this->variable('payload__1')));
        $this->assertSame(0, $this->inputs()['DynamicLists']['payload']['reportedCount']);
    }

    public function testSameNameWithDifferentItemTypeStillProtectsPositions(): void
    {
        $this->configure('UnrelatedModel', array_replace(self::FAULTS, ['item_type' => ['type' => 'text', 'access' => 1]]));
        $this->report(['faults' => ['surge', 'overload']]);
        $id = $this->variable('faults__1');
        $this->report(['faults' => ['surge']]);
        $this->assertSame(1, $this->inputs()['DynamicLists']['faults']['reportedCount']);
        $scan = StaleVariableCleanupHelper::ScanInstance($this->id);
        $this->assertSame([], $scan['errors']);
        $this->assertSame(['faults__1'], array_column($scan['reviewCandidates'], 'ident'));
        $this->assertSame([$id], array_column($scan['reviewCandidates'], 'variableID'));
        $this->assertTrue($scan['reviewCandidates'][0]['protected']);
    }

    public function testArchiveAndReferenceProtectionSurviveEmptyFaultListAndRepopulation(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->report(['faults' => ['surge', 'overload']]);
        $logged = $this->variable('faults__0');
        $referenced = $this->variable('faults__1');
        $archive = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        AC_SetLoggingStatus($archive, $logged, true);
        (new ReflectionMethod($this->device, 'RegisterReference'))->invoke($this->device, $referenced);

        $this->report(['faults' => []]);
        $scan = $this->scanBoth();
        $rows = array_column(array_merge($scan['clearCandidates'], $scan['reviewCandidates']), null, 'variableID');
        $this->assertTrue($rows[$logged]['archived']);
        $this->assertSame([$this->id], $rows[$referenced]['references']);
        $this->assertTrue($rows[$logged]['protected']);
        $this->assertTrue($rows[$referenced]['protected']);
        $this->assertSame([], $scan['clearCandidates']);
        $this->assertSame('not_reported', $rows[$logged]['listStatus']);
        $this->assertStringContainsString('Dynamic list', $rows[$referenced]['protection']);
        $result = StaleVariableCleanupHelper::DeleteSelected($scan, [$logged, $referenced]);
        $this->assertSame([], $result['deleted']);
        $this->assertEqualsCanonicalizing([$logged, $referenced], array_column($result['skipped'], 'variableID'));
        $this->assertSame($result, StaleVariableCleanupHelper::DeleteSelectedForInstance($this->id, $scan, [$logged, $referenced]));
        $this->assertSame(['faults'], $this->device->writes);

        $this->report(['faults' => ['overload', 'over_voltage']]);
        $this->assertSame($logged, $this->variable('faults__0'));
        $this->assertSame($referenced, $this->variable('faults__1'));
        $this->assertTrue(AC_GetLoggingStatus($archive, $logged));
        $this->assertContains($referenced, IPS_GetReferenceList($this->id));
        $this->assertSame('overload', GetValue($logged));
        $this->assertSame('over_voltage', GetValue($referenced));
        $this->assertSame([], $this->scanBoth()['clearCandidates']);
    }

    public function testMaintenanceTracksRemovedPositionsAndMissingFieldsUntilTheirReturn(): void
    {
        $this->configureComposite('VZM32-SN', 'mmwave_targets', ['id', 'x', 'y', 'z', 'dop']);
        $this->report(['mmwave_targets' => [self::TARGET_A, self::TARGET_B]]);
        $this->assertSame([], $this->missingFields());

        $this->report(['mmwave_targets' => [array_diff_key(self::TARGET_B, ['dop' => true])]]);
        $this->assertEqualsCanonicalizing([
            'mmwave_targets__0__dop',
            'mmwave_targets__1__id', 'mmwave_targets__1__x', 'mmwave_targets__1__y',
            'mmwave_targets__1__z', 'mmwave_targets__1__dop'
        ], $this->missingFields());
        $this->assertSame(2.0, GetValue($this->variable('mmwave_targets__0__id')));
        $this->assertSame(-2.0, GetValue($this->variable('mmwave_targets__0__dop')));

        $this->report(['mmwave_targets' => []]);
        $expected = [];
        foreach ([0, 1] as $position) {
            foreach (['id', 'x', 'y', 'z', 'dop'] as $field) {
                $expected[] = 'mmwave_targets__' . $position . '__' . $field;
            }
        }
        $this->assertEqualsCanonicalizing($expected, $this->missingFields());
        $this->assertSame(['mmwave_targets'], $this->device->writes);
        $this->report(['mmwave_targets' => [self::TARGET_A, self::TARGET_B]]);
        $this->assertSame([], $this->missingFields());
    }

    public function testReportedFaultsUseMqttPositionsRegardlessOfCode(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->assertSame('unknown', $this->device->listState('faults')['status']);
        $this->report(['faults' => ['surge', 'overload']]);
        $first = $this->device->listState('faults');
        $this->assertSame([0, 1], $first['ids']);
        $this->assertSame([0, 1], array_column($first['mqttSlots'], 'id'));
        $this->assertFalse($first['valid']);
        $this->assertNull($first['confirmedAt']);
        $this->report(['faults' => ['overload', 'surge']]);
        $this->assertSame($first['ids'], $this->device->listState('faults')['ids']);
        $this->assertSame(['faults__0', 'faults__1', 'faults'], $this->device->writes);
        $this->report(['faults' => []]);
        $empty = $this->device->listState('faults');
        $this->assertSame('reported', $empty['status']);
        $this->assertSame(0, $empty['count']);
        $this->assertFalse($empty['valid']);
        $this->assertSame([], $empty['mqttSlots']);
        $this->assertSame(['faults'], $this->device->writes);
    }

    public function testInvalidFaultReportsCannotBecomeEmptyOrConfirmedLists(): void
    {
        $this->configure('TS0601_din_4', self::FAULTS);
        $this->report(['faults' => ['surge', 'surge']]);
        $this->assertSame('reported', $this->device->listState('faults')['status']);
        $this->assertSame(2, $this->device->listState('faults')['count']);
        foreach ([['new_code'], [null], ['surge', 42], (object) ['0' => 'surge']] as $invalid) {
            $this->report(['faults' => ['overload']]);
            $this->report(['faults' => $invalid]);
            $state = $this->device->listState('faults');
            $this->assertSame('invalid', $state['status']);
            $this->assertNull($state['count']);
            $this->assertFalse($state['valid']);
        }
    }

    public function testExposedAndUnexposedAlarmIndicatorsAreIndependent(): void
    {
        $alarms = array_replace(self::FAULTS, ['name' => 'alarms', 'property' => 'alarms']);
        $this->configure('Neutral', $alarms);
        $this->report(['alarms' => ['surge']]);
        $this->assertSame('reported', $this->device->listState('alarms')['status']);
        $this->report(['alarm_active' => false]);
        $this->assertSame('reported', $this->device->listState('alarms')['status']);

        $this->configure('Neutral', $alarms, [
            'name'     => 'alarm_active', 'property' => 'alarm_active', 'type' => 'binary', 'access' => 1,
            'value_on' => 'ON', 'value_off' => 'OFF'
        ]);
        $this->report(['alarms' => ['surge'], 'alarm_active' => 'ON']);
        $this->assertSame('reported', $this->device->listState('alarms')['status']);
        $this->report(['alarms' => ['surge'], 'alarm_active' => 'OFF']);
        $this->assertSame('reported', $this->device->listState('alarms')['status']);
    }

    public function testFaultCodesFollowTheExposeAcrossModels(): void
    {
        foreach (['SPM01', 'Neutral'] as $model) {
            $faults = self::FAULTS;
            $this->configure($model, $faults);
            $this->report(['faults' => ['negative_power']]);
            $this->assertSame('invalid', $this->device->listState('faults')['status']);
            $this->assertSame('negative_power', GetValue($this->variable('faults__0')));
            $faults['access'] = 5;
            $faults['item_type']['values'][] = 'negative_power';
            $this->configure($model, $faults);
            $this->report(['faults' => ['negative_power']]);
            $this->assertSame('reported', $this->device->listState('faults')['status']);
        }
    }

    public function testScheduleUsesExposedValuesAndLimitsOnlyForMatchingFields(): void
    {
        $this->configureComposite('ZNCWWSQ01LM', 'schedule', ['days', 'hour', 'minute', 'temperature']);
        $this->assertSame('unknown', $this->device->listState('schedule')['status']);
        $this->configure('Neutral', [
            'name'      => 'schedule', 'property' => 'schedule', 'type' => 'list', 'access' => 1, 'length_max' => 1,
            'item_type' => ['type' => 'composite', 'access' => 1, 'features' => [
                ['name' => 'days', 'property' => 'days', 'type' => 'enum', 'access' => 1, 'values' => ['daily']],
                ['name' => 'hour', 'property' => 'hour', 'type' => 'numeric', 'access' => 1],
                ['name' => 'minute', 'property' => 'minute', 'type' => 'numeric', 'access' => 1],
                ['name' => 'size', 'property' => 'size', 'type' => 'numeric', 'access' => 1, 'value_min' => 1, 'value_max' => 3]
            ]]
        ]);
        $entry = ['days' => 'daily', 'hour' => 12, 'minute' => 30, 'size' => 1.5];
        $this->report(['schedule' => [$entry]]);
        $this->assertSame('reported', $this->device->listState('schedule')['status']);
        foreach ([[$entry, $entry], [['days' => 'mon'] + $entry], [['size' => 0] + $entry], [['size' => 4] + $entry]] as $invalid) {
            $this->report(['schedule' => $invalid]);
            $this->assertSame('invalid', $this->device->listState('schedule')['status']);
        }
    }

    public function testPreviouslySupportedListShapesCanShareOneDeviceAndReport(): void
    {
        $this->configure(
            'Neutral',
            self::FAULTS,
            ['name' => 'alarms', 'property' => 'alarms'] + self::FAULTS,
            ['name' => 'weather_alerts_interest', 'property' => 'weather_alerts_interest'] + self::FAULTS,
            self::compositeList('targets', ['id', 'x', 'y', 'zone']),
            self::compositeList('mmwave_targets', ['id', 'x', 'y', 'z', 'dop']),
            self::compositeList('schedule', ['days', 'hour', 'minute', 'size'], 3),
            ['name'         => 'gradient', 'property' => 'gradient', 'type' => 'list', 'access' => 7,
                'item_type' => ['type' => 'text', 'name' => 'hex', 'access' => 7]]
        );
        $payload = [
            'faults'         => ['surge'], 'alarms' => [], 'weather_alerts_interest' => ['overload'],
            'targets'        => [['id' => 1, 'x' => 2, 'y' => 3, 'zone' => 1]],
            'mmwave_targets' => [self::TARGET_A, self::TARGET_B],
            'schedule'       => [['days' => 'mon', 'hour' => 8, 'minute' => 15, 'size' => 2]],
            'gradient'       => ['#012345', '#123456']
        ];
        $rows = $this->selection();
        $this->assertNotSame($rows['targets_count']['label'], $rows['mmwave_targets_count']['label']);
        foreach (array_keys($payload) as $path) {
            $this->selectStatus($path);
        }
        $this->report($payload);
        $lists = $this->inputs()['DynamicLists'];
        foreach ($payload as $path => $entries) {
            $this->assertSame('reported', GetValue($this->variable($path . '_report_status')), $path);
            $this->assertSame(count($entries), GetValue($this->variable($path . '_count')), $path);
            $this->assertSame(count($entries), $lists[$path]['reportedCount']);
            $this->assertFalse($this->device->listState($path)['valid']);
        }
    }

    public function testMultipleListsKeepIndependentValuesAndUpdateEvents(): void
    {
        $alarms = ['property' => 'alarms', 'name' => 'alarms'] + self::FAULTS;
        $this->configure('Neutral', self::FAULTS, $alarms);
        $this->selectStatus('faults');
        $this->selectStatus('alarms');
        $this->device->sent = [];
        $this->report(['faults' => ['surge'], 'alarms' => ['overload', 'magnetism']]);
        $this->assertSame(['faults__0', 'alarms__0', 'alarms__1', 'faults', 'alarms', 'faults_count', 'faults_report_status', 'alarms_count', 'alarms_report_status'], $this->device->writes);
        $this->assertSame(1, GetValue($this->variable('faults_count')));
        $this->assertSame(2, GetValue($this->variable('alarms_count')));
        $alarm = $this->device->listState('alarms');
        $this->assertSame('reported', $alarm['status']);
        $this->report(['faults' => ['surge']]);
        $this->assertSame(['faults__0', 'faults', 'faults_report_status'], $this->device->writes);
        $this->report(['faults' => []], true);
        $this->assertSame(['faults_report_status'], $this->device->writes);
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
        $this->assertSame(1, GetValue($this->variable('faults_count')));
        $this->assertSame($alarm, $this->device->listState('alarms'));
        $this->report(['alarms' => ['unsupported'], 'faults' => []]);
        $this->assertSame('invalid', GetValue($this->variable('alarms_report_status')));
        $this->assertSame(2, GetValue($this->variable('alarms_count')));
        $this->assertSame('reported', GetValue($this->variable('faults_report_status')));
        $this->assertSame(0, GetValue($this->variable('faults_count')));
        $this->assertSame([], $this->device->sent);
    }

    public function testAddingRemovingAndDuplicatingAListKeepsUnchangedAutomations(): void
    {
        $alarms = ['property' => 'alarms', 'name' => 'alarms'] + self::FAULTS;
        $this->configure('Neutral', self::FAULTS);
        $this->selectStatus('faults');
        $this->report(['faults' => ['surge']]);
        $id = $this->variable('faults_report_status');
        $slot = $this->variable('faults__0');
        $this->configure('Neutral', $alarms, self::FAULTS);
        $this->selectStatus('alarms');
        $this->assertNotContains('faults_report_status', $this->device->writes);
        $this->report(['alarms' => ['overload']]);
        $this->report(['alarms' => []]);
        $this->configure('Neutral', self::FAULTS, $alarms, $alarms);
        $this->assertSame(['alarms__0' => 'unknown'], $this->reviewStatuses());
        $this->assertNull($this->device->listState('alarms'));
        $this->assertSame('unknown', GetValue($this->variable('alarms_report_status')));
        $this->assertSame('reported', GetValue($id));
        $this->assertSame('reported', $this->device->listState('faults')['status']);
        $this->configure('Neutral', self::FAULTS);
        $this->configure('Neutral', self::FAULTS, $alarms);
        $this->assertSame('unknown', $this->device->listState('alarms')['status']);
        $this->assertSame($id, $this->variable('faults_report_status'));
        $this->assertSame($slot, $this->variable('faults__0'));
        $this->assertSame('surge', GetValue($slot));
        $this->assertSame('reported', GetValue($id));
        $this->assertNotContains('faults_report_status', $this->device->writes);
    }

    public function testFailedSlotAndPendingRetryOnlyAffectTheirOwnList(): void
    {
        $this->configure('Neutral', self::FAULTS, ['property' => 'alarms', 'name' => 'alarms'] + self::FAULTS);
        $this->selectStatus('faults');
        $this->selectStatus('alarms');
        $this->report(['faults' => [], 'alarms' => []]);
        $this->device->failWrite = 'faults__0';
        $this->report(['faults' => ['surge'], 'alarms' => ['overload']]);
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
        $this->assertSame('reported', GetValue($this->variable('alarms_report_status')));
        $this->assertSame(1, GetValue($this->variable('alarms_count')));
        $this->device->failWrite = 'faults_count';
        $this->report(['faults' => ['surge']]);
        $this->device->failWrite = null;
        $this->report(['alarms' => []]);
        $this->assertSame(['alarms', 'alarms_count', 'alarms_report_status'], $this->device->writes);
        $this->device->writes = [];
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->device->RequestAction('RetryDynamicListStatus', true);
        $this->assertSame(['faults_count', 'faults_report_status'], $this->device->writes);
        $this->assertSame('reported', GetValue($this->variable('faults_report_status')));
    }

    public function testMultipleListsProtectMissingSlotsInBothMaintenanceExports(): void
    {
        $this->configure('Neutral', self::FAULTS, ['property' => 'alarms', 'name' => 'alarms'] + self::FAULTS);
        $this->report(['faults' => ['surge'], 'alarms' => ['overload']]);
        $this->report(['faults' => []]);
        $this->assertSame(['faults__0' => 'not_reported'], $this->reviewStatuses());
        $this->report(['alarms' => []]);
        $this->assertSame(['alarms__0' => 'not_reported', 'faults__0' => 'not_reported'], $this->reviewStatuses());
        $this->device->legacyExport = true;
        $scan = StaleVariableCleanupHelper::ScanInstance($this->id);
        $this->assertSame([], $scan['errors']);
        $this->assertSame([], $scan['clearCandidates']);
        $this->assertCount(2, $scan['reviewCandidates']);
        foreach ($scan['reviewCandidates'] as $row) {
            $this->assertTrue($row['protected']);
            $this->assertSame('unknown', $row['listStatus']);
        }
    }

    public function testLegacyBufferIsScopedAndMigratesWithoutReplayingAnEvent(): void
    {
        $this->configure('Neutral', self::FAULTS);
        $this->selectStatus('faults');
        $this->report(['faults' => ['surge']]);
        $old = $this->device->listState('faults');
        $read = new ReflectionMethod($this->device, 'GetBuffer');
        $write = new ReflectionMethod($this->device, 'SetBuffer');
        $reports = json_decode($read->invoke($this->device, 'DynamicListReport'), true, flags: JSON_THROW_ON_ERROR);
        $flat = json_encode($reports['faults'], JSON_THROW_ON_ERROR);
        $write->invoke($this->device, 'DynamicListReport', $flat);
        $this->configure('Neutral', self::FAULTS, ['property' => 'alarms', 'name' => 'alarms'] + self::FAULTS);
        $this->report(['alarms' => []]);
        $this->assertSame(['alarms'], $this->device->writes);
        $this->assertSame($old, $this->device->listState('faults'));
        $write->invoke($this->device, 'DynamicListReport', $flat);
        IPS_SetProperty($this->id, 'MQTTTopic', 'other');
        IPS_ApplyChanges($this->id);
        IPS_SetProperty($this->id, 'MQTTTopic', 'device');
        IPS_ApplyChanges($this->id);
        $this->assertSame('unknown', $this->device->listState('faults')['status']);
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
        $this->assertSame(1, GetValue($this->variable('faults_count')));
    }

    public function testAlarmIndicatorDoesNotChangeEitherList(): void
    {
        $this->configure('Neutral', self::FAULTS, ['property' => 'alarms', 'name' => 'alarms'] + self::FAULTS, [
            'name'     => 'alarm_active', 'property' => 'alarm_active', 'type' => 'binary', 'access' => 1,
            'value_on' => true, 'value_off' => false
        ]);
        $this->selectStatus('faults');
        $this->selectStatus('alarms');
        $this->report(['faults' => ['surge'], 'alarms' => ['overload'], 'alarm_active' => true]);
        $this->report(['alarm_active' => false]);
        $this->assertSame(['alarm_active'], $this->device->writes);
        $this->assertSame('reported', GetValue($this->variable('alarms_report_status')));
        $this->assertSame('reported', GetValue($this->variable('faults_report_status')));
        $this->device->failWrite = 'alarm_active';
        $this->report(['alarm_active' => false, 'alarms' => [], 'faults' => []]);
        $this->assertSame('reported', GetValue($this->variable('alarms_report_status')));
        $this->assertSame(0, GetValue($this->variable('alarms_count')));
        $this->assertSame('reported', GetValue($this->variable('faults_report_status')));
        $this->assertSame(0, GetValue($this->variable('faults_count')));
    }

    public function testSlotExceptionDoesNotSuppressAnIndependentList(): void
    {
        $this->configure('Neutral', self::FAULTS, ['property' => 'alarms', 'name' => 'alarms'] + self::FAULTS);
        $this->selectStatus('faults');
        $this->selectStatus('alarms');
        $this->report(['faults' => [], 'alarms' => []]);
        $this->device->beforeWrite = static function (string $ident): void
        {
            if ($ident === 'faults__0') {
                throw new RuntimeException('Slot failure');
            }
        };
        try {
            $this->report(['faults' => ['surge'], 'alarms' => ['overload']]);
            $this->fail('The failed write must remain visible');
        } catch (RuntimeException $error) {
            $this->assertSame('Slot failure', $error->getMessage());
        }
        $this->assertSame('unknown', GetValue($this->variable('faults_report_status')));
        $this->assertSame('overload', GetValue($this->variable('alarms__0')));
        $this->assertSame('reported', GetValue($this->variable('alarms_report_status')));
        $this->assertSame(1, GetValue($this->variable('alarms_count')));
    }

    public function testUnsupportedAndAmbiguousExposesAreIgnored(): void
    {
        foreach ([
            [array_replace(self::FAULTS, ['access' => 2])],
            [array_replace(self::FAULTS, ['type' => 'text'])],
            [array_replace(self::FAULTS, ['item_type' => ['type' => 'unknown']])],
            [self::FAULTS, self::FAULTS],
            []
        ] as $exposes) {
            $this->configure('TS0601_din_1', ...$exposes);
            $this->report(['faults' => ['surge']]);
            $this->assertNull($this->device->listState('faults'));
            $this->assertSame('surge', GetValue($this->variable('faults__0')));
        }
    }

    public function testContextChangesDoNotReviveReportsFromCachedPayload(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->report(['faults' => ['surge']]);
        $state = $this->device->listState('faults');
        IPS_ApplyChanges($this->id);
        $this->assertSame($state, $this->device->listState('faults'));
        foreach (['MQTTTopic' => 'other', 'MQTTBaseTopic' => 'other', 'IEEE' => '0x00158d0000000012'] as $name => $new) {
            $this->report(['faults' => ['surge']]);
            $this->assertSame('reported', $this->device->listState('faults')['status']);
            $old = IPS_GetProperty($this->id, $name);
            IPS_SetProperty($this->id, $name, $new);
            IPS_ApplyChanges($this->id);
            IPS_SetProperty($this->id, $name, $old);
            IPS_ApplyChanges($this->id);
            $this->assertSame('unknown', $this->device->listState('faults')['status']);
        }
        $this->report(['faults' => ['overload']]);
        $this->configure('TS0601_din_1');
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->assertSame('unknown', $this->device->listState('faults')['status']);
    }

    public function testNewExposesAndListInSameReportAndChangedModel(): void
    {
        $model = new ReflectionMethod($this->device, 'WriteAttributeString');
        $model->invoke($this->device, 'Model', 'TS0601_din_1');
        $this->report(['exposes' => [self::FAULTS], 'faults' => ['surge']]);
        $this->assertSame('reported', $this->device->listState('faults')['status']);
        $this->assertSame('reported', $this->inputs()['DynamicLists']['faults']['status']);
        $this->assertArrayNotHasKey('count', $this->inputs()['DynamicLists']['faults']);
        $this->device->writes = [];
        foreach (['SPM02', 'TS0601_din_1'] as $name) {
            $model->invoke($this->device, 'Model', $name);
            $this->device->MessageSink(time(), $this->id, IM_CHANGEATTRIBUTE, ['Model', $name]);
            $this->assertSame('unknown', $this->device->listState('faults')['status']);
        }
        $this->assertSame([], $this->device->writes);
    }

    public function testObservationFailureDoesNotInterruptNormalPayloadWrites(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->report(['faults' => ['surge']]);
        $this->device->failReport = true;
        $this->report(['faults' => ['overload', 'surge']]);
        $this->assertSame(['faults__0', 'faults__1'], $this->device->writes);
        $this->assertSame('overload', GetValue($this->variable('faults__0')));
        $this->assertSame('unknown', $this->device->listState('faults')['status']);
        $this->device->failReport = false;
        $this->report(['faults' => ['surge']]);
        $this->assertSame('reported', $this->device->listState('faults')['status']);
    }

    public function testUnmatchedPayloadAndLostOrCorruptBufferNeverProveListMembership(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $buffer = new ReflectionMethod($this->device, 'SetBuffer');
        $scope = $this->device->listState('faults')['scope'];
        $forged = json_encode(['scope' => $scope, 'status' => 'confirmed', 'source' => 'mqtt'], JSON_THROW_ON_ERROR);
        foreach (['', '{broken', $forged] as $bad) {
            $this->report(['faults' => ['surge']]);
            $buffer->invoke($this->device, 'DynamicListReport', $bad);
            $this->assertSame('unknown', $this->device->listState('faults')['status']);
            $this->assertNull($this->inputs()['DynamicLists']['faults']['reportedCount']);
        }
        $this->report(['faults' => ['surge']]);
        $this->device->lastPayload = ['faults' => ['overload']];
        $this->assertSame('unknown', $this->inputs()['DynamicLists']['faults']['status']);
    }

    public function testIdIsAnOrdinaryFieldAndMayRepeat(): void
    {
        $this->configureComposite('VZM32-SN', 'mmwave_targets', ['id', 'x', 'y', 'z', 'dop']);
        $this->report(['mmwave_targets' => [self::TARGET_A, self::TARGET_A]]);
        $this->assertSame('reported', $this->device->listState('mmwave_targets')['status']);
        $this->report(['mmwave_targets' => [array_diff_key(self::TARGET_B, ['id' => true])]]);
        $state = $this->device->listState('mmwave_targets');
        $this->assertSame('incomplete', $state['status']);
        $this->assertSame([0], $state['ids']);
        $this->assertSame(0, $state['mqttSlots'][0]['id']);
        $this->report(['mmwave_targets' => []]);
        $this->assertFalse($this->device->listState('mmwave_targets')['valid']);
    }

    public function testFaultMaintenanceKeepsOnlyMissingSlotsInProtectedReview(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->report(['faults' => ['surge', 'overload']]);
        $this->assertSame([], $this->reviewStatuses());
        $this->report(['faults' => ['overload']]);
        $this->assertSame(['faults__1' => 'not_reported'], $this->reviewStatuses());
        $this->report(['faults' => []]);
        $this->assertSame(['faults__0' => 'not_reported', 'faults__1' => 'not_reported'], $this->reviewStatuses());
        $this->assertSame(['faults'], $this->device->writes);
        $this->device->RequestAction('ScanLocalStaleVariables', true);
        $read = new ReflectionMethod($this->device, 'ReadLocalStaleVariableScan');
        $cached = $read->invoke($this->device);
        $this->assertSame([], $cached['clearCandidates']);
        $this->assertSame(['not_reported', 'not_reported'], array_column($cached['reviewCandidates'], 'listStatus'));
        $this->report(['faults' => ['overload', 'surge']]);
        $this->assertSame([], $this->reviewStatuses());
        $this->device->RequestAction('ScanLocalStaleVariables', true);
        $this->assertSame([], $read->invoke($this->device)['reviewCandidates']);
        $this->assertSame(['faults__0', 'faults__1', 'faults'], $this->device->writes);
    }

    public function testUncertainFaultReportsRemainProtectedEvenWithCachedPayload(): void
    {
        $this->configure('SPM01', self::FAULTS);
        $this->report(['faults' => ['surge']]);
        $this->report(['faults' => ['surge']], true);
        $this->assertSame(['faults__0' => 'unknown'], $this->reviewStatuses());
        $this->report(['faults' => null]);
        $this->assertSame(['faults__0' => 'invalid'], $this->reviewStatuses());
        $this->report(['faults' => ['surge']]);
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'DynamicListReport', '');
        $this->assertSame(['faults__0' => 'unknown'], $this->reviewStatuses());
        IPS_SetProperty($this->id, 'MQTTTopic', '');
        IPS_ApplyChanges($this->id);
        $this->assertSame(['faults__0' => 'unknown'], $this->reviewStatuses());
    }

    public function testLegacyMaintenanceAndPendingDeletionCannotRemoveDynamicListSlots(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->report(['faults' => ['surge', 'overload']]);
        $this->report(['faults' => ['surge']]);
        $first = $this->variable('faults__0');
        $second = $this->variable('faults__1');
        $candidate = ['instanceID' => $this->id, 'variableID' => $second, 'ident' => 'faults__1'];
        $legacy = [
            'clearCandidates'  => [$candidate],
            'reviewCandidates' => [['instanceID' => $this->id, 'variableID' => $first, 'ident' => 'faults__0']]
        ];
        $write = new ReflectionMethod($this->device, 'WriteAttributeArray');
        $write->invoke($this->device, 'LocalStaleVariableScan', $legacy);
        $write->invoke($this->device, 'PendingLocalStaleVariableDelete', $candidate);
        $read = new ReflectionMethod($this->device, 'ReadLocalStaleVariableScan');
        $cached = $read->invoke($this->device);
        $this->assertSame([], $cached['clearCandidates']);
        $this->assertSame(['unknown', 'unknown'], array_column($cached['reviewCandidates'], 'listStatus'));
        $this->assertSame($cached, $read->invoke($this->device));
        $this->assertFalse((new ReflectionMethod($this->device, 'RequestDeleteLocalStaleVariableFromForm'))->invoke($this->device, $second));
        $this->assertFalse((new ReflectionMethod($this->device, 'ConfirmPendingLocalStaleVariableDelete'))->invoke($this->device));
        $legacy['clearCandidates'][0]['ident'] = 'obsolete';
        $this->report(['faults' => []]);
        foreach ([$legacy, $this->scanBoth()] as $scan) {
            $result = StaleVariableCleanupHelper::DeleteSelected($scan, [$first, $second], [
                'protectArchivedVariables' => false, 'protectReferencedVariables' => false
            ]);
            $this->assertSame([], $result['deleted']);
            $this->assertSame(['Dynamic list fields cannot be deleted here.'], array_unique(array_column($result['skipped'], 'reason')));
        }
        $this->assertSame('overload', GetValue($second));
        $this->assertSame('surge', GetValue($first));
    }

    public function testMaintenanceMatchesOnlyNumericListPositionsOfTheExpectedShape(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->report(['faults' => []]);
        $others = ['faults__name', 'faults__01', 'faults__0__value', 'faults__1_extra', 'alarms__0', 'targets__0__zone'];
        foreach (array_merge($others, ['faults__10']) as $ident) {
            $id = IPS_CreateVariable(VARIABLETYPE_STRING);
            IPS_SetParent($id, $this->id);
            IPS_SetIdent($id, $ident);
        }
        $scan = $this->scanBoth();
        $this->assertSame([], $scan['clearCandidates']);
        $ordinary = array_filter($scan['reviewCandidates'], static fn ($row) => !isset($row['listStatus']));
        $this->assertEqualsCanonicalizing($others, array_column($ordinary, 'ident'));
        $slots = array_values(array_filter($scan['reviewCandidates'], static fn ($row) => isset($row['listStatus'])));
        $this->assertSame(['faults__10'], array_column($slots, 'ident'));
        $rows = (new ReflectionMethod($this->device, 'BuildLocalStaleVariableCandidateFormValues'))
            ->invoke($this->device, $slots, false);
        $this->assertSame('', $rows[0]['action']);
        $this->assertSame('Position missing from last list report', $rows[0]['reason']);
        $this->assertSame('Dynamic list', $rows[0]['protection']);
    }

    public function testLegacyDebugExportCanProtectButCannotConfirmListPositions(): void
    {
        $this->configure('TS0601_din_1', self::FAULTS);
        $this->report(['faults' => ['overload', 'surge']]);
        $this->report(['faults' => ['surge']]);
        $this->device->legacyExport = true;
        $scan = StaleVariableCleanupHelper::ScanInstance($this->id);
        $this->assertSame([], $scan['errors']);
        $this->assertSame([], array_column($scan['clearCandidates'], 'ident'));
        $this->assertSame(['unknown', 'unknown'], array_column($scan['reviewCandidates'], 'listStatus'));
        $this->configure('UnrelatedModel', self::FAULTS);
        $scan = StaleVariableCleanupHelper::ScanInstance($this->id);
        $this->assertSame([], $scan['clearCandidates']);
        $this->configure('UnrelatedModel', array_replace(self::FAULTS, ['item_type' => ['type' => 'text', 'access' => 1]]));
        $scan = StaleVariableCleanupHelper::ScanInstance($this->id);
        $this->assertSame([], $scan['clearCandidates']);
    }

    public function testLegacyMaintenanceProtectsListFieldsOnReadFailureAndResolvesEachOwnerOnce(): void
    {
        $candidate = ['instanceID' => $this->id, 'ident' => 'faults__0'];
        $legacy = [
            'clearCandidates'  => [$candidate, ['instanceID' => $this->id + 1, 'ident' => 'ordinary']],
            'reviewCandidates' => [['instanceID' => $this->id, 'ident' => 'faults__1']]
        ];
        $calls = [];
        $resolve = static function (int $id) use (&$calls): ?array
        {
            $calls[] = $id;
            return null;
        };
        $scan = StaleVariableCleanupHelper::ProtectLegacyListCandidates($legacy, $resolve);
        $this->assertSame(['ordinary'], array_column($scan['clearCandidates'], 'ident'));
        $this->assertSame(['unknown', 'unknown'], array_column($scan['reviewCandidates'], 'listStatus'));
        $this->assertSame($scan, StaleVariableCleanupHelper::ProtectLegacyListCandidates($scan, $resolve));
        $this->assertSame([$this->id], $calls);
    }

    public function testArbitraryNumericListUsesExposeAndKeepsLegacyStringArchive(): void
    {
        $path = 'temperature_history';
        $old = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($old, $this->id);
        IPS_SetIdent($old, $path . '__1');
        IPS_SetName($old, 'Archiv');
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($old, $script);
        $this->configure('Neutral', [
            'name'      => $path, 'property' => $path, 'label' => 'History', 'type' => 'list', 'access' => 7,
            'item_type' => ['type' => 'numeric', 'unit' => '°C', 'value_min' => -5, 'value_max' => 30, 'value_step' => 0.1]
        ]);
        $this->selectStatus($path);
        $this->device->sent = [];
        $this->report([$path => [21.5, 23.7]]);
        $first = $this->variable($path . '__0');
        $this->assertSame(21.5, GetValue($first));
        $this->assertSame(VARIABLETYPE_FLOAT, IPS_GetVariable($first)['VariableType']);
        $this->assertStringContainsString('°C', IPS_GetVariable($first)['VariablePresentation']['SUFFIX']);
        $this->assertSame(0, IPS_GetVariable($first)['VariableAction']);
        $this->assertFalse(@IPS_GetObjectIDByIdent($path . '_item', $this->id));
        $this->assertSame($old, $this->variable($path . '__1'));
        $this->assertSame('23.7', GetValue($old));
        $this->assertSame('Archiv', IPS_GetName($old));
        $this->assertSame($script, IPS_GetVariable($old)['VariableCustomAction']);
        $this->device->RequestAction($path . '__0', 18);
        $this->device->RequestAction($path . '__1', 18);
        $this->assertSame([], $this->device->sent);
        $this->report([$path => [21.5, 23.7]]);
        $this->assertSame([$path . '__0', $path . '__1', $path, $path . '_report_status'], $this->device->writes);
        foreach ([-6, 30.1, 21.55, '21.5'] as $invalid) {
            $this->report([$path => [$invalid]]);
            $this->assertSame('invalid', GetValue($this->variable($path . '_report_status')));
            $this->assertSame(2, GetValue($this->variable($path . '_count')));
        }
        $this->report([$path => [22]]);
        $this->assertSame(22.0, GetValue($first));
        $this->assertSame([$path . '__1' => 'not_reported'], $this->reviewStatuses());
    }

    public function testRecursiveItemsUseFieldTypesAndPayloadOrderWithoutGuessingMeaning(): void
    {
        $this->configure('Neutral', [
            'property'  => 'records', 'name' => 'records', 'type' => 'list', 'access' => 3,
            'item_type' => ['type' => 'composite', 'features' => [
                ['property' => 'id', 'type' => 'text'],
                ['property' => 'color', 'type' => 'composite', 'features' => [
                    ['property'     => 'samples', 'type' => 'list', 'length_max' => 2,
                        'item_type' => ['type' => 'numeric', 'value_step' => 1]],
                    ['property' => 'enabled', 'type' => 'binary', 'value_on' => 'YES', 'value_off' => 'NO']
                ]]
            ]]
        ]);
        $this->selectStatus('records');
        $row = ['color' => ['enabled' => 'YES', 'samples' => [4, 5]], 'id' => 'A'];
        $this->report(['records' => [$row]]);
        $this->assertSame(['records__0__color__enabled', 'records__0__color__samples__0', 'records__0__color__samples__1',
            'records__0__id', 'records', 'records_count', 'records_report_status'], $this->device->writes);
        $this->assertTrue(GetValue($this->variable('records__0__color__enabled')));
        $this->assertSame(json_encode([$row]), GetValue($this->variable('records')));
        $second = $this->variable('records__0__color__samples__1');
        $this->assertSame(5, GetValue($second));
        $this->assertSame('reported', GetValue($this->variable('records_report_status')));
        $this->device->RequestAction('records__0__color__enabled', false);
        $this->assertSame([], $this->device->sent);
        $this->report(['records' => [['color' => ['enabled' => 'NO', 'samples' => [3]]]]]);
        $this->assertFalse(GetValue($this->variable('records__0__color__enabled')));
        $this->assertSame('incomplete', GetValue($this->variable('records_report_status')));
        $this->assertSame(json_encode([$row]), GetValue($this->variable('records')));
        $this->assertSame(5, GetValue($second));
        $this->assertSame(['records__0__color__samples__1' => 'field_missing', 'records__0__id' => 'field_missing'], $this->reviewStatuses());
        foreach ([['enabled' => true], ['samples' => [1, 2, 3]], ['samples' => (object) []]] as $bad) {
            $this->report(['records' => [['color' => $bad + $row['color'], 'id' => 'B']]]);
            $this->assertSame('invalid', GetValue($this->variable('records_report_status')));
        }
    }

    public function testGroupedAndNestedListsHaveIndependentPathsAndStatus(): void
    {
        $matrix = ['type' => 'list', 'property' => 'matrix', 'name' => 'matrix', 'access' => 1,
            'item_type'   => ['type' => 'list', 'item_type' => ['type' => 'binary']]];
        $this->configure(
            'Neutral',
            ['type' => 'switch', 'features' => [$matrix]],
            ['type' => 'composite', 'property' => 'data', 'name' => 'data', 'access' => 1, 'features' => [$matrix]]
        );
        $this->selectStatus('matrix');
        $this->selectStatus('data__matrix');
        $this->report(['matrix' => [[false]], 'data' => ['matrix' => [[true, false]]]]);
        $this->assertFalse(GetValue($this->variable('matrix__0__0')));
        $this->assertTrue(GetValue($this->variable('data__matrix__0__0')));
        $this->assertSame(1, GetValue($this->variable('data__matrix_count')));
        $this->report(['data' => ['other' => 1]]);
        $this->assertSame('reported', $this->device->listState('data__matrix')['status']);
        $this->report(['data' => ['matrix' => []]]);
        $this->assertSame(['data__matrix', 'data__matrix_count', 'data__matrix_report_status'], $this->device->writes);
        $this->assertSame(1, GetValue($this->variable('matrix_count')));
        $this->assertSame(0, GetValue($this->variable('data__matrix_count')));
    }

    public function testUnusableItemSchemasDoNotMaskAnIndependentList(): void
    {
        $items = [
            ['type' => 'binary', 'value_on' => 'Y', 'value_off' => 'Y'],
            ['type' => 'numeric', 'access' => 2],
            ['type' => 'numeric', 'value_step' => 0],
            ['type' => 'enum', 'values' => []],
            ['type' => 'list', 'length_min' => 3, 'length_max' => 1, 'item_type' => ['type' => 'text']],
            ['type' => 'composite', 'features' => array_fill(0, 2, ['type' => 'text', 'property' => 'x'])]
        ];
        foreach ($items as $item) {
            $this->configure('Neutral', self::FAULTS, ['name' => 'other', 'property' => 'other', 'item_type' => $item] + self::FAULTS);
            $this->assertNull($this->device->listState('other'));
            $this->assertSame('unknown', $this->device->listState('faults')['status']);
        }
    }

    public function testDeletedPositionStaysSuppressedAndCanBeRestoredFromCatalog(): void
    {
        $list = ['name' => 'channels', 'property' => 'channels', 'type' => 'list', 'access' => 3,
            'item_type' => ['type' => 'binary', 'value_on' => 'open', 'value_off' => 'closed']];
        $this->configure('Neutral', $list);
        $this->report(['channels' => ['open']]);
        $ident = 'channels__0';
        $id = $this->variable($ident);
        $this->assertTrue(GetValue($id));
        $this->device->RequestAction('ToggleVariableCreation', $ident);
        IPS_DeleteVariable($id);
        $this->report(['channels' => ['closed']]);
        $this->device->RequestAction('RefreshVariableSelection', true);
        $this->report(['channels' => []]);
        $this->device->RequestAction('RefreshVariableSelection', true);
        $this->report(['channels' => ['open']]);
        $this->assertFalse(@IPS_GetObjectIDByIdent($ident, $this->id));
        $this->device->RequestAction('ToggleVariableCreation', $ident);
        $restored = $this->variable($ident);
        $this->assertTrue(GetValue($restored));
        $this->assertSame(0, IPS_GetVariable($restored)['VariableAction']);
        $this->report(['channels' => ['closed']]);
        $this->assertFalse(GetValue($restored));
    }

    public function testSchemaChangeCannotCoerceExistingPositionsOrClaimADeviceCount(): void
    {
        $list = ['name' => 'values', 'property' => 'values', 'type' => 'list', 'access' => 1,
            'item_type' => ['type' => 'numeric', 'value_step' => 1]];
        $parent = ['name' => 'data', 'property' => 'data', 'type' => 'composite', 'access' => 1,
            'features'    => [$list, ['type' => 'numeric', 'name' => 'values_count', 'property' => 'values_count', 'access' => 1]]];
        $this->configure('Neutral', $parent);
        $this->selection();
        $this->device->RequestAction('ToggleVariableCreation', 'data__values_report_status');
        $this->report(['data' => ['values' => [45], 'values_count' => 10]]);
        $slot = $this->variable('data__values__0');
        $status = $this->variable('data__values_report_status');
        $this->assertSame(45, GetValue($slot));
        $this->assertSame(10, GetValue($this->variable('data__values_count')));
        $this->assertSame('reported', GetValue($status));
        $this->report(['data' => ['values_report_status' => 'invalid']]);
        $this->assertSame('reported', GetValue($status));
        $parent['features'][0]['item_type'] = ['type' => 'text'];
        $this->configure('Neutral', $parent);
        $this->report(['data' => ['values' => ['word']]]);
        $this->assertSame('unknown', GetValue($status));
        $this->assertSame($slot, $this->variable('data__values__0'));
        $this->assertSame(45, GetValue($slot));
    }

    private function configureAlarms(): void
    {
        $this->configure('amina S', [
            'name'      => 'alarms', 'property' => 'alarms', 'type' => 'list', 'access' => 5,
            'item_type' => ['type' => 'enum', 'name' => 'alarm', 'access' => 5, 'values' => ['overvoltage']]
        ], [
            'name'     => 'alarm_active', 'property' => 'alarm_active', 'type' => 'binary', 'access' => 1,
            'value_on' => true, 'value_off' => false
        ]);
    }

    private function selection(): array
    {
        return array_column((new ReflectionMethod($this->device, 'BuildVariableSelectionFormValues'))->invoke($this->device), null, 'ident');
    }

    private function selectStatus(string $path): void
    {
        $rows = $this->selection();
        foreach (['_report_status', '_count'] as $suffix) {
            $ident = $path . $suffix;
            $this->assertArrayHasKey($ident, $rows);
            $this->device->RequestAction('ToggleVariableCreation', $ident);
            $this->assertIsInt(@IPS_GetObjectIDByIdent($ident, $this->id));
        }
    }

    private function reviewStatuses(): array
    {
        $scan = $this->scanBoth(['showPayloadOnlyReview' => false]);
        $this->assertSame([], array_column($scan['clearCandidates'], 'ident'));
        $statuses = [];
        foreach ($scan['reviewCandidates'] as $row) {
            $this->assertTrue($row['protected']);
            $statuses[$row['ident']] = $row['listStatus'];
        }
        ksort($statuses);
        return $statuses;
    }

    private function missingFields(): array
    {
        return array_keys($this->reviewStatuses());
    }

    private function scanBoth(array $options = []): array
    {
        $local = StaleVariableCleanupHelper::ScanInstance($this->id, $options);
        $this->assertSame([], $local['errors']);
        $this->assertSame(1, $local['instanceCount']);
        $this->assertSame($local, StaleVariableCleanupHelper::Scan($options + [
            'instanceIDs' => [$this->id],
            'otaIndex'    => ['bridgeID' => $this->inputs()['BridgeID'], 'topic' => [], 'ieee' => [], 'ota' => []]
        ]));
        return $local;
    }

    private function configure(string $model, array ...$exposes): void
    {
        (new ReflectionMethod($this->device, 'WriteAttributeString'))->invoke($this->device, 'Model', $model);
        $this->report(['exposes' => $exposes]);
    }

    private function configureComposite(string $model, string $property, array $fields, int $access = 1): void
    {
        $this->configure($model, self::compositeList($property, $fields, $access));
    }

    private static function compositeList(string $property, array $fields, int $access = 1): array
    {
        $features = [];
        foreach ($fields as $field) {
            $features[] = ['name' => $field, 'property' => $field, 'access' => $access] + ($field === 'days'
                ? ['type' => 'enum', 'values' => ['everyday', 'mon']]
                : ['type' => 'numeric']);
        }
        return [
            'name'      => $property, 'property' => $property, 'type' => 'list', 'access' => $access,
            'item_type' => ['type' => 'composite', 'name' => 'entry', 'features' => $features, 'access' => $access]
        ];
    }

    private function report(array $payload, bool $retained = false): void
    {
        $this->device->writes = [];
        $this->device->ReceiveData(json_encode([
            'Topic'   => 'test/device',
            'Retain'  => $retained,
            'Payload' => bin2hex(json_encode($payload, JSON_THROW_ON_ERROR))
        ], JSON_THROW_ON_ERROR));
    }

    private function inputs(): array
    {
        return $this->device->GetVariableMaintenanceInputs();
    }

    private function variable(string $ident): int
    {
        return IPS_GetObjectIDByIdent($ident, $this->id);
    }
}

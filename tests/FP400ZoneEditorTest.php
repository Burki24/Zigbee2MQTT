<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/FP400AreaBackupCases.php';
include_once __DIR__ . '/fixtures/DiscoveryMqtt5Client/module.php';
include_once __DIR__ . '/../FP400ZoneEditor/module.php';
include_once __DIR__ . '/../Device/module.php';

use PHPUnit\Framework\TestCase;
use Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper;

class FP400MqttRecorder extends DiscoveryMqtt5Client
{
    public array $publications = [];

    public function ForwardData($JSONString)
    {
        $this->publications[] = json_decode($JSONString, true, flags: JSON_THROW_ON_ERROR);
        return '';
    }
}

class FP400ZoneEditorWithClock extends Zigbee2MQTTFP400ZoneEditor
{
    public const PLAN = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a66QAAAAASUVORK5CYII=';
    public array $lastVisualizationState = [];
    public array $lastEditorState = [];
    public string $backupRoot = '';
    public bool $corruptReadBack = false;
    public bool $rejectLabels = false;
    public bool $failReadingFile = false;

    protected function WriteAttributeString(string $Name, string $Value): bool
    {
        return !($this->rejectLabels && $Name === 'ZoneLabels') && parent::WriteAttributeString($Name, $Value);
    }

    protected function ReadNativeZoneBackupFile(string $file): string|false
    {
        if ($this->failReadingFile) {
            throw new RuntimeException('Storage interrupted');
        }
        $bytes = parent::ReadNativeZoneBackupFile($file);
        return $this->corruptReadBack ? substr($bytes, 0, -2) : $bytes;
    }

    protected function GetBackupKernelDirectory(): string
    {
        return $this->backupRoot;
    }

    protected function UpdateVisualizationValue(mixed $value): void
    {
        $this->lastVisualizationState = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        if (isset($this->lastVisualizationState['labels'])) {
            $this->lastEditorState = $this->lastVisualizationState;
        }
        parent::UpdateVisualizationValue($value);
    }

    protected function getTime(): int
    {
        return time();
    }

    protected function ReadFloorPlan(int $media): string
    {
        return $media === 12345 ? self::PLAN : '';
    }
}

class FP400SoftwareDevice extends Zigbee2MQTTDevice
{
    public const OPTION = ['property' => 'software_zones', 'type' => 'list'];
    public bool $failWrite = false;
    public ?Closure $beforeWrite = null;
    public ?Closure $directResult = null;
    public array $softwareZones = [];
    public array $softwareWrites = [];
    public bool $acceptSoftwareWrite = true;

    public array $writes = [];
    public ?string $failedStatusIdent = null;
    public ?Closure $afterStatusWrite = null;
    public int $tileChecks = 0;

    public function listState(string $path = 'native_zones'): ?array
    {
        return $this->GetDynamicListState($path);
    }

    public function GetFP400ZoneState(): array
    {
        $state = parent::GetFP400ZoneState();
        if ($this->directResult !== null && ($state['result']['status'] ?? '') === 'direct') {
            $state['result']['zones'] = ($this->directResult)($state['result']['zones']);
        }
        return $state;
    }

    public function RequestFP400ZoneCommand(string $action, array $request): string
    {
        if ($action === 'write' && $this->beforeWrite !== null) {
            ($this->beforeWrite)();
        }
        return parent::RequestFP400ZoneCommand($action, $request);
    }

    public function Command(string $topic, string $value): bool
    {
        if ($topic === 'set' && $this->failWrite) {
            throw new RuntimeException('Transport interrupted');
        }
        return parent::Command($topic, $value);
    }

    protected function getTime(): int
    {
        return time();
    }

    protected function ShouldForceSensorTile(): bool
    {
        ++$this->tileChecks;
        return parent::ShouldForceSensorTile();
    }

    protected function SetValueDirect(string $ident, mixed $value): void
    {
        $this->writes[] = [$ident, $value];
        parent::SetValueDirect($ident, $value);
    }

    protected function SetValue(string $ident, mixed $value): bool
    {
        $this->writes[] = [$ident, $value];
        if ($ident === $this->failedStatusIdent) {
            return false;
        }
        $written = parent::SetValue($ident, $value);
        if ($written && $this->afterStatusWrite !== null) {
            ($this->afterStatusWrite)($ident);
        }
        return $written;
    }

    protected function LoadFP400SoftwareOptions(): array|bool
    {
        return [
            'model'              => 'FP400',
            'definition_options' => [self::OPTION],
            'ieeeAddr'           => '0x00158d0000000012',
            'options'            => ['software_zones' => $this->softwareZones]
        ];
    }

    protected function WriteFP400SoftwareZones(int $bridge, string $device, array $zones): bool
    {
        $this->softwareWrites[] = [$bridge, $device, $zones];
        if ($this->acceptSoftwareWrite) {
            $this->softwareZones = $zones;
        }
        return true;
    }
}

class FP400ZoneEditorTest extends TestCase
{
    use FP400AreaBackupCases;

    private const DEVICE_MODULE = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const EDITOR_MODULE = '{F341517B-5DB8-461F-8666-26B80633C396}';
    private const MQTT_CLIENT = '{7B0A22DD-3D1D-4812-A178-64F11B37A17D}';
    private const TOPIC = 'room/z2m/Hall/FP400';
    private const IEEE = '0x00158d0000000012';
    private const DIRECT_RESPONSE = 'room/z2m/SymconExtension/response/getFP400Zones/' . self::IEEE;
    private FP400SoftwareDevice $device;
    private Zigbee2MQTTFP400ZoneEditor $editor;
    private FP400MqttRecorder $gateway;
    private int $deviceID;
    private int $editorID;

    protected function setUp(): void
    {
        if (!defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN')) {
            define('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN', 2);
        }
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $gatewayID = $this->createGateway(self::MQTT_CLIENT);
        $this->gateway = IPS\InstanceManager::getInstanceInterface($gatewayID);
        $this->deviceID = IPS\ObjectManager::registerObject(1);
        IPS\InstanceManager::createInstance($this->deviceID, array_replace(
            IPS\ModuleLoader::getModule(self::DEVICE_MODULE),
            ['Class' => FP400SoftwareDevice::class]
        ));
        $this->device = IPS\InstanceManager::getInstanceInterface($this->deviceID);
        IPS_SetProperty($this->deviceID, 'IEEE', '0x00158d0000000012');
        IPS_SetProperty($this->deviceID, 'MQTTBaseTopic', 'room/z2m');
        IPS_SetProperty($this->deviceID, 'MQTTTopic', 'Hall/FP400');
        IPS_ConnectInstance($this->deviceID, $gatewayID);
        IPS_ApplyChanges($this->deviceID);
        $this->device->BUFFER_MQTT_SUSPENDED = false;
        (new ReflectionMethod($this->device, 'WriteAttributeString'))->invoke($this->device, 'Model', 'FP400');
        (new ReflectionMethod($this->device, 'WriteAttributeArray'))->invoke($this->device, 'Exposes', [
            ['property' => 'native_zones', 'type' => 'list', 'access' => 5],
            ['property' => 'native_zone', 'type' => 'composite', 'access' => 2],
            ['property' => 'native_zone_remove', 'type' => 'numeric', 'access' => 2]
        ]);
        $this->editorID = IPS\ObjectManager::registerObject(1);
        IPS\InstanceManager::createInstance($this->editorID, array_replace(
            IPS\ModuleLoader::getModule(self::EDITOR_MODULE),
            ['Class' => FP400ZoneEditorWithClock::class]
        ));
        $this->editor = IPS\InstanceManager::getInstanceInterface($this->editorID);
        $this->editor->backupRoot = sys_get_temp_dir() . '/fp400-' . bin2hex(random_bytes(8));
        IPS_SetProperty($this->editorID, 'DeviceID', $this->deviceID);
        IPS_ApplyChanges($this->editorID);
        $this->gateway->publications = [];
    }

    protected function tearDown(): void
    {
        if (!isset($this->editor) || $this->editor->backupRoot === '') {
            return;
        }
        $root = $this->editor->backupRoot;
        $folder = $root . '/IPSZigbee2MQTT/fp400/' . self::IEEE;
        foreach (glob($folder . '/*.json') ?: [] as $file) {
            unlink($file);
        }
        foreach ([$folder, dirname($folder), dirname($folder, 2), $root] as $path) {
            if (is_dir($path)) {
                rmdir($path);
            }
        }
    }

    public function testRestoreRejectsLostLabelWriteAfterVerifiedSensorChange(): void
    {
        $data = $this->backupDocument();
        $data['zones'][] = ['zone_id' => 3] + $data['zones'][0];
        $request = $this->restoreSelection($data, [], [2, 3]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->restoreRead([]);
        $this->report([$data['zones'][0]]);
        $this->backupAction('CheckZoneCommand');
        $this->editor->rejectLabels = true;
        $result = $this->restoreRead([$data['zones'][0]]);
        $this->assertSame('stopped', $result['phase']);
        $this->assertSame('label_failed', $result['error']);
        $this->assertSame([2 => 'label_failed', 3 => 'waiting'], $result['zones']);
        $this->assertSame([], $this->backupAction('GetZoneEditorState')['labels']);
        $this->assertCount(3, $this->gateway->publications);
    }

    public function testRestoreProtectsNamesOfMissingZonesAndDetectsInterveningLocalEdits(): void
    {
        $data = $this->backupDocument();
        $data['zones'][0]['label'] = '';
        $store = new ReflectionMethod($this->editor, 'WriteAttributeArray');
        $device = $this->device->GetFP400ZoneState()['identity'];
        $store->invoke($this->editor, 'ZoneLabels', ['device' => $device, 'values' => [2 => 'Existing', 7 => 'Keep']]);
        $request = $this->restoreSelection($data, [], [2]);
        $this->assertSame('Existing', $this->editor->lastVisualizationState['comparison']['rows'][0]['localLabel']);
        $this->backupAction('RestoreNativeZones', $request);
        $store->invoke($this->editor, 'ZoneLabels', ['device' => $device, 'values' => [2 => 'Edited', 7 => 'Keep']]);
        $result = $this->restoreRead([]);
        $this->assertSame('labels_changed', $result['error']);
        $this->assertSame([2 => 'Edited', 7 => 'Keep'], $this->backupAction('GetZoneEditorState')['labels']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testRestoreDoesNotOverwriteUnreadableLabelStorage(): void
    {
        $data = $this->backupDocument();
        $request = $this->restoreSelection($data, $data['zones'], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        (new ReflectionMethod($this->editor, 'WriteAttributeString'))->invoke($this->editor, 'ZoneLabels', 'Z2MZ1:broken');
        $reply = $this->restoreRead($data['zones']);
        $this->assertSame('labels_changed', $reply['error']);
        $this->assertSame('Z2MZ1:broken', (new ReflectionMethod($this->editor, 'ReadAttributeString'))->invoke($this->editor, 'ZoneLabels'));
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testRestoreStopsIfAnotherCommandCompletesBetweenReadAndWrite(): void
    {
        $request = $this->restoreSelection($this->backupDocument(), [], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->device->beforeWrite = function (): void
        {
            $state = $this->device->GetFP400ZoneState();
            $this->device->RequestFP400ZoneCommand('read', ['scope' => $state['scope']]);
            $this->report([]);
        };
        $result = $this->restoreRead([]);
        $this->assertSame('stopped', $result['phase']);
        $this->assertSame('refresh', $result['error']);
        $this->assertSame([2 => 'waiting'], $result['zones']);
        $this->assertCount(2, $this->gateway->publications);
    }

    public function testRestoreDoesNotRetryWhenTransportThrows(): void
    {
        $request = $this->restoreSelection($this->backupDocument(), [], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->device->failWrite = true;
        $result = $this->restoreRead([]);
        $this->assertSame('stopped', $result['phase']);
        $this->assertSame('send_failed', $result['error']);
        $this->assertSame([2 => 'unverified'], $result['zones']);
        $this->assertNull($this->device->GetFP400ZoneState()['pending']);
        $this->report([]);
        $this->assertNull($this->device->GetFP400ZoneState()['revision']);
        $this->device->failWrite = false;
        $this->backupAction('CheckZoneCommand');
        $this->assertSame('restore_expired', $this->backupAction('RestoreNativeZones', $request)['status']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testRestoreStatusRecoveryNeverAdvancesCommandsAndOnlyReturnsMatchingReceipt(): void
    {
        $data = $this->backupDocument();
        $request = $this->restoreSelection($data, [], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        $status = ['requestId' => $request['requestId']];
        $this->assertSame('restore_unknown', $this->backupAction('GetNativeRestoreStatus', ['requestId' => 'other'])['status']);
        $this->assertSame('preflight', $this->backupAction('GetNativeRestoreStatus', $status)['phase']);
        $this->restoreRead([]);
        $this->report($data['zones']);
        $this->assertSame('writing', $this->backupAction('GetNativeRestoreStatus', $status)['phase']);
        $this->assertCount(2, $this->gateway->publications);
        $this->backupAction('CheckZoneCommand');
        $result = $this->restoreRead($data['zones']);
        $this->assertSame('done', $result['phase']);
        $this->assertSame($result, $this->backupAction('GetNativeRestoreStatus', $status));
        $this->assertSame('restore_unknown', $this->backupAction('GetNativeRestoreStatus', ['requestId' => 'other'])['status']);
        $this->assertCount(3, $this->gateway->publications);
    }

    public function testRestoreInterruptionKeepsConfirmedStepsAndDiscardsLateConfirmation(): void
    {
        $data = $this->backupDocument();
        $data['zones'][] = ['zone_id' => 3] + $data['zones'][0];
        $data['zones'][] = ['zone_id' => 4] + $data['zones'][0];
        $request = $this->restoreSelection($data, [], [2, 3, 4]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->restoreRead([]);
        $this->report([$data['zones'][0]]);
        $this->backupAction('CheckZoneCommand');
        $this->restoreRead([$data['zones'][0]]);
        IPS_ApplyChanges($this->editorID);
        $this->report(array_slice($data['zones'], 0, 2));
        $this->backupAction('CheckZoneCommand');
        $status = $this->backupAction('GetNativeRestoreStatus', ['requestId' => $request['requestId']]);
        $this->assertSame('restore_interrupted', $status['error']);
        $this->assertSame([2 => 'restored', 3 => 'unverified', 4 => 'waiting'], $status['zones']);
        $this->assertSame([2 => 'Desk'], $this->backupAction('GetZoneEditorState')['labels']);
        $this->assertCount(4, $this->gateway->publications);
    }

    public function testRestoreStopsOnChangedMountingEvenAfterAcknowledgingOriginalWarning(): void
    {
        $data = $this->backupDocument();
        $data['device']['ieee'] = '0x00158d0000000013';
        $this->publishReport(['installation_mode' => 'wall', 'installation_height' => 2100]);
        $request = $this->restoreSelection($data, [], [2]) + ['confirmForeign' => true, 'confirmMounting' => true];
        $this->assertSame('preflight', $this->backupAction('RestoreNativeZones', $request)['phase']);
        $this->publishReport(['installation_height' => 2200]);
        $this->assertSame('refresh', $this->restoreRead([])['error']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testRestoreRequiresAValidDirectVerificationDespiteMatchingMqttReport(): void
    {
        $data = $this->backupDocument();
        $request = $this->restoreSelection($data, [], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->restoreRead([]);
        $this->report($data['zones']);
        $this->backupAction('CheckZoneCommand');
        $id = $this->device->GetFP400ZoneState()['pending']['id'];
        $this->publishReport(['transaction' => $id, 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => $data['zones']], self::DIRECT_RESPONSE, true);
        $this->assertSame($id, $this->device->GetFP400ZoneState()['pending']['id']);
        $result = $this->restoreRead([['zone_id' => 2]]);
        $this->assertSame('invalid_zones', $result['error']);
        $this->assertSame([2 => 'unverified'], $result['zones']);
        $this->assertSame([], $this->backupAction('GetZoneEditorState')['labels']);
        $this->assertCount(3, $this->gateway->publications);
    }

    public function testRestoreRetryUsesFreshComparisonAndPreservesUnselectedState(): void
    {
        $data = $this->backupDocument();
        $data['device']['ieee'] = '0x00158d0000000013';
        $data['device']['name'] = 'Other/Sensor/set';
        $data['zones'][] = ['zone_id' => 3, 'label' => 'Window'] + $data['zones'][0];
        $extra = ['zone_id' => 7] + $data['zones'][0];
        $this->backupAction('SaveSensorPlacement', ['mode' => 'wall', 'media' => 0, 'room' => [4, 5], 'points' => [[0, 0], [1, 0]]]);
        $position = $this->tileState()['placement'];
        $this->assertNotNull($position);
        $target = $this->comparisonTarget($data);
        $this->backupAction('CompareNativeZoneBackup', $target);
        $token = $this->completeComparison([$extra])['comparison']['token'];
        $request = ['token' => $token, 'zones' => [2, 3], 'confirmed' => true, 'confirmForeign' => true, 'labels' => true, 'requestId' => 'attempt-1'];
        $this->backupAction('RestoreNativeZones', $request);
        $this->assertSame('busy', $this->backupAction('SaveSensorPlacement', [])['status']);
        $this->assertSame('busy', $this->backupAction('WriteSoftwareZone', [])['status']);
        $this->restoreRead([$extra]);
        $first = [$extra, $data['zones'][0]];
        $this->report($first);
        $this->backupAction('CheckZoneCommand');
        $this->restoreRead($first);
        $all = [...$first, $data['zones'][1]];
        $this->report($all);
        $this->backupAction('CheckZoneCommand');
        $this->assertSame('refresh', $this->restoreRead($first)['error']);
        $this->assertSame('restore_expired', $this->backupAction('RestoreNativeZones', $request)['status']);
        $this->backupAction('CompareNativeZoneBackup', $target);
        $fresh = $this->completeComparison($first)['comparison'];
        $this->assertSame([[], ['missing'], ['sensor_only']], array_column($fresh['rows'], 'changes'));
        $this->assertSame('restore_expired', $this->backupAction('RestoreNativeZones', $request)['status']);
        $this->gateway->publications = [];
        $this->backupAction('RestoreNativeZones', ['token' => $fresh['token'], 'zones' => [3], 'requestId' => 'attempt-2'] + $request);
        $this->restoreRead($first);
        $this->assertLastPublication('/set', ['native_zone' => \Zigbee2MQTT\FP400Zone::Normalize($data['zones'][1])]);
        $this->report($all);
        $this->backupAction('CheckZoneCommand');
        $this->assertSame('done', $this->restoreRead($all)['phase']);
        $this->assertCount(3, $this->gateway->publications);
        $this->assertSame([2 => 'Desk', 3 => 'Window'], $this->tileState()['labels']);
        $this->assertSame($position, $this->tileState()['placement']);
        $this->assertSame([], $this->device->softwareWrites);
        $this->assertSame('export_ready', $this->backupAction('ExportNativeZoneBackup', $target)['status']);
    }

    public function testRestoreAbortsWhenModelChangesAfterDirectResponse(): void
    {
        $request = $this->restoreSelection($this->backupDocument(), [], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        $id = $this->device->GetFP400ZoneState()['pending']['id'];
        $this->publishReport(['transaction' => $id, 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => []], self::DIRECT_RESPONSE);
        $setModel = new ReflectionMethod($this->device, 'WriteAttributeString');
        $setModel->invoke($this->device, 'Model', 'Other');
        $this->editor->RequestAction('CheckZoneCommand', true);
        $this->assertSame('unavailable', $this->editor->lastVisualizationState['error']);
        $setModel->invoke($this->device, 'Model', 'FP400');
        $this->backupAction('CheckZoneCommand');
        $this->assertCount(1, $this->gateway->publications);
        $this->assertSame([], $this->tileState()['labels']);
    }

    public function testRestoreDoesNotReplayATimerStepAfterAStorageException(): void
    {
        $request = $this->restoreSelection($this->backupDocument(), [], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->editor->failReadingFile = true;
        $result = $this->restoreRead([]);
        $this->assertSame('restore_interrupted', $result['error']);
        $this->editor->failReadingFile = false;
        $this->backupAction('CheckZoneCommand');
        $this->assertCount(1, $this->gateway->publications);
        $this->assertSame([], $this->tileState()['labels']);
    }

    public function testSymconFieldOrderSupportsBackupComparisonAndVerifiedRestore(): void
    {
        // Symcon can sort object fields alphabetically when passing arrays between module instances.
        $this->device->directResult = static function (array $zones): array
        {
            foreach (array_keys($zones) as $i) {
                ksort($zones[$i]);
            }
            return $zones;
        };
        $zones = [
            ['zone_id' => 1, 'mask_hex' => str_repeat('ab', 40), 'enabled' => false],
            ['zone_id' => 5, 'mask_hex' => str_repeat('15', 40), 'enabled' => true]
        ];
        $preview = $this->previewBackup($zones);
        $this->assertSame('backup_ready', $preview['status']);
        $this->assertSame($zones[0] + ['label' => ''], $preview['backup']['zones'][0]);
        $this->assertSame('backup_saved', $this->backupAction('SaveNativeZoneBackup', ['token' => $preview['backup']['token']])['status']);
        $target = $this->backupAction('ListNativeZoneBackups')['items'][0];
        $this->assertTrue($target['valid']);
        $this->backupAction('CompareNativeZoneBackup', $target);
        $current = [$zones[0]];
        $reply = $this->completeComparison($current);
        $this->assertSame('comparison_ready', $reply['status']);
        $this->assertSame([[], ['missing']], array_column($reply['comparison']['rows'], 'changes'));
        $this->backupAction('RestoreNativeZones', [
            'token'     => $reply['comparison']['token'],
            'confirmed' => true,
            'labels'    => false,
            'zones'     => [5],
            'requestId' => 'sorted-fields'
        ]);
        $this->assertSame('writing', $this->restoreRead($current)['phase']);
        $this->assertLastPublication('/set', ['native_zone' => $zones[1]]);
        $this->report($zones);
        $this->assertSame('checking', $this->backupAction('CheckZoneCommand')['phase']);
        $this->assertSame('done', $this->restoreRead($zones)['phase']);
        $this->assertSame('export_ready', $this->backupAction('ExportNativeZoneBackup', $target)['status']);
    }

    public function testSymconFieldOrderStillRejectsAlteredDirectData(): void
    {
        $zone = ['zone_id' => 1, 'mask_hex' => str_repeat('ab', 40), 'enabled' => true];
        foreach ([
            ['mask_hex'   => str_repeat('cd', 40)],
            ['enabled'    => false],
            ['enabled'    => 1],
            ['zone_id'    => 2],
            ['unexpected' => 'extra']
        ] as $changes) {
            $this->device->directResult = static fn (array $zones): array => [$changes + $zones[0]];
            $this->assertSame('invalid_zones', $this->previewBackup([$zone])['status']);
        }
        $this->device->directResult = static fn (array $zones): array => array_reverse($zones);
        $this->assertSame('invalid_zones', $this->previewBackup([$zone, ['zone_id' => 2] + $zone])['status']);
        $this->assertDirectoryDoesNotExist($this->editor->backupRoot . '/IPSZigbee2MQTT');
    }

    public function testRestoreWritesOnlySelectedZonesAndVerifiesEachFullListBeforeCommittingLabels(): void
    {
        $data = $this->backupDocument();
        $zone = $data['zones'][0];
        $data['zones'][] = ['zone_id' => 4, 'label' => 'Window', 'enabled' => false] + $zone;
        $data['zones'][] = ['zone_id' => 5, 'label' => 'Skip'] + $zone;
        $current = [['zone_id' => 4, 'mask_hex' => str_repeat('ac', 40)] + $zone, ['zone_id' => 7] + $zone];
        $request = $this->restoreSelection($data, $current, [4, 2]);
        $reply = $this->backupAction('RestoreNativeZones', $request);
        $this->assertSame('preflight', $reply['phase']);
        $this->assertSame('restore-1', $reply['requestId']);
        $this->assertSame('busy', $this->backupAction('RestoreNativeZones', $request)['status']);
        $this->assertSame('busy', $this->backupAction('RemoveNativeZone', ['zone_id' => 7])['status']);
        $this->assertSame([2 => 'writing', 4 => 'waiting'], $this->restoreRead($current)['zones']);
        $this->assertSame(['native_zone' => \Zigbee2MQTT\FP400Zone::Normalize($zone)], json_decode(hex2bin($this->gateway->publications[1]['Payload']), true));
        $current[] = $zone;
        $this->report($current);
        $this->assertTrue($this->backupAction('GetZoneEditorState')['pending']);
        $this->assertCount(2, $this->gateway->publications);
        $this->assertSame('checking', $this->backupAction('CheckZoneCommand')['phase']);
        $this->assertSame([], $this->backupAction('GetZoneEditorState')['labels']);
        $this->assertSame([2 => 'restored', 4 => 'writing'], $this->restoreRead($current)['zones']);
        $this->assertSame([2 => 'Desk'], $this->backupAction('GetZoneEditorState')['labels']);
        $current[0] = $data['zones'][1];
        $this->report($current);
        $this->assertSame('checking', $this->backupAction('CheckZoneCommand')['phase']);
        $result = $this->restoreRead($current);
        $this->assertSame('done', $result['phase']);
        $this->assertSame([2 => 'restored', 4 => 'restored'], $result['zones']);
        $this->assertSame([2 => 'Desk', 4 => 'Window'], $this->backupAction('GetZoneEditorState')['labels']);
        $this->assertSame('restore_expired', $this->backupAction('RestoreNativeZones', $request)['status']);
        $direct = 'room/z2m/SymconExtension/request/getFP400Zones/' . self::IEEE;
        $this->assertSame([$direct, self::TOPIC . '/set', $direct, self::TOPIC . '/set', $direct], array_column($this->gateway->publications, 'Topic'));
        $this->assertSame([2, 4, 7], array_column($this->device->GetFP400ZoneState()['zones'], 'zone_id'));
    }

    public function testRestoreRequiresACompleteExplicitSelectionAndSeparateWarnings(): void
    {
        $data = $this->backupDocument();
        $data['device']['ieee'] = '0x00158d0000000013';
        $this->publishReport(['installation_mode' => 'wall']);
        $current = [['zone_id' => 8] + $data['zones'][0]];
        $target = $this->comparisonTarget($data);
        foreach ([
            ['zones' => []], ['zones'     => (object) [2]], ['zones' => [2, 2]], ['zones' => [2, 8]], ['zones' => [7]], ['zones' => ['2']],
            ['confirmed' => 1], ['labels' => 1], ['confirmForeign' => false], ['confirmMounting' => 1], ['token' => 'wrong']
        ] as $invalid) {
            $this->backupAction('CompareNativeZoneBackup', $target);
            $comparison = $this->completeComparison($current)['comparison'];
            $request = $invalid + ['token' => $comparison['token'], 'confirmed' => true, 'zones' => [2],
                'labels'                   => true, 'confirmForeign' => true, 'confirmMounting' => true];
            $before = $this->gateway->publications;
            $this->assertSame('restore_expired', $this->backupAction('RestoreNativeZones', $request)['status']);
            $this->assertSame($before, $this->gateway->publications);
        }
    }

    public function testRestoreStopsOnChangedDeviceEvenIfCachedReportMatches(): void
    {
        $data = $this->backupDocument();
        $request = $this->restoreSelection($data, [], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->report([]);
        $this->assertSame('refresh', $this->restoreRead([['zone_id' => 6] + $data['zones'][0]])['error']);
        $this->assertCount(1, $this->gateway->publications);
        $this->assertSame([], $this->backupAction('GetZoneEditorState')['labels']);
    }

    public function testRestoreFinalDisplayUsesDirectSnapshotAfterLateCachedReport(): void
    {
        $data = $this->backupDocument();
        $request = $this->restoreSelection($data, [], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->restoreRead([]);
        $this->report($data['zones']);
        $this->backupAction('CheckZoneCommand');
        // This helper injects a stale empty report immediately after the matching response.
        $this->assertSame('done', $this->completeComparison($data['zones'])['phase']);
        $this->assertSame([], $this->device->GetFP400ZoneState()['zones']);
        $this->assertSame([2], array_column($this->editor->lastEditorState['zones'], 'zone_id'));
        $this->assertSame([2 => 'Desk'], $this->editor->lastEditorState['labels']);
    }

    public function testRestoreRejectsChangedBackupDuringPreflight(): void
    {
        $request = $this->restoreSelection($this->backupDocument(), [], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->editor->corruptReadBack = true;
        $this->assertSame('backup_changed', $this->restoreRead([])['error']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testRestoreKeepsOnlyVerifiedLabelsAndStopsAfterContradictoryDirectRead(): void
    {
        $data = $this->backupDocument();
        $zone = $data['zones'][0];
        $data['zones'][] = ['zone_id' => 3] + $zone;
        $data['zones'][] = ['zone_id' => 4] + $zone;
        $request = $this->restoreSelection($data, [], [2, 3, 4]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->restoreRead([]);
        $this->report([$zone]);
        $this->backupAction('CheckZoneCommand');
        $this->restoreRead([$zone]);
        $this->report([$zone, $data['zones'][1]]);
        $this->backupAction('CheckZoneCommand');
        $reply = $this->restoreRead([$zone]);
        $this->assertSame('stopped', $reply['phase']);
        $this->assertSame([2 => 'restored', 3 => 'unverified', 4 => 'waiting'], $reply['zones']);
        $this->assertSame([2 => 'Desk'], $this->backupAction('GetZoneEditorState')['labels']);
        $this->backupAction('CheckZoneCommand');
        $this->assertCount(5, $this->gateway->publications);
    }

    public function testRestoreNameOnlyNeverWritesTheSensor(): void
    {
        $data = $this->backupDocument();
        $request = $this->restoreSelection($data, $data['zones'], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->assertSame('done', $this->restoreRead($data['zones'])['phase']);
        $this->assertSame([2 => 'Desk'], $this->backupAction('GetZoneEditorState')['labels']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testRestoreCanLeaveExistingNamesUntouched(): void
    {
        $data = $this->backupDocument();
        $zone = ['enabled' => false, 'label' => 'Keep'] + $data['zones'][0];
        $this->report([$zone]);
        $this->backupAction('WriteNativeZone', $zone + ['revision' => $this->device->GetFP400ZoneState()['revision']]);
        $request = $this->restoreSelection($data, [$zone], [2]);
        $this->backupAction('RestoreNativeZones', ['labels' => false] + $request);
        $this->restoreRead([$zone]);
        $this->report($data['zones']);
        $this->backupAction('CheckZoneCommand');
        $this->assertSame('done', $this->restoreRead($data['zones'])['phase']);
        $this->assertSame([2 => 'Keep'], $this->backupAction('GetZoneEditorState')['labels']);
    }

    public function testRestoreRequestsOneReadBackThenStopsOnTimeout(): void
    {
        $data = $this->backupDocument();
        $data['zones'][] = ['zone_id' => 3] + $data['zones'][0];
        $request = $this->restoreSelection($data, [], [2, 3]);
        $this->backupAction('RestoreNativeZones', $request);
        $this->restoreRead([]);
        foreach ([8, 7, -1] as $seconds) {
            $state = $this->device->GetFP400ZoneState();
            $state['pending']['deadline'] = microtime(true) + $seconds;
            (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'FP400ZoneState', json_encode($state));
            $reply = $this->backupAction('CheckZoneCommand');
        }
        $this->assertSame('unconfirmed', $reply['error']);
        $this->assertSame([2 => 'unverified', 3 => 'waiting'], $reply['zones']);
        $this->assertSame(self::TOPIC . '/get', $this->gateway->publications[2]['Topic']);
        $this->assertCount(3, $this->gateway->publications);
        $this->assertSame([], $this->backupAction('GetZoneEditorState')['labels']);
    }

    public function testRestoreDoesNotResumeAfterReconfiguration(): void
    {
        $request = $this->restoreSelection($this->backupDocument(), [], [2]);
        $this->backupAction('RestoreNativeZones', $request);
        IPS_ApplyChanges($this->editorID);
        $this->restoreRead([]);
        $this->assertSame('restore_expired', $this->backupAction('RestoreNativeZones', $request)['status']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testComparisonUsesOnlyTheRequestedSnapshotAndPreservesAllDifferences(): void
    {
        $zone = ['zone_id' => 1, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false];
        $current = [$zone, ['zone_id' => 3] + $zone, ['zone_id' => 4] + $zone, ['zone_id' => 6] + $zone];
        $this->publishReport(['native_zones' => $current, 'installation_mode' => 'wall', 'installation_height' => 2300]);
        $this->backupAction('WriteNativeZone', $zone + ['revision' => $this->device->GetFP400ZoneState()['revision'], 'label' => 'Desk']);
        $saved = $this->backupDocument();
        $saved['device']['ieee'] = '0x00158d0000000013';
        $saved['zones'] = [
            ['zone_id' => 6, 'label' => 'Old'] + $zone,
            ['zone_id' => 4, 'label' => '', 'mask_hex' => str_repeat('AC', 40)] + $zone,
            ['zone_id' => 2, 'label' => 'New'] + $zone,
            ['label' => 'Old', 'enabled' => true, 'mask_hex' => str_repeat('ab', 40)] + $zone
        ];
        $target = $this->comparisonTarget($saved);
        $pending = $this->backupAction('CompareNativeZoneBackup', $target);
        $this->assertSame('comparison_pending', $pending['status']);
        $this->assertSame('busy', $this->backupAction('CompareNativeZoneBackup', $target)['status']);
        $this->assertSame('room/z2m/SymconExtension/request/getFP400Zones/' . self::IEEE, $this->gateway->publications[0]['Topic']);
        $this->report([]);
        $this->publishReport(['transaction' => 'unrelated', 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => []], self::DIRECT_RESPONSE);
        $this->assertNotNull($this->device->GetFP400ZoneState()['pending']);
        $reply = $this->completeComparison($current);
        $this->assertSame('comparison_ready', $reply['status']);
        $this->assertSame('compare-1', $reply['requestId']);
        $comparison = $reply['comparison'];
        $this->assertTrue($comparison['foreign']);
        $this->assertSame(['mode', 'height'], $comparison['mountingChanges']);
        $this->assertSame([1, 2, 3, 4, 6], array_column($comparison['rows'], 'zone_id'));
        $this->assertSame([['mask', 'enabled', 'label'], ['missing'], ['sensor_only'], [], ['label']], array_column($comparison['rows'], 'changes'));
        $this->assertSame('Desk', $comparison['rows'][0]['current']['label']);
        $this->assertSame('Old', $comparison['rows'][0]['saved']['label']);
        $this->assertSame('Desk', $this->tileState()['labels'][1]);
        $this->assertCount(1, $this->gateway->publications);
        $this->assertSame('export_ready', $this->backupAction('ExportNativeZoneBackup', $target)['status']);
    }

    public function testComparisonChecksDirectionIndependentlyOfMarkerDistanceAndRejectsChangedScope(): void
    {
        $data = $this->backupDocument();
        $data['mounting']['direction'] = [0.25, 0];
        $target = $this->comparisonTarget($data);
        $placement = ['mode' => 'wall', 'media' => 0, 'room' => [4, 5]];
        $this->backupAction('SaveSensorPlacement', $placement + ['points' => [[0, 0], [1, 0]]]);
        $this->backupAction('CompareNativeZoneBackup', $target);
        $first = $this->completeComparison([])['comparison'];
        $this->assertSame([], $first['mountingChanges']);
        $this->assertContains('height', $first['mountingUnknown']);
        $this->assertSame(['missing'], $first['rows'][0]['changes']);
        $this->backupAction('SaveSensorPlacement', $placement + ['points' => [[1, 0], [0, 0]]]);
        $this->backupAction('CompareNativeZoneBackup', $target);
        $this->assertSame(['direction'], $this->completeComparison([])['comparison']['mountingChanges']);
        $this->backupAction('CompareNativeZoneBackup', $target);
        IPS_SetProperty($this->deviceID, 'IEEE', '0x00158d0000000013');
        IPS_ApplyChanges($this->deviceID);
        $reply = $this->backupAction('CheckZoneCommand');
        $this->assertSame('unavailable', $reply['status']);
        $this->assertArrayNotHasKey('comparison', $reply);
    }

    public function testComparisonRejectsStaleFilesBeforeAndDuringRead(): void
    {
        $target = $this->comparisonTarget($this->backupDocument());
        $this->assertSame('backup_changed', $this->backupAction('CompareNativeZoneBackup', ['digest' => 'other'] + $target)['status']);
        $this->assertSame([], $this->gateway->publications);
        $this->assertSame('comparison_pending', $this->backupAction('CompareNativeZoneBackup', $target)['status']);
        $file = $this->editor->backupRoot . '/IPSZigbee2MQTT/fp400/' . self::IEEE . '/' . $target['id'] . '.json';
        file_put_contents($file, 'changed');
        $reply = $this->completeComparison([]);
        $this->assertSame('backup_changed', $reply['status']);
        $this->assertArrayNotHasKey('comparison', $reply);
        $this->assertSame('backup_invalid', $this->backupAction('CompareNativeZoneBackup', ['digest' => hash('sha256', 'changed')] + $target)['status']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testComparisonHandlesEmptyListsFailuresAndRetriesWithoutFallingBackToCache(): void
    {
        $target = $this->comparisonTarget(['zones' => []] + $this->backupDocument());
        $this->backupAction('CompareNativeZoneBackup', $target);
        $this->assertSame([], $this->completeComparison([])['comparison']['rows']);
        $this->backupAction('CompareNativeZoneBackup', $target);
        $this->assertSame('invalid_zones', $this->completeComparison([['zone_id' => 9]])['status']);
        $this->backupAction('CompareNativeZoneBackup', $target);
        $state = $this->device->GetFP400ZoneState();
        $state['pending']['deadline'] = 1;
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'FP400ZoneState', json_encode($state));
        $this->assertSame('unconfirmed', $this->backupAction('CheckZoneCommand')['status']);
        $this->backupAction('CompareNativeZoneBackup', $target);
        $this->assertSame('comparison_ready', $this->completeComparison([])['status']);
        $this->assertCount(4, $this->gateway->publications);
        foreach ($this->gateway->publications as $message) {
            $this->assertStringContainsString('/request/getFP400Zones/', $message['Topic']);
        }
    }

    public function testBackupManagementExportsImportsAndDeletesOnlyTheConfirmedFile(): void
    {
        $preview = $this->previewBackup([['zone_id' => 2, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false]]);
        $this->backupAction('SaveNativeZoneBackup', ['token' => $preview['backup']['token'], 'comment' => 'Vor Update 🏡']);
        $list = $this->backupAction('ListNativeZoneBackups', ['requestId' => 'test-1']);
        $this->assertSame('backups', $list['statusMode']);
        $this->assertSame('test-1', $list['requestId']);
        $this->assertSame(1, $list['total']);
        $row = $list['items'][0];
        $this->assertSame('Vor Update 🏡', $row['comment']);
        $this->assertSame(1, $row['count']);
        $this->assertArrayNotHasKey('zones', $row);
        $target = ['id' => $row['id'], 'digest' => $row['digest']];
        $export = $this->backupAction('ExportNativeZoneBackup', $target);
        $this->assertSame('export_ready', $export['status']);
        $file = $this->editor->backupRoot . '/IPSZigbee2MQTT/fp400/' . self::IEEE . '/' . $row['id'] . '.json';
        $this->assertSame(file_get_contents($file), $export['content']);
        $import = $this->backupAction('PreviewNativeZoneImport', ['content' => $export['content']]);
        $this->assertSame('import_ready', $import['status']);
        $this->assertSame($preview['backup']['zones'], $import['preview']['zones']);
        $token = ['token' => $import['preview']['token']];
        $this->assertSame('backup_duplicate', $this->backupAction('ImportNativeZoneBackup', $token)['status']);
        $this->assertSame('delete_unconfirmed', $this->backupAction('DeleteNativeZoneBackup', $target)['status']);
        $this->assertFileExists($file);
        $this->assertSame('backup_deleted', $this->backupAction('DeleteNativeZoneBackup', $target + ['confirmed' => true])['status']);
        $this->assertFileDoesNotExist($file);
        $import = $this->backupAction('PreviewNativeZoneImport', ['content' => $export['content']]);
        $this->assertFileDoesNotExist($file);
        $token = ['token' => $import['preview']['token']];
        $this->assertSame('backup_imported', $this->backupAction('ImportNativeZoneBackup', $token)['status']);
        $this->assertSame('backup_expired', $this->backupAction('ImportNativeZoneBackup', $token)['status']);
        $copy = $this->backupAction('ListNativeZoneBackups')['items'][0];
        $this->assertNotSame($row['id'], $copy['id']);
        $this->assertSame($export['content'], $this->backupAction('ExportNativeZoneBackup', $copy)['content']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testBackupImportChecksSchemaEvenWithValidChecksumAndRejectsOversizedFiles(): void
    {
        $data = $this->backupDocument();
        $this->assertSame('import_ready', $this->backupAction('PreviewNativeZoneImport', ['content' => $this->backupJson($data)])['status']);
        $invalid = [
            ['version' => 2], ['format'                                            => 'unknown'], ['created' => '2026-02-31T14:00:00+01:00'],
            ['mqtt_topic' => 'other'], ['comment'                                  => str_repeat('x', 201)], ['zones' => (object) []],
            ['zones' => (object) $data['zones']], ['zones'                         => array_merge($data['zones'], $data['zones'])],
            ['device' => ['model' => 'other'] + $data['device']], ['device'        => ['ieee' => '../sensor'] + $data['device']],
            ['mounting' => ['mode' => 'invalid'] + $data['mounting']], ['mounting' => ['direction' => [0, 0]] + $data['mounting']]
        ];
        foreach (['zone_id' => 9, 'enabled' => 1, 'label' => [], 'mask_hex' => str_repeat('0', 80), 'unknown' => true] as $key => $value) {
            $invalid[] = ['zones' => [[$key => $value] + $data['zones'][0]]];
        }
        foreach ($invalid as $changes) {
            $reply = $this->backupAction('PreviewNativeZoneImport', ['content' => $this->backupJson($changes + $data)]);
            $this->assertSame('backup_invalid', $reply['status'], json_encode($changes));
        }
        $valid = $this->backupJson($data);
        $duplicate = str_replace('"label":"Desk"', '"label":"Other","label":"Desk"', $valid);
        foreach (['{', '[]', $duplicate, str_replace('Desk', 'Hall', $valid), str_repeat(' ', 32768) . $valid] as $content) {
            $this->assertSame('backup_invalid', $this->backupAction('PreviewNativeZoneImport', ['content' => $content])['status']);
        }
        $this->assertDirectoryDoesNotExist($this->editor->backupRoot . '/IPSZigbee2MQTT');
        $this->assertSame([], $this->gateway->publications);
    }

    public function testBackupImportRejectsReplacedPreviewsAndChangedDeviceScope(): void
    {
        $data = $this->backupDocument();
        $data['comment'] = 'Test: "enabled": true, path \\';
        $first = $this->backupAction('PreviewNativeZoneImport', ['content' => $this->backupJson($data)]);
        $data['comment'] = str_repeat('ä', 200);
        $data['zones'] = [];
        for ($i = 1; $i <= 8; ++$i) {
            $data['zones'][] = ['zone_id' => $i, 'mask_hex' => str_repeat('a1', 40), 'enabled' => true, 'label' => str_repeat('ü', 40)];
        }
        $json = $this->backupJson($data);
        $this->assertGreaterThan(4096, strlen($json));
        $second = $this->backupAction('PreviewNativeZoneImport', ['content' => $json]);
        $this->assertSame('import_ready', $second['status']);
        $this->assertSame('backup_expired', $this->backupAction('ImportNativeZoneBackup', ['token' => $first['preview']['token']])['status']);
        IPS_SetProperty($this->deviceID, 'IEEE', '0x00158d0000000013');
        IPS_ApplyChanges($this->deviceID);
        $this->assertSame('backup_expired', $this->backupAction('ImportNativeZoneBackup', ['token' => $second['preview']['token'], 'confirmForeign' => true])['status']);
        $this->assertDirectoryDoesNotExist($this->editor->backupRoot . '/IPSZigbee2MQTT');
        $this->assertSame([], $this->gateway->publications);
    }

    public function testBackupForeignAndEmptyImportRequiresBothApprovalsAndPreservesSourceIdentity(): void
    {
        $data = $this->backupDocument();
        $data['device']['ieee'] = '0x00158d0000000013';
        $data['zones'] = [];
        $reply = $this->backupAction('PreviewNativeZoneImport', ['content' => $this->backupJson($data)]);
        $this->assertTrue($reply['preview']['foreign']);
        $request = ['token' => $reply['preview']['token']];
        $this->assertSame('foreign_unconfirmed', $this->backupAction('ImportNativeZoneBackup', $request + ['confirmForeign' => 1])['status']);
        $request['confirmForeign'] = true;
        $this->assertSame('backup_empty', $this->backupAction('ImportNativeZoneBackup', $request)['status']);
        $this->assertSame(0, $this->backupAction('ListNativeZoneBackups')['total']);
        $this->assertSame('backup_imported', $this->backupAction('ImportNativeZoneBackup', $request + ['confirmEmpty' => true])['status']);
        $row = $this->backupAction('ListNativeZoneBackups')['items'][0];
        $this->assertTrue($row['foreign']);
        $export = $this->backupAction('ExportNativeZoneBackup', $row);
        $this->assertSame($data['device'], json_decode($export['content'], true)['device']);
        $this->assertDirectoryDoesNotExist($this->editor->backupRoot . '/IPSZigbee2MQTT/fp400/' . $data['device']['ieee']);
        $this->assertSame([], $this->gateway->publications);
    }

    public function testBackupPagesSortByCreationTimeAndRejectChangedOrUnsafeTargets(): void
    {
        $data = $this->backupDocument();
        for ($i = 1; $i <= 11; ++$i) {
            $data['created'] = sprintf('2026-11-%02dT12:00:00+01:00', $i);
            $reply = $this->backupAction('PreviewNativeZoneImport', ['content' => $this->backupJson($data)]);
            $this->assertSame('backup_imported', $this->backupAction('ImportNativeZoneBackup', ['token' => $reply['preview']['token']])['status']);
        }
        $page = $this->backupAction('ListNativeZoneBackups');
        $this->assertSame(2, $page['pages']);
        $this->assertCount(10, $page['items']);
        $this->assertSame($data['created'], $page['items'][0]['created']);
        $last = $this->backupAction('ListNativeZoneBackups', ['page' => 99]);
        $this->assertCount(1, $last['items']);
        $row = $last['items'][0];
        $this->assertSame('2026-11-01T12:00:00+01:00', $row['created']);
        $folder = $this->editor->backupRoot . '/IPSZigbee2MQTT/fp400/' . self::IEEE;
        $file = $folder . '/' . $row['id'] . '.json';
        foreach (['../' . self::IEEE . '/' . $row['id'], $file, 'x', []] as $id) {
            $this->assertSame('backup_changed', $this->backupAction('DeleteNativeZoneBackup', ['id' => $id, 'confirmed' => true] + $row)['status']);
        }
        file_put_contents($file, 'broken');
        $this->assertSame('backup_changed', $this->backupAction('DeleteNativeZoneBackup', $row + ['confirmed' => true])['status']);
        $this->assertFileExists($file);
        $damaged = $this->backupAction('ListNativeZoneBackups', ['page' => 2])['items'][0];
        $this->assertFalse($damaged['valid']);
        $this->assertSame('backup_invalid', $this->backupAction('ExportNativeZoneBackup', $damaged)['status']);
        $this->assertSame('backup_deleted', $this->backupAction('DeleteNativeZoneBackup', $damaged + ['confirmed' => true])['status']);
        $this->assertSame(10, $this->backupAction('ListNativeZoneBackups')['total']);
        $this->assertSame([], $this->gateway->publications);
    }

    public function testBackupPersistsOnlyTheConfirmedDirectPreviewAndKeepsEarlierFiles(): void
    {
        $zone = ['zone_id' => 3, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false];
        $this->publishReport(['native_zones' => [$zone], 'installation_mode' => 'wall', 'side_installation' => 'left_corner',
            'installation_height'            => 2300, 'update' => ['installed_version' => 123], 'occupancy' => true]);
        $this->backupAction('WriteNativeZone', $zone + ['revision' => $this->device->GetFP400ZoneState()['revision'], 'label' => 'Fenster']);
        $this->backupAction('SaveSensorPlacement', ['mode' => 'wall', 'media' => 0, 'room' => [4, 5], 'points' => [[0, 0], [1, 0]]]);
        $folder = $this->editor->backupRoot . '/IPSZigbee2MQTT/fp400/' . self::IEEE;
        $preview = $this->previewBackup([$zone]);
        $this->assertSame('backup_ready', $preview['status']);
        $this->assertSame([$zone + ['label' => 'Fenster']], $preview['backup']['zones']);
        $this->assertDirectoryDoesNotExist($folder);
        $this->report([]);
        $request = ['token' => $preview['backup']['token'], 'comment' => ' Küche 🌿 ', 'zones' => [], 'ieee' => '../', 'path' => '../'];
        $this->assertSame('backup_saved', $this->backupAction('SaveNativeZoneBackup', $request)['status']);
        $this->assertSame('backup_expired', $this->backupAction('SaveNativeZoneBackup', $request)['status']);
        $files = glob($folder . '/*.json');
        $this->assertCount(1, $files);
        $bytes = file_get_contents($files[0]);
        $data = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Zigbee2MQTT.FP400.NativeZones', $data['format']);
        $this->assertSame(1, $data['version']);
        $this->assertSame(self::IEEE, $data['device']['ieee']);
        $this->assertSame('FP400', $data['device']['model']);
        $this->assertSame(123, $data['device']['firmware']);
        $this->assertSame('wall', $data['mounting']['mode']);
        $this->assertSame('left_corner', $data['mounting']['side']);
        $this->assertSame(2300, $data['mounting']['height']);
        $this->assertSame([1, 0], $data['mounting']['direction']);
        $this->assertSame('Küche 🌿', $data['comment']);
        $this->assertSame($preview['backup']['zones'], $data['zones']);
        $this->assertNotFalse(strtotime($data['created']));
        $this->assertSame(['format', 'version', 'created', 'comment', 'device', 'mounting', 'zones', 'checksum'], array_keys($data));
        $checksum = array_pop($data);
        $this->assertSame(hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)), $checksum);
        $next = $this->previewBackup([]);
        $save = ['token' => $next['backup']['token']];
        $this->assertSame('backup_empty', $this->backupAction('SaveNativeZoneBackup', $save)['status']);
        $this->assertCount(1, glob($folder . '/*.json'));
        $this->assertSame('backup_saved', $this->backupAction('SaveNativeZoneBackup', $save + ['confirmEmpty' => true])['status']);
        $this->assertCount(2, glob($folder . '/*.json'));
        $this->assertSame($bytes, file_get_contents($files[0]));
        $this->assertCount(2, $this->gateway->publications);
    }

    public function testBackupReadBackFailureRemovesOnlyTheNewFileAndAllowsRetry(): void
    {
        $zones = [];
        for ($i = 8; $i > 0; --$i) {
            $zones[] = ['zone_id' => $i, 'mask_hex' => str_repeat('AB', 40), 'enabled' => $i % 2 === 0];
        }
        $first = $this->previewBackup($zones);
        $this->assertSame(range(1, 8), array_column($first['backup']['zones'], 'zone_id'));
        $this->assertSame('backup_saved', $this->backupAction('SaveNativeZoneBackup', ['token' => $first['backup']['token']])['status']);
        $pattern = $this->editor->backupRoot . '/IPSZigbee2MQTT/fp400/' . self::IEEE . '/*.json';
        $original = glob($pattern);
        $this->assertCount(1, $original);
        $second = $this->previewBackup($zones);
        $request = ['token' => $second['backup']['token']];
        $this->editor->corruptReadBack = true;
        $this->assertSame('backup_failed', $this->backupAction('SaveNativeZoneBackup', $request)['status']);
        $this->assertSame($original, glob($pattern));
        $this->editor->corruptReadBack = false;
        $this->assertSame('backup_saved', $this->backupAction('SaveNativeZoneBackup', $request)['status']);
        $this->assertCount(2, glob($pattern));
    }

    public function testBackupRejectsInvalidOrStaleConfirmationsAndFailedStorage(): void
    {
        $zone = ['zone_id' => 1, 'mask_hex' => str_repeat('ac', 40), 'enabled' => true];
        $preview = $this->previewBackup([$zone]);
        $request = ['token' => $preview['backup']['token']];
        $this->assertSame('backup_expired', $this->backupAction('SaveNativeZoneBackup', ['token' => 'fake'])['status']);
        foreach (["a\nb", str_repeat('ä', 201), []] as $comment) {
            $this->assertSame('invalid_comment', $this->backupAction('SaveNativeZoneBackup', $request + ['comment' => $comment])['status']);
        }
        $blocked = $this->editor->backupRoot . '/IPSZigbee2MQTT';
        file_put_contents($blocked, 'unchanged');
        try {
            $this->assertSame('backup_failed', $this->backupAction('SaveNativeZoneBackup', $request)['status']);
            $this->assertSame('unchanged', file_get_contents($blocked));
        } finally {
            unlink($blocked);
        }
        $second = $this->previewBackup([$zone]);
        $this->assertSame('backup_expired', $this->backupAction('SaveNativeZoneBackup', $request)['status']);
        IPS_SetProperty($this->deviceID, 'IEEE', '0x00158d0000000013');
        IPS_ApplyChanges($this->deviceID);
        $this->assertSame('backup_expired', $this->backupAction('SaveNativeZoneBackup', ['token' => $second['backup']['token']])['status']);
        $this->assertDirectoryDoesNotExist($blocked);
    }

    public function testBackupDoesNotAcceptInvalidRepliesTimeoutsOrConcurrentWrites(): void
    {
        $zone = ['zone_id' => 1, 'mask_hex' => str_repeat('ac', 40), 'enabled' => true];
        $failed = $this->previewBackup([$zone, $zone]);
        $this->assertSame('invalid_zones', $failed['status']);
        $this->assertArrayNotHasKey('backup', $failed);
        $this->backupAction('PreviewNativeZoneBackup');
        $state = $this->device->GetFP400ZoneState();
        $state['pending']['deadline'] = 1;
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'FP400ZoneState', json_encode($state));
        $this->assertSame('unconfirmed', $this->backupAction('CheckZoneCommand')['status']);
        $this->assertSame('backup_expired', $this->backupAction('SaveNativeZoneBackup', ['confirmEmpty' => true])['status']);
        $this->assertCount(2, $this->gateway->publications);
        $this->assertTrue($this->backupAction('ReadNativeZones')['pending']);
        $this->report([]);
        $read = $this->backupAction('CheckZoneCommand');
        $this->assertTrue($this->backupAction('WriteNativeZone', $zone + ['revision' => $read['revision']])['pending']);
        $this->assertSame('busy', $this->backupAction('PreviewNativeZoneBackup')['status']);
        $this->assertSame('busy', $this->backupAction('SaveNativeZoneBackup')['status']);
        $this->assertCount(4, $this->gateway->publications);
        $this->assertDirectoryDoesNotExist($this->editor->backupRoot . '/IPSZigbee2MQTT');
    }

    public function testQueuedMqttZonesCannotCompleteALaterRead(): void
    {
        $this->report([]);
        (new ReflectionMethod($this->device, 'RegisterVariableBoolean'))->invoke($this->device, 'occupancy', 'Occupancy');
        $scope = $this->device->GetFP400ZoneState()['scope'];
        $this->device->afterStatusWrite = function () use ($scope): void
        {
            $this->device->afterStatusWrite = null;
            $this->publishReport(['native_zones' => [], 'occupancy' => false]);
            $this->device->RequestFP400ZoneCommand('read', ['scope' => $scope]);
        };
        $this->publishReport(['occupancy' => true]);
        $this->assertSame('read', $this->device->GetFP400ZoneState()['pending']['action'] ?? null);
        $this->assertFalse(GetValue(IPS_GetObjectIDByIdent('occupancy', $this->deviceID)));
        $this->report([]);
        $this->assertNull($this->device->GetFP400ZoneState()['pending']);
    }

    public function testQueuedMqttZonesCannotReplaceANewerDirectResult(): void
    {
        $this->report([]);
        (new ReflectionMethod($this->device, 'RegisterVariableBoolean'))->invoke($this->device, 'occupancy', 'Occupancy');
        $zone = ['zone_id' => 3, 'mask_hex' => str_repeat('ab', 40), 'enabled' => false];
        $id = $this->requestDirectRead();
        $this->device->afterStatusWrite = function () use ($id, $zone): void
        {
            $this->device->afterStatusWrite = null;
            $this->publishReport(['native_zones' => [], 'occupancy' => false]);
            $this->publishReport(['transaction' => $id, 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => [$zone]], self::DIRECT_RESPONSE);
        };
        $this->publishReport(['occupancy' => true]);
        $this->assertSame([$zone], $this->device->GetFP400ZoneState()['zones']);
        $this->assertTrue($this->device->listState()['valid']);
        $this->assertFalse(GetValue(IPS_GetObjectIDByIdent('occupancy', $this->deviceID)));
    }

    public function testDirectReadOnlyAcceptsItsExtensionReplyAndKeepsTheVerifiedListSeparate(): void
    {
        $zone = ['zone_id' => 3, 'mask_hex' => str_repeat('ab', 40), 'enabled' => false];
        $this->report([]);
        $id = $this->requestDirectRead();
        $state = $this->device->GetFP400ZoneState();
        $this->assertSame('busy', $this->device->RequestFP400ZoneCommand('read', ['scope' => $state['scope']]));
        $reply = ['transaction' => $id, 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => [$zone]];
        $this->publishReport(['occupancy' => true, 'native_zones' => []]);
        $this->publishReport($reply, self::DIRECT_RESPONSE, true);
        $this->publishReport($reply, self::DIRECT_RESPONSE . '1');
        $this->publishReport(['transaction' => 'unrelated'] + $reply, self::DIRECT_RESPONSE);
        $this->publishReport(['ieee_address' => '0x00158d0000000021'] + $reply, self::DIRECT_RESPONSE);
        $this->assertSame($id, $this->device->GetFP400ZoneState()['pending']['id']);
        $this->publishReport($reply, self::DIRECT_RESPONSE);
        $state = $this->device->GetFP400ZoneState();
        $this->assertNull($state['pending']);
        $this->assertSame($id, $state['result']['id']);
        $this->assertSame('direct', $state['result']['status']);
        $this->assertSame([$zone], $state['result']['zones']);
        $this->assertSame($state['revision'], $state['result']['revision']);
        $this->assertArrayNotHasKey('transaction', $this->device->GetVariableMaintenanceInputs()['LatestPayload']);
        $this->report([]);
        $this->assertSame($state['result'], $this->device->GetFP400ZoneState()['result']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testDirectReadRequiresTheConfiguredDeviceAndRejectsChangedScope(): void
    {
        $id = $this->requestDirectRead();
        $scope = $this->device->GetFP400ZoneState()['scope'];
        IPS_SetProperty($this->deviceID, 'MQTTTopic', 'Hall/NewFP400');
        IPS_ApplyChanges($this->deviceID);
        $this->publishReport(['transaction' => $id, 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => []], self::DIRECT_RESPONSE);
        $this->assertNull($this->device->GetFP400ZoneState()['revision']);
        $this->assertSame('unavailable', $this->device->RequestFP400ZoneCommand('read_direct', ['scope' => $scope]));
        IPS_SetProperty($this->deviceID, 'IEEE', '');
        IPS_ApplyChanges($this->deviceID);
        $state = $this->device->GetFP400ZoneState();
        $this->assertSame('unavailable', $this->device->RequestFP400ZoneCommand('read_direct', ['scope' => $state['scope']]));
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testDirectReadDoesNotTurnFailuresOrMalformedResponsesIntoEmptyZones(): void
    {
        $zone = ['zone_id' => 3, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false];
        $this->report([$zone]);
        foreach ([
            [['status' => 'error', 'error' => 'read_failed'], 'read_failed'],
            [['status' => 'error', 'error' => 'unavailable'], 'unavailable'],
            [['status' => 'ok'], 'invalid_zones'],
            [['status' => 'ok', 'native_zones' => (object) []], 'invalid_zones'],
            [['status' => 'ok', 'native_zones' => (object) [$zone]], 'invalid_zones'],
            [['status' => 'ok', 'native_zones' => [$zone, $zone]], 'invalid_zones'],
            [['status' => 'ok', 'native_zones' => [['mask_hex' => str_repeat('0', 80)] + $zone]], 'invalid_zones'],
            [['status' => 'ok', 'native_zones' => [], 'error' => 'invalid_zones'], 'invalid_zones'],
            [['status' => 'ok', 'native_zones' => [['zone_id' => 1]]], 'invalid_zones'],
            [['status' => 'ok', 'native_zones' => []], 'direct']
        ] as [$reply, $expected]) {
            $id = $this->requestDirectRead();
            $this->publishReport($reply + ['transaction' => $id, 'ieee_address' => self::IEEE], self::DIRECT_RESPONSE);
            $state = $this->device->GetFP400ZoneState();
            $this->assertNull($state['pending']);
            $this->assertSame($expected, $state['result']['status']);
            $this->assertSame($expected === 'direct' ? [] : null, $state['result']['zones'] ?? null);
            $this->assertSame($expected === 'direct' ? [] : [$zone], $state['zones']);
            $this->assertSame($expected === 'direct', $state['revision'] !== null);
        }
    }

    public function testDirectReadTimeoutAndRetryNeverFallBackToDeviceStatus(): void
    {
        $id = $this->requestDirectRead();
        $state = $this->device->GetFP400ZoneState();
        $state['pending']['deadline'] = microtime(true) + 2;
        $set = new ReflectionMethod($this->device, 'SetBuffer');
        $set->invoke($this->device, 'FP400ZoneState', json_encode($state));
        $this->assertFalse($this->device->VerifyPendingFP400ZoneCommand($state['scope'], $id));
        $state['pending']['deadline'] = 1;
        $set->invoke($this->device, 'FP400ZoneState', json_encode($state));
        $this->assertSame('unconfirmed', $this->device->GetFP400ZoneState()['result']['status']);
        $retry = $this->requestDirectRead();
        $this->publishReport(['transaction' => $id, 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => []], self::DIRECT_RESPONSE);
        $this->report([]);
        $this->assertSame($retry, $this->device->GetFP400ZoneState()['pending']['id']);
        $this->assertCount(2, $this->gateway->publications);
    }

    public function testDynamicListTracksOnlySupportedListsAndKeepsMqttPositionsSeparate(): void
    {
        $this->assertNull($this->device->listState('samples'));
        $initial = $this->device->listState();
        $this->assertFalse($initial['valid']);
        $this->assertNull($initial['confirmedAt']);
        $this->assertNull($initial['mqttSlots']);
        $this->assertSame(array_fill(1, 8, 'unknown'), $initial['presence']);

        $a = ['zone_id' => 2, 'mask_hex' => str_repeat('aa', 40), 'enabled' => true];
        $b = ['zone_id' => 7, 'mask_hex' => str_repeat('bb', 40), 'enabled' => false];
        $this->report([$b, $a]);
        $reported = $this->device->listState();
        $this->assertSame('mqtt', $reported['source']);
        $this->assertFalse($reported['valid']);
        $this->assertSame([7, 2], array_column($reported['mqttSlots'], 'id'));
        $this->assertSame(['zone_id', 'mask_hex', 'enabled'], $reported['mqttSlots'][0]['fields']);
        $this->assertSame([2, 7], $reported['ids']);
        $this->assertSame('unknown', $reported['presence'][2]);
        $this->assertStringNotContainsString($b['mask_hex'], json_encode($reported));
        $this->assertArrayNotHasKey('listState', $this->device->GetFP400ZoneState());

        $this->confirmList([$a, $b]);
        $confirmed = $this->device->listState();
        $this->assertTrue($confirmed['valid']);
        $this->assertSame('direct', $confirmed['source']);
        $this->assertGreaterThan(0, $confirmed['confirmedAt']);
        $this->assertTrue($confirmed['mqttMatches']);
        $this->assertSame('present', $confirmed['presence'][7]);
        $this->assertSame('absent', $confirmed['presence'][1]);
        $this->assertSame($reported['mqttSlots'], $confirmed['mqttSlots']);

        $this->report([$a, $b]);
        $reordered = $this->device->listState();
        $this->assertSame([2, 7], array_column($reordered['mqttSlots'], 'id'));
        $this->assertTrue($reordered['valid']);
        $this->assertSame($confirmed['confirmedAt'], $reordered['confirmedAt']);
        $this->assertSame($confirmed['presence'], $reordered['presence']);
    }

    public function testTargetObservationsCannotConfirmOrInvalidateNativeZoneBackups(): void
    {
        $exposes = $this->device->GetVariableMaintenanceInputs()['Exposes'];
        $exposes[] = [
            'property'  => 'targets',
            'type'      => 'list',
            'access'    => 1,
            'item_type' => [
                'type'     => 'composite', 'access' => 1,
                'features' => array_map(static fn (string $field): array => [
                    'type' => 'numeric', 'property' => $field, 'access' => 1
                ], ['id', 'x', 'y', 'zone'])
            ]
        ];
        (new ReflectionMethod($this->device, 'WriteAttributeArray'))->invoke($this->device, 'Exposes', $exposes);
        $zone = ['zone_id' => 1, 'mask_hex' => str_repeat('ac', 40), 'enabled' => true];
        $this->publishReport(['native_zones' => [$zone], 'targets' => []]);
        $this->assertFalse($this->device->listState()['valid']);
        $this->assertSame('reported', $this->device->listState('targets')['status']);
        $this->confirmList([$zone]);
        $confirmed = $this->device->listState();
        $this->assertTrue($confirmed['valid']);
        $this->assertSame('confirmed', $confirmed['status']);
        $this->assertSame('zone_id', $confirmed['identity']);
        $this->device->writes = [];
        $this->gateway->publications = [];
        $this->publishReport(['targets' => [['id' => 2, 'x' => 10, 'y' => 25]]]);
        $this->assertSame(['targets__0__id', 'targets__0__x', 'targets__0__y'], array_column($this->device->writes, 0));
        $this->assertSame($confirmed, $this->device->listState());
        $lists = $this->device->GetVariableMaintenanceInputs()['DynamicLists'];
        $this->assertSame(1, $lists['native_zones']['count']);
        $this->assertSame('incomplete', $lists['targets']['status']);
        $this->assertSame(1, $lists['targets']['reportedCount']);
        $this->assertArrayNotHasKey('count', $lists['targets']);
        $this->assertSame([], $this->gateway->publications);

        $this->selectZoneStatus();
        $this->device->RequestAction('ToggleVariableCreation', 'targets_report_status');
        $this->device->RequestAction('ToggleVariableCreation', 'targets_count');
        $this->assertSame('incomplete', GetValue(IPS_GetObjectIDByIdent('targets_report_status', $this->deviceID)));
        $this->assertSame(1, $this->zoneStatusValue('targets_count'));
        $this->device->writes = [];
        $this->publishReport(['targets' => []]);
        $this->assertSame([['targets_count', 0], ['targets_report_status', 'reported']], $this->device->writes);
        $this->assertTrue($this->zoneStatusValue('native_zones_valid'));
        $this->assertSame(1, $this->zoneStatusValue('native_zones_count'));
        $this->assertSame([], $this->gateway->publications);
        $this->device->writes = [];
        $this->confirmList([]);
        $this->assertSame([['native_zones_count', 0], ['native_zones_valid', true]], $this->device->writes);
        $this->gateway->publications = [];
        $this->device->writes = [];
        $scan = StaleVariableCleanupHelper::ScanInstance($this->deviceID);
        $this->assertSame([], $scan['errors']);
        $this->assertSame([], $scan['clearCandidates']);
        $statuses = array_column($scan['reviewCandidates'], 'listStatus', 'ident');
        $this->assertSame('absent', $statuses['native_zones__0__enabled']);
        $this->assertSame('not_reported', $statuses['targets__0__id']);
        $this->assertSame([], $this->device->writes);
        $this->assertSame([], $this->gateway->publications);
    }

    public function testDynamicListConflictingCacheCannotReconfirmAPreviousRevision(): void
    {
        $zone = ['zone_id' => 5, 'mask_hex' => str_repeat('55', 40), 'enabled' => false];
        $this->confirmList([$zone]);
        $confirmed = $this->device->listState();
        $this->assertNull($confirmed['mqttSlots']);
        $this->assertFalse($confirmed['mqttMatches']);
        $this->publishReport(['linkquality' => 91]);
        $this->report([], true);
        $this->publishReport(['native_zones' => (object) []]);
        $this->publishReport(['native_zones' => null]);
        $this->report([['zone_id' => 5, 'enabled' => false]]);
        $this->assertSame($confirmed, $this->device->listState());

        $this->report([]);
        $empty = $this->device->listState();
        $this->assertFalse($empty['valid']);
        $this->assertSame([], $empty['mqttSlots']);
        $this->assertSame('unknown', $empty['presence'][5]);
        $this->report([$zone]);
        $this->assertFalse($this->device->listState()['valid']);
        $this->assertSame('direct', $this->device->GetFP400ZoneState()['result']['status']);

        $this->device->writes = [];
        $this->confirmList([]);
        $cleared = $this->device->listState();
        $this->assertTrue($cleared['valid']);
        $this->assertSame([], $cleared['ids']);
        $this->assertSame(array_fill(1, 8, 'absent'), $cleared['presence']);
        $this->assertFalse($cleared['mqttMatches']);
        $this->assertSame([5], array_column($cleared['mqttSlots'], 'id'));
        $this->assertSame([$zone], $this->device->lastPayload['native_zones']);
        $this->assertSame([], $this->device->writes);
    }

    public function testDynamicListTracksRemovalAndReturnByZoneIDRatherThanPosition(): void
    {
        $first = ['zone_id' => 2, 'mask_hex' => str_repeat('ba', 40), 'enabled' => true];
        $second = ['zone_id' => 5, 'mask_hex' => str_repeat('cd', 40), 'enabled' => false];
        $this->report([$first, $second]);
        $this->confirmList([$first, $second]);
        $this->report([$second]);
        $this->assertSame('unknown', $this->device->listState()['presence'][2]);
        $this->confirmList([$second]);
        $short = $this->device->listState();
        $this->assertSame('absent', $short['presence'][2]);
        $this->assertSame('present', $short['presence'][5]);
        $this->assertSame([5], array_column($short['mqttSlots'], 'id'));
        $this->assertTrue($short['mqttMatches']);

        $this->confirmList([$second, $first]);
        $returned = $this->device->listState();
        $this->assertSame('present', $returned['presence'][2]);
        $this->assertFalse($returned['mqttMatches']);
        $this->assertSame($short['mqttSlots'], $returned['mqttSlots']);
        $this->report([$second, $first]);
        $this->assertTrue($this->device->listState()['mqttMatches']);
        $this->assertSame([5, 2], array_column($this->device->listState()['mqttSlots'], 'id'));
    }

    public function testDynamicListTracksFieldRemovalAndDetectsChangedContentsAtEqualLength(): void
    {
        $zone = ['zone_id' => 4, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false];
        $this->report([$zone + ['optional' => 'previous']]);
        $this->assertContains('optional', $this->device->listState()['mqttSlots'][0]['fields']);
        $this->confirmList([$zone]);
        $this->report([$zone]);
        $state = $this->device->listState();
        $this->assertNotContains('optional', $state['mqttSlots'][0]['fields']);
        $this->assertTrue($state['valid']);
        $this->assertSame('previous', GetValue(IPS_GetObjectIDByIdent('native_zones__0__optional', $this->deviceID)));

        $this->report([['mask_hex' => str_repeat('ca', 40)] + $zone]);
        $this->assertFalse($this->device->listState()['valid']);
        $this->confirmList([$zone]);
        $this->assertFalse($this->device->listState()['mqttMatches']);
        $this->report([['enabled' => true] + $zone]);
        $this->assertFalse($this->device->listState()['valid']);
    }

    public function testDynamicListReadFailureAndUnconfirmedRemovalNeverProveAbsence(): void
    {
        $zone = ['zone_id' => 6, 'mask_hex' => str_repeat('ab', 40), 'enabled' => false];
        $this->confirmList([$zone]);
        $state = $this->device->GetFP400ZoneState();
        $this->device->RequestFP400ZoneCommand('remove', [
            'scope' => $state['scope'], 'revision' => $state['revision'], 'zone_id' => 6
        ]);
        $this->assertFalse($this->device->listState()['valid']);
        $this->report([]);
        $this->assertSame('reported', $this->device->GetFP400ZoneState()['result']['status']);
        $this->assertSame('unknown', $this->device->listState()['presence'][6]);

        $this->confirmList([$zone]);
        $confirmed = $this->device->listState();
        $id = $this->requestDirectRead();
        $this->report([]);
        $this->publishReport(['transaction' => 'other', 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => []], self::DIRECT_RESPONSE);
        $this->assertSame($confirmed, $this->device->listState());
        $this->publishReport(['transaction' => $id, 'ieee_address' => self::IEEE, 'error' => 'read_failed'], self::DIRECT_RESPONSE);
        $failed = $this->device->listState();
        $this->assertFalse($failed['valid']);
        $this->assertSame('unknown', $failed['presence'][6]);
        $this->assertSame([6], $failed['ids']);
        $this->assertSame($confirmed['confirmedAt'], $failed['confirmedAt']);
    }

    public function testDynamicListNeverReusesConfirmationAcrossDeviceChangesOrLegacyBuffers(): void
    {
        $this->confirmList([]);
        $before = $this->device->listState();
        IPS_ApplyChanges($this->deviceID);
        $this->assertSame($before, $this->device->listState());

        IPS_SetProperty($this->deviceID, 'MQTTTopic', 'Hall/Replacement');
        IPS_ApplyChanges($this->deviceID);
        $this->assertNotSame($before['scope'], $this->device->listState()['scope']);
        $this->assertFalse($this->device->listState()['valid']);
        IPS_SetProperty($this->deviceID, 'MQTTTopic', 'Hall/FP400');
        IPS_ApplyChanges($this->deviceID);
        $this->assertFalse($this->device->listState()['valid']);

        $this->confirmList([]);
        $legacy = $this->device->GetFP400ZoneState();
        $set = new ReflectionMethod($this->device, 'SetBuffer');
        $set->invoke($this->device, 'FP400ZoneState', json_encode($legacy, JSON_THROW_ON_ERROR));
        $this->assertFalse($this->device->listState()['valid']);
        $this->assertNull($this->device->listState()['confirmedAt']);
        $set->invoke($this->device, 'FP400ZoneState', '');
        $this->assertSame(array_fill(1, 8, 'unknown'), $this->device->listState()['presence']);
    }

    public function testDynamicListTimeoutKeepsTheLastIDsWithoutTrustingLateReplies(): void
    {
        $zone = ['zone_id' => 8, 'mask_hex' => str_repeat('88', 40), 'enabled' => true];
        $this->confirmList([$zone]);
        $id = $this->requestDirectRead();
        $raw = (new ReflectionMethod($this->device, 'GetBuffer'))->invoke($this->device, 'FP400ZoneState');
        $pending = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $pending['pending']['deadline'] = 1;
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'FP400ZoneState', json_encode($pending));
        $expired = $this->device->listState();
        $this->assertFalse($expired['valid']);
        $this->assertSame([8], $expired['ids']);
        $this->assertSame('unknown', $expired['presence'][8]);
        $this->publishReport(['transaction' => $id, 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => []], self::DIRECT_RESPONSE);
        $this->assertSame($expired, $this->device->listState());
        $this->confirmList([]);
        $this->assertSame('absent', $this->device->listState()['presence'][8]);
    }

    public function testDynamicListRequiresNativeSupportAndConfiguredIdentityForConfirmation(): void
    {
        $this->confirmList([]);
        IPS_SetProperty($this->deviceID, 'IEEE', '');
        IPS_ApplyChanges($this->deviceID);
        $this->assertFalse($this->device->listState()['valid']);
        $this->report([]);
        $this->assertSame('mqtt', $this->device->listState()['source']);
        IPS_ApplyChanges($this->deviceID);
        $this->assertSame([], $this->device->listState()['mqttSlots']);

        $this->enableSoftwareZones();
        $this->assertNull($this->device->listState());
        $this->assertNull($this->device->listState('software_zones'));
    }

    public function testZoneStatusRespectsSelectionDeletionFilteringAndForeignVariables(): void
    {
        $ident = 'native_zone_1_present';
        $filtered = 'native_zone_2_present';
        $foreign = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($foreign, $this->deviceID);
        IPS_SetIdent($foreign, 'native_zones_count');
        SetValue($foreign, 'custom');
        (new ReflectionMethod($this->device, 'WriteAttributeArray'))->invoke($this->device, 'FilteredAttributes', [$filtered]);
        $rows = $this->zoneStatusRows();
        $this->assertArrayNotHasKey('native_zones_count', $rows);
        $this->assertSame('Sensorzone 1 vorhanden', $rows[$ident]['label']);
        $this->assertSame('', $rows[$filtered]['action']);
        $this->device->RequestAction('ToggleVariableCreation', $filtered);
        $this->assertFalse(@IPS_GetObjectIDByIdent($filtered, $this->deviceID));
        $this->device->RequestAction('ToggleVariableCreation', $ident);
        $id = IPS_GetObjectIDByIdent($ident, $this->deviceID);
        $this->assertIsInt($id);
        $this->device->RequestAction('ToggleVariableCreation', $ident);
        $this->device->RequestAction('RefreshVariableSelection', true);
        $this->assertSame($id, IPS_GetObjectIDByIdent($ident, $this->deviceID));
        $this->assertContains($ident, (new ReflectionMethod($this->device, 'ReadAttributeArray'))->invoke($this->device, 'DisabledVariables'));
        IPS_DeleteVariable($id);
        $this->confirmList([['zone_id' => 1, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false]]);
        $this->assertFalse(@IPS_GetObjectIDByIdent($ident, $this->deviceID));
        $this->device->RequestAction('ToggleVariableCreation', $ident);
        $this->assertTrue($this->zoneStatusValue($ident));
        IPS_DeleteVariable(IPS_GetObjectIDByIdent($ident, $this->deviceID));
        $this->device->RequestAction('RefreshVariableSelection', true);
        $this->confirmList([]);
        $this->assertFalse(@IPS_GetObjectIDByIdent($ident, $this->deviceID));
        $this->assertContains($ident, (new ReflectionMethod($this->device, 'ReadAttributeArray'))->invoke($this->device, 'DeletedVariables'));
        $this->assertSame('custom', GetValue($foreign));
        $this->assertFalse(@IPS_GetObjectIDByIdent('native_zones_valid', $this->deviceID));
    }

    public function testZoneStatusRespectsRealExposesAndOtherDeviceModels(): void
    {
        $ident = 'native_zones_count';
        $exposes = (new ReflectionMethod($this->device, 'ReadAttributeArray'))->invoke($this->device, 'Exposes');
        $exposes[] = ['property' => $ident, 'type' => 'numeric', 'access' => 1, 'label' => 'Converter count'];
        (new ReflectionMethod($this->device, 'WriteAttributeArray'))->invoke($this->device, 'Exposes', $exposes);
        $this->assertSame('Converter count', $this->zoneStatusRows()[$ident]['label']);
        $this->publishReport([$ident => 5]);
        $this->confirmList([]);
        $this->assertSame(5, $this->zoneStatusValue($ident));
        (new ReflectionMethod($this->device, 'WriteAttributeString'))->invoke($this->device, 'Model', 'Other');
        $this->device->RequestAction('RefreshVariableSelection', true);
        $this->assertSame([$ident], array_keys($this->zoneStatusRows()));
        $this->publishReport(['native_zones_valid' => true]);
        $this->assertTrue($this->device->GetVariableMaintenanceInputs()['LastPayload']['native_zones_valid']);
        $this->assertFalse(@IPS_GetObjectIDByIdent('native_zones_valid', $this->deviceID));
    }

    public function testZoneStatusCannotBeRepurposedByLaterExposesOrForeignReplacements(): void
    {
        $ident = 'native_zones_valid';
        $this->zoneStatusRows();
        $this->device->RequestAction('ToggleVariableCreation', $ident);
        $id = IPS_GetObjectIDByIdent($ident, $this->deviceID);
        $exposes = (new ReflectionMethod($this->device, 'ReadAttributeArray'))->invoke($this->device, 'Exposes');
        $exposes[] = ['property' => $ident, 'type' => 'numeric', 'access' => 3, 'label' => 'New converter value'];
        $this->publishReport(['exposes' => $exposes, $ident => 5]);
        $this->assertSame($id, IPS_GetObjectIDByIdent($ident, $this->deviceID));
        $this->assertSame(VARIABLETYPE_BOOLEAN, IPS_GetVariable($id)['VariableType']);
        $this->assertSame(0, IPS_GetVariable($id)['VariableAction']);
        $this->assertFalse(GetValue($id));
        $this->confirmList([]);
        $this->assertTrue(GetValue($id));
        IPS_DeleteVariable($id);
        $replacement = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($replacement, $this->deviceID);
        IPS_SetIdent($replacement, $ident);
        SetValue($replacement, 'custom');
        $this->confirmList([]);
        $this->assertSame('custom', GetValue($replacement));
    }

    public function testZoneStatusRetriesFailedInvalidationWithoutTrafficOrDuplicateEvents(): void
    {
        $this->selectZoneStatus();
        $this->confirmList([['zone_id' => 2, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false]]);
        $this->gateway->publications = [];
        $this->device->failedStatusIdent = 'native_zones_valid';
        $this->report([]);
        $this->assertFalse($this->device->listState()['valid']);
        $this->assertTrue($this->zoneStatusValue('native_zones_valid'));
        $this->assertTrue($this->zoneStatusTimerActive());
        $this->report([]);
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertTrue($this->zoneStatusTimerActive());
        $this->device->failedStatusIdent = null;
        $this->device->writes = [];
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->assertSame(1, $this->zoneStatusValue('native_zones_count'));
        $this->assertTrue($this->zoneStatusValue('native_zone_2_present'));
        $this->assertFalse($this->zoneStatusTimerActive());
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertSame([['native_zones_valid', false]], $this->device->writes);
        $this->assertSame([], $this->gateway->publications);
    }

    public function testZoneStatusBusyContextCannotReviveConfirmationAfterTopicRoundTrip(): void
    {
        $this->selectZoneStatus();
        $this->confirmList([]);
        $transaction = $this->requestDirectRead();
        $this->gateway->publications = [];
        $this->device->writes = [];
        $lock = 'Z2M_FP400_Zones_' . $this->deviceID;
        $this->assertTrue(IPS_SemaphoreEnter($lock, 0));
        try {
            foreach (['Hall/Replacement', 'Hall/FP400'] as $topic) {
                IPS_SetProperty($this->deviceID, 'MQTTTopic', $topic);
                IPS_ApplyChanges($this->deviceID);
                $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
            }
            $this->device->RequestAction('CheckFP400ZoneStatus', true);
            $this->assertTrue($this->zoneStatusTimerActive());
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        // A late reply can arrive before the first successful timer callback.
        $this->publishReport(['transaction' => $transaction, 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => []], self::DIRECT_RESPONSE);
        $this->assertFalse($this->device->listState()['valid']);
        $this->assertNull($this->device->GetFP400ZoneState()['revision']);
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertFalse($this->zoneStatusTimerActive());
        $this->assertSame([['native_zones_valid', false]], $this->device->writes);
        $this->assertSame([], $this->gateway->publications);
        $this->confirmList([]);
        $this->assertTrue($this->zoneStatusValue('native_zones_valid'));
    }

    public function testZoneStatusRecoversWhenRestartLockAndInvalidationBothFail(): void
    {
        $this->selectZoneStatus();
        $this->confirmList([]);
        $this->gateway->publications = [];
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'FP400ZoneState', '');
        $this->device->failedStatusIdent = 'native_zones_valid';
        $lock = 'Z2M_FP400_Zones_' . $this->deviceID;
        $this->assertTrue(IPS_SemaphoreEnter($lock, 0));
        try {
            IPS_ApplyChanges($this->deviceID);
            $this->assertTrue($this->zoneStatusTimerActive());
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertTrue($this->zoneStatusTimerActive());
        $this->device->failedStatusIdent = null;
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->assertFalse($this->zoneStatusTimerActive());
        $this->assertSame([], $this->gateway->publications);
    }

    public function testZoneStatusRechecksBusyContextWithOnlyAnIndividualFlagSelected(): void
    {
        $this->zoneStatusRows();
        $this->device->RequestAction('ToggleVariableCreation', 'native_zone_2_present');
        $this->confirmList([['zone_id' => 2, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false]]);
        $this->device->writes = [];
        $lock = 'Z2M_FP400_Zones_' . $this->deviceID;
        $this->assertTrue(IPS_SemaphoreEnter($lock, 0));
        try {
            IPS_SetProperty($this->deviceID, 'MQTTTopic', 'Hall/New');
            IPS_ApplyChanges($this->deviceID);
            $this->assertTrue($this->zoneStatusTimerActive());
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertFalse($this->zoneStatusTimerActive());
        $this->assertTrue($this->zoneStatusValue('native_zone_2_present'));
        $this->assertSame([], $this->device->writes);
        IPS_SetProperty($this->deviceID, 'MQTTTopic', 'Hall/FP400');
        IPS_ApplyChanges($this->deviceID);
        $this->assertFalse($this->device->listState()['valid']);
    }

    public function testZoneStatusNeverCompletesAnInterruptedPublicationForAnOldDevice(): void
    {
        $this->selectZoneStatus();
        $this->confirmList([]);
        $this->device->writes = [];
        $this->device->afterStatusWrite = function (string $ident): void
        {
            if ($ident === 'native_zone_2_present') {
                IPS_SetProperty($this->deviceID, 'MQTTTopic', 'Hall/New');
                IPS_ApplyChanges($this->deviceID);
            }
        };
        $this->confirmList([['zone_id' => 2, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false]]);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->assertTrue($this->zoneStatusTimerActive());
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertFalse($this->device->listState()['valid']);
        $this->assertFalse($this->zoneStatusTimerActive());
        $this->assertSame([['native_zone_2_present', true], ['native_zones_valid', false]], $this->device->writes);
    }

    public function testZoneStatusRetriesCompletionOnlyOnceAndNeverReplaysSupersededDetails(): void
    {
        $this->selectZoneStatus();
        $zone = ['zone_id' => 2, 'mask_hex' => str_repeat('ac', 40), 'enabled' => true];
        $this->confirmList([$zone]);
        $this->device->failedStatusIdent = 'native_zones_valid';
        $this->confirmList([$zone]);
        $this->assertTrue($this->zoneStatusTimerActive());
        $this->device->failedStatusIdent = null;
        $this->device->writes = [];
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertSame([['native_zones_valid', true]], $this->device->writes);
        $this->device->failedStatusIdent = 'native_zones_count';
        $this->confirmList([]);
        $this->assertTrue($this->zoneStatusTimerActive());
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->device->failedStatusIdent = null;
        $this->device->writes = [];
        $this->confirmList([$zone]);
        $this->assertSame([['native_zone_2_present', true], ['native_zones_valid', true]], $this->device->writes);
        $this->device->writes = [];
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertSame([], $this->device->writes);
        $this->assertSame(1, $this->zoneStatusValue('native_zones_count'));
        $this->assertTrue($this->zoneStatusValue('native_zones_valid'));
        $this->assertFalse($this->zoneStatusTimerActive());
    }

    public function testZoneStatusRetriesOnlyMissingDetailsAndKeepsTheReadDeadline(): void
    {
        $this->selectZoneStatus();
        $this->confirmList([]);
        $this->device->failedStatusIdent = 'native_zones_count';
        $this->confirmList([['zone_id' => 8, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false]]);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->device->writes = [];
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertSame([['native_zones_count', 1]], $this->device->writes);
        $this->assertTrue($this->zoneStatusTimerActive());
        $this->device->failedStatusIdent = null;
        $this->device->writes = [];
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertSame([['native_zones_count', 1], ['native_zones_valid', true]], $this->device->writes);
        $this->assertFalse($this->zoneStatusTimerActive());

        $this->requestDirectRead();
        $this->device->writes = [];
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertTrue($this->zoneStatusTimerActive());
        $this->assertSame([], $this->device->writes);
    }

    public function testZoneStatusFailedTimeoutInvalidationIsRetriedOnTheNextTick(): void
    {
        $this->selectZoneStatus();
        $this->confirmList([]);
        $this->requestDirectRead();
        $this->expireZoneCommand();
        $this->device->failedStatusIdent = 'native_zones_valid';
        $this->device->writes = [];
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertSame([['native_zones_valid', false]], $this->device->writes);
        $this->assertTrue($this->zoneStatusTimerActive());
        $this->device->failedStatusIdent = null;
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->assertFalse($this->zoneStatusTimerActive());
    }

    public function testZoneStatusCompletionAlwaysFollowsDetailsWithoutArtificialChanges(): void
    {
        $this->selectZoneStatus();
        $a = ['zone_id' => 2, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false];
        $b = ['zone_id' => 8, 'mask_hex' => str_repeat('cd', 40), 'enabled' => true];
        $events = [];
        $this->device->afterStatusWrite = function (string $ident) use (&$events): void
        {
            if ($ident === 'native_zones_valid') {
                $events[] = [
                    $this->zoneStatusValue('native_zones_valid'), $this->zoneStatusValue('native_zones_count'),
                    $this->zoneStatusValue('native_zone_2_present'), $this->zoneStatusValue('native_zone_8_present')
                ];
            }
        };
        $this->confirmList([$a, $b]);
        $this->confirmList([$b, $a]);
        $this->confirmList([$a]);
        $this->confirmList([$b]);
        $this->confirmList([]);
        $this->assertSame([
            [true, 2, true, true], [true, 2, true, true], [true, 1, true, false],
            [true, 1, false, true], [true, 0, false, false]
        ], $events);
    }

    public function testZoneStatusSelectionPreservesLegacyAutomationWritesAndVariableIDs(): void
    {
        $a = ['zone_id' => 2, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false];
        $b = ['zone_id' => 8, 'mask_hex' => str_repeat('cd', 40), 'enabled' => true];
        $this->report([$a, $b]);
        $this->confirmList([$a, $b]);
        $trace = function () use ($a, $b): array
        {
            $events = [];
            foreach ([[$a, $b], [$b, $a], [$b], [], [$a, $b]] as $zones) {
                $this->device->writes = [];
                $this->report($zones);
                $this->confirmList($zones);
                $writes = [];
                foreach ($this->device->writes as [$ident, $value]) {
                    if (str_starts_with($ident, 'native_zones__')) {
                        $writes[] = [$ident, IPS_GetObjectIDByIdent($ident, $this->deviceID), $value];
                    }
                }
                $events[] = $writes;
            }
            return $events;
        };
        $before = $trace();
        $this->assertSame([6, 6, 3, 0, 6], array_map('count', $before));
        $this->selectZoneStatus();
        $this->assertSame($before, $trace());
    }

    public function testZoneStatusDoesNotConfirmAnIncompletePublication(): void
    {
        $this->zoneStatusRows();
        foreach (['native_zones_valid', 'native_zone_8_present', 'native_zones_count'] as $ident) {
            $this->device->RequestAction('ToggleVariableCreation', $ident);
        }
        $this->device->writes = [];
        $this->confirmList([]);
        $this->assertSame([
            ['native_zone_8_present', false], ['native_zones_count', 0], ['native_zones_valid', true]
        ], $this->device->writes);
        $this->device->failedStatusIdent = 'native_zones_count';
        $zone = ['zone_id' => 8, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false];
        $this->confirmList([$zone]);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->assertSame(0, $this->zoneStatusValue('native_zones_count'));
        $this->assertTrue($this->device->listState()['valid']);
        $this->device->failedStatusIdent = null;
        $this->confirmList([$zone]);
        $this->assertSame(1, $this->zoneStatusValue('native_zones_count'));
        $this->assertTrue($this->zoneStatusValue('native_zones_valid'));
    }

    public function testZoneStatusInvalidatesOnTimeoutWriteAndTopicChange(): void
    {
        $zone = ['zone_id' => 4, 'mask_hex' => str_repeat('ad', 40), 'enabled' => false];
        $this->zoneStatusRows();
        $this->device->RequestAction('ToggleVariableCreation', 'native_zones_valid');
        $this->confirmList([$zone]);
        $this->requestDirectRead();
        $timer = new ReflectionMethod($this->device, 'GetTimerInterval');
        $this->assertGreaterThan(0, $timer->invoke($this->device, 'FP400ZoneStatusTimeout'));
        $this->expireZoneCommand();
        $this->device->RequestAction('CheckFP400ZoneStatus', true);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->assertLessThanOrEqual(0, $timer->invoke($this->device, 'FP400ZoneStatusTimeout'));
        $this->confirmList([$zone]);
        $state = $this->device->GetFP400ZoneState();
        $this->device->RequestFP400ZoneCommand('remove', ['zone_id' => 4, 'scope' => $state['scope'], 'revision' => $state['revision']]);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->report([]);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->confirmList([]);
        $this->assertTrue($this->zoneStatusValue('native_zones_valid'));
        IPS_SetProperty($this->deviceID, 'MQTTTopic', 'Hall/New');
        IPS_ApplyChanges($this->deviceID);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
    }

    public function testZoneStatusIsOptionalReadOnlyAndFollowsConfirmedZoneIDs(): void
    {
        $a = ['zone_id' => 8, 'mask_hex' => str_repeat('ab', 40), 'enabled' => false];
        $b = ['zone_id' => 2, 'mask_hex' => str_repeat('cd', 40), 'enabled' => true];
        $this->report([$a, $b]);
        $this->confirmList([$a, $b]);
        $this->device->RequestAction('RefreshVariableSelection', true);
        $rows = $this->zoneStatusRows();
        $this->assertCount(10, $rows);
        $this->gateway->publications = [];
        foreach (array_keys($rows) as $ident) {
            $this->assertFalse(@IPS_GetObjectIDByIdent($ident, $this->deviceID));
            $this->device->RequestAction('ToggleVariableCreation', $ident);
            $variable = IPS_GetVariable(IPS_GetObjectIDByIdent($ident, $this->deviceID));
            $this->assertSame($ident === 'native_zones_count' ? VARIABLETYPE_INTEGER : VARIABLETYPE_BOOLEAN, $variable['VariableType']);
            $this->assertSame(0, $variable['VariableAction']);
            $this->device->RequestAction($ident, true);
        }
        $this->assertSame([], $this->gateway->publications);
        $this->assertTrue($this->zoneStatusValue('native_zones_valid'));
        $this->assertSame(2, $this->zoneStatusValue('native_zones_count'));
        foreach (range(1, 8) as $id) {
            $this->assertSame(in_array($id, [2, 8], true), $this->zoneStatusValue('native_zone_' . $id . '_present'));
        }
        $this->device->writes = [];
        $this->confirmList([$b, $a]);
        $this->assertSame([['native_zones_valid', true]], $this->device->writes);
        $this->device->writes = [];
        $this->confirmList([$a]);
        $this->assertSame([
            ['native_zone_2_present', false], ['native_zones_count', 1], ['native_zones_valid', true]
        ], $this->device->writes);
        $this->device->writes = [];
        $this->confirmList([]);
        $this->assertSame([
            ['native_zone_8_present', false], ['native_zones_count', 0], ['native_zones_valid', true]
        ], $this->device->writes);
        $this->assertTrue($this->zoneStatusValue('native_zones_valid'));
        $this->assertSame(0, $this->zoneStatusValue('native_zones_count'));
        $scan = StaleVariableCleanupHelper::ScanInstance($this->deviceID);
        $this->assertSame([], $scan['errors']);
        foreach (['clearCandidates', 'reviewCandidates'] as $group) {
            $this->assertSame([], array_intersect(array_keys($rows), array_column($scan[$group], 'ident')));
        }
    }

    public function testZoneStatusRejectsCachedValuesAndPreservesLastConfirmedDetails(): void
    {
        $zone = ['zone_id' => 3, 'mask_hex' => str_repeat('ad', 40), 'enabled' => false];
        $this->zoneStatusRows();
        foreach (['native_zones_valid', 'native_zone_3_present', 'native_zones_count'] as $ident) {
            $this->device->RequestAction('ToggleVariableCreation', $ident);
        }
        $this->report([$zone]);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->device->writes = [];
        $this->confirmList([$zone]);
        $this->assertSame([
            ['native_zone_3_present', true], ['native_zones_count', 1], ['native_zones_valid', true]
        ], $this->device->writes);
        $this->device->writes = [];
        $this->publishReport(['native_zones_valid' => false, 'native_zones_count' => 0, 'native_zone_3_present' => false]);
        $this->report([], true);
        $this->assertSame([], $this->device->writes);
        $this->report([]);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->report([$zone]);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->assertTrue($this->zoneStatusValue('native_zone_3_present'));
        $this->assertSame(1, $this->zoneStatusValue('native_zones_count'));
        $this->confirmList([$zone]);
        $this->publishReport(['transaction' => $this->requestDirectRead(), 'ieee_address' => self::IEEE, 'status' => 'error'], self::DIRECT_RESPONSE);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->assertTrue($this->zoneStatusValue('native_zone_3_present'));
        $this->confirmList([$zone]);
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'FP400ZoneState', '');
        IPS_ApplyChanges($this->deviceID);
        $this->assertFalse($this->zoneStatusValue('native_zones_valid'));
        $this->assertSame(1, $this->zoneStatusValue('native_zones_count'));
    }

    public function testListMaintenanceProtectsSixOmittedVariablesAndKeepsCurrentSlots(): void
    {
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        $zones = [];
        foreach ([8, 2, 6, 3, 5, 1] as $id) {
            $zones[] = ['zone_id' => $id, 'mask_hex' => str_repeat('0' . $id, 40), 'enabled' => true];
        }
        $this->report($zones);
        $this->report(array_slice($zones, 0, 5));
        $remaining = array_slice($zones, 0, 4);
        $this->report($remaining);
        $this->confirmList(array_reverse($remaining));
        $this->device->writes = [];
        $this->gateway->publications = [];
        $expected = [];
        foreach ([4, 5] as $slot) {
            foreach (['zone_id', 'mask_hex', 'enabled'] as $field) {
                $expected[] = 'native_zones__' . $slot . '__' . $field;
            }
        }
        $variable = IPS_GetObjectIDByIdent($expected[0], $this->deviceID);
        $archive = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        AC_SetLoggingStatus($archive, $variable, true);
        (new ReflectionMethod($this->gateway, 'RegisterReference'))->invoke($this->gateway, $variable);
        $scan = StaleVariableCleanupHelper::ScanInstance($this->deviceID);
        $this->assertSame([], $scan['errors']);
        $this->assertSame([], $scan['clearCandidates']);
        $rows = array_column($scan['reviewCandidates'], null, 'ident');
        $this->assertEqualsCanonicalizing($expected, array_keys($rows));
        $this->assertTrue($rows[$expected[0]]['archived']);
        $this->assertNotEmpty($rows[$expected[0]]['references']);
        foreach ($rows as $row) {
            $this->assertSame('absent', $row['listStatus']);
            $this->assertTrue($row['protected']);
        }
        $inputs = $this->device->GetVariableMaintenanceInputs();
        $this->assertSame($scan, StaleVariableCleanupHelper::Scan([
            'instanceIDs' => [$this->deviceID],
            'otaIndex'    => ['bridgeID' => $inputs['BridgeID'], 'topic' => [], 'ieee' => [], 'ota' => []]
        ]));
        $result = StaleVariableCleanupHelper::DeleteSelected($scan, array_column($rows, 'variableID'), [
            'protectArchivedVariables' => false, 'protectReferencedVariables' => false
        ]);
        $this->assertSame([], $result['deleted']);
        $this->assertCount(6, $result['skipped']);
        $this->assertSame([], $this->device->writes);
        $this->assertSame([], $this->gateway->publications);
        $this->report($zones);
        $this->confirmList($zones);
        $this->assertSame([], StaleVariableCleanupHelper::ScanInstance($this->deviceID)['reviewCandidates']);
        $this->assertSame($variable, IPS_GetObjectIDByIdent($expected[0], $this->deviceID));
    }

    public function testListMaintenanceDistinguishesUnconfirmedListsMissingFieldsAndEmptyLists(): void
    {
        $zone = ['zone_id' => 8, 'mask_hex' => str_repeat('ab', 40), 'enabled' => false];
        $this->report([$zone + ['optional' => 'previous']]);
        $this->report([$zone]);
        $review = function (): array
        {
            $scan = StaleVariableCleanupHelper::ScanInstance($this->deviceID, ['showPayloadOnlyReview' => false]);
            $this->assertSame([], $scan['errors']);
            $this->assertSame([], $scan['clearCandidates']);
            return array_column($scan['reviewCandidates'], 'listStatus', 'ident');
        };
        $this->assertSame(['unknown'], array_unique(array_values($review())));
        $this->confirmList([$zone]);
        $this->assertSame(['native_zones__0__optional' => 'field_missing'], $review());
        $this->report([$zone + ['optional' => null]]);
        $this->assertSame(['native_zones__0__optional' => 'field_missing'], $review());
        $this->assertSame('previous', GetValue(IPS_GetObjectIDByIdent('native_zones__0__optional', $this->deviceID)));
        $this->confirmList([['zone_id' => 3] + $zone]);
        $this->assertSame(['unknown'], array_unique(array_values($review())));
        $this->confirmList([]);
        $this->assertCount(4, $review());
        $this->assertSame(['absent'], array_unique(array_values($review())));
        $this->report([$zone]);
        $this->assertSame(['unknown'], array_unique(array_values($review())));
    }

    public function testListMaintenanceFollowsMqttOrderAndRejectsInconsistentPayloadPositions(): void
    {
        $first = ['zone_id' => 2, 'mask_hex' => str_repeat('ab', 40), 'enabled' => false];
        $second = ['zone_id' => 8, 'mask_hex' => str_repeat('cd', 40), 'enabled' => true];
        $this->report([$first, $second]);
        $this->confirmList([$first, $second]);
        $this->report([$second, $first]);
        $this->assertSame([], StaleVariableCleanupHelper::ScanInstance($this->deviceID)['reviewCandidates']);
        // A report may reach the zone buffer before the payload variables have been updated.
        $this->device->lastPayload = ['native_zones' => [$first, $second]];
        $scan = StaleVariableCleanupHelper::ScanInstance($this->deviceID);
        $this->assertSame([], $scan['clearCandidates']);
        $this->assertCount(6, $scan['reviewCandidates']);
        $this->assertSame(['unknown'], array_unique(array_column($scan['reviewCandidates'], 'listStatus')));
    }

    public function testListMaintenanceSeparatesSupportedPositionsFromUnconfirmedFields(): void
    {
        $this->report([['zone_id' => 7, 'mask_hex' => str_repeat('ab', 40), 'enabled' => true]]);
        $this->report([]);
        $ident = 'native_zones__0__enabled';
        $id = IPS_GetObjectIDByIdent($ident, $this->deviceID);
        $candidate = ['instanceID' => $this->deviceID, 'variableID' => $id, 'ident' => $ident];
        $otherIdent = 'native_zones__0__zone_id';
        $legacy = [
            'clearCandidates'  => [$candidate],
            'reviewCandidates' => [[
                'instanceID' => $this->deviceID, 'ident' => $otherIdent,
                'variableID' => IPS_GetObjectIDByIdent($otherIdent, $this->deviceID)
            ]]
        ];
        $write = new ReflectionMethod($this->device, 'WriteAttributeArray');
        $write->invoke($this->device, 'LocalStaleVariableScan', $legacy);
        $write->invoke($this->device, 'PendingLocalStaleVariableDelete', $candidate);
        $cached = (new ReflectionMethod($this->device, 'ReadLocalStaleVariableScan'))->invoke($this->device);
        $this->assertSame([], $cached['clearCandidates']);
        $this->assertSame(['unknown', 'unknown'], array_column($cached['reviewCandidates'], 'listStatus'));
        $rows = (new ReflectionMethod($this->device, 'BuildLocalStaleVariableCandidateFormValues'))
            ->invoke($this->device, $cached['reviewCandidates'], false);
        $this->assertSame('List position unconfirmed', $rows[0]['reason']);
        $this->assertSame('Dynamic list', $rows[0]['protection']);
        $this->assertSame('', $rows[0]['action']);
        $this->assertSame([], StaleVariableCleanupHelper::DeleteSelected($legacy, [$id])['deleted']);
        $this->assertFalse((new ReflectionMethod($this->device, 'ConfirmPendingLocalStaleVariableDelete'))->invoke($this->device));
        $this->assertTrue(GetValue($id));

        $other = IPS_CreateVariable(0);
        IPS_SetParent($other, $this->deviceID);
        IPS_SetIdent($other, 'samples__0__enabled');
        $scan = StaleVariableCleanupHelper::ScanInstance($this->deviceID);
        $this->assertSame([], $scan['clearCandidates']);
        $this->assertArrayNotHasKey('listStatus', array_column($scan['reviewCandidates'], null, 'variableID')[$other]);
        (new ReflectionMethod($this->device, 'WriteAttributeString'))->invoke($this->device, 'Model', 'Other');
        $scan = StaleVariableCleanupHelper::ScanInstance($this->deviceID);
        $this->assertSame([], $scan['clearCandidates']);
        $this->assertArrayNotHasKey('listStatus', array_column($scan['reviewCandidates'], null, 'variableID')[$id]);
    }

    public function testNativeListShrinkPreservesAllSixOmittedVariablesWithoutWritingThem(): void
    {
        $zones = [];
        foreach (range(1, 6) as $id) {
            $zones[] = ['zone_id' => $id, 'mask_hex' => str_repeat('0' . $id, 40), 'enabled' => $id <= 4];
        }
        $this->report($zones);
        $omitted = [];
        foreach ([5, 4] as $length) {
            // The new length is the zero-based index of the first omitted entry.
            foreach (['zone_id', 'mask_hex', 'enabled'] as $field) {
                $ident = 'native_zones__' . $length . '__' . $field;
                $variableID = IPS_GetObjectIDByIdent($ident, $this->deviceID);
                $omitted[$ident] = [$variableID, GetValue($variableID)];
            }
            $remaining = array_slice($zones, 0, $length);
            $this->device->writes = [];
            $this->report($remaining);
            $this->assertSame($remaining, $this->device->GetFP400ZoneState()['zones']);
            $this->assertSame($remaining, $this->device->GetVariableMaintenanceInputs()['LastPayload']['native_zones']);
            $written = array_column($this->device->writes, 0);
            foreach ($omitted as $ident => [$variableID, $value]) {
                $this->assertNotContains($ident, $written);
                $this->assertSame($variableID, IPS_GetObjectIDByIdent($ident, $this->deviceID));
                $this->assertSame($value, GetValue($variableID), $ident);
            }
        }

        $this->device->writes = [];
        $this->report($zones);
        $written = array_column($this->device->writes, 0);
        foreach ($omitted as $ident => [$variableID]) {
            $this->assertSame($variableID, IPS_GetObjectIDByIdent($ident, $this->deviceID));
            $this->assertContains($ident, $written);
        }
    }

    public function testNativeListMiddleRemovalMovesPayloadValuesButKeepsZoneIdentity(): void
    {
        $first = ['zone_id' => 1, 'mask_hex' => str_repeat('11', 40), 'enabled' => true];
        $middle = ['zone_id' => 2, 'mask_hex' => str_repeat('22', 40), 'enabled' => true];
        $last = ['zone_id' => 7, 'mask_hex' => str_repeat('77', 40), 'enabled' => false];
        $this->report([$first, $middle, $last]);
        $slot = IPS_GetObjectIDByIdent('native_zones__1__zone_id', $this->deviceID);
        $this->device->writes = [];
        $this->report([$first, $last]);

        $this->assertSame([$first, $last], $this->device->GetFP400ZoneState()['zones']);
        $this->assertSame([$first, $last], $this->device->GetVariableMaintenanceInputs()['LastPayload']['native_zones']);
        $this->assertSame($slot, IPS_GetObjectIDByIdent('native_zones__1__zone_id', $this->deviceID));
        $this->assertSame(7, (int) GetValue($slot));
        $this->assertSame($last['mask_hex'], GetValue(IPS_GetObjectIDByIdent('native_zones__1__mask_hex', $this->deviceID)));
        $this->assertFalse(GetValue(IPS_GetObjectIDByIdent('native_zones__1__enabled', $this->deviceID)));
        $this->assertNotContains('native_zones__2__zone_id', array_column($this->device->writes, 0));
    }

    public function testNativeListReorderingChangesPayloadPositionsButNotZoneRevision(): void
    {
        $first = ['zone_id' => 2, 'mask_hex' => str_repeat('12', 40), 'enabled' => true];
        $second = ['zone_id' => 8, 'mask_hex' => str_repeat('34', 40), 'enabled' => false];
        $this->report([$first, $second]);
        $revision = $this->device->GetFP400ZoneState()['revision'];
        $this->assertNotNull($revision);
        $this->report([$second, $first]);

        $state = $this->device->GetFP400ZoneState();
        $this->assertSame([$first, $second], $state['zones']);
        $this->assertSame($revision, $state['revision']);
        $this->assertSame([$second, $first], $this->device->GetVariableMaintenanceInputs()['LastPayload']['native_zones']);
        $this->assertSame(8, (int) GetValue(IPS_GetObjectIDByIdent('native_zones__0__zone_id', $this->deviceID)));
        $this->assertSame(2, (int) GetValue(IPS_GetObjectIDByIdent('native_zones__1__zone_id', $this->deviceID)));
    }

    public function testNativeListOnlyExplicitEmptyReportClearsTheCurrentZones(): void
    {
        $zone = ['zone_id' => 3, 'mask_hex' => str_repeat('ab', 40), 'enabled' => true];
        $this->report([$zone]);
        $ident = 'native_zones__0__enabled';
        $id = IPS_GetObjectIDByIdent($ident, $this->deviceID);
        $this->device->writes = [];
        $ignored = [
            'missing key'  => [['linkquality' => 90], false],
            'null'         => [['native_zones' => null], false],
            'empty object' => [['native_zones' => (object) []], false],
            'retained'     => [['native_zones' => []], true]
        ];
        foreach ($ignored as $case => [$payload, $retained]) {
            $this->publishReport($payload, self::TOPIC, $retained);
            $this->assertSame([$zone], $this->device->GetFP400ZoneState()['zones'], $case);
            $this->assertSame([$zone], $this->device->GetVariableMaintenanceInputs()['LastPayload']['native_zones'], $case);
            $this->assertNotContains($ident, array_column($this->device->writes, 0), $case);
        }

        $this->report([]);
        $this->assertSame([], $this->device->GetFP400ZoneState()['zones']);
        $this->assertSame([], $this->device->GetVariableMaintenanceInputs()['LastPayload']['native_zones']);
        $this->assertNotContains($ident, array_column($this->device->writes, 0));
        $this->assertSame($id, IPS_GetObjectIDByIdent($ident, $this->deviceID));
        $this->assertTrue(GetValue($id));
    }

    public function testMalformedNativeListsCannotReplaceZonesOrConfirmReads(): void
    {
        (new ReflectionMethod($this->device, 'RegisterVariableBoolean'))->invoke($this->device, 'occupancy_1', 'Occupancy');
        $zone = ['zone_id' => 1, 'mask_hex' => str_repeat('ab', 40), 'enabled' => false];
        $second = ['zone_id' => 8] + $zone;
        $this->report([$zone]);
        $before = $this->device->GetFP400ZoneState();
        $this->editor->RequestAction('ReadNativeZones', json_encode(['scope' => $before['scope']]));
        $pending = $this->device->GetFP400ZoneState()['pending'];
        $invalid = [
            'empty object'      => (object) [],
            'numeric key'       => (object) [$second],
            'null'              => null,
            'scalar'            => false,
            'duplicate'         => [$second, $second],
            'too many'          => array_fill(0, 9, $zone),
            'invalid entry'     => [$second, null],
            'missing field'     => [$second, ['zone_id' => 1, 'enabled' => true]],
            'zero mask'         => [$second, ['mask_hex' => str_repeat('0', 80)] + $zone],
            'wrong mask length' => [['mask_hex' => str_repeat('01', 39)] + $zone],
            'non-hex'           => [['mask_hex' => str_repeat('g', 80)] + $zone],
            'string ID'         => [['zone_id' => '1'] + $zone],
            'invalid ID'        => [['zone_id' => 9] + $zone],
            'numeric flag'      => [['enabled' => 1] + $zone]
        ];
        foreach ($invalid as $case => $report) {
            $this->device->writes = [];
            $this->publishReport(['native_zones' => $report, 'occupancy_1' => true]);
            $state = $this->device->GetFP400ZoneState();
            $this->assertSame($pending, $state['pending'], $case);
            $this->assertSame($before['zones'], $state['zones'], $case);
            $this->assertSame($before['revision'], $state['revision'], $case);
            $this->assertSame([$zone], $this->device->lastPayload['native_zones'], $case);
            $this->assertSame(['occupancy_1' => true], $this->device->latestPayload, $case);
            $this->assertSame([['occupancy_1', true]], $this->device->writes, $case);
        }
        $this->report([]);
        $state = $this->device->GetFP400ZoneState();
        $this->assertSame([], $state['zones']);
        $this->assertSame(['id' => $pending['id'], 'status' => 'reported'], $state['result']);
    }

    public function testOtherModelsKeepTheirOwnNativeZonesPayload(): void
    {
        (new ReflectionMethod($this->device, 'WriteAttributeString'))->invoke($this->device, 'Model', 'Other');
        $this->assertNull($this->device->listState());
        $payload = ['native_zones' => ['custom' => true]];
        $this->publishReport($payload);
        $this->assertSame($payload, $this->device->latestPayload);
        $this->assertSame([], $this->device->GetFP400ZoneState());
    }

    public function testDirectAndRegularReadsNormalizeTheSameEightZones(): void
    {
        $zones = [];
        foreach (range(1, 8) as $id) {
            $zones[] = ['zone_id' => $id, 'mask_hex' => str_repeat('a' . $id, 40), 'enabled' => $id % 2 === 0];
        }
        $this->report($zones);
        $initial = $this->device->GetFP400ZoneState();
        $this->assertSame($zones, $initial['zones']);
        $reversed = array_reverse($zones);
        $reversed[0]['mask_hex'] = strtoupper($reversed[0]['mask_hex']);
        $this->publishReport([
            'transaction'  => $this->requestDirectRead(),
            'ieee_address' => self::IEEE,
            'status'       => 'ok',
            'native_zones' => $reversed
        ], self::DIRECT_RESPONSE);
        $result = $this->device->GetFP400ZoneState()['result'];
        $this->assertSame('direct', $result['status']);
        $this->assertSame($zones, $result['zones']);
        $this->assertSame($initial['revision'], $result['revision']);
    }

    public function testNativeWriteAndRemovalRequireTheEntireExpectedList(): void
    {
        $first = ['zone_id' => 2, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false];
        $second = ['zone_id' => 6, 'mask_hex' => str_repeat('01', 40), 'enabled' => true];
        $third = ['zone_id' => 8] + $first;
        $this->report([$second]);
        $state = $this->device->GetFP400ZoneState();
        $this->editor->RequestAction('WriteNativeZone', json_encode($first + [
            'scope' => $state['scope'], 'revision' => $state['revision'], 'label' => 'Desk'
        ]));
        foreach ([[$first], [$first, $second, $third], [$first, ['enabled' => false] + $second], [$first, ['mask_hex' => $first['mask_hex']] + $second]] as $wrong) {
            $this->report($wrong);
            $this->editor->RequestAction('CheckZoneCommand', true);
            $this->assertNotNull($this->device->GetFP400ZoneState()['pending']);
            $this->assertSame([$second], $this->tileState()['zones']);
            $this->assertSame([], $this->tileState()['labels']);
        }
        $this->report([$second, ['mask_hex' => strtoupper($first['mask_hex'])] + $first]);
        $this->editor->RequestAction('CheckZoneCommand', true);
        $this->assertSame('Desk', $this->tileState()['labels'][2]);
        $this->assertSame([$first, $second], $this->tileState()['zones']);

        $this->editor->RequestAction('RemoveNativeZone', json_encode([
            'scope' => $state['scope'], 'revision' => $this->tileState()['revision'], 'zone_id' => 2
        ]));
        $this->report([]);
        $this->editor->RequestAction('CheckZoneCommand', true);
        $this->assertNotNull($this->device->GetFP400ZoneState()['pending']);
        $this->assertSame('Desk', $this->tileState()['labels'][2]);
        $this->report([$second]);
        $this->editor->RequestAction('CheckZoneCommand', true);
        $this->assertSame([], $this->tileState()['labels']);
        $this->assertSame([$second], $this->tileState()['zones']);
        $this->assertCount(2, $this->gateway->publications);
    }

    public function testEditorWaitsForReportedStateAndPersistsTheLabelAfterConfirmation(): void
    {
        $scope = $this->device->GetFP400ZoneState()['scope'];
        $this->editor->RequestAction('ReadNativeZones', json_encode(['scope' => $scope]));
        $this->assertLastPublication('/get', ['native_zones' => '']);
        $this->assertNotNull($this->device->GetFP400ZoneState()['pending']);
        $this->report([], true);
        $this->report([], false, 'room/z2m/Other');
        $this->assertNull($this->device->GetFP400ZoneState()['revision']);
        $this->report([]);
        $this->editor->RequestAction('CheckZoneCommand', true);
        $revision = $this->device->GetFP400ZoneState()['revision'];
        $this->assertNotNull($revision);

        $zone = ['zone_id' => 2, 'mask_hex' => '80' . str_repeat('00', 39), 'enabled' => false];
        $this->editor->RequestAction('WriteNativeZone', json_encode($zone + [
            'scope' => $scope, 'revision' => $revision, 'label' => 'Flur </script>'
        ]));
        $this->assertLastPublication('/set', ['native_zone' => $zone]);
        $this->report([]);
        $this->assertNotNull($this->device->GetFP400ZoneState()['pending']);
        $this->assertSame('busy', $this->device->RequestFP400ZoneCommand('read', ['scope' => $scope]));
        $this->report([$zone]);
        $this->editor->RequestAction('CheckZoneCommand', true);
        $state = $this->device->GetFP400ZoneState();
        $this->assertSame('reported', $state['result']['status']);
        $this->assertSame([$zone], $state['zones']);
        $this->assertNull($state['pending']);
        $html = $this->editor->GetVisualizationTile();
        $this->assertStringContainsString('Flur \\u003C\\/script\\u003E', $html);
        $this->assertStringNotContainsString('Flur </script>', $html);

        $this->editor->RequestAction('RemoveNativeZone', json_encode([
            'scope' => $scope, 'revision' => $state['revision'], 'zone_id' => 2
        ]));
        $this->assertLastPublication('/set', ['native_zone_remove' => 2]);
        $this->assertNotNull($this->device->GetFP400ZoneState()['pending']);
        $this->report([]);
        $this->editor->RequestAction('CheckZoneCommand', true);
        $this->assertSame([], $this->device->GetFP400ZoneState()['zones']);
        $this->assertStringNotContainsString('Flur ', $this->editor->GetVisualizationTile());
    }

    public function testSettingsAfterReconnectDoNotReplayZonesOrReplaceLocalPlacement(): void
    {
        $this->publishReport(['exposes' => [
            ...$this->device->GetVariableMaintenanceInputs()['Exposes'],
            ['property' => 'human_count_enabled', 'type' => 'binary', 'access' => 7, 'value_on' => 'ON', 'value_off' => 'OFF'],
            ['property' => 'absence_timeout', 'type' => 'numeric', 'access' => 7, 'unit' => 's', 'value_min' => 0, 'value_max' => 300]
        ], 'human_count_enabled' => 'OFF', 'absence_timeout' => 60]);
        $countEnabled = IPS_GetObjectIDByIdent('human_count_enabled', $this->deviceID);
        $timeout = IPS_GetObjectIDByIdent('absence_timeout', $this->deviceID);
        $this->assertFalse(GetValue($countEnabled));
        $this->assertSame(60.0, GetValue($timeout));
        (new ReflectionMethod($this->device, 'WriteAttributeArray'))->invoke(
            $this->device,
            'DeviceOptionDefinitions',
            [FP400SoftwareDevice::OPTION]
        );
        $this->device->softwareZones = [['x_min' => -40, 'x_max' => 80, 'y_min' => 100, 'y_max' => 250]];
        $zone = ['zone_id' => 1, 'mask_hex' => '80' . str_repeat('00', 39), 'enabled' => true];
        $this->report([$zone]);
        $scope = $this->device->GetFP400ZoneState()['scope'];
        $this->editor->RequestAction('ReadSoftwareZones', json_encode(['scope' => $scope]));
        $placement = ['mode' => 'ceiling', 'points' => [[0.4, 0.5], [0.6, 0.5]], 'scale' => null, 'room' => [4.5, 6]];
        $this->editor->RequestAction('SaveSensorPlacement', json_encode(['scope' => $scope, 'media' => 0] + $placement));
        $before = $this->tileState();
        $this->assertCount(1, $before['software']['zones']);
        $this->assertSame([$zone], $before['zones']);

        $this->publishReport(['state' => 'offline'], self::TOPIC . '/availability');
        $this->publishReport(['state' => 'online'], self::TOPIC . '/availability');
        $this->publishReport(['installation_mode' => 'wall', 'side_installation' => 'left_corner', 'installation_height' => 2100]);
        $this->publishReport(['human_count_enabled' => 'ON', 'ai_adaptive_sensitivity' => 'OFF', 'absence_timeout' => 0]);
        $this->assertTrue(GetValue($countEnabled));
        $this->assertSame(0.0, GetValue($timeout));
        $after = $this->tileState();
        $this->assertSame(['mode' => 'wall', 'side' => 'left_corner', 'height' => 2100], $after['mounting']);
        $this->assertSame($placement, $after['placement']);
        $this->assertSame($before['zones'], $after['zones']);
        $this->assertSame($before['revision'], $after['revision']);
        $this->assertSame($before['software'], $after['software']);

        // A retained list is not a new sensor report. An explicit empty list supersedes the old zones.
        $this->report([], true);
        $this->assertSame([$zone], $this->tileState()['zones']);
        $this->report([]);
        $empty = $this->tileState();
        $this->assertSame([], $empty['zones']);
        $this->assertNotSame($before['revision'], $empty['revision']);
        $this->assertSame($before['software'], $empty['software']);
        $this->assertSame('refresh', $this->device->RequestFP400ZoneCommand('write', $zone + [
            'scope' => $scope, 'revision' => $before['revision']
        ]));
        $this->assertSame([], $this->gateway->publications);
        $this->assertSame([], $this->device->softwareWrites);
    }

    public function testRestoredSettingsAndAreaMasksCannotConfirmAPendingNativeZoneWrite(): void
    {
        $this->report([]);
        $state = $this->device->GetFP400ZoneState();
        $zone = ['zone_id' => 2, 'mask_hex' => '40' . str_repeat('00', 39), 'enabled' => true];
        $this->editor->RequestAction('WriteNativeZone', json_encode($zone + [
            'scope' => $state['scope'], 'revision' => $state['revision'], 'label' => 'Desk'
        ]));
        $this->assertLastPublication('/set', ['native_zone' => $zone]);
        $pending = $this->device->GetFP400ZoneState()['pending'];
        $this->assertNotNull($pending);
        $this->publishReport([
            'installation_mode'     => 'ceiling',
            'presence_sensitivity'  => 'high',
            'absence_timeout'       => 60,
            'entry_exit_mask_hex'   => $zone['mask_hex'],
            'interference_mask_hex' => $zone['mask_hex'],
            'edge_mask_hex'         => $zone['mask_hex']
        ]);
        $this->report([$zone], true);
        $this->report([['zone_id' => 2, 'mask_hex' => '40', 'enabled' => true]]);
        $this->assertSame($pending, $this->device->GetFP400ZoneState()['pending']);
        $this->assertSame([], $this->tileState()['labels']);
        $this->report([$zone]);
        $this->editor->RequestAction('CheckZoneCommand', true);
        $this->assertNull($this->device->GetFP400ZoneState()['pending']);
        $this->assertSame('Desk', $this->tileState()['labels'][2]);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testInvalidAndStaleWritesNeverReachMqtt(): void
    {
        $this->report([]);
        $state = $this->device->GetFP400ZoneState();
        $request = ['scope' => $state['scope'], 'revision' => $state['revision'], 'zone_id' => 1, 'enabled' => true, 'mask_hex' => 'broken'];
        $this->assertSame('invalid', $this->device->RequestFP400ZoneCommand('write', $request));
        $request['mask_hex'] = str_repeat('0', 80);
        $this->assertSame('invalid', $this->device->RequestFP400ZoneCommand('write', $request));
        $request['mask_hex'] = '80' . str_repeat('00', 39);
        $request['revision'] = 'old';
        $this->assertSame('refresh', $this->device->RequestFP400ZoneCommand('write', $request));
        $request['scope'] = 'wrong device';
        $this->assertSame('unavailable', $this->device->RequestFP400ZoneCommand('write', $request));
        $this->assertSame([], $this->gateway->publications);
    }

    public function testTimeoutRequiresAnExplicitReadBeforeRetryingAWrite(): void
    {
        $this->report([]);
        $state = $this->device->GetFP400ZoneState();
        $request = [
            'scope'    => $state['scope'],
            'revision' => $state['revision'],
            'zone_id'  => 1,
            'enabled'  => true,
            'mask_hex' => '80' . str_repeat('00', 39)
        ];
        $this->assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $this->device->RequestFP400ZoneCommand('write', $request));
        $pending = $this->device->GetFP400ZoneState();
        $pending['pending']['deadline'] = 1;
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'FP400ZoneState', json_encode($pending));
        $this->assertSame('unconfirmed', $this->device->GetFP400ZoneState()['result']['status']);
        $this->report([]);
        $this->assertSame('refresh', $this->device->RequestFP400ZoneCommand('write', $request));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $this->device->RequestFP400ZoneCommand('read', $request));
        $this->report([['zone_id' => 1, 'mask_hex' => $request['mask_hex'], 'enabled' => true]]);
        $this->assertNotNull($this->device->GetFP400ZoneState()['revision']);
    }

    public function testUnconfirmedNativeDeactivationReadsBackOnce(): void
    {
        $zone = ['zone_id' => 1, 'mask_hex' => '80' . str_repeat('00', 39), 'enabled' => true];
        $this->report([$zone]);
        $state = $this->device->GetFP400ZoneState();
        $zone['enabled'] = false;
        $this->editor->RequestAction('WriteNativeZone', json_encode($zone + [
            'scope' => $state['scope'], 'revision' => $state['revision']
        ]));
        $this->assertLastPublication('/set', ['native_zone' => $zone]);

        $this->editor->RequestAction('CheckZoneCommand', true);
        $this->assertCount(1, $this->gateway->publications);
        $state = $this->device->GetFP400ZoneState();
        $state['pending']['deadline'] = microtime(true) + 8;
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'FP400ZoneState', json_encode($state));

        $this->editor->RequestAction('CheckZoneCommand', true);
        $this->assertLastPublication('/get', ['native_zones' => '']);
        $this->editor->RequestAction('CheckZoneCommand', true);
        $this->assertCount(2, $this->gateway->publications);
        $this->assertNotNull($this->device->GetFP400ZoneState()['pending']);

        $this->report([$zone]);
        $this->editor->RequestAction('CheckZoneCommand', true);
        $state = $this->device->GetFP400ZoneState();
        $this->assertNull($state['pending']);
        $this->assertSame('reported', $state['result']['status']);
        $this->assertSame([$zone], $state['zones']);
    }

    public function testReadUsesTheLegacyMqttConnectionWhenSelectedOnTheDevice(): void
    {
        $parentID = $this->createGateway('{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}');
        IPS_ConnectInstance($this->deviceID, $parentID);
        $parent = IPS\InstanceManager::getInstanceInterface($parentID);
        $this->editor->RequestAction('ReadNativeZones', json_encode(['scope' => $this->device->GetFP400ZoneState()['scope']]));
        $this->assertCount(1, $parent->publications);
        $this->assertSame(self::TOPIC . '/get', $parent->publications[0]['Topic']);
        $this->assertSame(['native_zones' => ''], json_decode(hex2bin($parent->publications[0]['Payload']), true));
    }

    public function testCalibrationPersistsForTheSelectedMediaAndPhysicalDevice(): void
    {
        IPS_SetProperty($this->editorID, 'FloorPlanID', 12345);
        IPS_ApplyChanges($this->editorID);
        $calibration = ['points' => [[0.1, 0.1], [0.2, 0.1], [0.5, 0.9], [0.5, 0.7]], 'distance' => 2];
        $request = ['scope' => $this->device->GetFP400ZoneState()['scope'], 'media' => 12345] + $calibration;
        $this->editor->RequestAction('SaveFloorPlanCalibration', json_encode($request));
        $this->assertSame($calibration, $this->tileState()['calibration']);
        $this->assertSame(FP400ZoneEditorWithClock::PLAN, $this->tileState()['floorPlan']);
        $request['points'][3] = $request['points'][2];
        $this->editor->RequestAction('SaveFloorPlanCalibration', json_encode($request));
        $this->assertSame($calibration, $this->tileState()['calibration']);

        IPS_SetProperty($this->deviceID, 'MQTTTopic', 'Hall/New Name');
        IPS_ApplyChanges($this->deviceID);
        $this->assertSame($calibration, $this->tileState()['calibration']);
        IPS_SetProperty($this->editorID, 'FloorPlanID', 54321);
        IPS_ApplyChanges($this->editorID);
        $this->assertNull($this->tileState()['calibration']);
    }

    public function testSensorPlacementWorksWithoutMediaAndKeepsReportedMountingSeparate(): void
    {
        $this->device->ReceiveData(json_encode([
            'Topic'   => self::TOPIC,
            'Payload' => bin2hex(json_encode([
                'installation_mode'   => 'wall',
                'side_installation'   => 'left_corner',
                'installation_height' => 2100
            ]))
        ]));
        $state = $this->tileState();
        $this->assertSame(['mode' => 'wall', 'side' => 'left_corner', 'height' => 2100], $state['mounting']);
        $placement = ['mode' => 'ceiling', 'points' => [[0.4, 0.5], [0.6, 0.5]], 'scale' => null, 'room' => [4.5, 6]];
        $request = ['scope' => $state['scope'], 'media' => 0] + $placement;
        $this->editor->RequestAction('SaveSensorPlacement', json_encode($request));
        $this->assertSame($placement, $this->tileState()['placement']);
        $this->assertSame($state['mounting'], $this->tileState()['mounting']);
        $this->assertSame([], $this->gateway->publications);

        $request['points'][1] = $request['points'][0];
        $this->editor->RequestAction('SaveSensorPlacement', json_encode($request));
        $this->assertSame($placement, $this->tileState()['placement']);
    }

    public function testSensorPositionOnFloorPlanPersistsWithItsScale(): void
    {
        IPS_SetProperty($this->editorID, 'FloorPlanID', 12345);
        IPS_ApplyChanges($this->editorID);
        $placement = [
            'mode'   => 'wall',
            'points' => [[0.25, 0.8], [0.5, 0.65]],
            'scale'  => ['points' => [[0.1, 0.1], [0.7, 0.1]], 'distance' => 3],
            'room'   => null
        ];
        $request = ['scope' => $this->tileState()['scope'], 'media' => 12345] + $placement;
        $this->editor->RequestAction('SaveSensorPlacement', json_encode($request));
        $this->assertSame($placement, $this->tileState()['placement']);

        $request['media'] = 12346;
        $request['points'][0] = [0.4, 0.5];
        $this->editor->RequestAction('SaveSensorPlacement', json_encode($request));
        $this->assertSame($placement, $this->tileState()['placement']);
        IPS_SetProperty($this->editorID, 'FloorPlanID', 12346);
        IPS_ApplyChanges($this->editorID);
        $this->assertNull($this->tileState()['placement']);
    }

    public function testTileIdentifiesItsConfiguredFP400ByCategoryPathAndInstanceID(): void
    {
        $floor = IPS_CreateCategory();
        IPS_SetName($floor, 'Obergeschoss');
        $room = IPS_CreateCategory();
        IPS_SetName($room, 'Bad');
        IPS_SetParent($room, $floor);
        IPS_SetName($this->deviceID, 'Radar');
        IPS_SetParent($this->deviceID, $room);

        $state = $this->tileState();
        $this->assertSame('Radar', $state['device']);
        $this->assertSame('Obergeschoss\\Bad', $state['devicePath']);
        $this->assertSame($this->deviceID, $state['deviceID']);

        IPS_SetParent($this->deviceID, 0);
        $state = $this->tileState();
        $this->assertSame('', $state['devicePath']);
        $this->assertSame($this->deviceID, $state['deviceID']);

        IPS_SetProperty($this->editorID, 'DeviceID', 0);
        IPS_ApplyChanges($this->editorID);
        $state = $this->tileState();
        $this->assertSame('', $state['device']);
        $this->assertSame('', $state['devicePath']);
        $this->assertSame(0, $state['deviceID']);
    }

    public function testSoftwareModeReadsAndSavesWithoutNativeZoneSupport(): void
    {
        $bridge = $this->enableSoftwareZones();
        $rectangle = ['x_min' => -45.0, 'x_max' => 80.0, 'y_min' => 110.0, 'y_max' => 285.0];
        $state = $this->tileState();
        $this->assertFalse($state['native']);
        $this->assertNull($state['software']['zones']);
        $this->assertSame('Softwarezone 12: Zielanzahl', $this->device->Translate('Software Zone 12 Count'));
        $this->editor->RequestAction('ReadSoftwareZones', json_encode(['scope' => $state['scope']], JSON_THROW_ON_ERROR));
        $state = $this->tileState();
        $this->assertSame([], $state['software']['zones']);
        $this->editor->RequestAction('WriteSoftwareZone', json_encode([
            'scope'     => $state['scope'],
            'revision'  => $state['software']['revision'],
            'zone_id'   => 1,
            'rectangle' => $rectangle
        ], JSON_THROW_ON_ERROR));
        $this->assertSame([[$bridge, '0x00158d0000000012', [$rectangle]]], $this->device->softwareWrites);
        $this->assertEquals($rectangle, $this->tileState()['software']['zones'][0]['rectangle']);
        $this->editor->RequestAction('GetSoftwareZoneStatus', json_encode(['scope' => $state['scope']], JSON_THROW_ON_ERROR));
        $poll = $this->editor->lastVisualizationState;
        $this->assertSame('software_poll', $poll['statusMode']);
        $this->assertSame($state['scope'], $poll['scope']);
        $this->assertSame($state['media'], $poll['media']);
        $this->assertSame($this->tileState()['software'], $poll['software']);
        $this->assertArrayNotHasKey('zones', $poll);
        $this->assertSame([], $this->gateway->publications);
    }

    public function testSoftwareWritesRequireCurrentRevisionAndConfirmationForRenumbering(): void
    {
        $this->enableSoftwareZones();
        $first = ['x_min' => -40.0, 'x_max' => 0.0, 'y_min' => 100.0, 'y_max' => 250.0];
        $second = ['x_min' => 0.0, 'x_max' => 40.0, 'y_min' => 100.0, 'y_max' => 250.0];
        $this->device->softwareZones = [$first, $second];
        $scope = $this->tileState()['scope'];
        $this->assertSame('reported', $this->device->RequestFP400SoftwareZoneCommand('read', ['scope' => $scope]));
        $request = ['scope' => $scope, 'revision' => $this->tileState()['software']['revision'], 'zone_id' => 1];
        $this->assertSame('invalid', $this->device->RequestFP400SoftwareZoneCommand('remove', $request));
        $request['confirm_shift'] = true;
        $this->device->softwareZones = [$second, $first];
        $this->assertSame('refresh', $this->device->RequestFP400SoftwareZoneCommand('remove', $request));
        $this->assertSame([], $this->device->softwareWrites);
        $request['revision'] = $this->tileState()['software']['revision'];
        $this->device->acceptSoftwareWrite = false;
        $this->assertSame('unconfirmed', $this->device->RequestFP400SoftwareZoneCommand('remove', $request));
        $this->assertCount(2, $this->tileState()['software']['zones']);
        $this->device->acceptSoftwareWrite = true;
        $this->assertSame('reported', $this->device->RequestFP400SoftwareZoneCommand('remove', $request));
        $this->assertSame([$first], $this->device->softwareZones);
    }

    public function testSoftwareZoneVariablesAppearWithoutRefreshingDeviceExposes(): void
    {
        $this->enableSoftwareZones();
        $this->device->softwareZones = [
            ['x_min' => -40.0, 'x_max' => 0.0, 'y_min' => 100.0, 'y_max' => 250.0],
            ['x_min' => 0.0, 'x_max' => 40.0, 'y_min' => 100.0, 'y_max' => 250.0]
        ];
        $publish = function (array $payload): void
        {
            $this->device->ReceiveData(json_encode([
                'Topic'   => self::TOPIC,
                'Payload' => bin2hex(json_encode($payload, JSON_THROW_ON_ERROR))
            ], JSON_THROW_ON_ERROR));
        };
        $publish(['software_zone_1_occupancy' => true, 'software_zone_1_count' => 2]);
        $occupancy = @IPS_GetObjectIDByIdent('software_zone_1_occupancy', $this->deviceID);
        $count = @IPS_GetObjectIDByIdent('software_zone_1_count', $this->deviceID);
        $this->assertIsInt($occupancy);
        $this->assertIsInt($count);
        $this->assertSame(VARIABLETYPE_BOOLEAN, IPS_GetVariable($occupancy)['VariableType']);
        $this->assertSame(VARIABLETYPE_INTEGER, IPS_GetVariable($count)['VariableType']);
        $this->assertTrue(GetValue($occupancy));
        $this->assertSame(2, GetValue($count));

        $scope = $this->tileState()['scope'];
        $this->assertSame('reported', $this->device->RequestFP400SoftwareZoneCommand('read', ['scope' => $scope]));
        $secondOccupancy = @IPS_GetObjectIDByIdent('software_zone_2_occupancy', $this->deviceID);
        $secondCount = @IPS_GetObjectIDByIdent('software_zone_2_count', $this->deviceID);
        $this->assertIsInt($secondOccupancy);
        $this->assertIsInt($secondCount);

        $publish(['software_zone_1_occupancy' => false, 'software_zone_1_count' => 0, 'software_zone_2_occupancy' => true, 'software_zone_2_count' => 1]);
        $this->assertFalse(GetValue($occupancy));
        $this->assertSame(0, GetValue($count));
        $this->assertTrue(GetValue($secondOccupancy));
        $this->assertSame(1, GetValue($secondCount));
    }

    public function testSoftwareRemovalPreviewFindsReferencesWithoutChangingTheZones(): void
    {
        $this->enableSoftwareZones();
        $zone = ['x_min' => -40.0, 'x_max' => 0.0, 'y_min' => 100.0, 'y_max' => 250.0];
        $this->device->softwareZones = [$zone, $zone, $zone];
        $scope = $this->tileState()['scope'];
        $this->assertSame('reported', $this->device->RequestFP400SoftwareZoneCommand('read', ['scope' => $scope]));
        $unaffected = IPS_GetObjectIDByIdent('software_zone_1_occupancy', $this->deviceID);
        $removed = IPS_GetObjectIDByIdent('software_zone_2_occupancy', $this->deviceID);
        $shifted = IPS_GetObjectIDByIdent('software_zone_3_count', $this->deviceID);
        $php = IPS_CreateScript(SCRIPTTYPE_PHP);
        IPS_SetName($php, 'Duschlicht');
        IPS_SetScriptContent($php, "<?php\n// GetValue($shifted);\nGetValue($unaffected);\nGetValueBoolean($removed);\n"
            . "IPS_GetObjectIDByIdent('software_zone_3_count', {$this->deviceID});\n");
        $flow = IPS_CreateScript(1);
        IPS_SetName($flow, 'Badewannenlicht');
        IPS_SetScriptContent($flow, json_encode(['actions' => [['parameters' => [
            'ACTIONS'   => [['targetID' => $unaffected]],
            'CONDITION' => json_encode([['rules' => ['variable' => [
                ['variableID' => $unaffected, 'type' => 1, 'value' => $shifted],
                ['variableID' => $unaffected, 'type' => 0, 'value' => $removed]
            ]]]], JSON_THROW_ON_ERROR)
        ]]]], JSON_THROW_ON_ERROR));

        $revision = $this->tileState()['software']['revision'];
        $request = ['scope' => $scope, 'revision' => $revision, 'zone_id' => 2];
        $this->editor->RequestAction('PreviewSoftwareZoneRemoval', json_encode($request, JSON_THROW_ON_ERROR));
        $state = $this->editor->lastVisualizationState;
        $this->assertSame('software_removal_preview', $state['statusMode']);
        $this->assertSame(2, $state['softwareRemoval']['zone']);
        $this->assertSame(3, $state['softwareRemoval']['last']);
        $this->assertSame([
            ['zone' => 2, 'field' => 'occupancy', 'id' => $php, 'path' => IPS_GetLocation($php), 'type' => 'php', 'use' => 'php', 'line' => 4],
            ['zone' => 3, 'field' => 'count', 'id' => $flow, 'path' => IPS_GetLocation($flow), 'type' => 'flow', 'use' => 'condition', 'line' => null],
            ['zone' => 3, 'field' => 'count', 'id' => $php, 'path' => IPS_GetLocation($php), 'type' => 'php', 'use' => 'php', 'line' => 5]
        ], $state['softwareRemoval']['references']);
        $this->assertSame([], $this->device->softwareWrites);
        $this->assertSame($revision, $this->tileState()['software']['revision']);

        $request['revision'] = 'stale';
        $this->editor->RequestAction('PreviewSoftwareZoneRemoval', json_encode($request, JSON_THROW_ON_ERROR));
        $this->assertSame('refresh', $this->editor->lastVisualizationState['status']);
        $this->assertArrayNotHasKey('softwareRemoval', $this->editor->lastVisualizationState);
    }

    public function testSoftwareReferencesRecognizeEventTriggersConditionsAndActions(): void
    {
        $matchEvent = new ReflectionMethod(\Zigbee2MQTT\SoftwareZoneReferences::class, 'MatchEvent');
        $this->assertSame([
            [12345, 'trigger', null], [23456, 'condition', null], [34567, 'action', null], ['45678', 'php', 1]
        ], $matchEvent->invoke(null, [
            'TriggerVariableID' => 12345,
            'EventConditions'   => [['rules' => ['variable' => [['variableID' => 23456, 'type' => 0, 'value' => true]]]]],
            'ScheduleActions'   => [['ActionParameters' => ['TARGET' => 34567]]],
            'EventScript'       => 'GetValue(45678);'
        ], 56789, []));
    }

    public function testRepeatedFP400ReportsPreserveEdgesAndEvents(): void
    {
        $this->enableSoftwareZones();
        foreach (['occupancy_1', 'occupancy_3', 'software_zone_1_occupancy', 'human_count', 'linkquality', 'last_seen', 'action'] as $name) {
            $type = match ($name) {
                'action'                                  => 'String',
                'human_count', 'linkquality', 'last_seen' => 'Integer',
                default                                   => 'Boolean'
            };
            (new ReflectionMethod($this->device, 'RegisterVariable' . $type))->invoke($this->device, $name, $name);
        }
        $publish = function (array $body, bool $retained = false, string $suffix = ''): array
        {
            $this->device->writes = [];
            $this->device->ReceiveData(json_encode([
                'Topic'   => self::TOPIC . $suffix,
                'Payload' => bin2hex(json_encode($body, JSON_THROW_ON_ERROR)),
                'Retain'  => $retained
            ], JSON_THROW_ON_ERROR));
            return array_column($this->device->writes, 0);
        };
        $p = ['occupancy_1' => false, 'occupancy_3' => false, 'software_zone_1_occupancy' => false, 'human_count' => 0, 'last_seen' => 1700000000000, 'linkquality' => 100];
        $this->assertSame(array_keys($p), $publish($p));
        $this->device->tileChecks = 0;
        $this->assertSame(array_keys($p), $publish($p));
        $this->assertSame(1, $this->device->tileChecks);
        $this->assertSame(array_keys($p), $publish($p));
        $this->assertSame(2, $this->device->tileChecks);
        $p['last_seen'] += 1000;
        $p['linkquality'] = 144;
        $this->assertSame(array_keys($p), $publish($p));
        $this->assertSame(1700000001, GetValue(IPS_GetObjectIDByIdent('last_seen', $this->deviceID)));
        $this->assertSame(144, GetValue(IPS_GetObjectIDByIdent('linkquality', $this->deviceID)));
        $this->assertSame($p, $this->device->latestPayload);
        $this->assertSame($p['last_seen'], $this->device->lastPayload['last_seen']);
        foreach (['occupancy_1', 'occupancy_3', 'software_zone_1_occupancy'] as $key) {
            foreach ([true, false, true, false] as $value) {
                $p[$key] = $value;
                $this->assertContains($key, $publish($p));
                $this->assertSame($value, GetValue(IPS_GetObjectIDByIdent($key, $this->deviceID)));
            }
        }
        foreach (['enter_3', 'enter_3', 'leave_3', 'leave_3'] as $action) {
            $this->assertContains('action', $publish($p + ['action' => $action]));
        }
        $this->assertContains('action', $publish(['action' => 'leave']));
        $this->assertContains('action', $publish(['action' => 'leave']));
        $partial = ['occupancy_1' => false, 'last_seen' => $p['last_seen']];
        $this->assertContains('occupancy_1', $publish($partial));
        $this->assertContains('occupancy_1', $publish($partial));
        $publish(['occupancy_3' => true]);
        $this->assertContains('occupancy_3', $publish($p));
        $this->assertFalse(GetValue(IPS_GetObjectIDByIdent('occupancy_3', $this->deviceID)));
        $this->assertContains('occupancy_1', $publish($p, true));
        $publish(['state' => 'offline'], false, '/availability');
        $this->assertContains('occupancy_1', $publish($p));
        $this->assertSame(array_keys($p), $publish($p));
        (new ReflectionMethod($this->device, 'WriteAttributeArray'))->invoke($this->device, 'Exposes', [['property' => 'occupancy_1', 'access' => 1]]);
        $this->device->MessageSink(time(), $this->deviceID, FM_CONNECT, []);
        $this->assertContains('occupancy_1', $publish($p));
        (new ReflectionMethod($this->device, 'WriteAttributeString'))->invoke($this->device, 'Model', 'Other');
        $this->assertContains('occupancy_1', $publish($p));
        $this->assertContains('occupancy_1', $publish($p));
    }

    public function testOverviewRequiresZonesAndAreasFromTheSameDirectRead(): void
    {
        $this->enableAreas();
        $this->assertFalse($this->tileState()['overviewReady']);
        $this->backupAction('ReadAreas');
        $this->assertTrue($this->replyAreas([], $this->areaMasks())['overviewReady']);
        $this->report([]);
        $this->assertTrue($this->tileState()['overviewReady']);
        $this->report([['zone_id' => 3, 'mask_hex' => str_repeat('ac', 40), 'enabled' => false]]);
        $this->assertFalse($this->tileState()['overviewReady']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testAreaEditorRequiresAllExposesAndNeverFallsBackToCachedReports(): void
    {
        $this->assertFalse($this->tileState()['areaSupported']);
        $this->assertSame('unavailable', $this->backupAction('ReadAreas')['status']);
        $this->assertSame([], $this->gateway->publications);
        $this->enableAreas();
        $this->assertTrue($this->tileState()['areaSupported']);
        $this->assertTrue($this->backupAction('ReadAreas')['pending']);
        $pending = $this->device->GetFP400ZoneState()['pending'];
        $reply = ['transaction' => $pending['id'], 'ieee_address' => self::IEEE, 'native_zones' => [], 'status' => 'ok'];
        $this->publishReport($this->areaMasks() + ['native_zones' => []]);
        $this->publishReport($reply + ['areas' => $this->areaMasks()], self::DIRECT_RESPONSE, true);
        $this->publishReport(['transaction' => str_repeat('b', 24), 'areas' => $this->areaMasks()] + $reply, self::DIRECT_RESPONSE);
        $this->assertTrue($this->backupAction('CheckZoneCommand')['pending']);
        $this->publishReport($reply, self::DIRECT_RESPONSE);
        $state = $this->backupAction('CheckZoneCommand');
        $this->assertSame('invalid_areas', $state['status']);
        $this->assertNull($state['areaRevision']);
        $this->assertNull($state['areas']);
        $this->assertCount(1, $this->gateway->publications);
    }

    public function testAreaWriteRequiresPreflightAndConfirmsAllMasksByDirectReadOnly(): void
    {
        $this->enableAreas();
        $areas = $this->areaMasks();
        $this->backupAction('ReadAreas');
        $state = $this->replyAreas([], array_reverse($areas));
        $this->assertSame('areas_loaded', $state['status']);
        $this->assertSame('areas', $state['statusMode']);
        $this->assertSame($areas, $state['areas']);
        $areas['edge_mask_hex'] = '8a' . str_repeat('0', 78);
        $edit = ['areaRevision' => $state['areaRevision'], 'confirmed' => true, 'area' => 'edge_mask_hex', 'mask_hex' => strtoupper($areas['edge_mask_hex'])];
        foreach ([['confirmed' => false], ['area' => 'native_zone'], ['mask_hex' => '12'], ['areaRevision' => 'obsolete']] as $invalid) {
            $this->assertFalse($this->backupAction('WriteArea', $invalid + $edit)['pending']);
        }
        $this->assertCount(1, $this->gateway->publications);
        $this->assertTrue($this->backupAction('WriteArea', $edit)['pending']);
        $this->assertTrue($this->replyAreas([], $this->areaMasks())['pending']);
        $this->assertLastPublication('/set', ['edge_mask_hex' => $areas['edge_mask_hex']]);
        $this->publishReport(['native_zones' => []] + $areas);
        $this->assertTrue($this->backupAction('CheckZoneCommand')['pending']);
        $this->assertTrue($this->backupAction('CheckZoneCommand')['pending']);
        $this->assertCount(4, $this->gateway->publications);
        $state = $this->replyAreas([], $areas);
        $this->assertSame('area_saved', $state['status']);
        $this->assertSame($areas, $state['areas']);
        $this->assertNotSame($edit['areaRevision'], $state['areaRevision']);
        $clear = ['mask_hex' => str_repeat('0', 80), 'areaRevision' => $state['areaRevision']] + $edit;
        $this->assertSame('invalid', $this->backupAction('WriteArea', $clear)['status']);
        $this->assertCount(4, $this->gateway->publications);
        $this->assertTrue($this->backupAction('WriteArea', ['confirmEmpty' => true] + $clear)['pending']);
        $areas['entry_exit_mask_hex'] = str_repeat('f', 80);
        $this->assertSame('area_changed', $this->replyAreas([], $areas)['status']);
        $this->assertCount(5, $this->gateway->publications);
    }

    public function testOlderExtensionKeepsMatchingNativeStateWithoutProducingAPartialBackup(): void
    {
        $this->enableAreas();
        $this->previewBackup([]);
        $state = $this->device->GetFP400ZoneState();
        $this->assertTrue($this->device->listState()['valid']);
        $this->backupAction('PreviewNativeZoneBackup', ['areas' => true]);
        $this->publishReport([
            'transaction'  => $this->device->GetFP400ZoneState()['pending']['id'],
            'ieee_address' => self::IEEE,
            'status'       => 'ok',
            'native_zones' => []
        ], self::DIRECT_RESPONSE);
        $reply = $this->backupAction('CheckZoneCommand');
        $this->assertSame('invalid_areas', $reply['status']);
        $this->assertArrayNotHasKey('backup', $reply);
        $this->assertSame($state['revision'], $reply['revision']);
        $this->assertTrue($this->device->listState()['valid']);
        $this->assertSame('backup_ready', $this->previewBackup([])['status']);
    }

    public function testAreaTimeoutAndLateConfirmationNeverRepeatOrConfirmTheWrite(): void
    {
        $this->enableAreas();
        $areas = ['interference_mask_hex' => str_repeat('f', 80)] + $this->areaMasks();
        $this->backupAction('ReadAreas');
        $state = $this->replyAreas([], $areas);
        $request = ['areaRevision' => $state['areaRevision'], 'confirmed' => true, 'area' => 'interference_mask_hex',
            'mask_hex'             => str_repeat('0', 80), 'confirmEmpty' => true];
        $this->backupAction('WriteArea', $request);
        $this->replyAreas([], $areas);
        $this->assertLastPublication('/set', ['interference_mask_hex' => str_repeat('0', 80)]);
        $this->backupAction('CheckZoneCommand');
        $this->expireZoneCommand();
        $reply = $this->replyAreas([], $this->areaMasks());
        $this->assertSame('unconfirmed', $reply['status']);
        $this->assertNull($reply['areaRevision']);
        $this->assertSame('area_changed', $this->backupAction('WriteArea', $request)['status']);
        $this->assertCount(4, $this->gateway->publications);
    }

    public function testAreaPreflightNeverSendsAfterEditorReconfiguration(): void
    {
        $this->enableAreas();
        $this->backupAction('ReadAreas');
        $state = $this->replyAreas([], $this->areaMasks());
        $this->backupAction('WriteArea', ['areaRevision' => $state['areaRevision'], 'confirmed' => true,
            'area'                                       => 'entry_exit_mask_hex', 'mask_hex' => str_repeat('4', 80)]);
        $id = $this->device->GetFP400ZoneState()['pending']['id'];
        $this->publishReport(['transaction' => $id, 'ieee_address' => self::IEEE, 'status' => 'ok',
            'native_zones'                  => [], 'areas' => $this->areaMasks()], self::DIRECT_RESPONSE);
        $this->assertTrue($this->backupAction('GetZoneEditorState')['pending']);
        IPS_ApplyChanges($this->editorID);
        $this->assertFalse($this->backupAction('CheckZoneCommand')['pending']);
        $this->assertCount(2, $this->gateway->publications);
    }

    public function testAreaReadRequiresMatchingTextExposesWithReadAndWriteAccess(): void
    {
        $this->enableAreas();
        $items = (new ReflectionMethod($this->device, 'ReadAttributeArray'))->invoke($this->device, 'Exposes');
        foreach ([['access' => 5], ['access' => 3], ['type' => 'binary']] as $change) {
            $exposes = $items;
            $exposes[4] = $change + $items[4];
            (new ReflectionMethod($this->device, 'WriteAttributeArray'))->invoke($this->device, 'Exposes', $exposes);
            $this->assertSame('unavailable', $this->backupAction('ReadAreas')['status']);
            $this->assertFalse($this->tileState()['areaSupported']);
            $this->assertTrue($this->tileState()['native']);
        }
        $this->assertSame([], $this->gateway->publications);
    }

    private function expireZoneCommand(): void
    {
        $raw = (new ReflectionMethod($this->device, 'GetBuffer'))->invoke($this->device, 'FP400ZoneState');
        $state = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $state['pending']['deadline'] = 1;
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'FP400ZoneState', json_encode($state));
    }

    private function selectZoneStatus(): void
    {
        $this->zoneStatusRows();
        foreach (['native_zones_valid', 'native_zones_count', 'native_zone_2_present', 'native_zone_8_present'] as $ident) {
            $this->device->RequestAction('ToggleVariableCreation', $ident);
        }
    }

    private function zoneStatusTimerActive(): bool
    {
        return (new ReflectionMethod($this->device, 'GetTimerInterval'))->invoke($this->device, 'FP400ZoneStatusTimeout') > 0;
    }

    private function zoneStatusRows(): array
    {
        $rows = (new ReflectionMethod($this->device, 'BuildVariableSelectionFormValues'))->invoke($this->device);
        return array_filter(array_column($rows, null, 'ident'), static fn (string $ident): bool => preg_match('/^native_(zones_(valid|count)|zone_[1-8]_present)$/D', $ident) === 1, ARRAY_FILTER_USE_KEY);
    }

    private function zoneStatusValue(string $ident): bool|int
    {
        return GetValue(IPS_GetObjectIDByIdent($ident, $this->deviceID));
    }

    private function confirmList(array $zones): void
    {
        $this->publishReport([
            'transaction'  => $this->requestDirectRead(),
            'ieee_address' => self::IEEE,
            'status'       => 'ok',
            'native_zones' => $zones
        ], self::DIRECT_RESPONSE);
    }

    private function restoreSelection(array $data, array $zones, array $selection): array
    {
        $this->backupAction('CompareNativeZoneBackup', $this->comparisonTarget($data));
        $comparison = $this->completeComparison($zones)['comparison'];
        $this->gateway->publications = [];
        return ['requestId' => 'restore-1', 'token' => $comparison['token'], 'confirmed' => true, 'labels' => true, 'zones' => $selection];
    }

    private function restoreRead(array $zones): array
    {
        $pending = $this->device->GetFP400ZoneState()['pending'];
        $this->assertSame('read_direct', $pending['action']);
        $this->publishReport(['transaction' => $pending['id'], 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => $zones], self::DIRECT_RESPONSE);
        return $this->backupAction('CheckZoneCommand');
    }

    private function comparisonTarget(array $data): array
    {
        $preview = $this->backupAction('PreviewNativeZoneImport', ['content' => $this->backupJson($data)]);
        $this->backupAction('ImportNativeZoneBackup', ['token' => $preview['preview']['token'], 'confirmEmpty' => true, 'confirmForeign' => true]);
        $row = $this->backupAction('ListNativeZoneBackups')['items'][0];
        return ['id' => $row['id'], 'digest' => $row['digest'], 'requestId' => 'compare-1'];
    }

    private function completeComparison(array $zones): array
    {
        $transaction = $this->device->GetFP400ZoneState()['pending']['id'];
        $this->publishReport(['transaction' => $transaction, 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => $zones], self::DIRECT_RESPONSE);
        $this->report([]);
        return $this->backupAction('CheckZoneCommand');
    }

    private function backupDocument(): array
    {
        mkdir($this->editor->backupRoot, 0700);
        return [
            'format'   => 'Zigbee2MQTT.FP400.NativeZones', 'version' => 1, 'created' => '2026-11-11T12:00:00+01:00', 'comment' => 'Test',
            'device'   => ['model' => 'FP400', 'ieee' => self::IEEE, 'name' => 'Sensor', 'firmware' => null],
            'mounting' => ['mode' => 'ceiling', 'side' => null, 'height' => 2500, 'editor_mode' => null, 'direction' => null],
            'zones'    => [['zone_id' => 2, 'mask_hex' => str_repeat('a1', 40), 'enabled' => true, 'label' => 'Desk']]
        ];
    }

    private function backupJson(array $data): string
    {
        $data['checksum'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    private function backupAction(string $action, array $fields = []): array
    {
        $fields['scope'] = $this->device->GetFP400ZoneState()['scope'];
        $this->editor->RequestAction($action, json_encode($fields, JSON_THROW_ON_ERROR));
        return $this->editor->lastVisualizationState;
    }

    private function enableAreas(): void
    {
        $items = (new ReflectionMethod($this->device, 'ReadAttributeArray'))->invoke($this->device, 'Exposes');
        foreach (array_keys($this->areaMasks()) as $key) {
            $items[] = ['property' => $key, 'type' => 'text', 'access' => 7];
        }
        (new ReflectionMethod($this->device, 'WriteAttributeArray'))->invoke($this->device, 'Exposes', $items);
    }

    private function areaMasks(): array
    {
        return array_fill_keys(['entry_exit_mask_hex', 'interference_mask_hex', 'edge_mask_hex'], str_repeat('0', 80));
    }

    private function replyAreas(array $zones, array $areas): array
    {
        $request = end($this->gateway->publications);
        $this->assertSame('room/z2m/SymconExtension/request/getFP400Zones/' . self::IEEE, $request['Topic']);
        $payload = json_decode(hex2bin($request['Payload']), true);
        $this->assertTrue($payload['areas']);
        $this->publishReport([
            'transaction'  => $payload['transaction'],
            'ieee_address' => self::IEEE,
            'status'       => 'ok',
            'native_zones' => $zones,
            'areas'        => $areas
        ], self::DIRECT_RESPONSE);
        return $this->backupAction('CheckZoneCommand');
    }

    private function previewBackup(array $zones): array
    {
        if (!is_dir($this->editor->backupRoot)) {
            mkdir($this->editor->backupRoot, 0700);
        }
        $this->assertTrue($this->backupAction('PreviewNativeZoneBackup')['pending']);
        $request = end($this->gateway->publications);
        $this->assertSame('room/z2m/SymconExtension/request/getFP400Zones/' . self::IEEE, $request['Topic']);
        $transaction = json_decode(hex2bin($request['Payload']), true)['transaction'];
        $this->report([]);
        $this->assertTrue($this->backupAction('CheckZoneCommand')['pending']);
        $this->publishReport(['transaction' => $transaction, 'ieee_address' => self::IEEE, 'status' => 'ok', 'native_zones' => $zones], self::DIRECT_RESPONSE);
        return $this->backupAction('CheckZoneCommand');
    }

    private function requestDirectRead(): string
    {
        $state = $this->device->GetFP400ZoneState();
        $id = $this->device->RequestFP400ZoneCommand('read_direct', ['scope' => $state['scope']]);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $id);
        $request = end($this->gateway->publications);
        $this->assertSame('room/z2m/SymconExtension/request/getFP400Zones/' . self::IEEE, $request['Topic']);
        $this->assertSame(['transaction' => $id], json_decode(hex2bin($request['Payload']), true));
        return $id;
    }

    private function enableSoftwareZones(): int
    {
        $attribute = new ReflectionMethod($this->device, 'WriteAttributeArray');
        $attribute->invoke($this->device, 'DeviceOptionDefinitions', [FP400SoftwareDevice::OPTION]);
        $attribute->invoke($this->device, 'Exposes', []);
        $bridge = IPS_CreateInstance('{00160D82-9E2F-D1BD-6D0B-952F945332C5}');
        IPS_SetProperty($bridge, 'MQTTBaseTopic', 'room/z2m');
        IPS_ApplyChanges($bridge);
        IPS_ConnectInstance($bridge, IPS_GetInstance($this->deviceID)['ConnectionID']);
        return $bridge;
    }

    private function tileState(): array
    {
        preg_match('/<script id="initialState" type="application\/json">(.*?)<\/script>/s', $this->editor->GetVisualizationTile(), $matches);
        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private function createGateway(string $module): int
    {
        $id = IPS\ObjectManager::registerObject(1);
        IPS\InstanceManager::createInstance($id, array_replace(
            IPS\ModuleLoader::getModule(self::MQTT_CLIENT),
            ['ModuleID' => $module, 'Class' => FP400MqttRecorder::class]
        ));
        return $id;
    }

    private function report(array $zones, bool $retained = false, string $topic = self::TOPIC): void
    {
        $this->publishReport(['native_zones' => $zones], $topic, $retained);
    }

    private function publishReport(array $payload, string $topic = self::TOPIC, bool $retained = false): void
    {
        $this->device->ReceiveData(json_encode([
            'Topic'   => $topic,
            'Retain'  => $retained,
            'Payload' => bin2hex(json_encode($payload, JSON_THROW_ON_ERROR))
        ], JSON_THROW_ON_ERROR));
    }

    private function assertLastPublication(string $suffix, array $payload): void
    {
        $publication = end($this->gateway->publications);
        $this->assertIsArray($publication);
        $this->assertSame(self::TOPIC . $suffix, $publication['Topic']);
        $this->assertSame($payload, json_decode(hex2bin($publication['Payload']), true));
    }
}

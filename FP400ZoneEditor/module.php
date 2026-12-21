<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/AttributeArrayHelper.php';
require_once dirname(__DIR__) . '/libs/ModuleConstants.php';
require_once dirname(__DIR__) . '/libs/ModuleUpdateGuard.php';
require_once __DIR__ . '/SoftwareZoneReferences.php';
require_once __DIR__ . '/NativeZoneBackup.php';
require_once __DIR__ . '/NativeZoneComparison.php';
require_once __DIR__ . '/NativeZoneRestore.php';

/**
 * Presents the FP400's native and software zones on an optional, calibrated floor plan.
 */
class Zigbee2MQTTFP400ZoneEditor extends IPSModuleStrict
{
    use \Zigbee2MQTT\AttributeArrayHelper;
    use \Zigbee2MQTT\Constants;
    use \Zigbee2MQTT\NativeZoneBackup;
    use \Zigbee2MQTT\NativeZoneComparison;
    use \Zigbee2MQTT\NativeZoneRestore;

    private const TIMER = 'CheckZoneCommand';
    private const PLAN_LIMIT = 4 * 1024 * 1024;
    private const JSON = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger('DeviceID', 0);
        $this->RegisterPropertyInteger('FloorPlanID', 0);
        $this->RegisterAttributeArray('Calibration', []);
        $this->RegisterAttributeArray('SensorPlacement', []);
        $this->RegisterAttributeArray('ZoneLabels', []);
        $this->RegisterTimer(self::TIMER, 0, '@IPS_RequestAction($_IPS[\'TARGET\'], \'CheckZoneCommand\', true);');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->SetBuffer('NativeRestoreCandidate', '');
        $restore = json_decode($this->GetBuffer('NativeRestore'), true);
        if ($restore !== null) {
            $this->FinishNativeRestore($restore, 'restore_interrupted');
        }
        // Never resume an uncommitted area edit after a change of editor configuration.
        $command = json_decode($this->GetBuffer('ZoneCommand'), true);
        if (($command['command'] ?? '') === 'area_preflight') {
            $this->SetBuffer('ZoneCommand', '');
        }
        $this->SetVisualizationType(INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN);
        $this->SetTimerInterval(self::TIMER, $this->GetBuffer('ZoneCommand') === '' ? 0 : 1000);
    }

    public function GetVisualizationTile(): string
    {
        return \Zigbee2MQTT\ModuleUpdateGuard::Execute(function (): string
        {
            $template = file_get_contents(__DIR__ . '/module.html');
            $editor = file_get_contents(__DIR__ . '/editor.js');
            $grid = file_get_contents(__DIR__ . '/grid.js');
            $theme = file_get_contents(dirname(__DIR__) . '/libs/Visualization/tiles/theme_support.html');
            $state = $this->BuildEditorState($this->ReadDeviceZoneState(), '', true);
            return strtr($template, [
                '__FP400_THEME__'      => $theme,
                '__FP400_STATE__'      => json_encode($state, self::JSON),
                '__FP400_GRID__'       => $grid,
                '__FP400_COMPARISON__' => file_get_contents(__DIR__ . '/zoneComparison.js'),
                '__FP400_RESTORE__'    => file_get_contents(__DIR__ . '/zoneRestore.js'),
                '__FP400_BACKUPS__'    => file_get_contents(__DIR__ . '/backupManager.js'),
                '__FP400_EDITOR__'     => $editor
            ]);
        }, '');
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        \Zigbee2MQTT\ModuleUpdateGuard::Execute(function () use ($Ident, $Value): void
        {
            $lock = 'Z2M_FP400_Editor_' . $this->InstanceID;
            if (!IPS_SemaphoreEnter($lock, 1000)) {
                return;
            }
            try {
                $this->HandleEditorAction($Ident, $Value);
            } finally {
                IPS_SemaphoreLeave($lock);
            }
        }, null);
    }

    protected function ReadFloorPlan(int $media): string
    {
        if ($media <= 0 || !IPS_MediaExists($media) || (IPS_GetMedia($media)['MediaType'] ?? 0) !== MEDIATYPE_IMAGE) {
            return '';
        }
        $content = @IPS_GetMediaContent($media);
        if (!\is_string($content) || strlen($content) > 4 * (int) ceil(self::PLAN_LIMIT / 3)) {
            return '';
        }
        $bytes = base64_decode($content, true);
        if ($bytes === false || strlen($bytes) > self::PLAN_LIMIT) {
            return '';
        }
        $image = @getimagesizefromstring($bytes);
        if ($image === false || max($image[0], $image[1]) > 4096 || !\in_array($image['mime'], ['image/png', 'image/jpeg'], true)) {
            return '';
        }
        return 'data:' . $image['mime'] . ';base64,' . base64_encode($bytes);
    }

    private function HandleEditorAction(string $action, mixed $input): void
    {
        $device = $this->ReadDeviceZoneState();
        $restore = json_decode($this->GetBuffer('NativeRestore'), true);
        if ($restore !== null && ($action === self::TIMER || $action === 'GetZoneEditorState')) {
            if ($action === self::TIMER) {
                $this->AdvanceNativeRestore($device, $restore);
            } else {
                $this->PublishEditorState($device);
            }
            return;
        }
        if ($action === self::TIMER) {
            $pending = $device['pending'] ?? null;
            if ($pending !== null && Z2M_VerifyPendingFP400ZoneCommand(
                $this->ReadPropertyInteger('DeviceID'),
                $device['scope'],
                $pending['id']
            )) {
                $device = $this->ReadDeviceZoneState();
            }
            $this->CheckCommand($device, true, true);
            return;
        }
        if ($action === 'GetZoneEditorState') {
            if (($device['pending'] ?? null) !== null || $this->GetBuffer('ZoneCommand') !== '') {
                $this->SetTimerInterval(self::TIMER, 1000);
            }
            $this->CheckCommand($device);
            return;
        }
        $limit = $action === 'PreviewNativeZoneImport' ? 2 * \Zigbee2MQTT\NativeZoneBackupFormat::MAX_BYTES + 1024 : 4096;
        // Keep the restore selection a JSON array. Numeric object keys must not become a list.
        $request = \is_string($input) && strlen($input) <= $limit ? json_decode($input, $action !== 'RestoreNativeZones') : null;
        if ($request instanceof \stdClass) {
            $request = (array) $request;
        }
        if (!\is_array($request) || $device === [] || ($request['scope'] ?? null) !== $device['scope']) {
            $this->PublishEditorState($device, 'unavailable');
            return;
        }
        if ($action === 'GetNativeRestoreStatus') {
            $this->PublishBackupResponse($device, $request, $this->NativeRestoreStatus($request, $restore));
            return;
        }
        if ($restore !== null) {
            if (\in_array($action, self::BACKUP_ACTIONS, true) && $action !== 'SaveNativeZoneBackup') {
                $this->PublishBackupResponse($device, $request, ['status' => 'busy']);
            } else {
                $this->PublishEditorState($device, 'busy');
            }
            return;
        }
        if (\in_array($action, self::BACKUP_ACTIONS, true)) {
            $this->HandleBackupManagement($device, $action, $request);
            return;
        }
        if ($action === 'SaveFloorPlanCalibration') {
            $status = $this->SaveCalibration($request, $device['identity']) ? 'calibrated' : 'invalid_calibration';
            $this->PublishEditorState($device, $status);
            return;
        }
        if ($action === 'SaveSensorPlacement') {
            $status = $this->SaveSensorPlacement($request, $device['identity']) ? 'positioned' : 'invalid_placement';
            $this->PublishEditorState($device, $status);
            return;
        }
        if ($action === 'GetSoftwareZoneStatus' && ($device['software'] ?? null) !== null) {
            $this->UpdateVisualizationValue(json_encode([
                'scope'      => $device['scope'],
                'media'      => $this->ReadPropertyInteger('FloorPlanID'),
                'software'   => $device['software'],
                'statusMode' => 'software_poll'
            ], self::JSON));
            return;
        }
        if ($action === 'PreviewSoftwareZoneRemoval') {
            $zone = $request['zone_id'] ?? null;
            $revision = $device['software']['revision'] ?? null;
            $last = \count($device['software']['zones'] ?? []);
            if ($revision === null || ($request['revision'] ?? null) !== $revision
                || !\is_int($zone) || $zone < 1 || $zone > $last) {
                $this->PublishEditorState($device, 'refresh', 'software');
                return;
            }
            $this->PublishEditorState($device, '', 'software_removal_preview', [
                'zone'       => $zone,
                'last'       => $last,
                'references' => \Zigbee2MQTT\SoftwareZoneReferences::Find($this->ReadPropertyInteger('DeviceID'), $zone, $last)
            ]);
            return;
        }
        $softwareCommand = match ($action) {
            'ReadSoftwareZones'  => 'read',
            'WriteSoftwareZone'  => 'write',
            'RemoveSoftwareZone' => 'remove',
            default              => null
        };
        if ($softwareCommand !== null) {
            $result = Z2M_RequestFP400SoftwareZoneCommand($this->ReadPropertyInteger('DeviceID'), $softwareCommand, $request);
            $this->PublishEditorState($this->ReadDeviceZoneState(), $result, 'software');
            return;
        }
        $command = match ($action) {
            'PreviewNativeZoneBackup' => 'read_direct',
            'ReadAreas'               => 'read_areas',
            'WriteArea'               => 'area_preflight',
            'ReadNativeZones'         => 'read',
            'WriteNativeZone'         => 'write',
            'RemoveNativeZone'        => 'remove',
            default                   => null
        };
        if ($command === null) {
            $this->PublishEditorState($device, 'invalid');
            return;
        }

        if ($this->GetBuffer('ZoneCommand') !== '') {
            $this->CheckCommand($device, false);
            if ($this->GetBuffer('ZoneCommand') !== '') {
                $this->PublishEditorState($device, 'busy');
                return;
            }
        }
        $this->SetBuffer('NativeRestoreCandidate', '');
        $this->SetBuffer('NativeBackupPreview', '');
        $areaMode = \in_array($command, ['read_areas', 'area_preflight'], true);
        if ($command === 'area_preflight') {
            $error = $this->ValidateAreaEdit($device, $request);
            if ($error !== '') {
                $this->PublishEditorState($device, $error, 'areas');
                return;
            }
        }
        $payload = $areaMode ? ['scope' => $device['scope'], 'areas' => true] : $request;
        $result = Z2M_RequestFP400ZoneCommand($this->ReadPropertyInteger('DeviceID'), $areaMode ? 'read_direct' : $command, $payload);
        $zoneId = $request['zone_id'] ?? null;
        $label = \is_string($request['label'] ?? null) ? trim($request['label']) : '';
        if (strlen($label) > 160) {
            $label = '';
        }
        if ($result === 'unchanged' && $command === 'write') {
            $this->SaveZoneLabel($device['identity'], $zoneId, $label);
        }
        if (preg_match('/\A[0-9a-f]{24}\z/', $result) !== 1) {
            $this->PublishEditorState($this->ReadDeviceZoneState(), $result, $areaMode ? 'areas' : '');
            return;
        }

        $this->SetBuffer('ZoneCommand', json_encode([
            'id'       => $result,
            'scope'    => $device['scope'],
            'command'  => $command,
            'areas'    => $action === 'PreviewNativeZoneBackup' && ($request['areas'] ?? false) === true,
            'edit'     => $command === 'area_preflight' ? $request : null,
            'zone_id'  => $zoneId,
            'label'    => $label,
            'deadline' => microtime(true) + 17
        ], self::JSON));
        $this->SetTimerInterval(self::TIMER, 1000);
        $this->CheckCommand($this->ReadDeviceZoneState());
    }

    private function ValidateAreaEdit(array $device, array $request): string
    {
        if (!($device['areaSupported'] ?? false)) {
            return 'unavailable';
        }
        $area = $request['area'] ?? null;
        $mask = $request['mask_hex'] ?? null;
        if (($request['confirmed'] ?? null) !== true || !\in_array($area, \Zigbee2MQTT\FP400Zone::AREA_KEYS, true)
            || !\is_string($mask) || !preg_match('/\A[0-9a-f]{80}\z/i', $mask)
            || ($mask === str_repeat('0', 80) && ($request['confirmEmpty'] ?? null) !== true)) {
            return 'invalid';
        }
        if (!isset($device['areaRevision']) || $device['areaRevision'] !== ($request['areaRevision'] ?? null)) {
            return 'area_changed';
        }
        return $device['areas'][$area] === strtolower($mask) ? 'unchanged' : '';
    }

    private function StartAreaWrite(array $device, array $local): string
    {
        $error = $this->ValidateAreaEdit($device, $local['edit']);
        if ($error !== '') {
            return $error;
        }
        // Consume the preflight before sending. A failed or interrupted send must never be replayed.
        $this->SetBuffer('ZoneCommand', '');
        $id = Z2M_RequestFP400ZoneCommand($this->ReadPropertyInteger('DeviceID'), 'write_area', [
            'scope'           => $local['scope'],
            'previousCommand' => $local['id'],
            'area'            => $local['edit']['area'],
            'mask_hex'        => $local['edit']['mask_hex']
        ]);
        if (!preg_match('/\A[0-9a-f]{24}\z/', $id)) {
            return $id;
        }
        $local['command'] = 'write_area';
        $local['id'] = $id;
        $local['deadline'] = microtime(true) + 17;
        $this->SetBuffer('ZoneCommand', json_encode($local, self::JSON));
        return '';
    }

    private function CheckCommand(array $device, bool $publish = true, bool $timer = false): void
    {
        $local = json_decode($this->GetBuffer('ZoneCommand'), true);
        $result = $device['result'] ?? [];
        $comparison = null;
        $mode = \in_array($local['command'] ?? null, ['read_areas', 'area_preflight', 'write_area'], true) ? 'areas' : '';
        $status = '';
        if (\is_array($local)) {
            if ($local['scope'] !== ($device['scope'] ?? null)) {
                $status = 'unavailable';
            } elseif ($local['id'] === ($result['id'] ?? null)) {
                $status = $result['status'];
                if ($local['command'] === 'area_preflight' && $status === 'direct') {
                    if ($local['deadline'] <= microtime(true)) {
                        $status = 'unconfirmed';
                    } elseif (!$timer) {
                        $status = '';
                    } else {
                        $status = $this->StartAreaWrite($device, $local);
                        $device = $this->ReadDeviceZoneState();
                    }
                } elseif ($mode === 'areas' && $status === 'direct') {
                    $status = $local['command'] === 'write_area' ? 'area_saved' : 'areas_loaded';
                } elseif ($local['command'] === 'read_direct' && $status === 'direct') {
                    $status = $this->PrepareNativeZoneBackup($device, !empty($local['areas']));
                } elseif ($status === 'reported' && \in_array($local['command'], ['write', 'remove'], true)) {
                    $this->SaveZoneLabel($device['identity'], $local['zone_id'], $local['command'] === 'remove' ? '' : $local['label']);
                }
            } elseif ($local['deadline'] <= microtime(true)) {
                $status = 'unconfirmed';
            }
            if ($status !== '') {
                if ($local['command'] === 'compare') {
                    $comparison = $local['target'];
                }
                $this->SetBuffer('ZoneCommand', '');
                $local = null;
            }
        } elseif (($result['status'] ?? '') === 'unconfirmed') {
            $status = 'unconfirmed';
        }
        if ($local === null && ($device['pending'] ?? null) === null) {
            $this->SetTimerInterval(self::TIMER, 0);
        }
        if ($publish) {
            $this->PublishEditorState($device, $comparison !== null && $status === 'direct' ? '' : $status, $mode);
        }
        if ($comparison !== null) {
            $reply = $status === 'direct' ? $this->FinishNativeZoneComparison($device, $comparison) : ['status' => $status];
            $this->PublishBackupResponse($device, $comparison, $reply);
        }
    }

    private function ReadDeviceZoneState(): array
    {
        $id = $this->ReadPropertyInteger('DeviceID');
        if ($id <= 0 || !IPS_InstanceExists($id) || IPS_GetInstance($id)['ModuleInfo']['ModuleID'] !== self::GUID_MODULE_DEVICE) {
            return [];
        }
        return Z2M_GetFP400ZoneState($id);
    }

    private function PublishEditorState(array $device, string $status = '', string $statusMode = '', ?array $softwareRemoval = null): void
    {
        $state = $this->BuildEditorState($device, $status, false);
        if ($status === 'backup_ready') {
            $preview = json_decode($this->GetBuffer('NativeBackupPreview'), true, flags: JSON_THROW_ON_ERROR);
            $state['backup'] = ['token' => $preview['token'], 'zones' => $preview['data']['zones']];
            if (isset($preview['data']['areas'])) {
                $state['backup'] += ['version' => 2, 'areas' => $preview['data']['areas']];
            }
        }
        $state['statusMode'] = $statusMode;
        if ($softwareRemoval !== null) {
            $state['softwareRemoval'] = $softwareRemoval;
        }
        $this->UpdateVisualizationValue(json_encode($state, self::JSON));
    }

    private function BuildEditorState(array $device, string $status, bool $includeImage): array
    {
        $id = $this->ReadPropertyInteger('DeviceID');
        $media = $this->ReadPropertyInteger('FloorPlanID');
        $labels = $this->ReadAttributeArray('ZoneLabels');
        $calibration = $this->ReadAttributeArray('Calibration');
        $placement = $this->ReadAttributeArray('SensorPlacement');
        $scope = $device['scope'] ?? '';
        $parent = $scope !== '' ? IPS_GetParent($id) : 0;
        $identity = $device['identity'] ?? '';
        $savedCalibration = ($calibration['device'] ?? null) === $identity && ($calibration['media'] ?? null) === $media
            ? $calibration['value'] : null;
        $savedPlacement = ($placement['device'] ?? null) === $identity && ($placement['media'] ?? null) === $media
            ? $placement['value'] : null;
        $state = [
            'device'        => $scope !== '' ? IPS_GetName($id) : '',
            'devicePath'    => $parent > 0 ? IPS_GetLocation($parent) : '',
            'deviceID'      => $scope !== '' ? $id : 0,
            'scope'         => $scope,
            'zones'         => $device['zones'] ?? null,
            'revision'      => $device['revision'] ?? null,
            'native'        => $device['native'] ?? false,
            'areaSupported' => $device['areaSupported'] ?? false,
            'areas'         => !empty($device['areaSupported']) ? ($device['areas'] ?? null) : null,
            'areaRevision'  => !empty($device['areaSupported']) ? ($device['areaRevision'] ?? null) : null,
            'overviewReady' => !empty($device['areaSupported']) && isset($device['revision'], $device['areaRevision'])
                && ($device['result']['status'] ?? '') === 'direct'
                && ($device['result']['revision'] ?? null) === $device['revision']
                && ($device['result']['areaRevision'] ?? null) === $device['areaRevision'],
            'software'      => $device['software'] ?? null,
            'pending'       => ($device['pending'] ?? null) !== null || $this->GetBuffer('NativeRestore') !== '' || $this->GetBuffer('ZoneCommand') !== '',
            'status'        => $status,
            'language'      => str_replace('_', '-', IPS_GetSystemLanguage()),
            'labels'        => ($labels['device'] ?? null) === $identity ? $labels['values'] : [],
            'media'         => $media,
            'mounting'      => $device['mounting'] ?? [],
            'calibration'   => $savedCalibration,
            'placement'     => $savedPlacement
        ];
        if ($includeImage) {
            $state['floorPlan'] = $this->ReadFloorPlan($media);
        }
        return $state;
    }

    private function SaveCalibration(array $request, string $identity): bool
    {
        $media = $this->ReadPropertyInteger('FloorPlanID');
        $points = $request['points'] ?? null;
        $distance = $request['distance'] ?? null;
        if ($media !== ($request['media'] ?? null) || $this->ReadFloorPlan($media) === ''
            || !$this->ValidPoints($points, 4)
            || (!\is_int($distance) && !\is_float($distance)) || $distance < 0.1 || $distance > 100) {
            return false;
        }
        $this->WriteAttributeArray('Calibration', [
            'device' => $identity, 'media' => $media,
            'value'  => ['points' => $points, 'distance' => $distance]
        ]);
        return true;
    }

    private function SaveSensorPlacement(array $request, string $identity): bool
    {
        $media = $this->ReadPropertyInteger('FloorPlanID');
        $mode = $request['mode'] ?? null;
        $points = $request['points'] ?? null;
        if ($media !== ($request['media'] ?? null) || !\in_array($mode, ['wall', 'ceiling'], true) || !$this->ValidPoints($points, 2)) {
            return false;
        }
        $scale = $request['scale'] ?? null;
        $room = $request['room'] ?? null;
        if ($scale !== null) {
            if (!\is_array($scale)) {
                return false;
            }
            $distance = $scale['distance'] ?? null;
            if (!$this->ValidPoints($scale['points'] ?? null, 2)
                || (!\is_int($distance) && !\is_float($distance)) || $distance < 0.1 || $distance > 100
                || $this->ReadFloorPlan($media) === '') {
                return false;
            }
            $scale = ['points' => $scale['points'], 'distance' => $distance];
            $room = null;
        } else {
            if (!\is_array($room) || !array_is_list($room) || \count($room) !== 2) {
                return false;
            }
            foreach ($room as $dimension) {
                if ((!\is_int($dimension) && !\is_float($dimension)) || $dimension < 0.5 || $dimension > 50) {
                    return false;
                }
            }
        }
        $this->WriteAttributeArray('SensorPlacement', [
            'device' => $identity, 'media' => $media,
            'value'  => ['mode' => $mode, 'points' => $points, 'scale' => $scale, 'room' => $room]
        ]);
        return true;
    }

    private function ValidPoints(mixed $points, int $count): bool
    {
        if (!\is_array($points) || !array_is_list($points) || \count($points) !== $count) {
            return false;
        }
        foreach ($points as $point) {
            if (!\is_array($point) || !array_is_list($point) || \count($point) !== 2) {
                return false;
            }
            foreach ($point as $coordinate) {
                if ((!\is_int($coordinate) && !\is_float($coordinate)) || $coordinate < 0 || $coordinate > 1) {
                    return false;
                }
            }
        }
        for ($index = 0; $index < $count; $index += 2) {
            if (hypot($points[$index][0] - $points[$index + 1][0], $points[$index][1] - $points[$index + 1][1]) < 0.005) {
                return false;
            }
        }
        return true;
    }

    private function SaveZoneLabel(string $identity, int $zoneId, string $label): void
    {
        $stored = $this->ReadAttributeArray('ZoneLabels');
        $labels = ($stored['device'] ?? null) === $identity ? $stored['values'] : [];
        $this->WriteZoneLabel($identity, $labels, $zoneId, $label);
    }

    private function WriteZoneLabel(string $identity, array $labels, int $zoneId, string $label): array
    {
        if ($label === '') {
            unset($labels[$zoneId]);
        } else {
            $labels[$zoneId] = $label;
        }
        $this->WriteAttributeArray('ZoneLabels', ['device' => $identity, 'values' => $labels]);
        return $labels;
    }
}

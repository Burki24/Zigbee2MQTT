<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

require_once __DIR__ . '/NativeZoneBackupFormat.php';
require_once __DIR__ . '/NativeZoneBackupManagement.php';

trait NativeZoneBackup
{
    use NativeZoneBackupManagement;

    protected function GetBackupKernelDirectory(): string
    {
        return rtrim(IPS_GetKernelDir(), '\\/');
    }

    protected function ReadNativeZoneBackupFile(string $file): string|false
    {
        return @file_get_contents($file, false, null, 0, NativeZoneBackupFormat::MAX_BYTES + 1);
    }

    /** Keep the transaction snapshot separate from the display, which can change with any MQTT report. */
    private function DirectNativeZoneSnapshot(array $device): array|string
    {
        $result = $device['result'];
        $zones = $result['zones'] ?? null;
        if (($result['status'] ?? '') !== 'direct' || !\is_array($zones) || !array_is_list($zones) || \count($zones) > 8) {
            return 'invalid_zones';
        }
        // Symcon can reorder map keys between instances. Rebuild the device's field order, never the list order.
        $previousId = 0;
        foreach ($zones as $i => $entry) {
            $zone = \is_array($entry) && \count($entry) === 3 ? FP400Zone::Normalize($entry) : null;
            if ($zone === null || $zone['zone_id'] <= $previousId) {
                return 'invalid_zones';
            }
            $zones[$i] = $zone;
            $previousId = $zone['zone_id'];
        }
        if (($result['revision'] ?? null) !== hash('sha256', json_encode($zones, JSON_THROW_ON_ERROR))) {
            return 'invalid_zones';
        }
        $editor = $this->BuildEditorState($device, '', false);
        $ieee = strtolower(trim(IPS_GetProperty($editor['deviceID'], 'IEEE')));
        if (preg_match(NativeZoneBackupFormat::IEEE, $ieee) !== 1) {
            return 'unavailable';
        }
        foreach ($zones as $i => $zone) {
            $zones[$i]['label'] = $editor['labels'][$zone['zone_id']] ?? '';
        }
        // Only the direction in normalized editor coordinates, never plan, position or calibration.
        $points = $editor['placement']['points'] ?? array_slice($editor['calibration']['points'] ?? [], 2);
        $direction = \count($points) === 2 ? [$points[1][0] - $points[0][0], $points[1][1] - $points[0][1]] : null;
        $snapshot = [
            'format'   => 'Zigbee2MQTT.FP400.NativeZones',
            'version'  => 1,
            'created'  => date(DATE_ATOM),
            'comment'  => '',
            'device'   => ['model' => 'FP400', 'ieee' => $ieee, 'name' => $editor['device'], 'firmware' => $device['firmware'] ?? null],
            'mounting' => [
                'mode'        => $device['mounting']['mode'],
                'side'        => $device['mounting']['side'],
                'height'      => $device['mounting']['height'],
                'editor_mode' => $editor['placement']['mode'] ?? null,
                'direction'   => $direction
            ],
            'zones'    => $zones
        ];
        if (array_key_exists('areas', $result)) {
            $areas = FP400Zone::NormalizeAreas($result['areas']);
            if ($areas === null || ($result['areaRevision'] ?? null) !== hash('sha256', json_encode($areas, JSON_THROW_ON_ERROR))) {
                return 'invalid_areas';
            }
            $snapshot['version'] = 2;
            $snapshot['areas'] = $areas;
        }
        return $snapshot;
    }

    private function PrepareNativeZoneBackup(array $device, bool $areas = false): string
    {
        $data = $this->DirectNativeZoneSnapshot($device);
        if (\is_string($data)) {
            return $data;
        }
        if ($areas !== isset($data['areas'])) {
            return 'invalid_areas';
        }
        $this->SetBuffer('NativeBackupPreview', json_encode([
            'scope'    => $device['scope'],
            'id'       => $device['result']['id'],
            'token'    => bin2hex(random_bytes(16)),
            'data'     => $data
        ], self::JSON));
        return 'backup_ready';
    }

    private function SaveNativeZoneBackup(array $device, array $request): string
    {
        if ($device['pending'] !== null || $this->GetBuffer('ZoneCommand') !== '') {
            return 'busy';
        }
        $preview = json_decode($this->GetBuffer('NativeBackupPreview'), true);
        if (!$device['native'] || !\is_array($preview) || $preview['scope'] !== $device['scope']
            || $preview['token'] !== ($request['token'] ?? null) || $preview['id'] !== ($device['result']['id'] ?? null)
            || ($device['result']['status'] ?? '') !== 'direct') {
            return 'backup_expired';
        }
        $data = $preview['data'];
        if ($data['zones'] === [] && ($request['confirmEmpty'] ?? false) !== true) {
            return 'backup_empty';
        }
        $comment = $request['comment'] ?? '';
        if (!\is_string($comment) || preg_match(NativeZoneBackupFormat::COMMENT, $comment) !== 1) {
            return 'invalid_comment';
        }
        $data['comment'] = trim($comment);
        if (!$this->WriteNativeZoneBackup($data, $data['device']['ieee'])) {
            return 'backup_failed';
        }
        $this->SetBuffer('NativeBackupPreview', '');
        return 'backup_saved';
    }

    private function NativeBackupDirectory(string $ieee, bool $create): ?string
    {
        $directory = $this->GetBackupKernelDirectory();
        if ($directory === '' || !is_dir($directory) || !preg_match(NativeZoneBackupFormat::IEEE, $ieee)) {
            return null;
        }
        foreach (['IPSZigbee2MQTT', 'fp400', $ieee] as $part) {
            $directory .= DIRECTORY_SEPARATOR . $part;
            if (is_link($directory) || (file_exists($directory) && !is_dir($directory))
                || ($create && !is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))) {
                return null;
            }
        }
        return $directory;
    }

    private function WriteNativeZoneBackup(array $data, string $ieee): bool
    {
        $directory = $this->NativeBackupDirectory($ieee, true);
        if ($directory === null) {
            return false;
        }
        unset($data['checksum']);
        $data['checksum'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $bytes = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (NativeZoneBackupFormat::Decode($bytes) === null) {
            return false;
        }
        $file = $directory . DIRECTORY_SEPARATOR . date('Ymd-His') . '-' . bin2hex(random_bytes(12)) . '.json';
        $handle = @fopen($file, 'xb');
        if ($handle === false) {
            return false;
        }
        $verified = false;
        try {
            if (!@chmod($file, 0600) && PHP_OS_FAMILY !== 'Windows') {
                return false;
            }
            $written = @fwrite($handle, $bytes) === strlen($bytes) && @fflush($handle);
            if (!@fclose($handle) || !$written) {
                return false;
            }
            $stored = $this->ReadNativeZoneBackupFile($file);
            $verified = $stored === $bytes && NativeZoneBackupFormat::Decode($stored) !== null;
            return $verified;
        } finally {
            if (\is_resource($handle)) {
                @fclose($handle);
            }
            if (!$verified) {
                @unlink($file);
            }
        }
    }
}

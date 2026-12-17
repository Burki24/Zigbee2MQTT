<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

trait NativeZoneBackup
{
    protected function GetBackupKernelDirectory(): string
    {
        return rtrim(IPS_GetKernelDir(), '\\/');
    }

    protected function ReadNativeZoneBackupFile(string $file): string|false
    {
        return @file_get_contents($file);
    }

    /** Keep the transaction snapshot separate from the display, which can change with any MQTT report. */
    private function PrepareNativeZoneBackup(array $device): string
    {
        $result = $device['result'];
        $zones = $result['zones'] ?? null;
        if (!\is_array($zones) || !array_is_list($zones) || \count($zones) > 8
            || ($result['revision'] ?? null) !== hash('sha256', json_encode($zones, JSON_THROW_ON_ERROR))) {
            return 'invalid_zones';
        }
        $editor = $this->BuildEditorState($device, '', false);
        $ieee = strtolower(trim(IPS_GetProperty($editor['deviceID'], 'IEEE')));
        if (preg_match('/\A0x(?!0{16})[a-f0-9]{16}\z/', $ieee) !== 1) {
            return 'unavailable';
        }
        foreach ($zones as $i => $zone) {
            $zones[$i]['label'] = $editor['labels'][$zone['zone_id']] ?? '';
        }
        // Only the direction in normalized editor coordinates, never plan, position or calibration.
        $points = $editor['placement']['points'] ?? array_slice($editor['calibration']['points'] ?? [], 2);
        $direction = \count($points) === 2 ? [$points[1][0] - $points[0][0], $points[1][1] - $points[0][1]] : null;
        $data = [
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
        $this->SetBuffer('NativeBackupPreview', json_encode([
            'scope'    => $device['scope'],
            'id'       => $result['id'],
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
        if (!\is_string($comment) || preg_match('/\A[^\x00-\x1f]{0,200}\z/u', $comment) !== 1) {
            return 'invalid_comment';
        }
        $data['comment'] = trim($comment);
        if (!$this->WriteNativeZoneBackup($data)) {
            return 'backup_failed';
        }
        $this->SetBuffer('NativeBackupPreview', '');
        return 'backup_saved';
    }

    private function WriteNativeZoneBackup(array $data): bool
    {
        $directory = $this->GetBackupKernelDirectory();
        if ($directory === '' || !is_dir($directory) || preg_match('/\A0x(?!0{16})[a-f0-9]{16}\z/', $data['device']['ieee']) !== 1) {
            return false;
        }
        foreach (['IPSZigbee2MQTT', 'fp400', $data['device']['ieee']] as $part) {
            $directory .= DIRECTORY_SEPARATOR . $part;
            if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))) {
                return false;
            }
        }

        $data['checksum'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $bytes = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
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
            if ($stored !== $bytes) {
                return false;
            }
            $decoded = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
            $checksum = $decoded['checksum'];
            unset($decoded['checksum']);
            $verified = hash_equals($checksum, hash('sha256', json_encode($decoded, JSON_THROW_ON_ERROR)));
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

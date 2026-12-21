<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

trait NativeZoneBackupManagement
{
    private const BACKUP_ACTIONS = [
        'SaveNativeZoneBackup', 'ListNativeZoneBackups', 'ExportNativeZoneBackup', 'DeleteNativeZoneBackup',
        'PreviewNativeZoneImport', 'ImportNativeZoneBackup', 'CompareNativeZoneBackup', 'RestoreNativeZones'
    ];
    private const BACKUP_ID = '/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{24}\z/';
    private const BACKUP_PAGE_SIZE = 10;

    private function HandleBackupManagement(array $device, string $action, array $request): void
    {
        $ieee = strtolower(trim(IPS_GetProperty($this->ReadPropertyInteger('DeviceID'), 'IEEE')));
        $lock = 'Z2M_FP400_Backups_' . $ieee;
        if (!$device['native'] || !preg_match(NativeZoneBackupFormat::IEEE, $ieee)) {
            $reply = ['status' => 'unavailable'];
        } elseif (!IPS_SemaphoreEnter($lock, 1000)) {
            $reply = ['status' => 'busy'];
        } else {
            // Different editor instances for the same sensor share this directory.
            try {
                $reply = match ($action) {
                    'SaveNativeZoneBackup'    => ['status' => $this->SaveNativeZoneBackup($device, $request)],
                    'ListNativeZoneBackups'   => $this->ListNativeZoneBackups($ieee, $request),
                    'PreviewNativeZoneImport' => $this->PreviewNativeZoneImport($ieee, $request),
                    'ImportNativeZoneBackup'  => $this->ImportNativeZoneBackup($ieee, $request),
                    'CompareNativeZoneBackup' => $this->StartNativeZoneComparison($ieee, $device, $request),
                    'RestoreNativeZones'      => $this->StartNativeRestore($ieee, $device, $request),
                    default                   => $this->SelectedNativeZoneBackup($ieee, $request, $action)
                };
            } finally {
                IPS_SemaphoreLeave($lock);
            }
        }
        if ($action === 'SaveNativeZoneBackup') {
            $this->PublishEditorState($device, $reply['status']);
            return;
        }
        $this->PublishBackupResponse($device, $request, $reply);
    }

    private function PublishBackupResponse(array $device, array $request, array $reply): void
    {
        // A file response must never replace a tile's current device state or draft.
        $this->UpdateVisualizationValue(json_encode($reply + [
            'scope'      => $device['scope'] ?? '',
            'media'      => $this->ReadPropertyInteger('FloorPlanID'),
            'statusMode' => 'backups',
            'requestId'  => \is_string($request['requestId'] ?? null) && strlen($request['requestId']) <= 64 ? $request['requestId'] : ''
        ], self::JSON));
    }

    private function BackupRows(string $ieee): ?array
    {
        $directory = $this->NativeBackupDirectory($ieee, false);
        if ($directory === null) {
            return null;
        }
        $names = is_dir($directory) ? @scandir($directory, SCANDIR_SORT_NONE) : [];
        if ($names === false) {
            return null;
        }
        $rows = [];
        foreach ($names as $name) {
            $id = substr($name, 0, -5);
            $file = $directory . DIRECTORY_SEPARATOR . $name;
            if (!str_ends_with($name, '.json') || !preg_match(self::BACKUP_ID, $id) || is_link($file) || !is_file($file)) {
                continue;
            }
            $bytes = $this->ReadNativeZoneBackupFile($file);
            $readable = $bytes !== false && strlen($bytes) <= NativeZoneBackupFormat::MAX_BYTES;
            $data = $readable ? NativeZoneBackupFormat::Decode($bytes) : null;
            $row = ['id' => $id, 'digest' => $readable ? hash('sha256', $bytes) : null, 'valid' => $data !== null];
            if ($data !== null) {
                $row += [
                    'version' => $data['version'],
                    'created' => $data['created'],
                    'comment' => $data['comment'],
                    'count'   => \count($data['zones']),
                    'foreign' => $data['device']['ieee'] !== $ieee,
                    'checksum'=> $data['checksum']
                ];
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private function ListNativeZoneBackups(string $ieee, array $request): array
    {
        $rows = $this->BackupRows($ieee);
        if ($rows === null) {
            return ['status' => 'backup_access_failed'];
        }
        usort($rows, static fn (array $a, array $b): int => strtotime($b['created'] ?? '') <=> strtotime($a['created'] ?? '') ?: strcmp($b['id'], $a['id']));
        $total = \count($rows);
        $pages = max(1, (int) ceil($total / self::BACKUP_PAGE_SIZE));
        $page = \is_int($request['page'] ?? null) ? min($pages, max(1, $request['page'])) : 1;
        return [
            'status' => 'backup_list',
            'items'  => \array_slice($rows, ($page - 1) * self::BACKUP_PAGE_SIZE, self::BACKUP_PAGE_SIZE),
            'total'  => $total,
            'page'   => $page,
            'pages'  => $pages
        ];
    }

    private function SelectedNativeZoneBackup(string $ieee, array $request, string $action): array
    {
        $id = $request['id'] ?? null;
        $directory = $this->NativeBackupDirectory($ieee, false);
        if ($directory === null || !\is_string($id) || !preg_match(self::BACKUP_ID, $id)) {
            return ['status' => 'backup_changed'];
        }
        $file = $directory . DIRECTORY_SEPARATOR . $id . '.json';
        $bytes = !is_link($file) && is_file($file) ? $this->ReadNativeZoneBackupFile($file) : false;
        if ($bytes === false || strlen($bytes) > NativeZoneBackupFormat::MAX_BYTES || hash('sha256', $bytes) !== ($request['digest'] ?? null)) {
            return ['status' => 'backup_changed'];
        }
        if ($action === 'DeleteNativeZoneBackup') {
            if (($request['confirmed'] ?? null) !== true) {
                return ['status' => 'delete_unconfirmed'];
            }
            return ['status' => @unlink($file) ? 'backup_deleted' : 'backup_access_failed'];
        }
        $data = NativeZoneBackupFormat::Decode($bytes);
        if ($data === null) {
            return ['status' => 'backup_invalid'];
        }
        return $action === 'CompareNativeZoneBackup'
            ? ['status' => 'comparison_source', 'data' => $data]
            : ['status' => 'export_ready', 'content' => $bytes];
    }

    private function PreviewNativeZoneImport(string $ieee, array $request): array
    {
        $this->SetBuffer('NativeImportPreview', '');
        $content = $request['content'] ?? null;
        $data = \is_string($content) ? NativeZoneBackupFormat::Decode($content) : null;
        if ($data === null) {
            return ['status' => 'backup_invalid'];
        }
        $token = bin2hex(random_bytes(16));
        $this->SetBuffer('NativeImportPreview', json_encode([
            'token' => $token, 'scope' => $request['scope'], 'data' => $data
        ], JSON_THROW_ON_ERROR));
        return ['status' => 'import_ready', 'preview' => [
            'token'   => $token,
            'version' => $data['version'],
            'areas'   => $data['areas'] ?? null,
            'created' => $data['created'],
            'comment' => $data['comment'],
            'device'  => $data['device'],
            'foreign' => $data['device']['ieee'] !== $ieee,
            'zones'   => $data['zones']
        ]];
    }

    private function ImportNativeZoneBackup(string $ieee, array $request): array
    {
        $preview = json_decode($this->GetBuffer('NativeImportPreview'), true);
        if (!\is_array($preview) || $preview['scope'] !== $request['scope'] || $preview['token'] !== ($request['token'] ?? null)) {
            return ['status' => 'backup_expired'];
        }
        $data = $preview['data'];
        if ($data['device']['ieee'] !== $ieee && ($request['confirmForeign'] ?? null) !== true) {
            return ['status' => 'foreign_unconfirmed'];
        }
        if ($data['zones'] === [] && ($request['confirmEmpty'] ?? null) !== true) {
            return ['status' => 'backup_empty'];
        }
        $rows = $this->BackupRows($ieee);
        if ($rows === null) {
            return ['status' => 'backup_access_failed'];
        }
        if (\in_array($data['checksum'], array_column($rows, 'checksum'), true)) {
            $this->SetBuffer('NativeImportPreview', '');
            return ['status' => 'backup_duplicate'];
        }
        // Preserve the original sensor metadata. Only the selected editor determines the destination.
        if (!$this->WriteNativeZoneBackup($data, $ieee)) {
            return ['status' => 'backup_failed'];
        }
        $this->SetBuffer('NativeImportPreview', '');
        return ['status' => 'backup_imported'];
    }
}

<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

trait NativeZoneComparison
{
    private function StartNativeZoneComparison(string $ieee, array $device, array $request): array
    {
        if ($device['pending'] !== null || $this->GetBuffer('ZoneCommand') !== '') {
            return ['status' => 'busy'];
        }
        $this->SetBuffer('NativeRestoreCandidate', '');
        $source = $this->SelectedNativeZoneBackup($ieee, $request, 'CompareNativeZoneBackup');
        if (!isset($source['data'])) {
            return $source;
        }
        $query = ['scope' => $device['scope']];
        if ($source['data']['version'] === 2) {
            if (!($device['areaSupported'] ?? false)) {
                return ['status' => 'unavailable'];
            }
            $query['areas'] = true;
        }
        $id = Z2M_RequestFP400ZoneCommand($this->ReadPropertyInteger('DeviceID'), 'read_direct', $query);
        if (!preg_match('/\A[0-9a-f]{24}\z/', $id)) {
            return ['status' => $id];
        }

        // Retain only the selection. Revalidate the file when the matching sensor reply arrives.
        $this->SetBuffer('ZoneCommand', json_encode([
            'id'       => $id,
            'scope'    => $device['scope'],
            'command'  => 'compare',
            'target'   => array_intersect_key($request, array_flip(['id', 'digest', 'requestId'])),
            'deadline' => microtime(true) + 17
        ], self::JSON));
        $this->SetTimerInterval(self::TIMER, 1000);
        return ['status' => 'comparison_pending'];
    }

    private function FinishNativeZoneComparison(array $device, array $target): array
    {
        if ($device['pending'] !== null) {
            return ['status' => 'busy'];
        }
        $current = $this->DirectNativeZoneSnapshot($device);
        if (\is_string($current)) {
            return ['status' => $current];
        }
        $ieee = $current['device']['ieee'];
        $source = $this->SelectedNativeZoneBackup($ieee, $target, 'CompareNativeZoneBackup');
        if (!isset($source['data'])) {
            return $source;
        }
        $saved = $source['data'];
        $labels = $this->ReadRestoreLabels($device['identity']);
        if ($labels === null) {
            return ['status' => 'labels_changed'];
        }
        $before = array_column($saved['zones'], null, 'zone_id');
        $now = array_column($current['zones'], null, 'zone_id');
        $rows = [];
        for ($id = 1; $id <= 8; ++$id) {
            $savedZone = $before[$id] ?? null;
            $currentZone = $now[$id] ?? null;
            $localLabel = $labels[$id] ?? '';
            if ($currentZone !== null) {
                $currentZone['label'] = $localLabel;
            }
            if ($savedZone === null && $currentZone === null) {
                continue;
            }
            $changes = [];
            if ($savedZone === null || $currentZone === null) {
                $changes[] = $savedZone === null ? 'sensor_only' : 'missing';
            } else {
                if (strcasecmp($savedZone['mask_hex'], $currentZone['mask_hex']) !== 0) {
                    $changes[] = 'mask';
                }
                foreach (['enabled', 'label'] as $field) {
                    if ($savedZone[$field] !== $currentZone[$field]) {
                        $changes[] = $field;
                    }
                }
            }
            $rows[] = ['zone_id' => $id, 'saved' => $savedZone, 'current' => $currentZone, 'localLabel' => $localLabel, 'changes' => $changes];
        }

        if ($saved['version'] === 2) {
            if (!isset($current['areas'])) {
                return ['status' => 'invalid_areas'];
            }
            // Sensor order is fixed by normalization, regardless of the imported JSON key order.
            foreach ($current['areas'] as $key => $mask) {
                $original = strtolower($saved['areas'][$key]);
                $rows[] = [
                    'zone_id'    => $key,
                    'saved'      => ['mask_hex' => $original],
                    'current'    => ['mask_hex' => $mask],
                    'localLabel' => '',
                    'changes'    => $original === $mask ? [] : ['mask']
                ];
            }
        }

        $changed = [];
        $unknown = [];
        foreach ($current['mounting'] as $field => $value) {
            $original = $saved['mounting'][$field];
            if ($field === 'side' && $saved['mounting']['mode'] === 'ceiling' && $current['mounting']['mode'] === 'ceiling') {
                continue;
            }
            if ($original === null || $value === null) {
                $unknown[] = $field;
            } elseif ($field === 'direction') {
                // Moving the direction marker along the same ray does not rotate the sensor.
                $cross = $original[0] * $value[1] - $original[1] * $value[0];
                $dot = $original[0] * $value[0] + $original[1] * $value[1];
                if (abs(atan2($cross, $dot)) > 1e-6) {
                    $changed[] = $field;
                }
            } elseif ($original !== $value) {
                $changed[] = $field;
            }
        }
        $comparison = [
            'version'         => $saved['version'],
            'token'           => bin2hex(random_bytes(16)),
            'sourceIEEE'      => $saved['device']['ieee'],
            'targetIEEE'      => $ieee,
            'created'         => $saved['created'],
            'checked'         => $current['created'],
            'comment'         => $saved['comment'],
            'foreign'         => $saved['device']['ieee'] !== $ieee,
            'savedMounting'   => $saved['mounting'],
            'currentMounting' => $current['mounting'],
            'mountingChanges' => $changed,
            'mountingUnknown' => $unknown,
            'rows'            => $rows
        ];
        $this->SetBuffer('NativeRestoreCandidate', json_encode([
            'scope'      => $device['scope'],
            'identity'   => $device['identity'],
            'ieee'       => $ieee,
            'media'      => $this->ReadPropertyInteger('FloorPlanID'),
            'target'     => $target,
            'labels'     => $labels,
            'comparison' => $comparison
        ], self::JSON));
        return ['status' => 'comparison_ready', 'comparison' => $comparison];
    }
}

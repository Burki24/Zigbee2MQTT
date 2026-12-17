<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** One transient, timer-driven restore per editor. Only the server-side comparison supplies zone data. */
trait NativeZoneRestore
{
    private function StartNativeRestore(string $ieee, array $device, array $request): array
    {
        if ($device['pending'] !== null || $this->GetBuffer('ZoneCommand') !== '') {
            return ['status' => 'busy'];
        }
        $run = json_decode($this->GetBuffer('NativeRestoreCandidate'), true);
        $comparison = $run['comparison'] ?? null;
        if ($comparison === null || $comparison['token'] !== ($request['token'] ?? null)
            || $run['scope'] !== $device['scope'] || $run['identity'] !== $device['identity']
            || $run['ieee'] !== $ieee || $run['media'] !== $this->ReadPropertyInteger('FloorPlanID')) {
            return ['status' => 'restore_expired'];
        }
        $this->SetBuffer('NativeRestoreCandidate', '');
        $selected = $request['zones'] ?? null;
        if (($request['confirmed'] ?? null) !== true || !\is_bool($request['labels'] ?? null)
            || !\is_array($selected) || !array_is_list($selected) || !$selected || \count($selected) > 8
            || ($comparison['foreign'] && ($request['confirmForeign'] ?? null) !== true)
            || ($comparison['mountingChanges'] && ($request['confirmMounting'] ?? null) !== true)) {
            return ['status' => 'restore_expired'];
        }
        $run['expected'] = [];
        $run['jobs'] = [];
        foreach ($comparison['rows'] as $row) {
            $id = $row['zone_id'];
            if ($row['current'] !== null) {
                $run['expected'][$id] = FP400Zone::Normalize($row['current']);
            }
            if ($row['saved'] === null || !$row['changes'] || !\in_array($id, $selected, true)) {
                continue;
            }
            $write = $row['changes'] !== ['label'];
            if ($write || $request['labels']) {
                $run['jobs'][$id] = [
                    'zone'   => $write ? FP400Zone::Normalize($row['saved']) : null,
                    'label'  => $request['labels'] ? $row['saved']['label'] : null,
                    'status' => 'waiting'
                ];
            }
        }
        // Reject the whole request on duplicate, unknown, unchanged or non-actionable IDs.
        if (\count($run['jobs']) !== \count($selected)) {
            return ['status' => 'restore_expired'];
        }
        $source = $this->SelectedNativeZoneBackup($ieee, $run['target'], 'CompareNativeZoneBackup');
        if (!isset($source['data'])) {
            return $source;
        }
        unset($run['comparison']);
        $run['mounting'] = $comparison['currentMounting'];
        $run['requestId'] = $request['requestId'] ?? '';
        $this->SetBuffer('NativeBackupPreview', '');
        return $this->RequestRestoreStep($run, 'preflight');
    }

    private function RequestRestoreStep(array $run, string $phase, ?int $zone = null, ?string $revision = null): array
    {
        $write = $phase === 'writing';
        $request = ['scope' => $run['scope']];
        if ($write) {
            $request += ['revision' => $revision] + $run['jobs'][$zone]['zone'];
        }
        $id = Z2M_RequestFP400ZoneCommand($this->ReadPropertyInteger('DeviceID'), $write ? 'write' : 'read_direct', $request);
        if (!preg_match('/\A[0-9a-f]{24}\z/', $id)) {
            return $this->FinishNativeRestore($run, $id);
        }
        if ($write) {
            $run['expected'][$zone] = $run['jobs'][$zone]['zone'];
            ksort($run['expected']);
        }
        if ($zone !== null) {
            $run['jobs'][$zone]['status'] = $phase;
        }
        $run['phase'] = $phase;
        $run['active'] = $zone;
        $run['id'] = $id;
        $run['deadline'] = microtime(true) + 17;
        $this->SetBuffer('NativeRestore', json_encode($run, self::JSON));
        $this->SetTimerInterval(self::TIMER, 1000);
        return $this->RestoreProgress($run);
    }

    private function AdvanceNativeRestore(array $device, array $run): void
    {
        $reply = $this->CheckRestoreStep($device, $run);
        if ($reply === null) {
            return;
        }
        if ($reply['status'] === 'restore_finished') {
            // A later cache report must not replace the snapshot just verified in the dialog.
            if ($reply['phase'] === 'done') {
                $device['zones'] = $device['result']['zones'];
                $device['revision'] = $device['result']['revision'];
            } else {
                $device = $this->ReadDeviceZoneState();
            }
            $this->PublishEditorState($device);
        }
        $this->PublishBackupResponse($device, $run, $reply);
    }

    private function CheckRestoreStep(array $device, array $run): ?array
    {
        if (!($device['native'] ?? false) || $device['scope'] !== $run['scope'] || $device['identity'] !== $run['identity']
            || $this->ReadPropertyInteger('FloorPlanID') !== $run['media']) {
            return $this->FinishNativeRestore($run, 'unavailable');
        }
        if ($run['deadline'] <= microtime(true)) {
            return $this->FinishNativeRestore($run, 'unconfirmed');
        }
        if (($device['pending']['id'] ?? null) === $run['id']) {
            if ($run['phase'] === 'writing') {
                Z2M_VerifyPendingFP400ZoneCommand($this->ReadPropertyInteger('DeviceID'), $run['scope'], $run['id']);
            }
            return null;
        }
        $result = $device['result'];
        if ($device['pending'] !== null || ($result['id'] ?? null) !== $run['id']) {
            return $this->FinishNativeRestore($run, 'refresh');
        }
        $writing = $run['phase'] === 'writing';
        if ($result['status'] !== ($writing ? 'reported' : 'direct')) {
            return $this->FinishNativeRestore($run, $result['status']);
        }
        if ($writing) {
            // A matching MQTT report is necessary but may still contain cached data.
            return $this->RequestRestoreStep($run, 'checking', $run['active']);
        }

        $snapshot = $this->DirectNativeZoneSnapshot($device);
        if (\is_string($snapshot)) {
            return $this->FinishNativeRestore($run, $snapshot);
        }
        if ($snapshot['device']['ieee'] !== $run['ieee'] || $snapshot['mounting'] !== $run['mounting']
            || $result['zones'] !== array_values($run['expected'])) {
            return $this->FinishNativeRestore($run, 'refresh');
        }
        $source = $this->SelectedNativeZoneBackup($run['ieee'], $run['target'], 'CompareNativeZoneBackup');
        if (!isset($source['data'])) {
            return $this->FinishNativeRestore($run, $source['status']);
        }
        if ($run['active'] !== null) {
            $this->CompleteRestoreZone($run, $run['active']);
        }
        foreach ($run['jobs'] as $id => $job) {
            if ($job['status'] !== 'waiting') {
                continue;
            }
            if ($job['zone'] !== null) {
                return $this->RequestRestoreStep($run, 'writing', $id, $result['revision']);
            }
            // Name-only differences are local and the full list has just been verified.
            $this->CompleteRestoreZone($run, $id);
        }
        return $this->FinishNativeRestore($run, '');
    }

    private function CompleteRestoreZone(array &$run, int $id): void
    {
        $label = $run['jobs'][$id]['label'];
        if ($label !== null) {
            $this->SaveZoneLabel($run['identity'], $id, $label);
        }
        $run['jobs'][$id]['status'] = 'restored';
    }

    private function RestoreProgress(array $run): array
    {
        return [
            'status' => 'restore_progress',
            'phase'  => $run['phase'] ?? 'preflight',
            'zones'  => array_map(static fn (array $job): string => $job['status'], $run['jobs'])
        ];
    }

    private function FinishNativeRestore(array $run, string $error): array
    {
        $this->SetBuffer('NativeRestore', '');
        $this->SetTimerInterval(self::TIMER, 0);
        if ($error !== '' && isset($run['active']) && $run['jobs'][$run['active']]['status'] !== 'restored') {
            $run['jobs'][$run['active']]['status'] = 'unverified';
        }
        return ['status' => 'restore_finished', 'phase' => $error === '' ? 'done' : 'stopped', 'error' => $error] + $this->RestoreProgress($run);
    }
}

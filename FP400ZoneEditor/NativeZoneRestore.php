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
            || !\is_array($selected) || !array_is_list($selected) || !$selected || \count($selected) > \count($comparison['rows'])
            || ($comparison['foreign'] && ($request['confirmForeign'] ?? null) !== true)
            || ($comparison['mountingChanges'] && ($request['confirmMounting'] ?? null) !== true)) {
            return ['status' => 'restore_expired'];
        }
        $run['expected'] = [];
        $run['jobs'] = [];
        foreach ($comparison['rows'] as $row) {
            $id = $row['zone_id'];
            if (\is_string($id)) {
                // Area masks are independent of the numbered zones and have no labels or enabled flag.
                $run['expectedAreas'][$id] = $row['current']['mask_hex'];
                if ($row['changes'] && \in_array($id, $selected, true)) {
                    $mask = $row['saved']['mask_hex'];
                    if ($mask === str_repeat('0', 80) && ($request['confirmClearAreas'] ?? null) !== true) {
                        return ['status' => 'restore_expired'];
                    }
                    $run['jobs'][$id] = ['zone' => ['area' => $id, 'mask_hex' => $mask], 'label' => null, 'status' => 'waiting'];
                }
                continue;
            }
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
        if (!$request['labels']) {
            unset($run['labels']);
        }
        $run['mounting'] = $comparison['currentMounting'];
        $run['requestId'] = $request['requestId'] ?? '';
        $this->SetBuffer('NativeRestoreReceipt', '');
        $this->SetBuffer('NativeBackupPreview', '');
        return $this->RequestRestoreStep($run, 'preflight');
    }

    private function RequestRestoreStep(array $run, string $phase, int|string|null $zone = null, ?string $revision = null): array
    {
        $write = $phase === 'writing';
        $action = 'read_direct';
        $request = ['scope' => $run['scope']];
        if (isset($run['id'])) {
            $request['previousCommand'] = $run['id'];
        }
        if ($write) {
            $action = \is_string($zone) ? 'write_area' : 'write';
            $request += ['revision' => $revision] + $run['jobs'][$zone]['zone'];
        } elseif (isset($run['expectedAreas'])) {
            $request['areas'] = true;
        }
        $id = Z2M_RequestFP400ZoneCommand($this->ReadPropertyInteger('DeviceID'), $action, $request);
        if (!preg_match('/\A[0-9a-f]{24}\z/', $id)) {
            if ($write && $id === 'send_failed') {
                $run['jobs'][$zone]['status'] = 'unverified';
            }
            return $this->FinishNativeRestore($run, $id);
        }
        if ($action === 'write_area') {
            $run['expectedAreas'][$zone] = $run['jobs'][$zone]['zone']['mask_hex'];
        } elseif ($write) {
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
        try {
            $reply = $this->CheckRestoreStep($device, $run);
        } catch (\Throwable $error) {
            // A timer must never replay a step after an exception with an uncertain outcome.
            $reply = $this->FinishNativeRestore($run, 'restore_interrupted');
            $this->SendDebug('FP400 restore interrupted', $error::class, 0);
        }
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

    private function CheckRestoreStep(array $device, array &$run): ?array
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
        // The device performs a correlated direct read itself after each area write.
        $writing = $run['phase'] === 'writing' && \is_int($run['active']);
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
        // The direct snapshot has verified the revision against the normalized device data.
        $expectedRevision = hash('sha256', json_encode(array_values($run['expected']), JSON_THROW_ON_ERROR));
        if ($snapshot['device']['ieee'] !== $run['ieee'] || $snapshot['mounting'] !== $run['mounting']
            || ($snapshot['areas'] ?? null) !== ($run['expectedAreas'] ?? null)
            || $result['revision'] !== $expectedRevision) {
            return $this->FinishNativeRestore($run, 'refresh');
        }
        $source = $this->SelectedNativeZoneBackup($run['ieee'], $run['target'], 'CompareNativeZoneBackup');
        if (!isset($source['data'])) {
            return $this->FinishNativeRestore($run, $source['status']);
        }
        if (isset($run['labels']) && $this->ReadRestoreLabels($run['identity']) !== $run['labels']) {
            return $this->FinishNativeRestore($run, 'labels_changed');
        }
        if ($run['active'] !== null && !$this->CompleteRestoreZone($run, $run['active'])) {
            return $this->FinishNativeRestore($run, 'label_failed');
        }
        foreach ($run['jobs'] as $id => $job) {
            if ($job['status'] !== 'waiting') {
                continue;
            }
            if ($job['zone'] !== null) {
                return $this->RequestRestoreStep($run, 'writing', $id, $result['revision']);
            }
            // Name-only differences are local and the full list has just been verified.
            if (!$this->CompleteRestoreZone($run, $id)) {
                return $this->FinishNativeRestore($run, 'label_failed');
            }
        }
        return $this->FinishNativeRestore($run, '');
    }

    // The usual attribute helper returns [] on a read error. Never treat that as permission to erase names.
    private function ReadRestoreLabels(string $identity): ?array
    {
        try {
            $json = DataCompressionHelper::Decode($this->ReadAttributeString('ZoneLabels'));
            $stored = json_decode($json ?? '', true);
        } catch (\Throwable) {
            return null;
        }
        if ($stored === [] && trim($json) === '[]') {
            return [];
        }
        if (!\is_string($stored['device'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $stored['device']) || !\is_array($stored['values'] ?? null)) {
            return null;
        }
        foreach ($stored['values'] as $id => $label) {
            if (!\is_int($id) || $id < 1 || $id > 8 || !\is_string($label)) {
                return null;
            }
        }
        return $stored['device'] === $identity ? $stored['values'] : [];
    }

    private function CompleteRestoreZone(array &$run, int|string $id): bool
    {
        $label = $run['jobs'][$id]['label'];
        if ($label !== null && ($run['labels'][$id] ?? '') !== $label) {
            $run['labels'] = $this->WriteZoneLabel($run['identity'], $run['labels'], $id, $label);
            if ($this->ReadRestoreLabels($run['identity']) !== $run['labels']) {
                $run['jobs'][$id]['status'] = 'label_failed';
                return false;
            }
        }
        $run['jobs'][$id]['status'] = 'restored';
        return true;
    }

    private function RestoreProgress(array $run): array
    {
        return [
            'status' => 'restore_progress',
            'phase'  => $run['phase'] ?? 'preflight',
            'zones'  => array_map(static fn (array $job): string => $job['status'], $run['jobs'])
        ];
    }

    /** A lost visualization push may be recovered without starting or advancing a device command. */
    private function NativeRestoreStatus(array $request, ?array $run): array
    {
        $record = $run ?? json_decode($this->GetBuffer('NativeRestoreReceipt'), true);
        $id = $request['requestId'] ?? '';
        if (!\is_string($id) || $id === '' || strlen($id) > 64 || ($record['requestId'] ?? null) !== $id
            || ($run !== null && $run['deadline'] <= microtime(true))
            || $record['scope'] !== $request['scope'] || $record['media'] !== $this->ReadPropertyInteger('FloorPlanID')) {
            return ['status' => 'restore_unknown'];
        }
        return $run === null ? $record['reply'] : $this->RestoreProgress($run);
    }

    private function FinishNativeRestore(array $run, string $error): array
    {
        $this->SetBuffer('NativeRestore', '');
        $this->SetTimerInterval(self::TIMER, 0);
        if ($error !== '' && isset($run['active']) && \in_array($run['jobs'][$run['active']]['status'], ['writing', 'checking'], true)) {
            $run['jobs'][$run['active']]['status'] = 'unverified';
        }
        $reply = ['status' => 'restore_finished', 'phase' => $error === '' ? 'done' : 'stopped', 'error' => $error] + $this->RestoreProgress($run);
        // Keep only the last status in volatile memory, never the masks or a resumable command.
        $this->SetBuffer('NativeRestoreReceipt', json_encode([
            'scope'     => $run['scope'],
            'media'     => $run['media'],
            'requestId' => $run['requestId'],
            'reply'     => $reply
        ], self::JSON));
        return $reply;
    }
}

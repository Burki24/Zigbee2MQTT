<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Optional, read-only automation variables keyed by native zone ID. */
trait FP400ZoneStatus
{
    private const FP400_STATUS_IDS = 'FP400ZoneStatusIDs';
    private const FP400_STATUS_TIMEOUT = 'FP400ZoneStatusTimeout';
    private const FP400_STATUS_RETRY = 'FP400StatusRetry';
    private const FP400_STATUS_RETRY_MS = 2000;
    private const FP400_VALID = 'native_zones_valid';
    private const FP400_COUNT = 'native_zones_count';

    protected function GetOptionalStatusFeatures(): array
    {
        if (!($this->GetFP400ZoneContext()['native'] ?? false)) {
            return [];
        }

        $features = [
            self::FP400_VALID => ['label' => $this->Translate('Native zones valid'), 'type' => 'binary', 'value_on' => 'Valid', 'value_off' => 'Invalid'],
            self::FP400_COUNT => ['label' => $this->Translate('Native zone count'), 'type' => 'integer', 'value_min' => 0, 'value_max' => 8, 'value_step' => 1]
        ];
        $zoneLabel = $this->Translate('Native zone %d exists');
        for ($id = 1; $id <= 8; ++$id) {
            $features['native_zone_' . $id . '_present'] = [
                'label'     => sprintf($zoneLabel, $id),
                'type'      => 'binary',
                'value_on'  => 'Exists',
                'value_off' => 'Does Not Exist'
            ];
        }
        foreach (array_keys($features) as $ident) {
            if (!$this->IsAvailableFP400StatusIdent($ident)) {
                unset($features[$ident]);
                continue;
            }
            $features[$ident] += ['property' => $ident, 'access' => 1];
        }
        return $features;
    }

    /** Never claim a foreign child or a converter feature that predates the opt-in. */
    protected function IsLocalStatusIdent(string $ident, bool $ownedOnly = false): bool
    {
        if (!str_starts_with($ident, 'native_zone') || !preg_match('/^native_(zones_(valid|count)|zone_[1-8]_present)$/D', $ident)) {
            return false;
        }
        if ($ownedOnly || !($this->GetFP400ZoneContext()['native'] ?? false)) {
            return $this->IsAvailableFP400StatusIdent($ident, true);
        }
        return $this->IsAvailableFP400StatusIdent($ident);
    }

    protected function CreateOptionalStatusVariable(string $ident, array $feature): bool
    {
        if (!($this->GetFP400ZoneContext()['native'] ?? false) || !$this->IsLocalStatusIdent($ident)) {
            return false;
        }
        return $this->WithFP400ZoneLock(function () use ($ident, $feature): bool
        {
            if (@IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false) {
                return $this->IsLocalStatusIdent($ident, true);
            }
            if ($ident === self::FP400_COUNT) {
                $this->RegisterVariableInteger($ident, $feature['label'], $this->BuildNumericFeaturePresentation($feature) ?? '');
            } else {
                $this->RegisterVariableBoolean($ident, $feature['label'], $this->BuildBinaryFeaturePresentation($feature) ?? '');
            }
            $variableID = $this->GetIDForIdent($ident);
            if ($variableID === false) {
                return false;
            }
            $this->DisableAction($ident);
            $ids = $this->ReadAttributeArray(self::FP400_STATUS_IDS);
            $ids[$ident] = $variableID;
            $this->WriteAttributeArray(self::FP400_STATUS_IDS, $ids);
            $this->PublishFP400ZoneStatus($this->ReadFP400ZoneState(), false, $ident);
            return true;
        }) === true;
    }

    private function IsAvailableFP400StatusIdent(string $ident, bool $ownedOnly = false): bool
    {
        $variableID = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($variableID !== false) {
            return ($this->ReadAttributeArray(self::FP400_STATUS_IDS)[$ident] ?? null) === $variableID;
        }
        return !$ownedOnly && !$this->HasExposeProperty($ident);
    }

    private function SetFP400StatusTimer(int $milliseconds): bool
    {
        try {
            return $this->SetTimerInterval(self::FP400_STATUS_TIMEOUT, $milliseconds);
        } catch (\Throwable $error) {
            $this->SendDebug('FP400 zone status timer', $error::class, 0);
            return false;
        }
    }

    /** A missed context check may only revoke validity. Never publish details without the zone lock. */
    private function InvalidateBusyFP400Status(): void
    {
        $ids = $this->ReadAttributeArray(self::FP400_STATUS_IDS);
        if ($ids === []) {
            return;
        }
        if (!$this->WriteFP400StatusValue($ids, self::FP400_VALID, false, false)) {
            $this->SetBuffer(self::FP400_STATUS_RETRY, '1');
        }
        $this->SetFP400StatusTimer(self::FP400_STATUS_RETRY_MS);
    }

    private function CheckFP400ZoneStatus(): void
    {
        $checked = $this->WithFP400ZoneLock(function (): bool
        {
            $this->RefreshFP400ZoneStatus();
            return true;
        });
        if ($checked !== true && $this->ReadAttributeArray(self::FP400_STATUS_IDS) !== []) {
            $this->SetFP400StatusTimer(self::FP400_STATUS_RETRY_MS);
        }
    }

    private function RefreshFP400ZoneStatus(): void
    {
        $state = $this->ReadFP400ZoneState($expired);
        // Expiring a command already publishes its invalidation through StoreFP400ZoneState.
        if (!$expired) {
            $this->PublishFP400ZoneStatus($state);
        }
    }

    /** Called under the zone lock. Publish the completion event only after the selected details. */
    private function PublishFP400ZoneStatus(array $state, bool $confirmed = false, ?string $initialize = null): void
    {
        if ($this->GetBuffer(self::FP400_CONTEXT_RECHECK) !== '') {
            $this->InvalidateBusyFP400Status();
            return;
        }
        $ids = $this->ReadAttributeArray(self::FP400_STATUS_IDS);
        if ($ids === []) {
            return;
        }
        $list = $this->FP400ListState($state);
        $valid = $list['valid'] ?? false;
        // Keep only the retry intent. A newer report or device change supersedes all previous values.
        $retry = $this->GetBuffer(self::FP400_STATUS_RETRY) !== '';
        $deadline = $state['pending']['deadline'] ?? null;
        // A pending read supersedes a failed publication. Wait for its result or timeout.
        if ($valid && $deadline !== null && (isset($ids[self::FP400_VALID]) || $retry)) {
            $timeout = max(1, (int) ceil(($deadline - microtime(true)) * 1000));
            if (!$this->SetFP400StatusTimer($timeout)) {
                $valid = false;
            } elseif ($retry) {
                return;
            }
        } elseif (!$retry) {
            $this->SetFP400StatusTimer(0);
        }
        if ($valid && !$confirmed && !$retry && $initialize === null) {
            return;
        }

        $success = !$valid || $this->WriteFP400ZoneDetails($ids, $list, $retry ? null : $initialize);
        if ($this->GetBuffer(self::FP400_CONTEXT_RECHECK) !== '') {
            $this->InvalidateBusyFP400Status();
            return;
        }
        if ($initialize === null || $initialize === self::FP400_VALID || $retry || !$success || !$valid) {
            $complete = $valid && $success;
            $force = $initialize === self::FP400_VALID || ($complete && ($confirmed || $retry));
            if (!$this->WriteFP400StatusValue($ids, self::FP400_VALID, $complete, $force)) {
                $success = false;
            }
        }
        if ($this->GetBuffer(self::FP400_CONTEXT_RECHECK) !== '') {
            $this->InvalidateBusyFP400Status();
        } elseif (!$success) {
            $this->SetBuffer(self::FP400_STATUS_RETRY, '1');
            $this->SetFP400StatusTimer(self::FP400_STATUS_RETRY_MS);
        } elseif ($retry) {
            $this->SetBuffer(self::FP400_STATUS_RETRY, '');
            $this->SetFP400StatusTimer(0);
        }
    }

    private function WriteFP400ZoneDetails(array $ids, array $list, ?string $initialize): bool
    {
        $values = [];
        foreach ($list['presence'] as $id => $presence) {
            $values['native_zone_' . $id . '_present'] = $presence === 'present';
        }
        $values[self::FP400_COUNT] = \count($list['ids']);
        $success = true;
        foreach (array_intersect_key($values, $ids) as $ident => $value) {
            if ($initialize !== null && $initialize !== self::FP400_VALID && $ident !== $initialize) {
                continue;
            }
            if ($this->GetBuffer(self::FP400_CONTEXT_RECHECK) !== '') {
                return false;
            }
            if (!$this->WriteFP400StatusValue($ids, $ident, $value, $ident === $initialize)) {
                $success = false;
            }
        }
        return $success;
    }

    private function WriteFP400StatusValue(array $ids, string $ident, bool|int $value, bool $force): bool
    {
        $id = $ids[$ident] ?? null;
        if ($id === null || @IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== $id) {
            return true;
        }
        try {
            if (!$force && IPS_GetVariable($id)['VariableUpdated'] > 0 && GetValue($id) === $value) {
                return true;
            }
            return $this->SetValue($ident, $value);
        } catch (\Throwable $error) {
            $this->SendDebug('FP400 zone status ' . $ident, $error::class, 0);
            return false;
        }
    }
}

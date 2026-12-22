<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Optionale, lokale Statusvariablen. Nur die native Zonenliste hat eine direkte Gerätebestätigung. */
trait DynamicListStatus
{
    private const LIST_STATUS_IDS = 'DynamicListStatusIDs';
    private const LIST_STATUS_RETRY = 'DynamicListStatusRetry';
    private const LIST_STATUS_RECOVERY = 'DynamicListStatusRecovery';
    private const LIST_LABELS = [
        'faults'                  => 'Fault list',
        'alarms'                  => 'Alarm list',
        'targets'                 => 'Radar targets',
        'mmwave_targets'          => 'Radar targets',
        'schedule'                => 'Feeding schedule',
        'gradient'                => 'Color gradient',
        'weather_alerts_interest' => 'Weather alert interests'
    ];
    private ?array $publishingListReport = null;

    protected function GetListStatusIDs(): array
    {
        return $this->ReadAttributeArray(self::LIST_STATUS_IDS);
    }

    protected function GetOptionalStatusFeatures(): array
    {
        $features = $this->GetNativeZoneStatusFeatures();
        $path = $this->DynamicListContext()[0]->path ?? null;
        if ($path === null) {
            return $features;
        }
        $label = $this->Translate(self::LIST_LABELS[$path]);
        $status = $path . '_report_status';
        $count = $path . '_count';
        if ($this->IsAvailableStatusIdent(self::LIST_STATUS_IDS, $status)) {
            $features[$status] = [
                'property' => $status, 'access' => 1, 'type' => 'enum',
                'label'    => sprintf($this->Translate('%s – report status'), $label),
                'values'   => ['unknown', 'reported', 'incomplete', 'conflicting', 'invalid']
            ];
        }
        if ($this->IsAvailableStatusIdent(self::LIST_STATUS_IDS, $count)) {
            $features[$count] = [
                'property'  => $count, 'access' => 1, 'type' => 'integer',
                'label'     => sprintf($this->Translate('%s – count'), $label),
                'value_min' => 0, 'value_step' => 1
            ];
        }
        return $features;
    }

    protected function IsLocalStatusIdent(string $ident, bool $ownedOnly = false): bool
    {
        if (str_starts_with($ident, 'native_zone')) {
            return $this->IsNativeZoneStatusIdent($ident, $ownedOnly);
        }
        if (!preg_match('/^(.+)_(?:report_status|count)$/D', $ident, $match) || !isset(self::LIST_LABELS[$match[1]])) {
            return false;
        }
        $ownedOnly = $ownedOnly || ($this->DynamicListContext()[0]->path ?? null) !== $match[1];
        return $this->IsAvailableStatusIdent(self::LIST_STATUS_IDS, $ident, $ownedOnly);
    }

    protected function CreateOptionalStatusVariable(string $ident, array $feature): bool
    {
        if (str_starts_with($ident, 'native_zone')) {
            return $this->CreateNativeZoneStatusVariable($ident, $feature);
        }
        $create = function () use ($ident): bool
        {
            // Der gespeicherte Katalog kann noch zu einem anderen Gerät gehören.
            $current = $this->GetOptionalStatusFeatures()[$ident] ?? null;
            if ($current === null || !$this->RegisterOptionalStatus(self::LIST_STATUS_IDS, $ident, $current)) {
                return $this->IsLocalStatusIdent($ident, true);
            }
            $this->RefreshListStatus($this->StoredDynamicListReport(), $ident);
            return true;
        };
        return $this->WithListPayloadLock(fn () => $this->WithListStatusLock($create)) === true;
    }

    /** Der Abschluss folgt allen bisherigen Payload-Schreibvorgängen, auch bei gleicher Meldung. */
    protected function CompleteDynamicListReport(array $report, array $failures): void
    {
        if ($failures !== []) {
            $definition = $this->DynamicListContext()[0] ?? null;
            foreach ($failures as $ident) {
                if ($definition !== null && (str_starts_with($ident, $definition->path . '__')
                    || ($definition->alarmValues !== [] && $ident === 'alarm_active'))) {
                    $this->RejectDynamicListReport($report);
                    return;
                }
            }
        }
        if ($report === []) {
            $this->ResetListStatus();
        } elseif ($this->GetListStatusIDs() !== []) {
            $this->UpdateListStatus($report);
        }
    }

    protected function RejectDynamicListReport(array $report): void
    {
        if ($report === $this->StoredDynamicListReport()) {
            $this->ClearDynamicListReport();
            $this->ResetListStatus();
        }
    }

    protected function ResetListStatus(): void
    {
        $ids = $this->GetListStatusIDs();
        if ($ids === []) {
            return;
        }
        // Auch während einer laufenden Veröffentlichung darf ein Kontextwechsel die Gültigkeit entziehen.
        $this->SetListStatusRetry(!$this->InvalidateListStatuses($ids));
    }

    /** Letzte Prüfung direkt vor dem Symcon-Schreibzugriff, auch bei verschachteltem ApplyChanges. */
    protected function CanPublishListStatus(): bool
    {
        return $this->publishingListReport === null
            || ($this->publishingListReport === $this->StoredDynamicListReport()
                && $this->publishingListReport['scope'] === ($this->DynamicListContext()[1] ?? null));
    }

    private function InvalidateListStatuses(array $ids): bool
    {
        $success = true;
        foreach (array_keys($ids) as $ident) {
            if (str_ends_with($ident, '_report_status')) {
                $success = $this->WriteOptionalStatusValue($ids, $ident, 'unknown', false) && $success;
            }
        }
        return $success;
    }

    private function IsAvailableStatusIdent(string $attribute, string $ident, bool $ownedOnly = false): bool
    {
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id !== false) {
            return ($this->ReadAttributeArray($attribute)[$ident] ?? null) === $id;
        }
        return !$ownedOnly && !$this->HasExposeProperty($ident);
    }

    private function RegisterOptionalStatus(string $attribute, string $ident, array $feature): bool
    {
        if (@IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false) {
            return false;
        }
        match ($feature['type']) {
            'integer' => $this->RegisterVariableInteger($ident, $feature['label'], $this->BuildNumericFeaturePresentation($feature) ?? ''),
            'enum'    => $this->RegisterVariableString($ident, $feature['label'], $this->BuildEnumerationPresentation($feature) ?? ''),
            'binary'  => $this->RegisterVariableBoolean($ident, $feature['label'], $this->BuildBinaryFeaturePresentation($feature) ?? '')
        };
        $id = $this->GetIDForIdent($ident);
        if ($id === false) {
            return false;
        }
        $this->DisableAction($ident);
        $ids = $this->ReadAttributeArray($attribute);
        $ids[$ident] = $id;
        $this->WriteAttributeArray($attribute, $ids);
        return ($this->ReadAttributeArray($attribute)[$ident] ?? null) === $id;
    }

    private function WriteOptionalStatusValue(array $ids, string $ident, bool|int|string $value, bool $force): bool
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
            $this->SendDebug('List status ' . $ident, $error::class, 0);
            return false;
        }
    }

    private function WithListStatusLock(\Closure $operation): mixed
    {
        $lock = 'Z2M_ListStatus_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return null;
        }
        try {
            return $operation();
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function RetryDynamicListStatus(): void
    {
        $this->WithListPayloadLock(function (): void
        {
            if (!$this->ListStatusRetryPending()) {
                $this->TryListStatusOperation('stop timer', fn () => $this->SetTimerInterval(self::LIST_STATUS_RETRY, 0));
                return;
            }
            $this->UpdateListStatus(null);
        });
    }

    /** Nur die Absicht zur Wiederholung merken. Der aktuelle Kontext entscheidet über den Inhalt. */
    private function UpdateListStatus(?array $report): void
    {
        try {
            $done = $this->WithListStatusLock(function () use ($report): bool
            {
                $current = $this->StoredDynamicListReport();
                if (($report === null && !$this->ListStatusRetryPending())
                    || ($report !== null && $report !== $current)) {
                    return true;
                }
                $this->RefreshListStatus($current);
                return true;
            });
            if ($done !== true) {
                $this->InvalidateListStatuses($this->GetListStatusIDs());
                $this->SetListStatusRetry(true);
            }
        } catch (\Throwable $error) {
            $this->SendDebug('List status update', $error::class, 0);
            $this->SetListStatusRetry(true);
        }
    }

    private function ListStatusRetryPending(): bool
    {
        return $this->GetBuffer(self::LIST_STATUS_RETRY) !== '' || $this->GetBuffer(self::LIST_STATUS_RECOVERY) !== '';
    }

    private function TryListStatusOperation(string $name, \Closure $operation): bool
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                if ($operation()) {
                    return true;
                }
                $this->SendDebug('List status ' . $name, 'Failed', 0);
            } catch (\Throwable $error) {
                $this->SendDebug('List status ' . $name, $error::class, 0);
            }
        }
        return false;
    }

    private function SetListStatusRetry(bool $retry): void
    {
        if (!$retry && !$this->ListStatusRetryPending()) {
            return;
        }
        $marked = $this->TryListStatusOperation('marker', fn () => $this->SetBuffer(self::LIST_STATUS_RETRY, $retry ? '1' : ''));
        $scheduled = $this->TryListStatusOperation('timer', fn () => $this->SetTimerInterval(self::LIST_STATUS_RETRY, $retry ? 2000 : 0));
        // Auch bei ausgefallenem Timer beim nächsten Kontextabgleich nachholen. Keine Payload wiederholen.
        $recovery = $retry && (!$marked || !$scheduled);
        if ($recovery || $this->GetBuffer(self::LIST_STATUS_RECOVERY) !== '') {
            $this->TryListStatusOperation('recovery', fn () => $this->SetBuffer(self::LIST_STATUS_RECOVERY, $recovery ? '1' : ''));
        }
        if ($recovery) {
            $this->InvalidateListStatuses($this->GetListStatusIDs());
        }
    }

    private function RefreshListStatus(array $report, ?string $initialize = null): void
    {
        $ids = $this->GetListStatusIDs();
        $context = $this->DynamicListContext();
        $path = $context[0]->path ?? null;
        $state = isset($context[1]) ? $this->ReadDynamicListReport($context[0], $context[1], $this->lastPayload, $report) : null;
        $status = $path . '_report_status';
        $count = $path . '_count';
        $success = $this->InvalidateListStatuses(array_diff_key($ids, [$status => true]));
        if (isset($state['count'])) {
            $success = $this->WriteOptionalStatusValue($ids, $count, $state['count'], $initialize === $count) && $success;
        }
        if ($report !== $this->StoredDynamicListReport()) {
            return;
        }
        if ($initialize !== $count || !$success || $this->ListStatusRetryPending()) {
            $value = $success ? ($state['status'] ?? 'unknown') : 'unknown';
            $force = $initialize === $status || ($initialize === null && $report !== []);
            $this->publishingListReport = $report ?: null;
            try {
                $success = $this->WriteOptionalStatusValue($ids, $status, $value, $force) && $success;
            } finally {
                $this->publishingListReport = null;
            }
        }
        if ($report === $this->StoredDynamicListReport()) {
            $this->SetListStatusRetry(!$success);
        } else {
            // Ein Wechsel während des Kernelaufrufs kann erst nach dessen Rückkehr korrigiert werden.
            $this->ResetListStatus();
        }
    }
}

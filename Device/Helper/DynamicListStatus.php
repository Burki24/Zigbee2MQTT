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
        $labels = array_intersect_key(self::LIST_LABELS, $this->DynamicListContexts());
        $usage = array_count_values($labels);
        foreach ($labels as $path => $name) {
            $label = $this->Translate($name) . ($usage[$name] > 1 ? ' (' . $path . ')' : '');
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
        $ownedOnly = $ownedOnly || !isset($this->DynamicListContexts()[$match[1]]);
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
            $path = preg_replace('/_(?:report_status|count)$/D', '', $ident);
            $this->RefreshListStatus($path, $this->StoredDynamicListReports()[$path] ?? [], $ident);
            return true;
        };
        return $this->WithListPayloadLock(fn () => $this->WithListStatusLock($create)) === true;
    }

    protected function ListForWrite(string $ident): string
    {
        if ($ident === 'alarm_active' && !empty($this->DynamicListContexts()['alarms'][0]->alarmValues)) {
            return 'alarms';
        }
        return explode('__', $ident, 2)[0];
    }

    /** Der Abschluss folgt allen bisherigen Payload-Schreibvorgängen, auch bei gleicher Meldung. */
    protected function CompleteDynamicListReport(array $reports, array $failures): void
    {
        if ($failures) {
            $failed = array_intersect_key($reports, array_flip(array_map($this->ListForWrite(...), $failures)));
            $this->RejectDynamicListReport($failed);
            $reports = array_diff_key($reports, $failed);
        }
        if ($reports && $this->GetListStatusIDs()) {
            $this->UpdateListStatus($reports);
        }
    }

    protected function RejectDynamicListReport(array $reports): void
    {
        $current = $this->StoredDynamicListReports();
        $failed = array_filter($reports, static fn ($report, $path) => $report === ($current[$path] ?? null), ARRAY_FILTER_USE_BOTH);
        if ($failed) {
            $this->DiscardListReports($failed);
        }
    }

    /** Letzte Prüfung direkt vor dem Symcon-Schreibzugriff, auch bei verschachteltem ApplyChanges. */
    protected function CanPublishListStatus(): bool
    {
        if ($this->publishingListReport === null) {
            return true;
        }
        [$path, $report] = $this->publishingListReport;
        return $report === ($this->StoredDynamicListReports()[$path] ?? null)
            && $report['scope'] === ($this->DynamicListContexts()[$path][1] ?? null);
    }

    private function ResetListStatus(array $paths): void
    {
        if (!$paths || !$this->GetListStatusIDs()) {
            return;
        }
        foreach (array_keys($paths) as $path) {
            $this->SetListStatusRetry([$path => true], !$this->InvalidateListStatus($path));
        }
    }

    private function InvalidateListStatus(string $path): bool
    {
        return $this->WriteOptionalStatusValue($this->GetListStatusIDs(), $path . '_report_status', 'unknown', false);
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
            $pending = $this->ListStatusRetries();
            if (!$pending) {
                $this->TryListStatusOperation('stop timer', fn () => $this->SetTimerInterval(self::LIST_STATUS_RETRY, 0));
                return;
            }
            $this->UpdateListStatus(array_intersect_key($this->StoredDynamicListReports(), $pending) + array_fill_keys(array_keys($pending), []));
        });
    }

    /** Nur die betroffenen Listen veröffentlichen. Die Positionswerte werden nie wiederholt. */
    private function UpdateListStatus(array $reports): void
    {
        try {
            $done = $this->WithListStatusLock(function () use ($reports): bool
            {
                foreach ($reports as $path => $report) {
                    if ($report === ($this->StoredDynamicListReports()[$path] ?? [])) {
                        $this->RefreshListStatus($path, $report);
                    }
                }
                return true;
            });
            if ($done === true) {
                return;
            }
        } catch (\Throwable $error) {
            $this->SendDebug('List status update', $error::class, 0);
        }
        foreach (array_keys($reports) as $path) {
            $this->InvalidateListStatus($path);
        }
        $this->SetListStatusRetry($reports, true);
    }

    private function ListStatusRetries(): array
    {
        $paths = $this->GetBuffer(self::LIST_STATUS_RECOVERY) ?: $this->GetBuffer(self::LIST_STATUS_RETRY);
        if ($paths === '1') {
            // Der frühere Marker gehörte zur einzigen gepufferten Liste.
            return array_intersect_key(self::LIST_LABELS, $this->StoredDynamicListReports());
        }
        return array_intersect_key(self::LIST_LABELS, array_flip(explode(',', $paths)));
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

    /** Ein gemeinsamer Timer merkt sich nur die noch offenen Properties. */
    private function SetListStatusRetry(array $paths, bool $retry): void
    {
        $pending = $this->ListStatusRetries();
        $next = $retry ? $pending + $paths : array_diff_key($pending, $paths);
        if (!$retry && count($pending) === count($next)) {
            return;
        }
        $marker = implode(',', array_keys($next));
        $marked = $this->TryListStatusOperation('marker', fn () => $this->SetBuffer(self::LIST_STATUS_RETRY, $marker));
        $scheduled = $this->TryListStatusOperation('timer', fn () => $this->SetTimerInterval(self::LIST_STATUS_RETRY, $next ? 2000 : 0));
        $recovery = $next && (!$marked || !$scheduled);
        if ($recovery || $this->GetBuffer(self::LIST_STATUS_RECOVERY) !== '') {
            $this->TryListStatusOperation('recovery', fn () => $this->SetBuffer(self::LIST_STATUS_RECOVERY, $recovery ? $marker : ''));
        }
        if ($recovery) {
            foreach (array_keys($next) as $path) {
                $this->InvalidateListStatus($path);
            }
        }
    }

    private function RefreshListStatus(string $path, array $report, ?string $initialize = null): void
    {
        $ids = $this->GetListStatusIDs();
        $context = $this->DynamicListContexts()[$path] ?? null;
        $state = isset($context[1]) ? $this->ReadDynamicListReport($context[0], $context[1], $this->lastPayload, $report) : null;
        $status = $path . '_report_status';
        $count = $path . '_count';
        $success = !isset($state['count']) || $this->WriteOptionalStatusValue($ids, $count, $state['count'], $initialize === $count);
        if ($report !== ($this->StoredDynamicListReports()[$path] ?? [])) {
            return;
        }
        if ($initialize !== $count || !$success || isset($this->ListStatusRetries()[$path])) {
            $value = $success ? ($state['status'] ?? 'unknown') : 'unknown';
            $force = $initialize === $status || ($initialize === null && $report !== []);
            $this->publishingListReport = $report ? [$path, $report] : null;
            try {
                $success = $this->WriteOptionalStatusValue($ids, $status, $value, $force) && $success;
            } finally {
                $this->publishingListReport = null;
            }
        }
        if ($report === ($this->StoredDynamicListReports()[$path] ?? [])) {
            $this->SetListStatusRetry([$path => true], !$success);
        } else {
            // Ein Wechsel während des Kernelaufrufs kann erst nach dessen Rückkehr korrigiert werden.
            $this->ResetListStatus([$path => true]);
        }
    }
}

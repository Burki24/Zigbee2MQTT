<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

require_once __DIR__ . '/DynamicListDefinition.php';

/** Flüchtige Metadaten der letzten Listenmeldung. Keine Aktionen, Variablen oder MQTT-Anfragen. */
trait DynamicListHelper
{
    private const LIST_REPORT = 'DynamicListReport';

    /** Nur für verschachtelte Aufrufe im selben PHP-Kontext. Andere Ausführungen warten am Semaphor. */
    private ?\SplQueue $pendingListPayloads = null;

    protected function RunListPayload(array $payload, \Closure $process): void
    {
        $exposes = \is_array($payload['exposes'] ?? null) ? $payload['exposes'] : null;
        $context = $this->DynamicListContext($exposes);
        if (!isset($context[1]) || !$this->ContainsListReport($context[0], $payload)) {
            $process($payload);
            return;
        }
        $scope = $context[1];
        $run = function () use ($scope, $exposes, $process, $payload): bool
        {
            if ($scope === ($this->DynamicListContext($exposes)[1] ?? null)) {
                $process($payload);
            }
            return true;
        };
        if ($this->pendingListPayloads !== null) {
            $this->pendingListPayloads->enqueue($run);
            return;
        }
        if ($this->WithListPayloadLock($run, 5000) !== null || $scope !== ($this->DynamicListContext($exposes)[1] ?? null)) {
            return;
        }
        // Bei Zeitüberschreitung nur die betroffene Liste verwerfen. Unabhängige Messwerte bleiben erhalten.
        $this->SendDebug('Dynamic list processing', 'Timeout waiting for payload lock', 0);
        $this->ClearDynamicListReport();
        $this->ResetListStatus();
        $path = $context[0]->path;
        unset($payload[$path]);
        if ($context[0]->alarmValues !== []) {
            unset($payload['alarm_active']);
        }
        if ($payload !== []) {
            $process($payload);
        }
    }

    /** Auch ein Wechsel zurück zum alten Topic darf den alten Stand nicht wiederherstellen. */
    protected function SynchronizeDynamicListContext(): void
    {
        $report = $this->StoredDynamicListReport();
        if ($report === []) {
            $this->ResetListStatus();
            return;
        }
        $context = $this->DynamicListContext();
        if ($report['scope'] !== ($context[1] ?? null)
            || (isset($report['mqttSlots']) && $this->GetListStatusIDs() !== []
                && $this->ReadDynamicListReport($context[0], $context[1], $this->lastPayload, $report)['status'] === 'unknown')) {
            $this->ClearDynamicListReport();
            $this->ResetListStatus();
        } elseif ($this->GetBuffer(self::LIST_STATUS_RECOVERY) !== '') {
            $this->RetryDynamicListStatus();
        }
    }

    /** null lässt die bisherigen Werte unberührt, ein leerer Report entzieht die Gültigkeit. */
    protected function ObserveDynamicLists(array $payload, string $rawPayload, bool $retained): ?array
    {
        if (!DynamicListDefinition::IsRelevant($payload)) {
            return null;
        }
        try {
            return $this->StoreDynamicListReport($payload, $rawPayload, $retained);
        } catch (\Throwable $error) {
            // Fehler im Zusatzpuffer dürfen die bisherigen Variablenschreibvorgänge nicht verhindern.
            $this->SendDebug('Dynamic list report', $error::class, 0);
            $this->ClearDynamicListReport();
            return [];
        }
    }

    /** Nur die bestehende direkte FP400-Abfrage kann einen Stand als bestätigt ausweisen. */
    protected function GetDynamicListState(string $path): ?array
    {
        if ($path === 'native_zones') {
            $native = $this->GetNativeZoneListState();
            if ($native !== null) {
                $native['status'] = $native['valid'] ? 'confirmed' : ($native['source'] === 'mqtt' ? 'reported' : 'unknown');
                $native['count'] = $native['valid'] ? \count($native['ids']) : null;
                $native['identity'] = 'zone_id';
            }
            return $native;
        }
        $context = $this->DynamicListContext();
        if (!isset($context[1]) || $context[0]->path !== $path) {
            return null;
        }
        return $this->ReadDynamicListReport($context[0], $context[1], $this->lastPayload);
    }

    /** Gemeldete Länge getrennt vom bestätigten count des FP400 halten. */
    protected function GetDynamicListMaintenanceData(?array $payload = null, ?array $exposes = null): array
    {
        $lists = $this->GetNativeZoneMaintenanceData($payload);
        $context = $this->DynamicListContext($exposes);
        if ($context !== null) {
            [$definition, $scope] = $context;
            if ($payload === null || $scope === null) {
                return $lists + [$definition->path => []];
            }
            $state = $this->ReadDynamicListReport($definition, $scope, $payload);
            $lists[$definition->path] = [
                'status'        => $state['status'],
                'reportedCount' => $state['count'],
                'fields'        => array_column($state['mqttSlots'] ?? [], 'fields')
            ];
        }
        return $lists;
    }

    /** Vom Zusammenführen der Payload bis zum letzten Statusereignis darf nur eine Meldung schreiben. */
    private function WithListPayloadLock(\Closure $operation, int $timeout = 1000): mixed
    {
        if ($this->pendingListPayloads !== null) {
            return null;
        }
        $lock = 'Z2M_ListPayload_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, $timeout)) {
            return null;
        }
        $this->pendingListPayloads = new \SplQueue();
        try {
            $this->pendingListPayloads->enqueue($operation);
            while (!$this->pendingListPayloads->isEmpty()) {
                $next = $this->pendingListPayloads->dequeue();
                try {
                    $value = $next();
                    if ($next === $operation) {
                        $result = $value;
                    }
                } catch (\Throwable $error) {
                    // Bereits empfangene Folgemeldungen verarbeiten und den ursprünglichen Fehler weitergeben.
                    $failure ??= $error;
                }
            }
            if (isset($failure)) {
                throw $failure;
            }
            return $result ?? null;
        } finally {
            $this->pendingListPayloads = null;
            IPS_SemaphoreLeave($lock);
        }
    }

    /** @return array{DynamicListDefinition, ?string}|null Definition und Gültigkeitsbereich der MQTT-Liste. */
    private function DynamicListContext(?array $exposes = null): ?array
    {
        $model = $this->ReadAttributeString('Model');
        $definition = DynamicListDefinition::Resolve($exposes ?? $this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES));
        if ($definition === null) {
            return null;
        }
        [$connection, $base, $topic, $ieee] = $this->AvailabilityScope();
        if ($base === '' || $topic === '') {
            // Auch ohne empfangsbereites Topic schützt die Wartung die bekannten Listenfelder.
            return [$definition, null];
        }
        $scope = hash('sha256', serialize([$model, $connection, $base, $topic, $ieee, $this->ReadAttributeString('IEEE'), $definition]));
        return [$definition, $scope];
    }

    private function StoredDynamicListReport(): array
    {
        try {
            $stored = $this->GetBuffer(self::LIST_REPORT);
            $report = $stored === '' ? null : json_decode($stored, true);
            // Ein alter oder fremder Puffer darf niemals eine direkte Bestätigung vortäuschen.
            if (!isset($report['scope'], $report['source'], $report['status'])
                || !\in_array($report['source'], ['mqtt', 'retained'], true)
                || !\in_array($report['status'], ['unknown', 'invalid', 'conflicting', 'incomplete', 'reported'], true)) {
                return [];
            }
            return $report;
        } catch (\Throwable $error) {
            $this->SendDebug('Dynamic list read', $error::class, 0);
            return [];
        }
    }

    private function ClearDynamicListReport(): void
    {
        try {
            $this->SetBuffer(self::LIST_REPORT, '');
        } catch (\Throwable $error) {
            $this->SendDebug('Dynamic list reset', $error::class, 0);
        }
    }

    private function ContainsListReport(DynamicListDefinition $definition, array $payload): bool
    {
        return array_key_exists($definition->path, $payload) || ($definition->alarmValues !== [] && array_key_exists('alarm_active', $payload));
    }

    private function StoreDynamicListReport(array $payload, string $rawPayload, bool $retained): ?array
    {
        $context = $this->DynamicListContext();
        if (!isset($context[1])) {
            return null;
        }
        [$definition, $scope] = $context;
        $path = $definition->path;
        if (!$this->ContainsListReport($definition, $payload)) {
            return null;
        }
        // Ein alter Timer darf den neuen Stand nicht mitten in der Payload-Verarbeitung veröffentlichen.
        $this->SetListStatusRetry(false);
        if ($retained) {
            $report = ['status' => 'unknown'];
        } elseif (!array_key_exists($path, $payload)) {
            // Bei einem Alarmstatus ohne Liste keine alten Details aus LastPayload ergänzen.
            $report = ['status' => 'incomplete'];
        } else {
            // Bei assoziativer Dekodierung wären {} und {"0": ...} nicht von Listen unterscheidbar.
            $raw = json_decode($rawPayload);
            $report = $definition->Inspect($raw->$path ?? null, $payload['alarm_active'] ?? null);
        }
        $report['scope'] = $scope;
        $report['source'] = $retained ? 'retained' : 'mqtt';
        if (isset($report['mqttSlots'])) {
            $report['revision'] = hash('sha256', serialize($payload[$path]));
        }
        if (!$this->SetBuffer(self::LIST_REPORT, json_encode($report, JSON_THROW_ON_ERROR))) {
            $this->ClearDynamicListReport();
            return [];
        }
        return $report;
    }

    private function ReadDynamicListReport(DynamicListDefinition $definition, string $scope, array $payload, ?array $report = null): array
    {
        $report ??= $this->StoredDynamicListReport();
        $path = $definition->path;
        $slots = $report['mqttSlots'] ?? null;
        // LastPayload und Listenpuffer können bei parallelen Meldungen aus verschiedenen Durchläufen stammen.
        $entries = $payload[$path] ?? null;
        $matches = $slots === null
            ? ($report['status'] ?? null) !== 'reported'
            : \is_array($slots) && array_is_list($slots) && \is_array($entries)
                && \count($slots) === \count($entries)
                && ($report['revision'] ?? null) === hash('sha256', serialize($entries));
        if (($report['scope'] ?? null) !== $scope || !$matches) {
            $report = [];
            $slots = null;
        }
        $ids = array_values(array_filter(array_column($slots ?? [], 'id'), static fn ($id): bool => $id !== null));
        if ($definition->identity === 'code') {
            sort($ids, SORT_STRING);
        }
        return [
            'path'        => $path,
            'scope'       => $scope,
            'identity'    => $definition->identity,
            'source'      => $report['source'] ?? null,
            'status'      => $report['status'] ?? 'unknown',
            'valid'       => false,
            'confirmedAt' => null,
            'count'       => $slots === null ? null : \count($slots),
            'ids'         => $ids,
            'mqttSlots'   => $slots
        ];
    }
}

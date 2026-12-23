<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

require_once __DIR__ . '/DynamicListDefinition.php';

/** Listen aus Exposes auflösen und die letzte Meldung je Liste getrennt vom Schreibauftrag halten. */
trait DynamicListHelper
{
    private const LIST_REPORT = 'DynamicListReport';
    private array $listExposes = [];
    private array $listDefinitions = [];
    private array $listCommands = [];
    private array $exposePaths = [];

    /** Nur für verschachtelte Aufrufe im selben PHP-Kontext. Andere Ausführungen warten am Semaphor. */
    private ?\SplQueue $pendingListPayloads = null;

    protected function RunListPayload(array $payload, \Closure $process): void
    {
        $exposes = \is_array($payload['exposes'] ?? null) ? $payload['exposes'] : null;
        // Bei normalen Meldungen das Expose nur einmal lesen. Nach einer Sperre den Kontext erneut laden.
        $lists = $this->WithCachedAttributes([self::ATTRIBUTE_EXPOSES], function () use ($payload, $exposes, $process): array
        {
            $lists = $this->ReportedListContexts($payload, $exposes);
            if (!$lists) {
                $process($payload);
            }
            return $lists;
        });
        if (!$lists) {
            return;
        }
        $run = function (bool $timeout = false) use ($lists, $exposes, $process, $payload): bool
        {
            $current = $this->ReportedListContexts($payload, $exposes);
            $matching = array_filter($lists, static fn ($list, $path) => $list[1] === ($current[$path][1] ?? null), ARRAY_FILTER_USE_BOTH);
            if (!$matching) {
                return true;
            }
            if ($timeout) {
                $this->SendDebug('Dynamic list processing', 'Timeout waiting for payload lock', 0);
                $this->DiscardListReports($matching);
            }
            // Bei einem Schemawechsel in der Warteschlange bleiben unabhängige Listen gültig.
            foreach ($timeout ? $lists : array_diff_key($lists, $matching) as [$definition]) {
                $definition->Remove($payload);
            }
            if ($payload) {
                $process($payload);
            }
            return true;
        };
        if ($this->pendingListPayloads !== null) {
            $this->pendingListPayloads->enqueue($run);
            return;
        }
        if ($this->WithListPayloadLock($run, 5000) === null) {
            $run(true);
        }
    }

    /** Auch ein Wechsel zurück zum alten Topic darf den alten Stand nicht wiederherstellen. */
    protected function SynchronizeDynamicListContext(): void
    {
        $contexts = $this->DynamicListContexts();
        $reports = $this->StoredDynamicListReports(migrate: true);
        $ids = $this->GetListStatusIDs();
        $invalid = [];
        foreach ($reports as $path => $report) {
            $scope = $contexts[$path][1] ?? null;
            if ($report['scope'] !== $scope || ($ids && isset($report['mqttSlots'])
                && $this->ReadDynamicListReport($contexts[$path][0], $scope, $this->lastPayload, $report)['status'] === 'unknown')) {
                $invalid[$path] = true;
            }
        }
        if ($invalid) {
            $this->SaveDynamicListReports(array_diff_key($reports, $invalid));
        }
        foreach (array_keys($this->OwnedListPaths()) as $path) {
            if (!isset($reports[$path]) && isset($ids[$path . '_report_status'])) {
                $invalid[$path] = true;
            }
        }
        $this->ResetListStatus($invalid);
        if ($this->GetBuffer(self::LIST_STATUS_RECOVERY) !== '') {
            $this->RetryDynamicListStatus();
        }
    }

    /** Nur in diesem Telegramm enthaltene Listen werden abgeschlossen. */
    protected function ObserveDynamicLists(array $payload, string $rawPayload, bool $retained, array &$positions, array &$snapshots): ?array
    {
        $lists = $this->ReportedListContexts($payload);
        if (!$lists) {
            return null;
        }
        // Alte Wiederholungen dürfen keine noch unvollständige Meldung veröffentlichen.
        $this->SetListStatusRetry($lists, false);
        $raw = json_decode($rawPayload);
        $reports = [];
        foreach ($lists as $path => [$definition, $scope]) {
            $entries = null;
            if ($raw instanceof \stdClass) {
                $definition->Read($raw, $entries);
            }
            $positions[$path] = [];
            $report = $definition->Inspect($entries, $positions[$path]);
            if ($retained) {
                $report = ['status' => 'unknown'];
            } elseif ($report['status'] === 'reported') {
                // Nur im aktuellen Durchlauf behalten. Die Rohstruktur unterscheidet leere Objekte von Listen.
                $snapshots[$path] = $entries;
            }
            $report['scope'] = $scope;
            $report['source'] = $retained ? 'retained' : 'mqtt';
            if (isset($report['mqttSlots'])) {
                $definition->Read($payload, $values);
                $report['revision'] = hash('sha256', serialize($values));
            }
            $reports[$path] = $report;
        }
        if (!$this->SaveDynamicListReports($reports + $this->StoredDynamicListReports())) {
            return null;
        }
        return $reports;
    }

    protected function PublishListSnapshot(string $path, array $report, array $entries): bool
    {
        if ($report !== ($this->StoredDynamicListReports()[$path] ?? null)
            || $report['scope'] !== ($this->DynamicListContexts()[$path][1] ?? null)) {
            return false;
        }
        $id = @IPS_GetObjectIDByIdent($path, $this->InstanceID);
        if (!$id || !IPS_VariableExists($id) || IPS_GetVariable($id)['VariableType'] !== VARIABLETYPE_STRING) {
            // Die Variablenauswahl und abweichende Altvariablen bleiben unangetastet.
            return true;
        }
        return $this->WriteListSnapshot($path, $id, json_encode($entries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Nur die bestehende direkte FP400-Abfrage kann einen Stand als bestätigt ausweisen. */
    protected function GetDynamicListState(string $path): ?array
    {
        if ($path === 'native_zones' && $this->ReadAttributeString('Model') === 'FP400') {
            $native = $this->GetNativeZoneListState();
            if ($native !== null) {
                $native['status'] = $native['valid'] ? 'confirmed' : ($native['source'] === 'mqtt' ? 'reported' : 'unknown');
                $native['count'] = $native['valid'] ? \count($native['ids']) : null;
                $native['identity'] = 'zone_id';
            }
            return $native;
        }
        $context = $this->DynamicListContexts()[$path] ?? null;
        if (!isset($context[1])) {
            return null;
        }
        return $this->ReadDynamicListReport($context[0], $context[1], $this->lastPayload);
    }

    /** Gemeldete Länge getrennt vom bestätigten count des FP400 halten. */
    protected function GetDynamicListMaintenanceData(?array $payload = null, ?array $exposes = null): array
    {
        $lists = $this->GetNativeZoneMaintenanceData($payload);
        $reports = $this->StoredDynamicListReports();
        foreach ($this->DynamicListContexts($exposes, maintenance: true) as $path => [$definition, $scope]) {
            if ($payload === null || $scope === null) {
                $lists[$path] = $definition ? ['structured' => $definition->Structured()] : [];
                continue;
            }
            $state = $this->ReadDynamicListReport($definition, $scope, $payload, $reports[$path] ?? []);
            $lists[$path] = [
                'status'        => $state['status'],
                'reportedCount' => $state['count'],
                'structured'    => $definition->Structured(),
                'fields'        => array_column($state['mqttSlots'] ?? [], 'fields')
            ];
        }
        return $lists;
    }

    /** Ein Zustandsbericht darf weder Feldrechte ändern noch eine mehrdeutige Liste freigeben. */
    protected function MatchesListCommands(array $exposes): bool
    {
        $this->ListDefinitions();
        if (!$this->listCommands || $exposes === $this->listExposes) {
            return true;
        }
        $commands = [];
        DynamicListDefinition::Resolve($exposes, commands: $commands);
        return serialize($commands) === serialize($this->listCommands);
    }

    /** null ist keine Liste, false eine gesperrte oder mehrdeutige Liste. */
    protected function ListCommand(string $ident): DynamicListDefinition|false|null
    {
        $this->ListDefinitions();
        if (!array_key_exists($ident, $this->listCommands)) {
            // Auch manuelle Aufrufe dürfen keinen Teilpfad als vollständige Liste senden.
            return $this->IsListChild($ident) ? false : null;
        }
        if ($ident === 'native_zones' && $this->ReadAttributeString('Model') === 'FP400') {
            return false;
        }
        return $this->listCommands[$ident] ?? false;
    }

    protected function IsListPosition(string $ident): bool
    {
        $this->ListDefinitions();
        return $this->IsListChild($ident);
    }

    private function IsListChild(string $ident): bool
    {
        while (($offset = strrpos($ident, '__')) !== false) {
            $ident = substr($ident, 0, $offset);
            if (array_key_exists($ident, $this->listCommands)) {
                return true;
            }
        }
        return false;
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

    private function ListDefinitions(?array $exposes = null): array
    {
        $exposes ??= $this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES);
        if ($exposes !== $this->listExposes) {
            $this->listExposes = $exposes;
            $this->listDefinitions = DynamicListDefinition::Resolve($exposes, $this->exposePaths, $this->listCommands);
        }
        return $this->listDefinitions;
    }

    /** @return array<string, array{?DynamicListDefinition, ?string}> Gültigkeitsbereich je Liste. */
    private function DynamicListContexts(?array $exposes = null, bool $maintenance = false, ?array $payload = null): array
    {
        $definitions = $this->ListDefinitions($exposes);
        if ($payload !== null) {
            $definitions = array_filter($definitions, static fn ($definition) => $definition?->Read($payload, $value));
        }
        if (!$definitions) {
            return [];
        }
        [$connection, $base, $topic, $ieee] = $this->AvailabilityScope();
        $device = [$this->ReadAttributeString('Model'), $connection, $base, $topic, $ieee, $this->ReadAttributeString('IEEE')];
        if ($device[0] === 'FP400') {
            unset($definitions['native_zones']);
        }
        $contexts = [];
        foreach ($definitions as $path => $definition) {
            if ($definition === null) {
                if ($maintenance) {
                    $contexts[$path] = [null, null];
                }
                continue;
            }
            // Der bisherige Schlüssel bleibt bei unveränderter Liste auch nach dem Hinzufügen weiterer Listen gültig.
            $scope = $base === '' || $topic === '' ? null : hash('sha256', serialize([...$device, $definition]));
            $contexts[$path] = [$definition, $scope];
        }
        return $contexts;
    }

    private function ReportedListContexts(array $payload, ?array $exposes = null): array
    {
        return array_filter($this->DynamicListContexts($exposes, payload: $payload), static fn (array $context): bool => isset($context[1]));
    }

    private function StoredDynamicListReports(bool $migrate = false): array
    {
        try {
            $stored = $this->GetBuffer(self::LIST_REPORT);
            $reports = $stored === '' ? [] : json_decode($stored, true);
            if (!\is_array($reports)) {
                return [];
            }
            if (\is_string($reports['scope'] ?? null)) {
                // Alte Einzelmeldung beim Kontextabgleich einmalig zuordnen oder verwerfen.
                $legacy = $reports;
                $reports = [];
                foreach ($this->DynamicListContexts() as $path => [, $scope]) {
                    if ($scope === $legacy['scope']) {
                        $reports[$path] = $legacy;
                        break;
                    }
                }
                if ($migrate && !$this->SaveDynamicListReports($reports)) {
                    return [];
                }
            }
            return array_filter($reports, static fn ($report): bool => isset($report['scope'], $report['source'], $report['status'])
                && \in_array($report['source'], ['mqtt', 'retained'], true)
                && \in_array($report['status'], ['unknown', 'invalid', 'conflicting', 'incomplete', 'reported'], true));
        } catch (\Throwable $error) {
            $this->SendDebug('Dynamic list read', $error::class, 0);
            return [];
        }
    }

    private function SaveDynamicListReports(array $reports): bool
    {
        try {
            if ($this->SetBuffer(self::LIST_REPORT, $reports ? json_encode($reports, JSON_THROW_ON_ERROR) : '')) {
                return true;
            }
        } catch (\Throwable $error) {
            $this->SendDebug('Dynamic list report', $error::class, 0);
        }
        // Ohne verlässlichen Puffer darf kein Status eine abgeschlossene Meldung anzeigen.
        try {
            $this->SetBuffer(self::LIST_REPORT, '');
        } catch (\Throwable $error) {
            $this->SendDebug('Dynamic list reset', $error::class, 0);
        }
        $this->ResetListStatus($this->OwnedListPaths());
        return false;
    }

    private function DiscardListReports(array $paths): void
    {
        $this->SaveDynamicListReports(array_diff_key($this->StoredDynamicListReports(), $paths));
        $this->ResetListStatus($paths);
    }

    private function ReadDynamicListReport(DynamicListDefinition $definition, string $scope, array $payload, ?array $report = null): array
    {
        $report ??= $this->StoredDynamicListReports()[$definition->path] ?? [];
        $path = $definition->path;
        $slots = $report['mqttSlots'] ?? null;
        // LastPayload und Listenpuffer können bei parallelen Meldungen aus verschiedenen Durchläufen stammen.
        if (!$definition->Read($payload, $entries)) {
            $entries = null;
        }
        $matches = $slots === null
            ? ($report['status'] ?? null) !== 'reported'
            : \is_array($slots) && array_is_list($slots) && \is_array($entries)
                && \count($slots) === \count($entries)
                && ($report['revision'] ?? null) === hash('sha256', serialize($entries));
        if (($report['scope'] ?? null) !== $scope || !$matches) {
            $report = [];
            $slots = null;
        }
        return [
            'path'        => $path,
            'scope'       => $scope,
            'identity'    => 'position',
            'source'      => $report['source'] ?? null,
            'status'      => $report['status'] ?? 'unknown',
            'valid'       => false,
            'confirmedAt' => null,
            'count'       => $slots === null ? null : \count($slots),
            'ids'         => array_keys($slots ?? []),
            'mqttSlots'   => $slots
        ];
    }
}

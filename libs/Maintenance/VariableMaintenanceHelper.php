<?php

declare(strict_types=1);

namespace Zigbee2MQTT\Maintenance;

require_once __DIR__ . '/StaleVariableCleanupHelper.php';
require_once __DIR__ . '/VariableHistoryHelper.php';

/**
 * Ergänzt Geräte- und Gruppeninstanzen um eine auf den jeweiligen Besitzer begrenzte Variablenwartung.
 */
trait VariableMaintenanceHelper
{
    use VariableHistoryHelper;

    private const ATTRIBUTE_LOCAL_STALE_VARIABLE_SCAN = 'LocalStaleVariableScan';
    private const ATTRIBUTE_PENDING_LOCAL_STALE_VARIABLE_DELETE = 'PendingLocalStaleVariableDelete';

    /**
     * Registriert die von der lokalen Variablenwartung verwendeten Attribute.
     */
    protected function InitializeLocalVariableMaintenance(): void
    {
        $this->RegisterAttributeArray(self::VARIABLE_HISTORY, []);
        $this->RegisterAttributeArray(self::ATTRIBUTE_LOCAL_STALE_VARIABLE_SCAN, []);
        $this->RegisterAttributeArray(self::ATTRIBUTE_PENDING_LOCAL_STALE_VARIABLE_DELETE, []);
    }

    /**
     * Ergänzt und befüllt die lokalen Bedienelemente der Variablenwartung.
     */
    protected function PrepareLocalVariableMaintenanceForm(array $form): array
    {
        $form['actions'] ??= [];
        $scan = $this->ReadLocalStaleVariableScan();
        $panel = $this->BuildLocalVariableMaintenancePanel($scan);

        if (!$this->AppendLocalVariableMaintenancePanel($form['actions'], $panel)) {
            $form['actions'][] = $panel;
        }

        $form['actions'][] = $this->BuildLocalStaleVariableDeleteWarning();
        $form['actions'][] = $this->BuildLocalStaleVariableMessage();

        return $form;
    }

    /**
     * Verarbeitet lokale Wartungsaktionen und liefert für andere Aktionen `null`.
     */
    protected function HandleLocalVariableMaintenanceAction(string $ident, mixed $value): ?bool
    {
        if ($ident === 'ShowReportedReviews') {
            $this->SetBuffer('ShowReportedReviews', $value ? '1' : '');
            $this->UpdateLocalStaleVariableFormListsSafely($this->ReadLocalStaleVariableScan());
            return true;
        }

        return match ($ident) {
            'ConfirmVariableReplacement'      => $this->ConfirmVariableReplacement($value),
            'ScanLocalStaleVariables'         => $this->ScanLocalStaleVariablesFromForm(),
            'RequestDeleteLocalStaleVariable' => $this->RequestDeleteLocalStaleVariableFromForm($value),
            'ConfirmDeleteLocalStaleVariable' => $this->ConfirmPendingLocalStaleVariableDelete(),
            default                           => null,
        };
    }

    /**
     * Prüft ausschließlich Variablen, die zur aktuellen Instanz gehören.
     */
    private function ScanLocalStaleVariablesFromForm(array $replacement = []): bool
    {
        $scan = StaleVariableCleanupHelper::ScanInstance($this->InstanceID, ['replacement' => $replacement] + $this->GetLocalStaleVariableCleanupOptions());
        $this->WriteAttributeArray(self::ATTRIBUTE_PENDING_LOCAL_STALE_VARIABLE_DELETE, []);
        $this->WriteAttributeArray(self::ATTRIBUTE_LOCAL_STALE_VARIABLE_SCAN, $scan);
        $this->UpdateLocalStaleVariableFormListsSafely($scan);

        return $replacement === [] || $scan['clearCandidates'] !== [];
    }

    /** Nur eine explizit geprüfte Zuordnung für diesen Suchlauf zulassen. Die Bestätigung löscht nichts. */
    private function ConfirmVariableReplacement(mixed $value): bool
    {
        $selection = \is_string($value) ? json_decode($value, true) : $value;
        if (!\is_array($selection)) {
            return false;
        }
        $old = (int) ($selection['old'] ?? 0);
        $new = (int) ($selection['new'] ?? 0);
        $row = array_column($this->ReadLocalStaleVariableScan()['reviewCandidates'], null, 'variableID')[$old] ?? [];
        if (!empty($row['canReplace']) && $old > 0 && $new > 0 && IPS_VariableExists($new)
            && $this->ScanLocalStaleVariablesFromForm([
                'variableID'     => $old,
                'identity'       => $row['identity'],
                'ident'          => $row['ident'],
                'successor'      => $new,
                'successorIdent' => IPS_GetObject($new)['ObjectIdent']
            ])) {
            return true;
        }
        $this->ShowLocalStaleVariableMessage('Review required', 'Check the review period, protection and current replacement in this instance.');
        return false;
    }

    /**
     * Öffnet die Sicherheitsabfrage für das instanzbezogene Löschen.
     */
    private function RequestDeleteLocalStaleVariableFromForm(mixed $value): bool
    {
        $selection = \is_string($value) ? json_decode($value, true) : $value;
        $variableID = (int) ((\is_array($selection) ? $selection['variable_id'] ?? 0 : $selection) ?? 0);
        $row = $this->FindLocalStaleVariableCandidate($variableID);

        if ($row === null) {
            $this->ShowLocalStaleVariableMessage(
                'Variable cannot be deleted.',
                'The selected variable is no clear deletion candidate from the last scan.'
            );
            return false;
        }

        if (StaleVariableCleanupHelper::IsProtected($row)) {
            $this->ShowLocalStaleVariableMessage(
                'Variable is protected.',
                'Archived or referenced variables are not deleted.'
            );
            return false;
        }

        $this->WriteAttributeArray(self::ATTRIBUTE_PENDING_LOCAL_STALE_VARIABLE_DELETE, $row);
        $this->UpdateFormField(
            'LocalStaleVariableDeleteWarningText',
            'caption',
            sprintf(
                $this->Translate('Delete variable %s (%s)? This cannot be undone.'),
                '#' . (int) $row['variableID'],
                $row['ident'] . ' → #' . $row['replacement']['successor'] . ' ' . $row['replacement']['successorIdent']
            )
        );
        $this->UpdateFormField('LocalStaleVariableDeleteWarning', 'visible', true);

        return true;
    }

    /**
     * Löscht den vorgemerkten Kandidaten nach erneuter Besitzer- und Schutzprüfung.
     */
    private function ConfirmPendingLocalStaleVariableDelete(): bool
    {
        $pending = $this->ReadAttributeArray(self::ATTRIBUTE_PENDING_LOCAL_STALE_VARIABLE_DELETE);
        $variableID = (int) ($pending['variableID'] ?? 0);
        $this->WriteAttributeArray(self::ATTRIBUTE_PENDING_LOCAL_STALE_VARIABLE_DELETE, []);
        $this->UpdateFormField('LocalStaleVariableDeleteWarning', 'visible', false);

        $scan = $this->ReadLocalStaleVariableScan();
        $candidate = array_column($scan['clearCandidates'], null, 'variableID')[$variableID] ?? null;
        if ($candidate === null || $candidate !== $pending) {
            $reason = $this->lastPayload === [] ? 'No MQTT state available. Scan again after the next status report.' : 'Protection changed. Scan again.';
            $this->UpdateLocalStaleVariableFormListsSafely($scan);
            $this->ShowLocalStaleVariableMessage('Variable was not deleted.', $reason);
            return false;
        }

        $result = StaleVariableCleanupHelper::DeleteSelectedForInstance(
            $this->InstanceID,
            $scan,
            [$variableID],
            $this->GetLocalStaleVariableCleanupOptions()
        );

        if (($result['deleted'] ?? []) !== []) {
            $updatedScan = $this->RemoveLocalStaleVariableFromScan($scan, $variableID);
            $this->WriteAttributeArray(self::ATTRIBUTE_LOCAL_STALE_VARIABLE_SCAN, $updatedScan);
            $this->UpdateLocalStaleVariableFormListsSafely($updatedScan);
            return true;
        }

        $this->ScanLocalStaleVariablesFromForm();
        $reason = (string) ($result['skipped'][0]['reason'] ?? 'The selected variable could not be deleted.');
        $this->ShowLocalStaleVariableMessage('Variable was not deleted.', $reason);

        return false;
    }

    /**
     * Liefert die von der lokalen Wartung verwendeten Schutzoptionen.
     */
    private function GetLocalStaleVariableCleanupOptions(): array
    {
        return [
            'includeGroups'              => true,
            'showPayloadOnlyReview'      => true,
            'protectArchivedVariables'   => true,
            'protectReferencedVariables' => true,
        ];
    }

    /**
     * Liefert das gespeicherte, auf die aktuelle Instanz begrenzte Prüfergebnis.
     */
    private function ReadLocalStaleVariableScan(): array
    {
        $scan = $this->ReadAttributeArray(self::ATTRIBUTE_LOCAL_STALE_VARIABLE_SCAN);

        $result = [
            'instanceCount'    => (int) ($scan['instanceCount'] ?? 0),
            'keptCount'        => (int) ($scan['keptCount'] ?? 0),
            'clearCandidates'  => \is_array($scan['clearCandidates'] ?? null) ? $scan['clearCandidates'] : [],
            'reviewCandidates' => \is_array($scan['reviewCandidates'] ?? null) ? $scan['reviewCandidates'] : [],
            'errors'           => \is_array($scan['errors'] ?? null) ? $scan['errors'] : [],
        ];
        if ($result['clearCandidates'] === [] && $result['reviewCandidates'] === []) {
            return $result;
        }
        // Nur die lokale Einzelprüfung kann einen Nachfolger bestätigen. Bei Wiederanzeige die Zuordnung erneut prüfen.
        $replacement = $result['clearCandidates'][0]['replacement'] ?? null;
        if (\is_array($replacement)) {
            return StaleVariableCleanupHelper::ScanInstance($this->InstanceID, ['replacement' => $replacement]);
        }
        $result = StaleVariableCleanupHelper::ProtectLegacyListCandidates($result, $this->GetDynamicListMaintenanceData());
        return StaleVariableCleanupHelper::ProtectCachedCandidates($result, fn () => $this->lastPayload);
    }

    /**
     * Erstellt den lokalen Wartungsbereich für das Konfigurationsformular.
     */
    private function BuildLocalVariableMaintenancePanel(array $scan): array
    {
        $showReported = $this->ReadRawBuffer('ShowReportedReviews') === '1';
        $scan = StaleVariableCleanupHelper::ForDisplay($scan, $showReported);
        return [
            'type'     => 'ExpansionPanel',
            'name'     => 'LocalVariableMaintenance',
            'caption'  => $this->Translate('Variable maintenance'),
            'expanded' => false,
            'items'    => [
                [
                    'type'    => 'Label',
                    'caption' => $this->Translate('Checks only variables owned by this instance. Archived or referenced variables are protected.'),
                ],
                [
                    'type'  => 'RowLayout',
                    'items' => [
                        [
                            'type'    => 'Button',
                            'caption' => $this->Translate('Scan stale variables'),
                            'onClick' => "IPS_RequestAction(\$id, 'ScanLocalStaleVariables', true);",
                        ],
                        [
                            'type'    => 'Label',
                            'name'    => 'LocalStaleVariableStatus',
                            'caption' => $this->BuildLocalStaleVariableStatusCaption($scan),
                        ],
                    ],
                ],
                $this->BuildPresentationMigrationLogList(),
                $this->BuildLocalStaleVariableCandidateList('LocalStaleVariableClearCandidates', 'Clear deletion candidates', $scan['clearCandidates'], true),
                [
                    'type'     => 'CheckBox',
                    'name'     => 'ShowReportedReviews',
                    'caption'  => $this->Translate('Show variables included in the MQTT state'),
                    'value'    => $showReported,
                    'onChange' => "IPS_RequestAction(\$id, 'ShowReportedReviews', \$ShowReportedReviews);",
                ],
                $this->BuildLocalStaleVariableCandidateList('LocalStaleVariableReviewCandidates', 'Review candidates', $scan['reviewCandidates'], false),
                [
                    'type'     => 'ExpansionPanel',
                    'name'     => 'VariableReplacementPanel',
                    'caption'  => $this->Translate('Confirm a replacement'),
                    'expanded' => false,
                    'items'    => [
                        ['type' => 'Label', 'caption' => $this->Translate('Only confirm a verified replacement. This checks one pair without deleting either variable.')],
                        ['type' => 'SelectVariable', 'name' => 'PreviousVariable', 'caption' => $this->Translate('Previous variable from review'), 'value' => 0],
                        ['type' => 'SelectVariable', 'name' => 'SuccessorVariable', 'caption' => $this->Translate('Current exposed variable in this instance'), 'value' => 0],
                        [
                            'type'    => 'Button',
                            'caption' => $this->Translate('Confirm replacement and rescan'),
                            'onClick' => "IPS_RequestAction(\$id, 'ConfirmVariableReplacement', json_encode(['old' => \$PreviousVariable, 'new' => \$SuccessorVariable]));"
                        ]
                    ]
                ],
                [
                    'type'                        => 'List',
                    'name'                        => 'LocalStaleVariableErrors',
                    'caption'                     => $this->Translate('Scan hints'),
                    'add'                         => false,
                    'delete'                      => false,
                    'rowCount'                    => min(6, max(2, \count($scan['errors']) + 1)),
                    'loadValuesFromConfiguration' => false,
                    'columns'                     => [
                        ['caption' => $this->Translate('Message'), 'name' => 'message', 'width' => 'auto'],
                    ],
                    'values' => $this->BuildLocalStaleVariableErrorFormValues($scan),
                ],
            ],
        ];
    }

    /**
     * Erstellt eine schreibgeschützte Liste der durch native Darstellungen ersetzten Z2M-Profile.
     */
    private function BuildPresentationMigrationLogList(): array
    {
        $rows = $this->ReadPresentationMigrationLogRows();

        return [
            'type'                        => 'List',
            'name'                        => 'PresentationMigrationLog',
            'caption'                     => $this->Translate('Presentation changes'),
            'add'                         => false,
            'delete'                      => false,
            'rowCount'                    => min(8, max(2, \count($rows) + 1)),
            'loadValuesFromConfiguration' => false,
            'columns'                     => [
                ['caption' => $this->Translate('Variable'), 'name' => 'variable', 'width' => 'auto', 'quickFilter' => true],
                ['caption' => $this->Translate('Ident'), 'name' => 'ident', 'width' => '180px', 'quickFilter' => true],
                ['caption' => $this->Translate('Previous profile'), 'name' => 'old_profile', 'width' => '220px', 'quickFilter' => true],
                ['caption' => $this->Translate('New presentation'), 'name' => 'new_presentation', 'width' => '160px', 'quickFilter' => true],
                ['caption' => $this->Translate('User override'), 'name' => 'custom_setting', 'width' => '120px', 'align' => 'center'],
                ['caption' => $this->Translate('Changed'), 'name' => 'changed', 'width' => '150px'],
            ],
            'values' => $this->BuildPresentationMigrationLogFormValues($rows),
        ];
    }

    /**
     * Liest und sortiert das Darstellungs-Migrationsprotokoll dieser Instanz.
     */
    private function ReadPresentationMigrationLogRows(): array
    {
        $rows = array_values(array_filter(
            $this->ReadAttributeArray(self::ATTRIBUTE_PRESENTATION_MIGRATION_LOG),
            static fn (mixed $row): bool => \is_array($row)
        ));

        usort(
            $rows,
            static fn (array $left, array $right): int => (int) ($right['time'] ?? 0) <=> (int) ($left['time'] ?? 0)
        );

        return $rows;
    }

    /**
     * Erstellt Formularzeilen für das Darstellungs-Migrationsprotokoll.
     */
    private function BuildPresentationMigrationLogFormValues(array $rows): array
    {
        $values = [];
        foreach ($rows as $row) {
            $values[] = [
                'variable'         => '#' . (int) ($row['variableID'] ?? 0) . ' ' . (string) ($row['variable'] ?? ''),
                'ident'            => (string) ($row['ident'] ?? ''),
                'old_profile'      => (string) ($row['oldProfile'] ?? ''),
                'new_presentation' => (string) ($row['newPresentation'] ?? ''),
                'custom_setting'   => $this->Translate(($row['customSetting'] ?? false) ? 'Yes' : 'No'),
                'changed'          => $this->FormatLocalStaleVariableTimestamp((int) ($row['time'] ?? 0)),
            ];
        }

        return $values;
    }

    /**
     * Erstellt die lokale Liste möglicher veralteter Variablen.
     */
    private function BuildLocalStaleVariableCandidateList(string $name, string $caption, array $rows, bool $withAction): array
    {
        $columns = [
            ['caption' => $this->Translate('Variable'), 'name' => 'variable', 'width' => 'auto', 'quickFilter' => true],
            ['caption' => $this->Translate('Ident'), 'name' => 'ident', 'width' => '180px', 'quickFilter' => true],
            ['caption' => $this->Translate('Archived'), 'name' => 'archived', 'width' => '90px', 'align' => 'center'],
            ['caption' => $this->Translate('Source'), 'name' => 'source', 'width' => '110px'],
            ['caption' => $this->Translate('Last MQTT report'), 'name' => 'last_seen', 'width' => '150px'],
            ['caption' => $this->Translate('Last expose'), 'name' => 'last_expose', 'width' => '150px'],
            ['caption' => $this->Translate('Evidence age (days)'), 'name' => 'age', 'width' => '150px'],
            ['caption' => $this->Translate('Last written'), 'name' => 'last_update', 'width' => '150px'],
            ['caption' => $this->Translate('Reason'), 'name' => 'reason', 'width' => '240px'],
            ['caption' => $this->Translate('Protection'), 'name' => 'protection', 'width' => '160px'],
        ];
        if ($withAction) {
            $columns[] = [
                'caption' => $this->Translate('Action'),
                'name'    => 'action',
                'width'   => '100px',
                'align'   => 'center',
                'onClick' => "IPS_RequestAction(\$id, 'RequestDeleteLocalStaleVariable', json_encode(['variable_id' => \${$name}['variable_id']]));",
            ];
        }

        return [
            'type'                        => 'List',
            'name'                        => $name,
            'caption'                     => $this->Translate($caption),
            'add'                         => false,
            'delete'                      => false,
            'rowCount'                    => min(10, max(3, \count($rows) + 1)),
            'loadValuesFromConfiguration' => false,
            'columns'                     => $columns,
            'values'                      => $this->BuildLocalStaleVariableCandidateFormValues($rows, $withAction),
        ];
    }

    /**
     * Erstellt die Zeilen einer lokalen Kandidatenliste.
     */
    private function BuildLocalStaleVariableCandidateFormValues(array $rows, bool $withAction): array
    {
        $values = [];
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }

            $protected = StaleVariableCleanupHelper::IsProtected($row);
            $reason = (string) ($row['reason'] ?? '');
            $source = match ($row['source'] ?? '') {
                'mqtt'              => 'MQTT',
                'payload'           => 'Cached state',
                'expose'            => 'Expose',
                'derived', 'system' => 'Derived value',
                default             => 'Existing variable'
            };
            $replacement = $row['replacement'] ?? null;
            $values[] = [
                'variable_id' => (int) ($row['variableID'] ?? 0),
                'variable'    => '#' . (int) ($row['variableID'] ?? 0) . ' ' . (string) ($row['name'] ?? ''),
                'ident'       => (string) ($row['ident'] ?? ''),
                'archived'    => $this->Translate(($row['archived'] ?? false) ? 'Yes' : 'No'),
                'last_update' => $this->FormatLocalStaleVariableTimestamp((int) ($row['lastUpdated'] ?? 0)),
                'source'      => $this->Translate($source),
                'last_seen'   => $this->FormatLocalStaleVariableTimestamp((int) ($row['lastSeen'] ?? 0)),
                'last_expose' => $this->FormatLocalStaleVariableTimestamp((int) ($row['lastExposeSeen'] ?? 0)),
                'age'         => empty($row['lastEvidence']) ? '-' : (string) intdiv(max(0, time() - $row['lastEvidence']), 86400),
                'reason'      => $this->Translate($reason) . ($replacement ? ' → #' . $replacement['successor'] : ''),
                'protection'  => StaleVariableCleanupHelper::FormatProtection(
                    $row,
                    isset($row['listStatus']) ? $this->Translate('Dynamic list') : '',
                    $this->Translate('Missing MQTT state'),
                    $this->Translate(!empty($row['canReplace']) ? 'Successor required' : 'Review required')
                ),
                'action'      => $withAction ? ($protected ? $this->Translate('Protected') : $this->Translate('Delete')) : '',
            ];
        }

        return $values;
    }

    /**
     * Erstellt Hinweiszeilen für das lokale Prüfergebnis.
     */
    private function BuildLocalStaleVariableErrorFormValues(array $scan): array
    {
        return array_map(
            static fn (array $error): array => ['message' => (string) ($error['error'] ?? '')],
            $scan['errors'] ?? []
        );
    }

    /**
     * Erstellt den Statustext der lokalen Variablenprüfung.
     */
    private function BuildLocalStaleVariableStatusCaption(array $scan): string
    {
        if (($scan['instanceCount'] ?? 0) === 0
            && ($scan['clearCandidates'] ?? []) === []
            && ($scan['reviewCandidates'] ?? []) === []
            && ($scan['errors'] ?? []) === []
        ) {
            return $this->Translate('No scan has been run yet.');
        }

        return sprintf(
            $this->Translate('Clear candidates: %d, review candidates: %d of %d, scan hints: %d'),
            \count($scan['clearCandidates'] ?? []),
            \count($scan['reviewCandidates'] ?? []),
            $scan['reviewTotal'],
            \count($scan['errors'] ?? [])
        );
    }

    /**
     * Aktualisiert die lokalen Formularfelder der Variablenwartung.
     */
    private function UpdateLocalStaleVariableFormLists(array $scan): void
    {
        $scan = StaleVariableCleanupHelper::ForDisplay($scan, $this->ReadRawBuffer('ShowReportedReviews') === '1');
        $this->UpdateFormField('LocalStaleVariableStatus', 'caption', $this->BuildLocalStaleVariableStatusCaption($scan));
        $this->UpdateFormField('LocalStaleVariableClearCandidates', 'values', json_encode($this->BuildLocalStaleVariableCandidateFormValues($scan['clearCandidates'] ?? [], true)));
        $this->UpdateFormField('LocalStaleVariableClearCandidates', 'rowCount', min(10, max(3, \count($scan['clearCandidates'] ?? []) + 1)));
        $this->UpdateFormField('LocalStaleVariableReviewCandidates', 'values', json_encode($this->BuildLocalStaleVariableCandidateFormValues($scan['reviewCandidates'] ?? [], false)));
        $this->UpdateFormField('LocalStaleVariableReviewCandidates', 'rowCount', min(10, max(3, \count($scan['reviewCandidates'] ?? []) + 1)));
        $this->UpdateFormField('LocalStaleVariableErrors', 'values', json_encode($this->BuildLocalStaleVariableErrorFormValues($scan)));
        $this->UpdateFormField('LocalStaleVariableErrors', 'rowCount', min(6, max(2, \count($scan['errors'] ?? []) + 1)));
    }

    /**
     * Aktualisiert lokale Wartungsfelder, ohne die Aktion bei Fehlern des Formular-Renderers abzubrechen.
     */
    private function UpdateLocalStaleVariableFormListsSafely(array $scan): void
    {
        try {
            $this->UpdateLocalStaleVariableFormLists($scan);
        } catch (\Throwable $exception) {
            $this->SendDebug(__FUNCTION__, $exception->getMessage(), 0);
        }
    }

    /**
     * Entfernt eine erfolgreich gelöschte Variable aus dem zwischengespeicherten Prüfergebnis.
     */
    private function RemoveLocalStaleVariableFromScan(array $scan, int $variableID): array
    {
        foreach (['clearCandidates', 'reviewCandidates'] as $key) {
            $scan[$key] = array_values(array_filter(
                \is_array($scan[$key] ?? null) ? $scan[$key] : [],
                static fn (mixed $row): bool => !\is_array($row) || (int) ($row['variableID'] ?? 0) !== $variableID
            ));
        }

        return $scan;
    }

    /**
     * Finds a clear local candidate.
     */
    private function FindLocalStaleVariableCandidate(int $variableID): ?array
    {
        foreach ($this->ReadLocalStaleVariableScan()['clearCandidates'] as $row) {
            if ((int) ($row['variableID'] ?? 0) === $variableID
                && (int) ($row['instanceID'] ?? 0) === $this->InstanceID
            ) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Zeigt eine lokale Ergebnismeldung der Variablenwartung an.
     */
    private function ShowLocalStaleVariableMessage(string $title, string $message): void
    {
        $this->UpdateFormField('LocalStaleVariableMessageTitle', 'caption', $this->Translate($title));
        $this->UpdateFormField('LocalStaleVariableMessageText', 'caption', $this->Translate($message));
        $this->UpdateFormField('LocalStaleVariableMessage', 'visible', true);
    }

    /**
     * Erstellt die lokale Sicherheitsabfrage zum Löschen einer Variable.
     */
    private function BuildLocalStaleVariableDeleteWarning(): array
    {
        return [
            'name'    => 'LocalStaleVariableDeleteWarning',
            'type'    => 'PopupAlert',
            'visible' => false,
            'popup'   => [
                'closeCaption' => $this->Translate('Cancel'),
                'buttons'      => [[
                    'caption' => $this->Translate('Delete variable'),
                    'onClick' => "IPS_RequestAction(\$id, 'ConfirmDeleteLocalStaleVariable', true);",
                ]],
                'items' => [
                    ['type' => 'Label', 'bold' => true, 'caption' => $this->Translate('Delete variable?')],
                    [
                        'name'    => 'LocalStaleVariableDeleteWarningText',
                        'type'    => 'Label',
                        'caption' => $this->Translate('The selected variable will be deleted.'),
                    ],
                ],
            ],
        ];
    }

    /**
     * Erstellt das lokale Meldungsfenster für Wartungsergebnisse.
     */
    private function BuildLocalStaleVariableMessage(): array
    {
        return [
            'name'    => 'LocalStaleVariableMessage',
            'type'    => 'PopupAlert',
            'visible' => false,
            'popup'   => [
                'closeCaption' => $this->Translate('Close'),
                'items'        => [
                    ['name' => 'LocalStaleVariableMessageTitle', 'type' => 'Label', 'bold' => true, 'caption' => ''],
                    ['name' => 'LocalStaleVariableMessageText', 'type' => 'Label', 'caption' => ''],
                ],
            ],
        ];
    }

    /**
     * Fügt den lokalen Wartungsbereich in den vorhandenen Expertenbereich ein.
     *
     * Device instances place it directly after the advanced removal controls.
     * Andere Instanzen hängen ihn an den Expertenbereich an.
     */
    private function AppendLocalVariableMaintenancePanel(array &$items, array $panel): bool
    {
        foreach ($items as &$item) {
            if (!\is_array($item)) {
                continue;
            }

            if (($item['type'] ?? '') === 'ExpansionPanel'
                && ($item['caption'] ?? '') === 'Expert tools'
                && isset($item['items'])
                && \is_array($item['items'])
            ) {
                $insertAt = \count($item['items']);
                foreach ($item['items'] as $index => $expertItem) {
                    if (($expertItem['name'] ?? '') === 'AdvancedDeviceRemovalSettings') {
                        $insertAt = $index + 1;
                        break;
                    }
                }

                array_splice($item['items'], $insertAt, 0, [$panel]);
                return true;
            }

            foreach (['items', 'actions', 'popup'] as $childKey) {
                if (isset($item[$childKey]) && \is_array($item[$childKey])
                    && $this->AppendLocalVariableMaintenancePanel($item[$childKey], $panel)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Formatiert den Aktualisierungszeitpunkt einer Variable.
     */
    private function FormatLocalStaleVariableTimestamp(int $timestamp): string
    {
        return $timestamp > 0 ? date('d.m.Y H:i:s', $timestamp) : '-';
    }
}

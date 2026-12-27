<?php

declare(strict_types=1);

namespace Zigbee2MQTT\Maintenance;

require_once dirname(__DIR__) . '/DeviceCompatibility.php';

use Zigbee2MQTT\DeviceCompatibility;

/**
 * Ermittelt Zigbee2MQTT-Variablen, die nicht mehr durch Exposes oder Payload-Daten belegt sind.
 */
final class StaleVariableCleanupHelper
{
    public const DEFAULT_OPTIONS = [
        'includeGroups'              => true,
        'showPayloadOnlyReview'      => true,
        'protectArchivedVariables'   => true,
        'protectReferencedVariables' => true,
    ];

    private const DEVICE_MODULE_ID = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const GROUP_MODULE_ID = '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}';
    private const ARCHIVE_MODULE_ID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const NO_PAYLOAD = 'No MQTT state available. Scan again after the next status report.';
    private const REPORTED = 'Reported in MQTT state';
    private const SKIP_COMPOSITES = ['device', 'endpoints', 'options'];
    private const LIST_FIELD = '/^(.+?)__(0|[1-9][0-9]*)(?:__(.+))?$/D';
    private const LIST_REASONS = [
        'absent'        => 'List position no longer present',
        'not_reported'  => 'Position missing from last list report',
        'field_missing' => 'Field missing at this list position',
        'incomplete'    => 'Incomplete list report',
        'conflicting'   => 'Conflicting list data',
        'invalid'       => 'Invalid list report',
        'unknown'       => 'List position unconfirmed',
    ];
    private const ALWAYS_KEEP_IDENTS = [
        'device_status',
        'last_seen',
        'Z2M_ActionTransaction',
        'Z2M_ActionTransTime',
        'Z2M_XAxis',
        'Z2M_YAxis',
        'Z2M_ZAxis',
    ];

    /**
     * Prüft alle Zigbee2MQTT-Geräte- und optional auch Gruppeninstanzen.
     *
     * @param array $options Prüfoptionen, die mit `DEFAULT_OPTIONS` zusammengeführt werden.
     *
     * @return array Prüfergebnis mit Löschkandidaten, Review-Kandidaten, Fehlern und Zählern.
     */
    public static function Scan(array $options = []): array
    {
        $hasInstanceFilter = array_key_exists('instanceIDs', $options);
        $options = array_replace(self::DEFAULT_OPTIONS, $options);
        $referenceIndex = null;
        $instanceFilter = array_values(array_unique(array_filter(array_map(
            'intval',
            \is_array($options['instanceIDs'] ?? null) ? $options['instanceIDs'] : []
        ))));

        if (!\function_exists('IPS_GetInstanceListByModuleID') || !\function_exists('Z2M_UIExportDebugData')) {
            return [
                'instanceCount'    => 0,
                'keptCount'        => 0,
                'clearCandidates'  => [],
                'reviewCandidates' => [],
                'errors'           => [[
                    'instanceID' => 0,
                    'path'       => '-',
                    'error'      => 'Dieses Script muss in IP-Symcon mit installiertem Zigbee2MQTT-Modul ausgefuehrt werden.',
                ]],
            ];
        }

        $moduleIDs = [
            'Device' => self::DEVICE_MODULE_ID,
            'Group'  => self::GROUP_MODULE_ID,
        ];
        if (!(bool) $options['includeGroups']) {
            unset($moduleIDs['Group']);
        }

        $clearCandidates = [];
        $reviewCandidates = [];
        $keptCount = 0;
        $instanceCount = 0;
        $errors = [];
        $variableObjectType = \defined('OBJECTTYPE_VARIABLE') ? OBJECTTYPE_VARIABLE : 2;
        $archiveIDs = IPS_GetInstanceListByModuleID(self::ARCHIVE_MODULE_ID);

        foreach ($moduleIDs as $moduleType => $moduleID) {
            foreach (IPS_GetInstanceListByModuleID($moduleID) as $instanceID) {
                if ($hasInstanceFilter && !\in_array((int) $instanceID, $instanceFilter, true)) {
                    continue;
                }

                ++$instanceCount;
                $debugData = self::DecodeExportData((int) $instanceID, $options['otaIndex'] ?? null);
                if (isset($debugData['error'])) {
                    $errors[] = [
                        'instanceID' => (int) $instanceID,
                        'path'       => self::GetObjectPath((int) $instanceID),
                        'error'      => (string) $debugData['error'],
                    ];
                    continue;
                }

                [$expected, , $payloadKeys] = self::BuildExpected($debugData);
                $history = $debugData['VariableHistory'] ?? [];
                $lists = self::MaintenanceLists($debugData);
                $hasExposeData = \is_array($debugData['Exposes'] ?? null) && $debugData['Exposes'] !== [];
                $hasPayloadData = self::HasPayload($debugData['LastPayload'] ?? null);

                if (!$hasExposeData && !$hasPayloadData) {
                    $errors[] = [
                        'instanceID' => (int) $instanceID,
                        'path'       => self::GetObjectPath((int) $instanceID),
                        'error'      => 'Keine Expose- oder Payload-Daten vorhanden, Instanz wurde uebersprungen.',
                    ];
                    continue;
                }

                foreach (IPS_GetChildrenIDs((int) $instanceID) as $childID) {
                    $object = IPS_GetObject((int) $childID);
                    if (($object['ObjectType'] ?? -1) !== $variableObjectType) {
                        continue;
                    }

                    $ident = (string) ($object['ObjectIdent'] ?? '');
                    if ($ident === '' || self::IsAlwaysKeepIdent($ident)
                        || \in_array($ident, $debugData['ProtectedGroupLight'] ?? [], true)
                        || DeviceCompatibility::ProtectedIdent($debugData['DeviceCompatibility'] ?? [], $ident)) {
                        ++$keptCount;
                        continue;
                    }

                    $sources = array_keys($expected[$ident] ?? []);
                    if (($lists['native_zones']['statusIDs'][$ident] ?? null) === (int) $childID
                        || ($debugData['ListStatusIDs'][$ident] ?? null) === (int) $childID) {
                        $sources[] = 'derived';
                    }
                    $inExpose = \in_array('expose', $sources, true)
                        || \in_array('derived', $sources, true)
                        || \in_array('system', $sources, true);
                    $inPayload = \in_array('payload', $sources, true);
                    $listStatus = self::ListStatus($lists, $ident, $inPayload);
                    if ($listStatus === 'current') {
                        ++$keptCount;
                        continue;
                    }
                    if ($listStatus === null && ($inExpose || ($inPayload && !$options['showPayloadOnlyReview']))) {
                        ++$keptCount;
                        continue;
                    }
                    $referenceIndex ??= self::BuildReferenceIndex();
                    $row = self::BuildCandidateRow(
                        (int) $instanceID,
                        (int) $childID,
                        $moduleType,
                        $ident,
                        $sources,
                        $archiveIDs,
                        $referenceIndex[$childID] ?? [],
                        $listStatus
                    );
                    $reported = $inPayload || array_key_exists($ident, $payloadKeys);
                    $row = self::Classify($row, $history, $hasPayloadData, $reported, $expected, $options['replacement'] ?? []);
                    if ($row['protected']) {
                        $reviewCandidates[] = $row;
                    } else {
                        $clearCandidates[] = $row;
                    }
                }
            }
        }

        return [
            'instanceCount'    => $instanceCount,
            'keptCount'        => $keptCount,
            'clearCandidates'  => $clearCandidates,
            'reviewCandidates' => $reviewCandidates,
            'errors'           => $errors,
        ];
    }

    /** Nur die Anzeige filtern. Für Schutzprüfungen und Bestätigungen bleibt der vollständige Suchlauf erhalten. */
    public static function ForDisplay(array $scan, bool $showReported): array
    {
        $scan['reviewTotal'] = \count($scan['reviewCandidates']);
        if (!$showReported) {
            $scan['reviewCandidates'] = array_values(array_filter(
                $scan['reviewCandidates'],
                static fn ($row): bool => ($row['historyStatus'] ?? null) !== self::REPORTED
            ));
        }
        return $scan;
    }

    /** Gespeicherte Suchläufe überleben den flüchtigen MQTT-Speicher. Je Besitzer nur einmal nachsehen. */
    public static function ProtectCachedCandidates(array $scan, \Closure $readPayload): array
    {
        $available = [];
        foreach ($scan['clearCandidates'] as $key => $row) {
            $owner = (int) ($row['instanceID'] ?? 0);
            $available[$owner] ??= self::HasPayload($readPayload($owner));
            if (!$available[$owner] || empty($row['replacement'])) {
                unset($scan['clearCandidates'][$key]);
                if (!$available[$owner]) {
                    $row = self::ProtectMissingPayload($row);
                } else {
                    $row['reason'] = $row['historyStatus'] = 'History unavailable';
                    $row['protected'] = true;
                    $row['protection'] = self::FormatProtection($row);
                }
                $scan['reviewCandidates'][] = $row;
            }
        }
        $scan['clearCandidates'] = array_values($scan['clearCandidates']);
        return $scan;
    }

    /** Lokale Daten für alte Suchläufe und ausstehende Löschbestätigungen. Bei Lesefehlern bleibt der Schutz aktiv. */
    public static function ReadProtectedLists(int $instanceID): ?array
    {
        try {
            $data = Z2M_GetVariableMaintenanceInputs($instanceID);
            return isset($data['Exposes']) ? self::MaintenanceLists($data) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Auch alte Suchläufe dürfen keine Listenfelder zum Löschen anbieten.
     * Die Bridge ermittelt die geschützten Pfade nur für betroffene Besitzer.
     *
     * @param array|\Closure(int):?array $lists Lokale Pfade oder Abfrage je Instanz. Bei Lesefehlern schützt null alle passenden Felder.
     */
    public static function ProtectLegacyListCandidates(array $scan, array|\Closure $lists): array
    {
        if ($lists === []) {
            return $scan;
        }
        $byOwner = [];
        foreach (['reviewCandidates', 'clearCandidates'] as $group) {
            foreach ($scan[$group] as $key => $row) {
                if (isset($row['listStatus']) || !preg_match(self::LIST_FIELD, (string) ($row['ident'] ?? ''), $match)) {
                    continue;
                }
                $owner = (int) ($row['instanceID'] ?? 0);
                if (!array_key_exists($owner, $byOwner)) {
                    $byOwner[$owner] = $lists instanceof \Closure ? $lists($owner) : $lists;
                }
                if ($byOwner[$owner] !== null && !self::MatchesList($byOwner[$owner], $match)) {
                    continue;
                }
                unset($scan[$group][$key]);
                $row['listStatus'] = 'unknown';
                $row['reason'] = self::LIST_REASONS['unknown'];
                $row['protected'] = true;
                $row['protection'] = self::FormatProtection($row);
                $scan['reviewCandidates'][] = $row;
            }
            $scan[$group] = array_values($scan[$group]);
        }
        return $scan;
    }

    /**
     * Prüft eine einzelne Zigbee2MQTT-Geräte- oder Gruppeninstanz.
     *
     * @param int   $instanceID Zu prüfende Instanz-ID.
     * @param array $options    Prüfoptionen, die mit `DEFAULT_OPTIONS` zusammengeführt werden.
     */
    public static function ScanInstance(int $instanceID, array $options = []): array
    {
        // Vor einer lokalen Löschbestätigung immer die aktuellen Instanzdaten prüfen.
        unset($options['otaIndex']);
        $options['includeGroups'] = true;
        $options['instanceIDs'] = [$instanceID];

        return self::Scan($options);
    }

    /**
     * Löscht ausgewählte Variablen, wenn sie im übergebenen Prüfergebnis als Kandidaten enthalten sind.
     *
     * @param array $scanResult  Ergebnis von `Scan()`.
     * @param array $variableIDs IDs der zu löschenden Variablenobjekte.
     * @param array $options     Schutzoptionen, die mit `DEFAULT_OPTIONS` zusammengeführt werden.
     *
     * @return array Ergebnis mit gelöschten und übersprungenen Einträgen.
     */
    public static function DeleteSelected(array $scanResult, array $variableIDs, array $options = []): array
    {
        $options = array_replace(self::DEFAULT_OPTIONS, $options);
        $ownerInstanceID = (int) ($options['ownerInstanceID'] ?? 0);
        $candidateByID = [];
        $clear = array_column($scanResult['clearCandidates'] ?? [], null, 'variableID');
        foreach (array_merge($scanResult['clearCandidates'] ?? [], $scanResult['reviewCandidates'] ?? []) as $row) {
            if (isset($row['variableID'])) {
                $candidateByID[(int) $row['variableID']] = $row;
            }
        }

        $deleted = [];
        $skipped = [];
        foreach (array_values(array_unique(array_filter(array_map('intval', $variableIDs)))) as $variableID) {
            if (!isset($candidateByID[$variableID])) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'ID ist kein Kandidat aus diesem Lauf.'];
                continue;
            }

            $row = $candidateByID[$variableID];
            if ($ownerInstanceID > 0 && (int) ($row['instanceID'] ?? 0) !== $ownerInstanceID) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'Variable gehoert nicht zu dieser Instanz.'];
                continue;
            }
            try {
                $variable = IPS_GetObject($variableID);
            } catch (\Throwable) {
                $variable = [];
            }
            $parentID = (int) ($variable['ParentID'] ?? 0);
            if ($parentID <= 0 || ($ownerInstanceID > 0 && $parentID !== $ownerInstanceID)) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'Variable ist kein direktes Kind dieser Instanz.'];
                continue;
            }

            // Zwischen Suchlauf und Bestätigung können Meldungen eingetroffen oder der Speicher geleert worden sein.
            $module = IPS_InstanceExists($parentID) ? IPS_GetInstance($parentID)['ModuleInfo']['ModuleID'] : null;
            if (!\in_array($module, [self::DEVICE_MODULE_ID, self::GROUP_MODULE_ID], true)) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'Unknown variable owner.'];
                continue;
            }
            try {
                $current = Z2M_GetVariableMaintenanceInputs($parentID);
            } catch (\Throwable) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'Device or group definition unavailable.'];
                continue;
            }
            $key = (string) ($variable['ObjectIdent'] ?? '');
            if (DeviceCompatibility::ProtectedIdent($current['DeviceCompatibility'] ?? [], $key)) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'Protected compatibility variable.'];
                continue;
            }
            if (\in_array($key, $current['ProtectedGroupLight'] ?? [], true)) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'Protected group light variable.'];
                continue;
            }

            if (isset($row['listStatus']) || self::IsProtectedListField($parentID, $key)) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'Dynamic list fields cannot be deleted here.'];
                continue;
            }
            if (!empty($row['missingPayload']) || !self::HasPayload($current['LastPayload'] ?? null)) {
                $skipped[] = ['variableID' => $variableID, 'reason' => self::NO_PAYLOAD];
                continue;
            }
            if (array_key_exists($key, self::FlattenPayload($current['LastPayload']))) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'The variable is present in the current MQTT state.'];
                continue;
            }

            // Nie aus einer Review-Zeile oder einer alten Bestätigung direkt löschen.
            if (!isset($clear[$variableID]) || self::IsProtected($row) || empty($row['replacement'])
                || ($row['instanceID'] ?? 0) !== $parentID || ($row['ident'] ?? '') !== $key) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'Review required'];
                continue;
            }
            try {
                $scan = self::ScanInstance($parentID, ['replacement' => $row['replacement']]);
                $fresh = array_column($scan['clearCandidates'], null, 'variableID')[$variableID] ?? null;
                if ($scan['errors'] || !$fresh || self::IsProtected($fresh)
                    || $fresh['replacement'] !== $row['replacement']
                    || $fresh['lastUpdated'] !== $row['lastUpdated']
                    || $fresh['lastEvidence'] !== $row['lastEvidence']
                    || IPS_GetChildrenIDs($variableID) !== []
                    || (IPS_GetVariable($variableID)['VariableCustomAction'] ?? 0) !== 0) {
                    $skipped[] = ['variableID' => $variableID, 'reason' => 'Protection changed. Scan again.'];
                    continue;
                }
            } catch (\Throwable) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'Protection changed. Scan again.'];
                continue;
            }

            if (!\function_exists('IPS_DeleteVariable')) {
                $skipped[] = ['variableID' => $variableID, 'reason' => 'IPS_DeleteVariable ist nicht verfuegbar.'];
                continue;
            }

            try {
                IPS_DeleteVariable($variableID);
                $deleted[] = $row;
            } catch (\Throwable $exception) {
                $skipped[] = ['variableID' => $variableID, 'reason' => $exception->getMessage()];
            }
        }

        return [
            'deleted' => $deleted,
            'skipped' => $skipped,
        ];
    }

    /**
     * Löscht ausgewählte Kandidaten nur als direkte Kinder ihrer Besitzerinstanz.
     *
     * @param int   $ownerInstanceID Besitzerinstanz vom Typ Gerät oder Gruppe.
     * @param array $scanResult      Ergebnis von `ScanInstance()`.
     * @param array $variableIDs     IDs der zu löschenden Variablenobjekte.
     * @param array $options         Schutzoptionen, die mit `DEFAULT_OPTIONS` zusammengeführt werden.
     */
    public static function DeleteSelectedForInstance(
        int $ownerInstanceID,
        array $scanResult,
        array $variableIDs,
        array $options = []
    ): array {
        $options['ownerInstanceID'] = $ownerInstanceID;

        return self::DeleteSelected($scanResult, $variableIDs, $options);
    }

    /**
     * Formatiert die Schutzdetails eines Kandidaten für Formular- oder Textausgaben.
     */
    public static function FormatProtection(array $row, string $listLabel = 'Dynamic list', string $payloadLabel = 'Missing MQTT state', string $reviewLabel = 'Review required'): string
    {
        $protection = [];
        if (!empty($row['missingPayload'])) {
            $protection[] = $payloadLabel;
        }
        if (isset($row['historyStatus']) && !isset($row['listStatus']) && empty($row['missingPayload']) && empty($row['references']) && empty($row['archived'])) {
            $protection[] = $reviewLabel;
        }
        if (isset($row['listStatus'])) {
            $protection[] = $listLabel;
        }
        if ($row['archived'] ?? false) {
            $protection[] = 'archiviert';
        }
        if (!empty($row['references'])) {
            $protection[] = 'Referenzen: ' . implode(', ', $row['references']);
        }

        return $protection === [] ? 'nicht geschuetzt' : implode('; ', $protection);
    }

    /**
     * Prüft den Schutz durch fehlende Meldungen, Listenzugehörigkeit, Archivierung oder Referenzen.
     */
    public static function IsProtected(array $row): bool
    {
        return isset($row['historyStatus']) || !empty($row['missingPayload']) || isset($row['listStatus']) || (bool) ($row['archived'] ?? false) || !empty($row['references']);
    }

    /** Herkunft ohne Übernahme von Messwerten oder Laufzeitdaten. */
    public static function HistorySources(array $exposes, array $payload): array
    {
        [$expected] = self::BuildExpected(['Exposes' => $exposes, 'LastPayload' => $payload]);
        $sources = [];
        foreach ($expected as $ident => $flags) {
            $sources[$ident] = array_key_first($flags);
        }
        return $sources;
    }

    /** Alter allein ist kein Nachweis für eine Ablösung. Ein Nachfolger gilt nur für einen einzelnen Suchlauf. */
    private static function Classify(array $row, array $history, bool $hasPayload, bool $reported, array $expected, array $replacement): array
    {
        $now = time();
        $field = $history['fields'][$row['ident']] ?? [];
        $row['identity'] = $history['identity'] ?? '';
        $row['source'] = $field['source'] ?? ($reported ? 'payload' : 'existing');
        foreach (['firstSeen', 'lastSeen', 'lastExposeSeen'] as $name) {
            $row[$name] = (int) ($field[$name] ?? 0);
        }
        $row['lastEvidence'] = max($row['lastSeen'], $row['lastExposeSeen']);
        $customAction = (int) (IPS_GetVariable($row['variableID'])['VariableCustomAction'] ?? 0);
        if ($customAction > 0) {
            $row['references'][] = $customAction;
        }
        $row['references'] = array_values(array_unique(array_merge($row['references'], IPS_GetChildrenIDs($row['variableID']))));
        $age = $now - $row['lastSeen'];
        $started = (int) ($history['started'] ?? 0);
        $row['historyStatus'] = match (true) {
            isset($row['listStatus'])                                          => self::LIST_REASONS[$row['listStatus']],
            !$hasPayload                                                       => self::NO_PAYLOAD,
            $reported                                                          => self::REPORTED,
            $row['lastSeen'] > 0 && $age <= 30 * 86400                         => 'Received within 30 days',
            $row['lastSeen'] > 0 && $age <= 90 * 86400                         => 'Received 31 to 90 days ago',
            $started <= 0 || $row['identity'] === ''                           => 'History unavailable',
            $now - $started < 30 * 86400                                       => 'Initial 30-day observation period',
            $row['lastUpdated'] > 0 && $now - $row['lastUpdated'] < 30 * 86400 => 'Recently written in Symcon',
            $row['lastSeen'] > 0                                               => 'Last received over 90 days ago',
            default                                                            => 'No confirmed MQTT report'
        };
        $row['reason'] = $row['historyStatus'];
        if (!$hasPayload && !isset($row['listStatus'])) {
            return self::ProtectMissingPayload($row);
        }
        $row['canReplace'] = !$row['archived'] && !$row['references'] && !isset($row['listStatus'])
            && !$reported && $row['identity'] !== '' && $started > 0
            && $now - max($started, $row['lastUpdated']) >= 30 * 86400
            && (!$row['lastSeen'] || $age > 90 * 86400);
        if ($row['canReplace'] && self::MatchesReplacement($row, $replacement, $expected)) {
            unset($row['historyStatus']);
            $row['replacement'] = $replacement;
            $row['reason'] = 'Replacement confirmed';
        }
        $row['protected'] = self::IsProtected($row);
        $row['protection'] = self::FormatProtection($row);
        return $row;
    }

    private static function MatchesReplacement(array $row, array $replacement, array $expected): bool
    {
        $id = (int) ($replacement['successor'] ?? 0);
        if (($replacement['variableID'] ?? 0) !== $row['variableID']
            || ($replacement['ident'] ?? '') !== $row['ident']
            || ($replacement['identity'] ?? '') !== $row['identity']
            || $id === $row['variableID'] || !IPS_VariableExists($id)) {
            return false;
        }
        $successor = IPS_GetObject($id);
        $key = $successor['ObjectIdent'] ?? '';
        return $successor['ParentID'] === $row['instanceID'] && $key !== ''
            && $key === ($replacement['successorIdent'] ?? '')
            && isset($expected[$key]['expose']);
    }

    private static function HasPayload(mixed $payload): bool
    {
        return \is_array($payload) && $payload !== [];
    }

    private static function ProtectMissingPayload(array $row): array
    {
        $row['missingPayload'] = true;
        $row['canReplace'] = false;
        $row['reason'] = self::NO_PAYLOAD;
        $row['protected'] = true;
        $row['protection'] = self::FormatProtection($row);
        return $row;
    }

    /** Alte Debugexporte liefern Modell und Exposes, aber keine belastbare Listenmeldung. */
    private static function MaintenanceLists(array $data): array
    {
        if (isset($data['DynamicLists'])) {
            return $data['DynamicLists'];
        }
        $model = $data['Model'] ?? '';
        require_once dirname(__DIR__, 2) . '/Device/Helper/DynamicListDefinition.php';
        $lists = $model === 'FP400' ? ['native_zones' => []] : [];
        foreach (\Zigbee2MQTT\DynamicListDefinition::Resolve((array) ($data['Exposes'] ?? [])) as $path => $definition) {
            $lists[$path] ??= $definition ? ['structured' => $definition->Structured()] : [];
        }
        return $lists;
    }

    private static function MatchesList(array $lists, array $match): bool
    {
        $list = $lists[$match[1]] ?? null;
        if ($match[1] === 'native_zones' && !isset($list['structured'])) {
            return $list !== null && isset($match[3]) && (int) $match[2] < 8;
        }
        return $list !== null && (!isset($list['structured']) || $list['structured'] === isset($match[3]));
    }

    /** Nur direkt bestätigte native Zonen belegen, dass eine Position am Gerät entfallen ist. */
    private static function ListStatus(array $lists, string $ident, bool $inPayload): ?string
    {
        if ($lists === [] || !preg_match(self::LIST_FIELD, $ident, $match) || !self::MatchesList($lists, $match)) {
            return null;
        }
        [, $path, $position] = $match;
        $list = $lists[$path];
        $index = (int) $position;
        $field = $match[3] ?? null;
        if ($path === 'native_zones' && !isset($list['structured'])) {
            if (!isset($list['count'])) {
                return 'unknown';
            }
            if ($index >= $list['count']) {
                return 'absent';
            }
        } else {
            $status = $list['status'] ?? 'unknown';
            if ($status !== 'reported' && !($status === 'incomplete' && $field !== null)) {
                return \in_array($status, ['incomplete', 'conflicting', 'invalid'], true) ? $status : 'unknown';
            }
            $count = $list['reportedCount'] ?? null;
            if (!\is_int($count) || $count < 0 || !\is_array($list['fields'] ?? null) || \count($list['fields']) !== $count) {
                return 'unknown';
            }
            if ($index >= $count) {
                return 'not_reported';
            }
            if ($field === null) {
                return $inPayload ? 'current' : 'unknown';
            }
        }
        if (!\is_array($list['fields'][$index] ?? null)) {
            return 'unknown';
        }
        return $inPayload && \in_array($field, $list['fields'][$index], true) ? 'current' : 'field_missing';
    }

    /** Alte Löschbestätigungen anhand des aktuellen Objekts prüfen, auch ohne gespeicherten Listenstatus. */
    private static function IsProtectedListField(int $instanceID, string $ident): bool
    {
        if (!preg_match(self::LIST_FIELD, $ident, $match)) {
            return false;
        }
        $lists = self::ReadProtectedLists($instanceID);
        return $lists === null || self::MatchesList($lists, $match);
    }

    /**
     * Liest und dekodiert den Debugexport einer Geräte- oder Gruppeninstanz.
     *
     * @return array Dekodierte Exportdaten oder ein Array mit dem Schlüssel `error`.
     */
    private static function DecodeExportData(int $instanceID, ?array $otaIndex): array
    {
        try {
            if ($otaIndex !== null && \function_exists('Z2M_GetVariableMaintenanceInputs')) {
                $data = Z2M_GetVariableMaintenanceInputs($instanceID);
                if (isset($data['Exposes'], $data['DeviceSupportsOTA'], $data['Topic'], $data['IEEE'])
                    && ($data['BridgeID'] ?? false) === $otaIndex['bridgeID']
                ) {
                    $ota = $data['DeviceSupportsOTA'] ? true : self::ResolveMaintenanceOTA($data, $otaIndex);
                    if ($ota !== null) {
                        $data['SupportsOTA'] = $ota;
                        return $data;
                    }
                }
            }
            if (\function_exists('Z2M_GetVariableMaintenanceData')) {
                $data = Z2M_GetVariableMaintenanceData($instanceID);
                if (\is_array($data) && isset($data['Exposes'])) {
                    return $data;
                }
            }
            // Abwärtskompatibel bei noch nicht aktualisierten Instanzen.
            $raw = Z2M_UIExportDebugData($instanceID);
        } catch (\Throwable $exception) {
            return ['error' => $exception->getMessage()];
        }

        $prefix = 'data:application/json;base64,';
        if (str_starts_with($raw, $prefix)) {
            $raw = substr($raw, \strlen($prefix));
        }

        $json = base64_decode($raw, true);
        if ($json === false) {
            return ['error' => 'Debugdaten konnten nicht decodiert werden.'];
        }

        $data = json_decode($json, true);
        if (!\is_array($data)) {
            return ['error' => 'Debugdaten enthalten kein gueltiges JSON.'];
        }

        return $data;
    }

    /** Bei mehrdeutigen oder widersprüchlichen Treffern bleibt die Einzelprüfung zuständig. */
    private static function ResolveMaintenanceOTA(array $data, array $index): ?bool
    {
        $address = strtolower(trim($data['IEEE']));
        $topic = $index['topic'][$data['Topic']] ?? [];
        $ieee = $index['ieee'][$address] ?? [];
        if (\count($topic) > 1 || \count($ieee) > 1 || ($address !== '' && $topic !== $ieee)) {
            return null;
        }

        $key = $topic[0] ?? $ieee[0] ?? null;
        return $key === null ? false : $index['ota'][$key];
    }

    /**
     * Erstellt eine Wartungszeile mit Objekt-, Schutz- und Herkunftsinformationen.
     */
    private static function BuildCandidateRow(
        int $instanceID,
        int $variableID,
        string $moduleType,
        string $ident,
        array $sources,
        array $archiveIDs,
        array $references,
        ?string $listStatus
    ): array {
        $object = IPS_GetObject($variableID);
        $row = [
            'moduleType'   => $moduleType,
            'instanceID'   => $instanceID,
            'instance'     => self::GetObjectPath($instanceID),
            'category'     => self::GetVariableCategoryPath($variableID),
            'variableID'   => $variableID,
            'ident'        => $ident,
            'name'         => (string) ($object['ObjectName'] ?? ''),
            'sources'      => $sources === [] ? '-' : implode(', ', $sources),
            'archived'     => self::IsArchived($variableID, $archiveIDs),
            'lastUpdated'  => self::GetVariableUpdatedTimestamp($variableID),
            'references'   => array_values(array_unique(array_merge($references, IPS_GetVariableEventList($variableID)))),
            'reason'       => '',
        ];
        if ($listStatus !== null) {
            $row['listStatus'] = $listStatus;
        }
        return $row;
    }

    /**
     * Ermittelt den letzten Änderungs- oder Aktualisierungszeitpunkt einer Variable.
     */
    private static function GetVariableUpdatedTimestamp(int $variableID): int
    {
        if (!\function_exists('IPS_GetVariable')) {
            return 0;
        }

        try {
            $variable = IPS_GetVariable($variableID);
        } catch (\Throwable) {
            return 0;
        }

        if (!\is_array($variable)) {
            return 0;
        }

        return (int) ($variable['VariableUpdated'] ?? ($variable['VariableChanged'] ?? 0));
    }

    /** @return array{array, array{color_temp:bool,native_color:bool,supports_ota:bool}, array} */
    private static function BuildExpected(array $debugData): array
    {
        $expected = [];
        $capabilities = [
            'color_temp'   => false,
            'native_color' => false,
            'supports_ota' => (bool) ($debugData['SupportsOTA'] ?? false),
        ];

        foreach (($debugData['Exposes'] ?? []) as $expose) {
            if (\is_array($expose)) {
                self::CollectExposeFeature($expose, $expected, $capabilities);
            }
        }

        // Auch herausgefilterte OTA-Einträge belegen, dass die Eigenschaft weiter gemeldet wird.
        $payloadKeys = self::FlattenPayload((array) ($debugData['LastPayload'] ?? []));
        foreach ($payloadKeys as $ident => $_value) {
            if (self::IsOTAIdent((string) $ident)
                && (!($capabilities['supports_ota'] ?? false) || self::IsTransientOTAIdent((string) $ident))
            ) {
                continue;
            }

            self::AddExpected($expected, (string) $ident, 'payload');
        }

        foreach (self::FlattenPayload((array) ($debugData['LatestPayload'] ?? [])) as $ident => $_value) {
            if (self::IsOTAIdent((string) $ident)) {
                self::AddExpected($expected, (string) $ident, 'payload');
            }
        }

        if (($capabilities['color_temp'] ?? false) && !($capabilities['native_color'] ?? false)) {
            self::AddExpected($expected, 'color', 'derived');
        }

        self::AddExpected($expected, 'device_status', 'system');

        return [$expected, $capabilities, $payloadKeys];
    }

    /**
     * Sammelt rekursiv die aus einem Expose-Feature erwarteten Variablen.
     *
     * @param array  $feature      Expose-Feature von Zigbee2MQTT.
     * @param array  $expected     Referenz auf die gesammelten Idents und ihre Quellen.
     * @param array  $capabilities Referenz auf die erkannten Gerätefähigkeiten.
     * @param string $parentIdent  Ident des übergeordneten Composite-Features.
     */
    private static function CollectExposeFeature(array $feature, array &$expected, array &$capabilities, string $parentIdent = ''): void
    {
        if (self::IsColorComposite($feature)) {
            $name = strtolower((string) ($feature['name'] ?? ''));
            $capabilities['native_color'] = true;

            if ($name === 'color_hs') {
                self::AddExpected($expected, 'color_hs', 'expose');
            } elseif ($name === 'color_rgb') {
                self::AddExpected($expected, 'color_rgb', 'expose');
            } else {
                self::AddExpected($expected, 'color', 'expose');
            }

            return;
        }

        if (self::IsCompositeContainer($feature)) {
            $parent = self::NormalizeIdent((string) ($feature['property'] ?? $parentIdent));
            foreach ($feature['features'] as $subFeature) {
                if (!\is_array($subFeature)) {
                    continue;
                }

                $subProperty = self::NormalizeIdent((string) ($subFeature['property'] ?? ''));
                if ($parent !== '' && $subProperty !== '') {
                    $subFeature['property'] = $parent . '__' . $subProperty;
                }

                self::CollectExposeFeature($subFeature, $expected, $capabilities, $parent);
            }

            return;
        }

        $property = self::NormalizeIdent((string) ($feature['property'] ?? ''));
        if ($property !== '') {
            self::AddExpected($expected, $property, 'expose');

            if ($property === 'occupancy') {
                self::AddExpected($expected, 'no_occupancy_since', 'derived');
            }

            if (isset(DeviceCompatibility::VALIDITY_LABELS[$property]) && ($feature['type'] ?? '') === 'numeric') {
                self::AddExpected($expected, $property . '_valid', 'derived');
            }

            if ($property === 'color') {
                $capabilities['native_color'] = true;
            }

            if ($property === 'color_temp') {
                $capabilities['color_temp'] = true;
                self::AddExpected($expected, 'color_temp_kelvin', 'derived');
            }

            if (isset($feature['presets']) && \is_array($feature['presets']) && $feature['presets'] !== []) {
                self::AddExpected($expected, $property . '_presets', 'derived');
            }
        }

        if (!isset($feature['features']) || !\is_array($feature['features'])) {
            return;
        }

        foreach ($feature['features'] as $subFeature) {
            if (\is_array($subFeature)) {
                self::CollectExposeFeature($subFeature, $expected, $capabilities, $parentIdent);
            }
        }
    }

    /**
     * Reduziert eine verschachtelte Payload auf die vom Modul verwendeten Variablen-Idents.
     *
     * @param string $prefix Ident-Präfix der aktuellen Verschachtelungsebene.
     */
    private static function FlattenPayload(array $payload, string $prefix = ''): array
    {
        $result = [];

        foreach ($payload as $key => $value) {
            $key = (string) $key;
            if ($prefix === '' && \in_array($key, self::SKIP_COMPOSITES, true) && \is_array($value)) {
                continue;
            }

            if ($prefix === '' && $key === 'exposes') {
                continue;
            }

            if ($prefix === '' && $key === 'color' && \is_array($value)) {
                $result['color'] = $value;
                continue;
            }

            $newKey = $prefix !== '' ? $prefix . '__' . $key : $key;
            if (\is_array($value)) {
                $result += self::FlattenPayload($value, $newKey);
                continue;
            }

            $result[$newKey] = $value;
        }

        return $result;
    }

    /**
     * Fügt einen normalisierten Ident mit seiner Herkunft zur Erwartungsliste hinzu.
     */
    private static function AddExpected(array &$expected, string $ident, string $source): void
    {
        $ident = self::NormalizeIdent($ident);
        if ($ident === '') {
            return;
        }

        $expected[$ident] ??= [];
        $expected[$ident][$source] = true;
    }

    /**
     * Prüft, ob ein Ident unabhängig von Exposes und Payload immer erhalten bleiben muss.
     */
    private static function IsAlwaysKeepIdent(string $ident): bool
    {
        return \in_array($ident, self::ALWAYS_KEEP_IDENTS, true);
    }

    /**
     * Prüft, ob ein Ident zum OTA-Variablenbaum gehört.
     */
    private static function IsOTAIdent(string $ident): bool
    {
        return $ident === 'update' || str_starts_with($ident, 'update__');
    }

    /**
     * Prüft, ob eine OTA-Variable nur während eines laufenden Updates benötigt wird.
     */
    private static function IsTransientOTAIdent(string $ident): bool
    {
        return \in_array($ident, ['update__progress', 'update__remaining'], true);
    }

    /**
     * Erkennt ein von Zigbee2MQTT geliefertes Farb-Composite.
     */
    private static function IsColorComposite(array $feature): bool
    {
        $name = strtolower((string) ($feature['name'] ?? ''));
        return (($feature['type'] ?? '') === 'composite'
                && \in_array($name, ['color_xy', 'color_hs', 'color_rgb'], true)
                && isset($feature['features'])
                && \is_array($feature['features']))
            || isset($feature['color_mode']);
    }

    /**
     * Erkennt einen gewöhnlichen Composite-Container, der rekursiv aufgelöst werden soll.
     */
    private static function IsCompositeContainer(array $feature): bool
    {
        return ($feature['type'] ?? '') === 'composite'
            && isset($feature['features'])
            && \is_array($feature['features'])
            && !self::IsColorComposite($feature);
    }

    /**
     * Normalisiert einen Zigbee2MQTT-Propertynamen für die Verwendung als Symcon-Ident.
     */
    private static function NormalizeIdent(string $ident): string
    {
        return str_replace('&', '_and_', $ident);
    }

    /**
     * Liefert den vollständigen Symcon-Pfad oder ersatzweise den Objektnamen.
     */
    private static function GetObjectPath(int $objectID): string
    {
        if (\function_exists('IPS_GetLocation')) {
            return IPS_GetLocation($objectID);
        }

        return IPS_GetName($objectID);
    }

    /**
     * Liefert den relativen Kategoriepfad einer Variable innerhalb ihrer Modulinstanz.
     */
    private static function GetVariableCategoryPath(int $variableID): string
    {
        $instanceObjectType = \defined('OBJECTTYPE_INSTANCE') ? OBJECTTYPE_INSTANCE : 1;
        $variable = IPS_GetObject($variableID);
        $parentID = (int) ($variable['ParentID'] ?? 0);
        if ($parentID <= 0) {
            return '-';
        }

        $parent = IPS_GetObject($parentID);
        if (($parent['ObjectType'] ?? -1) !== $instanceObjectType) {
            return self::GetObjectPath($parentID);
        }

        $categoryID = (int) ($parent['ParentID'] ?? 0);
        if ($categoryID <= 0) {
            return '-';
        }

        return self::GetObjectPath($categoryID);
    }

    /** Eine einzige aktive Archivierung genügt für den Schutz. */
    private static function IsArchived(int $variableID, array $archiveIDs): bool
    {
        foreach ($archiveIDs as $archiveID) {
            if (!\function_exists('AC_GetLoggingStatus') || @AC_GetLoggingStatus($archiveID, $variableID)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Erfasst die Referenzen aller Instanzen und Links einmal pro Prüflauf mit Kandidaten.
     *
     * @return array<int, list<int>> Referenzierende Instanz-IDs je Objekt.
     */
    private static function BuildReferenceIndex(): array
    {
        if (!\function_exists('IPS_GetInstanceList') || !\function_exists('IPS_GetReferenceList')) {
            return [];
        }

        $index = [];
        foreach (IPS_GetInstanceList() as $instanceID) {
            $references = @IPS_GetReferenceList((int) $instanceID);
            if (!\is_array($references)) {
                continue;
            }

            foreach ($references as $referencedObjectID) {
                $index[(int) $referencedObjectID][] = (int) $instanceID;
            }
        }

        foreach (IPS_GetLinkList() as $linkID) {
            $target = IPS_GetLink($linkID)['TargetID'] ?? 0;
            if ($target > 0) {
                $index[$target][] = $linkID;
            }
        }
        return $index;
    }
}

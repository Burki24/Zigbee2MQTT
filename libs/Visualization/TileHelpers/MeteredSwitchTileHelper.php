<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/**
 * Trait fuer eine HTML-SDK-Kachel fuer Schaltaktoren mit optionalen Messwerten.
 */
trait MeteredSwitchTileHelper
{
    /**
     * Prueft, ob die Schalter-Kachel aktiv verwendet werden soll.
     */
    protected function ShouldUseMeteredSwitchTile(): bool
    {
        return !$this->ReadPropertyBooleanSafe(self::PROPERTY_DISABLE_METERED_SWITCH_TILE, false) && $this->HasMeteredSwitchTileCapabilities();
    }

    /**
     * Prueft, ob diese Instanz als Schaltaktor dargestellt werden kann.
     */
    protected function HasMeteredSwitchTileCapabilities(): bool
    {
        if ($this->GetMeteredSwitchTileSwitchIdents() === []) {
            return false;
        }

        return $this->HasMeteredSwitchTileSwitchGroupCapability();
    }

    /**
     * Verarbeitet Aktionen der Metered-Switch-Kachel.
     */
    protected function HandleMeteredSwitchTileAction(string $ident, mixed $value): bool
    {
        switch ($ident) {
            case 'MeteredSwitchTile.SetGlobal':
                if (\in_array($value, ['ON', 'OFF'], true) && $this->GlobalSwitchWritable() === true) {
                    $this->RequestAction('state', $value);
                }
                return true;

            case 'MeteredSwitchTile.Toggle':
                $switchIdents = $this->GetMeteredSwitchTileSwitchIdents();
                $request = $this->DecodeMeteredSwitchTileRequest($value);
                $stateIdent = $request['ident'] ?? ($switchIdents[0] ?? 'state');
                if (!\in_array($stateIdent, $switchIdents, true)
                    || (($request['ident'] ?? 'state') === 'state' && $this->GlobalSwitchWritable() !== null)) {
                    return true;
                }

                $stateID = $this->GetObjectIDByIdent($stateIdent);
                if ($stateID === false) {
                    return true;
                }

                $this->RequestAction($stateIdent, !((bool) GetValue($stateID)));
                return true;

            case 'MeteredSwitchTile.Refresh':
                $this->UpdateMeteredSwitchTileValue();
                return true;

            case 'MeteredSwitchTile.OpenArchive':
                $request = $this->DecodeMeteredSwitchTileRequest($value);
                $archiveIdent = (string) ($request['ident'] ?? '');
                $range = (string) ($request['range'] ?? 'day');

                if (!\in_array($archiveIdent, $this->GetMeteredSwitchTileArchiveIdents(), true)) {
                    return true;
                }

                $this->UpdateMeteredSwitchTileValue($this->BuildMeteredSwitchTileArchiveData($archiveIdent, $range));
                return true;
        }

        return false;
    }

    /**
     * Sendet den aktuellen Kachelzustand an die HTML-SDK-Visualisierung.
     */
    protected function UpdateMeteredSwitchTileValue(?array $archiveData = null): void
    {
        if (!$this->ShouldUseMeteredSwitchTile()) {
            return;
        }

        $this->UpdateMeteredSwitchTileVisualizationValue($archiveData);
    }

    /**
     * Aktualisiert die Kachel nur, wenn ein relevanter Wert geaendert wurde.
     */
    protected function UpdateMeteredSwitchTileValueIfRelevant(string $ident): void
    {
        if (!\in_array($ident, $this->GetMeteredSwitchTileIdents(), true)) {
            return;
        }

        $this->ScheduleStateTileUpdate($this->UpdateMeteredSwitchTileValue(...));
    }

    /**
     * Baut die Datenstruktur fuer die HTML-Kachel.
     */
    protected function BuildMeteredSwitchTileData(?array $archiveData = null): array
    {
        $switches = [];
        foreach ($this->GetMeteredSwitchTileSwitchIdents() as $ident) {
            $variableID = $this->GetObjectIDByIdent($ident);
            if ($variableID === false) {
                continue;
            }

            $globalWritable = $ident === 'state' ? $this->GlobalSwitchWritable() : null;
            if ($globalWritable !== null) {
                $switches[$ident] = [
                    'available' => true,
                    'label'     => $this->Translate('Global'),
                    'value'     => null,
                    'commands'  => ['ON' => $this->Translate('On'), 'OFF' => $this->Translate('Off')],
                    'writable'  => $globalWritable
                ];
                continue;
            }

            $rawValue = GetValue($variableID);
            $switches[$ident] = [
                'available' => true,
                'label'     => $this->GetMeteredSwitchTileLabel($ident),
                'value'     => (bool) $rawValue,
                'formatted' => $this->FormatMeteredSwitchTileValue($ident, $rawValue)
            ];
        }

        $values = [];
        $archiveID = $this->GetMeteredSwitchTileArchiveID();
        foreach ($this->GetMeteredSwitchTileMeasurementIdents() as $ident) {
            $variableID = $this->GetObjectIDByIdent($ident);
            if ($variableID === false) {
                continue;
            }

            $rawValue = GetValue($variableID);
            $unit = $this->GetMeteredSwitchTileUnit($ident);
            $values[$ident] = [
                'available' => true,
                'label'     => $this->GetMeteredSwitchTileLabel($ident),
                'unit'      => $unit,
                'value'     => $rawValue,
                'formatted' => $this->FormatMeteredSwitchTileValue($ident, $rawValue, $unit),
                'archived'  => $this->IsMeteredSwitchTileValueArchived($variableID, $archiveID)
            ];
        }

        $data = [
            'type'     => 'meteredSwitch',
            'name'     => IPS_GetName($this->InstanceID),
            'switches' => $switches,
            'values'   => $values
        ];

        if ($archiveData !== null) {
            $data['view'] = 'archive';
            $data['archive'] = $archiveData;
        }

        return $data;
    }

    /**
     * Liefert die relevanten Idents fuer die Kachel.
     */
    protected function GetMeteredSwitchTileIdents(): array
    {
        return array_values(array_unique(array_merge(
            $this->GetMeteredSwitchTileSwitchIdents(),
            $this->GetMeteredSwitchTileMeasurementIdents()
        )));
    }

    /** Einzelne Schaltkanäle können auch benannte Endpunkte haben. */
    private function GetMeteredSwitchTileExposedIdents(): array
    {
        $idents = [];
        foreach ($this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES) as $expose) {
            if (($expose['type'] ?? '') !== 'switch') {
                continue;
            }
            foreach ($expose['features'] ?? [] as $feature) {
                $property = $feature['property'] ?? '';
                if (($feature['type'] ?? '') === 'binary' && ($property === 'state' || str_starts_with($property, 'state_'))) {
                    $idents[$property] = true;
                }
            }
        }
        return array_keys($idents);
    }

    /** Neben Einzelkanälen ist der globale Zustand kein Summenwert. null erlaubt normales Umschalten. */
    private function GlobalSwitchWritable(): ?bool
    {
        $idents = $this->GetMeteredSwitchTileExposedIdents();
        if (!$this instanceof \Zigbee2MQTTDevice || \count($idents) < 2 || !\in_array('state', $idents, true)) {
            return null;
        }
        $policy = $this->DevicePolicy();
        $field = $policy['fields']['state'] ?? [];
        if (($field['endpoint'] ?? '') !== '') {
            return null;
        }
        $id = $this->GetObjectIDByIdent('state');
        if (!$id || !IPS_VariableExists($id) || !empty($policy['blocked']) || !empty($policy['retired']['state'])
            || ($field['type'] ?? '') !== 'binary' || !(($field['access'] ?? 0) & 2)
            || \array_slice($field['tokens'] ?? [], 0, 2) !== ['ON', 'OFF']) {
            return false;
        }
        $variable = IPS_GetVariable($id);
        return $variable['VariableType'] === VARIABLETYPE_BOOLEAN
            && $variable['VariableAction'] === $this->InstanceID && !$variable['VariableCustomAction'];
    }

    /**
     * Sendet den aktuellen Kachelzustand ohne erneute Capability-Pruefung.
     */
    private function UpdateMeteredSwitchTileVisualizationValue(?array $archiveData = null): void
    {
        $this->UpdateCustomTileVisualizationValue(json_encode(
            $this->BuildMeteredSwitchTileData($archiveData),
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
        ));
    }

    /**
     * Liefert die Messwerte, fuer die eine Verlaufseite sinnvoll ist.
     */
    private function GetMeteredSwitchTileArchiveIdents(): array
    {
        return $this->GetMeteredSwitchTileMeasurementIdents();
    }

    /**
     * Liefert alle vorhandenen Schaltkanaele der Kachel.
     */
    private function GetMeteredSwitchTileSwitchIdents(): array
    {
        $idents = [];
        $candidates = $this->GetMeteredSwitchTileExposedIdents();
        if (!$candidates) {
            // Ältere Instanzen ohne gespeicherte Schalter-Exposes.
            $candidates = ['state', 'state_left', 'state_right'];
            for ($index = 1; $index <= 16; $index++) {
                foreach (['state_', 'state_l', 'state_left_', 'state_right_', 'state_left_l', 'state_right_l'] as $prefix) {
                    $candidates[] = $prefix . $index;
                }
            }
        }

        $channels = $this->ResolveSwitchChannelIDs($candidates);
        foreach ($candidates as $ident) {
            $variableID = $channels[$ident];
            if ($variableID === false || !IPS_VariableExists($variableID)) {
                continue;
            }
            if (IPS_GetVariable($variableID)['VariableType'] === VARIABLETYPE_BOOLEAN) {
                $idents[] = $ident;
            }
        }

        return $idents;
    }

    /**
     * Löst nur noch offene Kandidaten auf. Die Reihenfolge gibt der Aufrufer vor.
     *
     * @return array<string, int|false>
     */
    private function ResolveSwitchChannelIDs(array $candidates): array
    {
        $known = $this->payloadVariableIDs ?? [];
        $missing = array_diff_key(array_fill_keys($candidates, false), $known);
        if ($missing === []) {
            return $known;
        }

        // Im 9.1-Testkernel kostete ein Objektabruf etwa drei einzelne Ident-Suchen.
        $children = IPS_GetChildrenIDs($this->InstanceID);
        if (\count($children) * 3 <= \count($missing)) {
            foreach ($children as $childID) {
                $ident = @IPS_GetObject($childID)['ObjectIdent'] ?? '';
                if (($missing[$ident] ?? null) === false) {
                    $missing[$ident] = $childID;
                }
            }
        } elseif (\function_exists('IPS_FindObjectIDByIdent')) {
            foreach ($missing as $ident => $_) {
                $id = IPS_FindObjectIDByIdent($ident, $this->InstanceID);
                // IPS_FindObjectIDByIdent meldet einen Fehltreffer mit 1.
                $missing[$ident] = $id === 1 ? false : $id;
            }
        } else {
            foreach ($missing as $ident => $_) {
                $missing[$ident] = $this->GetObjectIDByIdent($ident);
            }
        }

        $known += $missing;
        if ($this->payloadVariableIDs !== null) {
            $this->payloadVariableIDs = $known;
        }
        return $known;
    }

    /**
     * Prueft, ob mindestens ein Schaltkanal aus einer Zigbee2MQTT-switch-Gruppe kommt.
     */
    private function HasMeteredSwitchTileSwitchGroupCapability(): bool
    {
        $foundFeature = false;

        foreach ($this->GetMeteredSwitchTileSwitchIdents() as $ident) {
            $feature = $this->FindMeteredSwitchTileFeature($ident);
            if ($feature === null) {
                continue;
            }

            $foundFeature = true;
            if (($feature['group_type'] ?? '') === 'switch') {
                return true;
            }
        }

        return !$foundFeature;
    }

    /**
     * Liefert alle vorhandenen Messwert-Idents passend zu den Schaltkanaelen.
     */
    private function GetMeteredSwitchTileMeasurementIdents(): array
    {
        $idents = [];
        $suffixes = $this->GetMeteredSwitchTileChannelSuffixes();
        $metricIdents = $this->GetMeteredSwitchTileMetricIdents();

        foreach ($suffixes as $suffix) {
            foreach ($metricIdents as $metricIdent) {
                $ident = $metricIdent . $suffix;
                if ($this->GetObjectIDByIdent($ident) !== false) {
                    $idents[] = $ident;
                }
            }
        }

        foreach ($metricIdents as $ident) {
            if (!\in_array($ident, $idents, true) && $this->GetObjectIDByIdent($ident) !== false) {
                $idents[] = $ident;
            }
        }

        return $idents;
    }

    /**
     * Liefert die bekannten elektrischen Messwerte in der gewuenschten Anzeige-Reihenfolge.
     *
     * @return array<string, array{label: string, unit: string, decimals: int}>
     */
    private function GetMeteredSwitchTileMetricDefinitions(): array
    {
        return [
            'energy'          => ['label' => 'Energie', 'unit' => 'kWh', 'decimals' => 2],
            'produced_energy' => ['label' => 'Erzeugte Energie', 'unit' => 'kWh', 'decimals' => 2],
            'consumption'     => ['label' => 'Verbrauch', 'unit' => 'kWh', 'decimals' => 2],
            'power'           => ['label' => 'Leistung', 'unit' => 'W', 'decimals' => 1],
            'power_apparent'  => ['label' => 'Scheinleistung', 'unit' => 'VA', 'decimals' => 1],
            'power_reactive'  => ['label' => 'Blindleistung', 'unit' => 'var', 'decimals' => 1],
            'power_factor'    => ['label' => 'Leistungsfaktor', 'unit' => '', 'decimals' => 2],
            'voltage'         => ['label' => 'Spannung', 'unit' => 'V', 'decimals' => 1],
            'current'         => ['label' => 'Strom', 'unit' => 'A', 'decimals' => 2],
            'ac_frequency'    => ['label' => 'Frequenz', 'unit' => 'Hz', 'decimals' => 2]
        ];
    }

    /**
     * Liefert die bekannten elektrischen Messwert-Idents.
     *
     * @return array<int, string>
     */
    private function GetMeteredSwitchTileMetricIdents(): array
    {
        return array_keys($this->GetMeteredSwitchTileMetricDefinitions());
    }

    /**
     * Liefert die Kanal-Suffixe anhand der vorhandenen Schaltkanaele.
     */
    private function GetMeteredSwitchTileChannelSuffixes(): array
    {
        $suffixes = [];
        foreach ($this->GetMeteredSwitchTileSwitchIdents() as $ident) {
            $suffixes[] = $ident === 'state' ? '' : substr($ident, 5);
        }

        return array_values(array_unique($suffixes));
    }

    /**
     * Sucht ein Feature in den gespeicherten Exposes.
     */
    private function FindMeteredSwitchTileFeature(string $property): ?array
    {
        $exposes = $this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES);

        foreach ($exposes as $expose) {
            $found = $this->FindMeteredSwitchTileFeatureRecursive($expose, $property);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Rekursive Feature-Suche fuer verschachtelte Zigbee2MQTT-Exposes.
     */
    private function FindMeteredSwitchTileFeatureRecursive(array $feature, string $property, ?string $groupType = null): ?array
    {
        $currentGroupType = $groupType;
        if (isset($feature['type']) && \in_array($feature['type'], ['light', 'switch', 'lock', 'cover', 'climate', 'fan', 'text'], true)) {
            $currentGroupType = (string) $feature['type'];
        }

        if (($feature['property'] ?? $feature['name'] ?? null) === $property) {
            $feature['group_type'] = $feature['group_type'] ?? $currentGroupType;
            return $feature;
        }

        if (!isset($feature['features']) || !\is_array($feature['features'])) {
            return null;
        }

        foreach ($feature['features'] as $subFeature) {
            if (!\is_array($subFeature)) {
                continue;
            }

            $found = $this->FindMeteredSwitchTileFeatureRecursive($subFeature, $property, $currentGroupType);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Dekodiert Nutzdaten aus HTML-SDK-Aktionen.
     */
    private function DecodeMeteredSwitchTileRequest(mixed $value): array
    {
        if (\is_array($value)) {
            return $value;
        }
        if (!\is_string($value)) {
            return [];
        }

        $decoded = json_decode($value, true);
        return \is_array($decoded) ? $decoded : [];
    }

    /**
     * Ermittelt die Archive-Control-Instanz.
     */
    private function GetMeteredSwitchTileArchiveID(): int|false
    {
        $archiveModuleID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';

        if (\function_exists('IPS_GetInstanceListByModuleID')) {
            $archiveIDs = IPS_GetInstanceListByModuleID($archiveModuleID);
            if (\is_array($archiveIDs) && $archiveIDs !== []) {
                return (int) $archiveIDs[0];
            }
        }

        if (\function_exists('IPS_GetInstanceList') && \function_exists('IPS_GetInstance')) {
            foreach (IPS_GetInstanceList() as $instanceID) {
                try {
                    $instance = IPS_GetInstance((int) $instanceID);
                } catch (\Throwable) {
                    continue;
                }

                if (($instance['ModuleInfo']['ModuleID'] ?? '') === $archiveModuleID) {
                    return (int) $instanceID;
                }
            }
        }

        return false;
    }

    /**
     * Prueft, ob ein Wert im Archive Control wirklich geloggt wird.
     */
    private function IsMeteredSwitchTileValueArchived(int $variableID, int|false $archiveID): bool
    {
        if ($archiveID === false || !\function_exists('AC_GetLoggingStatus')) {
            return false;
        }

        try {
            return (bool) AC_GetLoggingStatus($archiveID, $variableID);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Baut die Archivdaten fuer die interne Verlaufseite.
     */
    private function BuildMeteredSwitchTileArchiveData(string $ident, string $range): array
    {
        $range = $this->NormalizeMeteredSwitchTileArchiveRange($range);
        $variableID = $this->GetObjectIDByIdent($ident);
        $archiveID = $this->GetMeteredSwitchTileArchiveID();

        $data = [
            'ident'     => $ident,
            'label'     => $this->GetMeteredSwitchTileLabel($ident),
            'unit'      => $this->GetMeteredSwitchTileUnit($ident),
            'range'     => $range,
            'available' => false,
            'points'    => [],
            'message'   => $this->Translate('No archive data')
        ];

        if ($variableID === false || $archiveID === false || !$this->IsMeteredSwitchTileValueArchived($variableID, $archiveID)) {
            return $data;
        }

        $endTime = time();
        $startTime = $endTime - $this->GetMeteredSwitchTileArchiveRangeSeconds($range);

        try {
            $loggedValues = AC_GetLoggedValues($archiveID, $variableID, $startTime, $endTime, 700);
        } catch (\Throwable) {
            return $data;
        }

        $points = [];
        foreach (array_reverse($loggedValues) as $loggedValue) {
            if (!isset($loggedValue['TimeStamp'], $loggedValue['Value']) || !\is_numeric($loggedValue['Value'])) {
                continue;
            }

            $points[] = [
                'time'  => (int) $loggedValue['TimeStamp'],
                'value' => (float) $loggedValue['Value']
            ];
        }

        $data['available'] = true;
        $data['points'] = $points;
        $data['message'] = $points === [] ? $this->Translate('No values in selected period') : '';

        return $data;
    }

    /**
     * Normalisiert den angeforderten Zeitraum.
     */
    private function NormalizeMeteredSwitchTileArchiveRange(string $range): string
    {
        return \in_array($range, ['day', 'week', 'month'], true) ? $range : 'day';
    }

    /**
     * Liefert die Zeitspanne fuer eine Archivabfrage.
     */
    private function GetMeteredSwitchTileArchiveRangeSeconds(string $range): int
    {
        return match ($range) {
            'week'  => 7 * 24 * 60 * 60,
            'month' => 30 * 24 * 60 * 60,
            default => 24 * 60 * 60
        };
    }

    /**
     * Liefert die Anzeigeeinheit fuer einen Messwert.
     */
    private function GetMeteredSwitchTileUnit(string $ident): string
    {
        // Kanalwerte bleiben wie im Archiv in der vom Endpunkt gelieferten Einheit.
        if (str_starts_with($ident, 'voltage_')) {
            return $this->GetVoltageUnit($ident) ?? 'V';
        }
        $definition = $this->GetMeteredSwitchTileMetricDefinitions()[$this->GetMeteredSwitchTileBaseIdent($ident)] ?? null;
        return $definition['unit'] ?? '';
    }

    /**
     * Liefert die Beschriftung fuer einen Messwert.
     */
    private function GetMeteredSwitchTileLabel(string $ident): string
    {
        $baseIdent = $this->GetMeteredSwitchTileBaseIdent($ident);
        $suffix = $this->GetMeteredSwitchTileLabelSuffix($ident, $baseIdent);

        $label = match ($baseIdent) {
            'state' => 'Status',
            default => $this->GetMeteredSwitchTileMetricDefinitions()[$baseIdent]['label'] ?? $ident
        };

        return $label . $suffix;
    }

    /**
     * Formatiert Messwerte fuer die Kachel.
     */
    private function FormatMeteredSwitchTileValue(string $ident, mixed $value, string $unit = ''): string
    {
        $baseIdent = $this->GetMeteredSwitchTileBaseIdent($ident);
        if ($baseIdent === 'state') {
            return $value ? $this->Translate('On') : $this->Translate('Off');
        }

        $definition = $this->GetMeteredSwitchTileMetricDefinitions()[$baseIdent] ?? null;
        if ($definition !== null && \is_numeric($value)) {
            $unit = $unit === '' ? '' : ' ' . $unit;
            return \sprintf('%.' . $definition['decimals'] . 'f%s', (float) $value, $unit);
        }

        return (string) $value;
    }

    /**
     * Liefert den Basis-Ident ohne Kanal-Suffix.
     */
    private function GetMeteredSwitchTileBaseIdent(string $ident): string
    {
        $baseIdents = array_merge(['state'], $this->GetMeteredSwitchTileMetricIdents());
        usort($baseIdents, static fn (string $left, string $right): int => \strlen($right) <=> \strlen($left));

        foreach ($baseIdents as $baseIdent) {
            if ($ident === $baseIdent || str_starts_with($ident, $baseIdent . '_')) {
                return $baseIdent;
            }
        }

        return $ident;
    }

    /**
     * Liefert eine lesbare Kanalnummer als Label-Suffix.
     */
    private function GetMeteredSwitchTileLabelSuffix(string $ident, string $baseIdent): string
    {
        if ($ident === $baseIdent) {
            return '';
        }

        $suffix = substr($ident, \strlen($baseIdent));
        if (preg_match('/^_(\d+)$/', $suffix, $matches)) {
            return ' ' . $matches[1];
        }

        if (preg_match('/^_l(\d+)$/i', $suffix, $matches)) {
            return ' L' . $matches[1];
        }

        if (preg_match('/^_(left|right)$/i', $suffix, $matches)) {
            return $matches[1] === 'left' ? ' Links' : ' Rechts';
        }

        if (preg_match('/^_(left|right)_l?(\d+)$/i', $suffix, $matches)) {
            $side = strtolower($matches[1]) === 'left' ? 'Links' : 'Rechts';
            return ' ' . $side . ' ' . $matches[2];
        }

        return ' ' . strtoupper(ltrim($suffix, '_'));
    }
}

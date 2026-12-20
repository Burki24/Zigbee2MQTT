<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/**
 * Trait fuer eine HTML-SDK-Kachel fuer Kontakt- und Sicherheitsmelder.
 */
trait SecurityTileHelper
{
    /**
     * Prueft, ob die Sicherheits-Kachel aktiv verwendet werden soll.
     */
    protected function ShouldUseSecurityTile(): bool
    {
        return !$this->ReadPropertyBooleanSafe(self::PROPERTY_DISABLE_SECURITY_TILE, false) && $this->HasSecurityTileCapabilities();
    }

    /**
     * Prueft, ob diese Instanz als Sicherheits-Kachel dargestellt werden kann.
     */
    protected function HasSecurityTileCapabilities(): bool
    {
        foreach ($this->GetSecurityTilePrimaryIdents() as $ident) {
            $variableID = $this->GetObjectIDByIdent($ident);
            if ($variableID === false) {
                continue;
            }

            if ($this->IsSecurityTileUsablePrimaryVariable($ident, $variableID)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verarbeitet Aktionen der Sicherheits-Kachel.
     */
    protected function HandleSecurityTileAction(string $ident, mixed $value): bool
    {
        switch ($ident) {
            case 'SecurityTile.Refresh':
                $this->UpdateSecurityTileValue();
                return true;
        }

        return false;
    }

    /**
     * Sendet den aktuellen Kachelzustand an die HTML-SDK-Visualisierung.
     */
    protected function UpdateSecurityTileValue(): void
    {
        if (!$this->ShouldUseSecurityTile()) {
            return;
        }

        $this->UpdateCustomTileVisualizationValue(json_encode(
            $this->BuildSecurityTileData(),
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
        ));
    }

    /**
     * Aktualisiert die Kachel nur, wenn ein relevanter Wert geaendert wurde.
     */
    protected function UpdateSecurityTileValueIfRelevant(string $ident): void
    {
        if (!\in_array($ident, $this->GetSecurityTileIdents(), true)) {
            return;
        }

        $this->ScheduleStateTileUpdate($this->UpdateSecurityTileValue(...));
    }

    /**
     * Baut die Datenstruktur fuer die HTML-Kachel.
     */
    protected function BuildSecurityTileData(): array
    {
        $policy = $this instanceof \Zigbee2MQTTDevice ? $this->DevicePolicy() : [];
        $imou = \in_array($policy['model'] ?? '', ['ZD1-EN', 'ZD2-EN'], true);
        $reported = $imou ? $this->ImouReportedValues($policy) : [];
        $heiman = $this instanceof \Zigbee2MQTTDevice && $this->ReadAttributeString('Model') === 'S1-TL';
        $values = [];
        foreach ($this->GetSecurityTileIdents() as $ident) {
            $variableID = $this->GetObjectIDByIdent($ident);
            if ($variableID === false) {
                continue;
            }

            $rawValue = GetValue($variableID);
            $values[$ident] = [
                'available' => true,
                'label'     => $this->GetSecurityTileLabel($ident),
                'value'     => $rawValue,
                'formatted' => $this->FormatSecurityTileValue($ident, $rawValue, $variableID),
                'level'     => $this->GetSecurityTileLevel($ident, $rawValue),
                'primary'   => \in_array($ident, $this->GetSecurityTilePrimaryIdents(), true)
            ];
            if ($heiman && $ident === 'alarm_state') {
                [$values[$ident]['formatted'], $values[$ident]['level']] = match ($rawValue) {
                    'normal'         => [$this->Translate('Normal'), 'safe'],
                    'prealarm'       => [$this->Translate('Prealarm'), 'alert'],
                    'alarmed'        => [$this->Translate('Alarm'), 'alert'],
                    'critical_alarm' => [$this->Translate('Critical Alarm'), 'alert'],
                    default          => [$this->Translate('Unknown'), 'warning']
                };
            }
            if ($heiman && $ident === 'smoke' && !$rawValue && IPS_GetVariable($variableID)['VariableUpdated'] === 0) {
                $values[$ident]['formatted'] = $this->Translate('Unknown');
                $values[$ident]['level'] = 'warning';
                $values[$ident]['value'] = null;
            }
            if (!$imou || !\in_array($ident, ['contact', 'alarm', 'tamper'], true)) {
                continue;
            }
            if (!isset($policy['fields'][$ident])) {
                // Alte Alarmkopien und inaktive Kontakte sind keine aktuelle zweite Quelle.
                unset($values[$ident]);
                continue;
            }
            if (($reported[$ident]['id'] ?? null) !== $variableID || ($reported[$ident]['value'] ?? null) !== $rawValue) {
                // Gemeldete Warnungen niemals als Entwarnung zeigen, auch nach einem Neustart.
                if (IPS_GetVariable($variableID)['VariableUpdated'] === 0 || $values[$ident]['level'] !== 'alert') {
                    $values[$ident]['formatted'] = $this->Translate('Unknown');
                    $values[$ident]['level'] = 'warning';
                    $values[$ident]['value'] = null;
                }
            }
        }

        $primary = $imou ? $this->BuildImouPrimaryState($values, $policy) : $this->BuildSecurityTilePrimaryState($values);
        // Ein negatives Rauchbit entwarnt nicht bei unbekannter Alarmstufe. Aktive Alarme haben Vorrang.
        if ($heiman && $primary['level'] !== 'alert' && ($values['alarm_state']['level'] ?? '') === 'warning') {
            $primary = $this->BuildSecurityTilePrimaryCandidate('alarm_state', $values['alarm_state']);
        }

        return [
            'type'    => 'security',
            'name'    => IPS_GetName($this->InstanceID),
            'primary' => $primary,
            'values'  => $values
        ];
    }

    /**
     * Liefert alle Idents, welche die Sicherheits-Kachel beobachten kann.
     */
    protected function GetSecurityTileIdents(): array
    {
        return array_values(array_unique(array_merge(
            $this->GetSecurityTilePrimaryIdents(),
            $this->GetSecurityTileDetailIdents()
        )));
    }

    /** Sabotage und unabhängige Alarme haben Vorrang vor einer geschlossenen Tür. */
    private function BuildImouPrimaryState(array $values, array $policy): array
    {
        foreach (['tamper', 'alarm', 'contact'] as $ident) {
            if (($values[$ident]['level'] ?? '') === 'alert') {
                $primary = $this->BuildSecurityTilePrimaryCandidate($ident, $values[$ident]);
                if ($ident !== 'tamper' && isset($values['alarm']['value'], $values['contact']['value'])
                    && $values['alarm']['value'] === $values['contact']['value']) {
                    $primary['formatted'] = $this->Translate('Conflicting states');
                }
                return $primary;
            }
        }
        $sources = array_intersect(['contact', 'alarm'], array_keys($policy['fields']));
        if (\count($sources) === 1 && isset($values[current($sources)])) {
            $ident = current($sources);
            return $this->BuildSecurityTilePrimaryCandidate($ident, $values[$ident]);
        }
        return [
            'ident'     => '',
            'label'     => 'Status',
            'value'     => null,
            'formatted' => $this->Translate('Unknown'),
            'level'     => 'warning',
            'icon'      => 'shield'
        ];
    }

    /**
     * Liefert alle Hauptwerte, die eine Sicherheits-Kachel begruenden.
     */
    private function GetSecurityTilePrimaryIdents(): array
    {
        return [
            'contact',
            'window_open',
            'opening_state',
            'smoke',
            'carbon_monoxide',
            'gas',
            'water_leak',
            'tamper',
            'vibration',
            'alarm',
            'alarm_state',
            'alarm_status'
        ];
    }

    /**
     * Liefert Detailwerte fuer die zweite Kachelseite.
     */
    private function GetSecurityTileDetailIdents(): array
    {
        return [
            'battery',
            'battery_low',
            'linkquality',
            'last_seen',
            'device_status',
            'voltage',
            'illuminance',
            'illuminance_lux',
            'temperature',
            'humidity',
            'magnetic_status',
            'close_signal',
            'alarm_siren',
            'alarm_siren_duration',
            'vibration_limit',
            'vibration_siren',
            'vibration_siren_duration'
        ];
    }

    /**
     * Schuetzt Schalter-/Heizungs-/Sensorgruppen davor, faelschlich als Sicherheitsgeraet zu gelten.
     */
    private function IsSecurityTileUsablePrimaryVariable(string $ident, int $variableID): bool
    {
        $variable = IPS_GetVariable($variableID);
        if (!\in_array($variable['VariableType'], [VARIABLETYPE_BOOLEAN, VARIABLETYPE_STRING], true)) {
            return false;
        }

        $feature = $this->FindSecurityTileFeature($ident);
        if ($feature === null) {
            return true;
        }

        $groupType = (string) ($feature['group_type'] ?? '');
        if (\in_array($groupType, ['switch', 'light', 'cover', 'climate', 'lock'], true)) {
            return false;
        }

        if (isset($feature['type']) && !\in_array((string) $feature['type'], ['binary', 'enum', 'text'], true)) {
            return false;
        }

        return true;
    }

    /**
     * Baut den Hauptstatus fuer die erste Kachelseite.
     */
    private function BuildSecurityTilePrimaryState(array $values): array
    {
        foreach (['contact', 'window_open', 'opening_state'] as $ident) {
            if (!isset($values[$ident])) {
                continue;
            }

            return $this->BuildSecurityTilePrimaryCandidate($ident, $values[$ident]);
        }

        $fallback = null;

        foreach ($this->GetSecurityTilePrimaryIdents() as $ident) {
            if (!isset($values[$ident])) {
                continue;
            }

            $item = $values[$ident];
            $candidate = $this->BuildSecurityTilePrimaryCandidate($ident, $item);

            if ($item['level'] === 'alert') {
                return $candidate;
            }

            $fallback ??= $candidate;
        }

        return $fallback ?? [
            'ident'     => '',
            'label'     => 'Status',
            'value'     => false,
            'formatted' => 'OK',
            'level'     => 'safe',
            'icon'      => 'shield'
        ];
    }

    /**
     * Baut einen einheitlichen Hauptstatus-Kandidaten.
     */
    private function BuildSecurityTilePrimaryCandidate(string $ident, array $item): array
    {
        return [
            'ident'     => $ident,
            'label'     => $item['label'],
            'value'     => $item['value'],
            'formatted' => $item['formatted'],
            'level'     => $item['level'],
            'icon'      => $this->GetSecurityTileIcon($ident)
        ];
    }

    /**
     * Formatiert einen Kachelwert.
     */
    private function FormatSecurityTileValue(string $ident, mixed $value, ?int $variableID = null): string
    {
        if ($ident === 'last_seen') {
            return \date('d.m.Y H:i:s', (int) $value);
        }

        if (\is_bool($value)) {
            return $this->FormatSecurityTileBooleanValue($ident, $value);
        }

        if ($ident === 'device_status') {
            return $value ? 'Online' : 'Offline';
        }

        if (\is_string($value) && $this->IsSecurityTileAlarmString($value)) {
            return $this->FormatSecurityTileAlarmString($ident, $value);
        }

        if ($variableID !== null) {
            $formatted = $this->GetValueFormattedSafe($variableID);
            if ($formatted !== null) {
                return $formatted;
            }
        }

        return (string) $value;
    }

    /**
     * Formatiert boolesche Sicherheitswerte.
     */
    private function FormatSecurityTileBooleanValue(string $ident, bool $value): string
    {
        return match ($ident) {
            'contact'         => $value ? 'Geschlossen' : 'Geoeffnet',
            'window_open'     => $value ? 'Geoeffnet' : 'Geschlossen',
            'opening_state'   => $value ? 'Geoeffnet' : 'Geschlossen',
            'smoke'           => $value ? 'Rauch erkannt' : 'OK',
            'carbon_monoxide' => $value ? 'CO erkannt' : 'OK',
            'gas'             => $value ? 'Gas erkannt' : 'OK',
            'water_leak'      => $value ? 'Wasser erkannt' : 'OK',
            'tamper'          => $value ? 'Manipulation' : 'OK',
            'vibration'       => $value ? 'Erschuetterung' : 'OK',
            'alarm_state'     => $value ? 'Alarm' : 'OK',
            'alarm'           => $value ? 'Alarm' : 'OK',
            'battery_low'     => $value ? 'Batterie niedrig' : 'OK',
            'device_status'   => $value ? 'Online' : 'Offline',
            default           => $value ? $this->Translate('On') : $this->Translate('Off')
        };
    }

    /**
     * Ermittelt die Sicherheitsstufe fuer einen Wert.
     */
    private function GetSecurityTileLevel(string $ident, mixed $value): string
    {
        if ($ident === 'battery_low') {
            return $this->IsSecurityTileTruthy($value) ? 'warning' : 'safe';
        }

        if ($ident === 'device_status') {
            return $this->IsSecurityTileTruthy($value) ? 'safe' : 'warning';
        }

        if ($ident === 'contact') {
            return $this->IsSecurityTileTruthy($value) ? 'safe' : 'alert';
        }

        if ($ident === 'window_open') {
            return $this->IsSecurityTileTruthy($value) ? 'alert' : 'safe';
        }

        if ($ident === 'opening_state') {
            return $this->IsSecurityTileSafeString((string) $value) ? 'safe' : 'alert';
        }

        if (\in_array($ident, ['smoke', 'carbon_monoxide', 'gas', 'water_leak', 'tamper', 'vibration', 'alarm', 'alarm_state'], true)) {
            return $this->IsSecurityTileTruthy($value) ? 'alert' : 'safe';
        }

        if ($this->IsSecurityTileAlarmString((string) $value)) {
            return $this->IsSecurityTileSafeString((string) $value) ? 'safe' : 'alert';
        }

        return 'info';
    }

    /**
     * Liefert die Beschriftung fuer einen Wert.
     */
    private function GetSecurityTileLabel(string $ident): string
    {
        return match ($ident) {
            'contact'         => 'Kontakt',
            'window_open'     => 'Fenster',
            'opening_state'   => 'Oeffnungszustand',
            'smoke'           => 'Rauch',
            'carbon_monoxide' => 'Kohlenmonoxid',
            'gas'             => 'Gas',
            'water_leak'      => 'Wasser',
            'tamper'          => 'Manipulation',
            'vibration'       => 'Erschuetterung',
            'alarm'           => 'Alarm',
            'alarm_state'     => 'Alarmzustand',
            'alarm_status'    => 'Alarmstatus',
            'battery'         => 'Batterie',
            'battery_low'     => 'Batterie niedrig',
            'linkquality'     => 'Verbindung',
            'last_seen'       => 'Zuletzt gesehen',
            'device_status'   => 'Verfuegbarkeit',
            'voltage'         => 'Spannung',
            'illuminance',
            'illuminance_lux'          => 'Helligkeit',
            'temperature'              => 'Temperatur',
            'humidity'                 => 'Luftfeuchtigkeit',
            'magnetic_status'          => 'Magnetkontakt',
            'close_signal'             => 'Schliesssignal',
            'alarm_siren'              => 'Alarmsirene',
            'alarm_siren_duration'     => 'Dauer Alarmsirene',
            'vibration_limit'          => 'Erschuetterungsgrenze',
            'vibration_siren'          => 'Vibrationssirene',
            'vibration_siren_duration' => 'Dauer Vibrationssirene',
            default                    => $ident
        };
    }

    /**
     * Liefert ein Icon-Schluesselwort fuer die HTML-Kachel.
     */
    private function GetSecurityTileIcon(string $ident): string
    {
        return match ($ident) {
            'contact',
            'opening_state',
            'window_open'     => 'door',
            'smoke',
            'carbon_monoxide',
            'gas'             => 'alert',
            'water_leak'      => 'drop',
            'tamper',
            'vibration',
            'alarm',
            'alarm_state',
            'alarm_status'    => 'shield',
            'battery',
            'battery_low'     => 'battery',
            'linkquality'     => 'signal',
            'last_seen'       => 'clock',
            'device_status'   => 'plug',
            'voltage'         => 'bolt',
            'alarm_siren',
            'vibration_siren' => 'alert',
            'magnetic_status',
            'close_signal'    => 'door',
            'illuminance',
            'illuminance_lux' => 'sun',
            'temperature'     => 'thermo',
            'humidity'        => 'drop',
            default           => 'shield'
        };
    }

    /**
     * Sucht ein Expose-Feature anhand seiner Property.
     */
    private function FindSecurityTileFeature(string $property): ?array
    {
        $exposes = $this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES);
        foreach ($exposes as $expose) {
            $found = $this->FindSecurityTileFeatureRecursive($expose, $property);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Rekursive Suche in gruppierten Exposes.
     */
    private function FindSecurityTileFeatureRecursive(array $feature, string $property, ?string $groupType = null): ?array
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

            $found = $this->FindSecurityTileFeatureRecursive($subFeature, $property, $currentGroupType);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Interpretiert bekannte boolesche/stringbasierte Alarmwerte.
     */
    private function IsSecurityTileTruthy(mixed $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }
        if (\is_numeric($value)) {
            return ((float) $value) !== 0.0;
        }
        if (\is_string($value)) {
            return \in_array(strtolower($value), ['1', 'true', 'on', 'yes', 'open', 'opened', 'tilted', 'alarm', 'alert', 'detected', 'tamper', 'vibration', 'leak', 'smoke', 'gas', 'offline'], true);
        }

        return (bool) $value;
    }

    /**
     * Prueft, ob ein String wie ein Alarmstatus aussieht.
     */
    private function IsSecurityTileAlarmString(string $value): bool
    {
        $value = strtolower($value);
        return \in_array($value, ['ok', 'clear', 'cleared', 'normal', 'idle', 'safe', 'closed', 'close', 'off', 'alarm', 'alert', 'detected', 'open', 'opened', 'tilted', 'leak', 'smoke', 'gas', 'tamper', 'vibration'], true);
    }

    /**
     * Prueft, ob ein String einen sicheren Zustand beschreibt.
     */
    private function IsSecurityTileSafeString(string $value): bool
    {
        return \in_array(strtolower($value), ['ok', 'clear', 'cleared', 'normal', 'idle', 'safe', 'closed', 'close', 'off'], true);
    }

    /**
     * Formatiert stringbasierte Alarmwerte.
     */
    private function FormatSecurityTileAlarmString(string $ident, string $value): string
    {
        $isSafe = $this->IsSecurityTileSafeString($value);

        return match ($ident) {
            'contact'         => $isSafe ? 'Geschlossen' : 'Geoeffnet',
            'window_open'     => $isSafe ? 'Geschlossen' : 'Geoeffnet',
            'opening_state'   => $this->FormatSecurityTileOpeningState($value),
            'smoke'           => $isSafe ? 'OK' : 'Rauch erkannt',
            'carbon_monoxide' => $isSafe ? 'OK' : 'CO erkannt',
            'gas'             => $isSafe ? 'OK' : 'Gas erkannt',
            'water_leak'      => $isSafe ? 'OK' : 'Wasser erkannt',
            'tamper'          => $isSafe ? 'OK' : 'Manipulation',
            'vibration'       => $isSafe ? 'OK' : 'Erschuetterung',
            'alarm_state'     => $isSafe ? 'OK' : 'Alarm',
            default           => $isSafe ? 'OK' : 'Alarm'
        };
    }

    /**
     * Formatiert mehrstufige Oeffnungszustaende.
     */
    private function FormatSecurityTileOpeningState(string $value): string
    {
        return match (strtolower($value)) {
            'closed',
            'close'  => 'Geschlossen',
            'tilted' => 'Gekippt',
            'open',
            'opened' => 'Geoeffnet',
            default  => $value
        };
    }
}

<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/**
 * Trait mit Hilfsfunktionen fuer moderne Variablendarstellungen in der Tile-Visualisierung.
 */
trait VariablePresentationHelper
{
    /**
     * Erstellt eine passende Variablendarstellung fuer bekannte Expose-Typen.
     *
     * Die Darstellung wird an die RegisterVariable*-Methoden uebergeben und
     * setzt damit die Modul-Standarddarstellung. Benutzerdefinierte
     * Darstellungen bleiben Symcon-seitig unangetastet.
     */
    protected function BuildFeaturePresentation(array $feature, ?string $groupType = null, string $profileName = ''): ?array
    {
        if (!isset($feature['type'])) {
            return null;
        }

        if ($this instanceof \Zigbee2MQTTDevice && ($feature['property'] ?? $feature['name'] ?? '') === 'action') {
            $feature = $this->WithLearnedButtonActions($feature);
        }
        $shutterPresentation = $this->BuildShutterFeaturePresentation($feature, $groupType);
        if ($shutterPresentation !== null) {
            return $shutterPresentation;
        }

        if ($this->IsColorPresentationFeature($feature)) {
            return $this->BuildColorPresentation();
        }

        switch ($feature['type']) {
            case 'binary':
                return $this->BuildBinaryFeaturePresentation($feature, $profileName);
            case 'numeric':
                return $this->BuildNumericFeaturePresentation($feature, $groupType);
            case 'enum':
                return $this->BuildEnumerationPresentation($feature);
            case 'text':
                return $this->BuildTextFeaturePresentation($feature);
        }

        return null;
    }

    /**
     * Erstellt die Darstellung fuer den tatsaechlich in Symcon gespeicherten Wert.
     *
     * Spannung wird intern von Millivolt nach Volt umgerechnet. Deshalb muessen
     * Einheit und vorhandene Bereichsangaben vor dem Aufbau der Darstellung
     * dieselbe Umrechnung durchlaufen.
     */
    protected function BuildStoredFeaturePresentation(array $feature, ?string $groupType = null, string $profileName = ''): ?array
    {
        $property = strtolower((string) ($feature['property'] ?? ''));
        if ($property === 'voltage' && self::NormalizeVoltageUnit($feature['unit'] ?? null) === 'mV') {
            $feature['unit'] = 'V';
            foreach (['value_min', 'value_max', 'value_step'] as $key) {
                if (isset($feature[$key]) && \is_numeric($feature[$key])) {
                    $feature[$key] = (float) $feature[$key] / 1000;
                }
            }
        }

        return $this->BuildFeaturePresentation($feature, $groupType, $profileName);
    }

    /**
     * Erstellt fuer schreibbare Textwerte die native Werteingabe.
     *
     * Die Werteingabe setzt in Symcon eine Variablenaktion voraus. Reine
     * Statuswerte duerfen diese Darstellung daher nicht erhalten. Die
     * separate Text-Box-Darstellung besitzt keinen Konverter fuer das
     * klassische WebFront und darf hier deshalb nicht verwendet werden.
     */
    protected function BuildTextFeaturePresentation(array $feature): ?array
    {
        if (!$this->SupportsValueInputPresentation() || !$this->IsWritableFeature($feature)) {
            return null;
        }

        return [
            'PRESENTATION' => \constant('VARIABLE_PRESENTATION_VALUE_INPUT'),
            'MULTILINE'    => true
        ];
    }

    /**
     * Erstellt fuer die Kelvin-Farbtemperaturvariable die moderne Variablendarstellung.
     *
     * Zigbee2MQTT liefert color_temp in Mired. Fuer die Bedienung in der Tile-Visu
     * wird die zusaetzliche color_temp_kelvin-Variable verwendet und der Bereich
     * aus den Mired-Grenzen des Exposes nach Kelvin umgerechnet.
     */
    protected function BuildColorTemperaturePresentation(array $feature): ?array
    {
        [$minKelvin, $maxKelvin] = $this->GetColorTemperaturePresentationRange($feature);

        return $this->BuildSliderPresentation([
            'MIN'                 => $minKelvin,
            'MAX'                 => $maxKelvin,
            'STEP_SIZE'           => 1,
            'GRADIENT_TYPE'       => 3,
            'CUSTOM_GRADIENT'     => $this->CreateColorTemperatureGradient($minKelvin, $maxKelvin),
            'USAGE_TYPE'          => 1,
            'SUFFIX'              => ' K',
            'DIGITS'              => 0,
            'ICON'                => 'temperature-half',
        ]);
    }

    /**
     * Erstellt die native Farbdarstellung fuer RGB/Hex-Farbvariablen.
     *
     * Die zugehoerigen Variablen speichern den Farbwert als Integer im Format 0xRRGGBB.
     */
    protected function BuildColorPresentation(): ?array
    {
        if (!\defined('VARIABLE_PRESENTATION_COLOR')) {
            return null;
        }

        return [
            'PRESENTATION' => \constant('VARIABLE_PRESENTATION_COLOR'),
            'ENCODING'     => 0,
            'COLOR_SPACE'  => 1
        ];
    }

    /**
     * Ermittelt, ob ein Feature als RGB/Hex-Farbvariable dargestellt werden soll.
     */
    private function IsColorPresentationFeature(array $feature): bool
    {
        $property = strtolower((string) ($feature['property'] ?? ''));
        $name = strtolower((string) ($feature['name'] ?? ''));

        if ($property === 'color') {
            return true;
        }

        return \in_array($property, ['color_hs', 'color_rgb', 'color_xy'], true)
            || \in_array($name, ['color_hs', 'color_rgb', 'color_xy'], true);
    }

    /**
     * Erstellt fuer Sekundenwerte eine lesbare Dauerdarstellung.
     */
    protected function BuildDurationPresentation(): ?array
    {
        if (!$this->SupportsDurationPresentation()) {
            return null;
        }

        return [
            'PRESENTATION'   => \constant('VARIABLE_PRESENTATION_DURATION'),
            'COUNTDOWN_TYPE' => 0,
            'FORMAT'         => 2,
            'MILLISECONDS'   => false
        ];
    }

    /**
     * Erstellt fuer Unix-Zeitstempel eine native Datum/Uhrzeit-Darstellung.
     */
    protected function BuildDateTimePresentation(): ?array
    {
        if (!$this->SupportsDateTimePresentation()) {
            return null;
        }

        return [
            'PRESENTATION' => \constant('VARIABLE_PRESENTATION_DATE_TIME')
        ];
    }

    /**
     * Formatiert Variablenwerte nur dann ueber Symcon, wenn hinterlegte Profile noch existieren.
     *
     * Alte Z2M.*-Profile koennen vom Anwender geloescht worden sein. GetValueFormatted()
     * meldet dann einen Symcon-Warning, bevor unser Code auf einen Fallback wechseln kann.
     */
    protected function GetValueFormattedSafe(int $variableID): ?string
    {
        if (!\function_exists('GetValueFormatted')) {
            return null;
        }

        try {
            $variable = IPS_GetVariable($variableID);
            foreach (['VariableCustomProfile', 'VariableProfile'] as $profileField) {
                $profileName = (string) ($variable[$profileField] ?? '');
                if ($profileName !== '' && !IPS_VariableProfileExists($profileName)) {
                    $this->SendDebug(__FUNCTION__, \sprintf('Skipping formatted value for #%d because profile "%s" is missing.', $variableID, $profileName), 0);
                    return null;
                }
            }

            return GetValueFormatted($variableID);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Liefert den Kelvin-Bereich fuer die Farbtemperaturdarstellung.
     */
    protected function GetColorTemperaturePresentationRange(array $feature): array
    {
        $overrideRange = $this->ReadColorTemperaturePresentationOverrideRange();
        if ($overrideRange !== null) {
            return $overrideRange;
        }

        $minKelvin = 1000;
        $maxKelvin = 12000;

        if (isset($feature['value_min'], $feature['value_max'])
            && (int) $feature['value_min'] > 0
            && (int) $feature['value_max'] > (int) $feature['value_min']
        ) {
            $minKelvin = $this->convertMiredToKelvin((int) $feature['value_max']);
            $maxKelvin = $this->convertMiredToKelvin((int) $feature['value_min']);
        }

        return $this->NormalizeColorTemperaturePresentationRange($minKelvin, $maxKelvin);
    }

    /**
     * Begrenzt Kelvin-Aktionen auf einen manuell gesetzten Bereich.
     */
    protected function ClampColorTemperatureKelvinToConfiguredRange(int $kelvin): int
    {
        $range = $this->ReadColorTemperaturePresentationOverrideRange();
        if ($range === null) {
            return $kelvin;
        }

        return max($range[0], min($range[1], $kelvin));
    }

    /**
     * Liest den optionalen Kelvin-Override aus der Instanzkonfiguration.
     */
    private function ReadColorTemperaturePresentationOverrideRange(): ?array
    {
        try {
            $minKelvin = $this->ReadPropertyIntegerSafe(self::PROPERTY_COLOR_TEMPERATURE_PRESENTATION_MIN, 0);
            $maxKelvin = $this->ReadPropertyIntegerSafe(self::PROPERTY_COLOR_TEMPERATURE_PRESENTATION_MAX, 0);
        } catch (\Throwable) {
            return null;
        }

        if ($minKelvin <= 0 || $maxKelvin <= 0) {
            return null;
        }

        return $this->NormalizeColorTemperaturePresentationRange($minKelvin, $maxKelvin);
    }

    /**
     * Normalisiert Kelvin-Grenzen fuer die Darstellung.
     */
    private function NormalizeColorTemperaturePresentationRange(int $minKelvin, int $maxKelvin): array
    {
        if ($minKelvin > $maxKelvin) {
            [$minKelvin, $maxKelvin] = [$maxKelvin, $minKelvin];
        }
        if ($minKelvin === $maxKelvin) {
            $maxKelvin = $minKelvin + 1;
        }

        return [$minKelvin, $maxKelvin];
    }

    /**
     * Erstellt eine generische Schieberegler-Darstellung.
     *
     * Die Methode ist bewusst als Basis fuer weitere Tile-Visualisierungen gedacht.
     */
    protected function BuildSliderPresentation(array $presentation): ?array
    {
        if (!$this->SupportsCustomPresentation()) {
            return null;
        }

        return array_merge([
            'PRESENTATION'          => \constant('VARIABLE_PRESENTATION_SLIDER'),
            'MIN'                   => 0,
            'MAX'                   => 100,
            'STEP_SIZE'             => 1,
            'GRADIENT_TYPE'         => 0,
            'CUSTOM_GRADIENT'       => '[]',
            'USAGE_TYPE'            => 0,
            'PREFIX'                => '',
            'SUFFIX'                => '',
            'PERCENTAGE'            => false,
            'THOUSANDS_SEPARATOR'   => '',
            'DIGITS'                => 0,
            'DECIMAL_SEPARATOR'     => 'Client',
            'ICON'                  => '',
            'INTERVALS_ACTIVE'      => false,
            'INTERVALS'             => '[]'
        ], $presentation);
    }

    /**
     * Erstellt fuer numerische Exposes eine passende moderne Darstellung.
     *
     * Schreibbare Werte mit Wertebereich werden als Slider dargestellt. Reine
     * Statuswerte und Werte ohne Bereich erhalten eine Wertdarstellung, damit
     * dafuer kein eigenes dynamisches Variablenprofil erzeugt werden muss.
     */
    protected function BuildNumericFeaturePresentation(array $feature, ?string $groupType = null): ?array
    {
        if ($this->IsThermometerValue($feature, $groupType)) {
            return $this->BuildTemperatureValuePresentation($feature);
        }

        if ($this->IsBrightnessFeature($feature) && ($groupType === 'light' || !DeviceCompatibility::NativeBrightness($feature))) {
            return $this->BuildBrightnessFeaturePresentation($feature);
        }

        if (!isset($feature['value_min'], $feature['value_max'])) {
            return $this->BuildNumericValuePresentation($feature);
        }
        if (!$this->IsWritableFeature($feature)) {
            return $this->BuildNumericValuePresentation($feature);
        }

        $unit = $this->GetNumericPresentationUnit($feature);
        $stepSize = isset($feature['value_step']) ? (float) $feature['value_step'] : 1.0;
        $digits = $this->GetDigitsFromStepSize($stepSize);

        $presentation = [
            'MIN'       => (float) $feature['value_min'],
            'MAX'       => (float) $feature['value_max'],
            'STEP_SIZE' => $stepSize,
            'SUFFIX'    => $unit === '' ? '' : ' ' . $unit,
            'DIGITS'    => $digits,
            'ICON'      => $this->GetNumericPresentationIcon($feature)
        ];

        if ($unit === '%') {
            $presentation['PERCENTAGE'] = true;
        }

        if ($unit === '°C') {
            $presentation['GRADIENT_TYPE'] = 1;
            $presentation['USAGE_TYPE'] = 0;
        }

        if ($this->IsRoomTemperatureSetpoint($feature, $groupType) && \defined('VARIABLE_TEMPLATE_SLIDER_ROOM_TEMPERATURE')) {
            $presentation['TEMPLATE'] = \constant('VARIABLE_TEMPLATE_SLIDER_ROOM_TEMPERATURE');
        }

        return $this->BuildSliderPresentation($presentation);
    }

    /**
     * Erstellt die native Darstellung fuer Licht-Helligkeit.
     *
     * Zigbee2MQTT nutzt fuer Helligkeit haeufig 0..254. Das Modul fuehrt
     * brightness in Symcon als Prozentwert und skaliert Actions beim Senden
     * wieder in den Geraetewertebereich.
     */
    protected function BuildBrightnessFeaturePresentation(array $feature): ?array
    {
        if (!$this->IsWritableFeature($feature)) {
            return $this->BuildNumericValuePresentation($feature);
        }

        return $this->BuildSliderPresentation([
            'MIN'        => 0,
            'MAX'        => 100,
            'STEP_SIZE'  => 1,
            'SUFFIX'     => ' %',
            'USAGE_TYPE' => 2,
            'PERCENTAGE' => true,
            'DIGITS'     => 0,
            'ICON'       => 'sun'
        ]);
    }

    /**
     * Erstellt fuer nicht schreibbare numerische Statuswerte eine native Wertdarstellung.
     */
    private function BuildNumericValuePresentation(array $feature): ?array
    {
        if (!$this->SupportsValuePresentation()) {
            return null;
        }

        [$min, $max] = $this->GetNumericPresentationRange($feature);
        $unit = $this->GetNumericPresentationUnit($feature);
        return [
            'PRESENTATION'        => \constant('VARIABLE_PRESENTATION_VALUE_PRESENTATION'),
            'ICON'                => $this->GetNumericPresentationIcon($feature),
            'COLOR'               => -1,
            'PREFIX'              => '',
            'SUFFIX'              => $unit === '' ? '' : ' ' . $unit,
            'USAGE_TYPE'          => 0,
            'PERCENTAGE'          => $unit === '%',
            'MIN'                 => $min,
            'MAX'                 => $max,
            'THOUSANDS_SEPARATOR' => '',
            'DIGITS'              => $this->GetNumericPresentationDigits($feature),
            'DECIMAL_SEPARATOR'   => 'Client',
            'INTERVALS_ACTIVE'    => false,
            'INTERVALS'           => '[]'
        ];
    }

    /**
     * Liefert einen robusten Wertebereich fuer generische Wertanzeigen.
     */
    private function GetNumericPresentationRange(array $feature): array
    {
        if (isset($feature['value_min'], $feature['value_max'])) {
            $min = (float) $feature['value_min'];
            $max = (float) $feature['value_max'];
        } else {
            $property = strtolower((string) ($feature['property'] ?? $feature['name'] ?? ''));
            $unit = $this->GetNumericPresentationUnit($feature);
            $min = 0.0;
            $max = 1.0;

            if ($unit === '%' || $property === 'battery' || strpos($property, 'humidity') !== false || strpos($property, 'moisture') !== false || strpos($property, 'factor') !== false) {
                $max = 100.0;
            } elseif ($unit === 'Hz' || strpos($property, 'frequency') !== false) {
                $max = 100.0;
            } elseif ($unit === 'm' || strpos($property, 'distance') !== false) {
                $max = 100.0;
            } elseif ($unit === 's' || strpos($property, 'time') !== false) {
                $max = 86400.0;
            } elseif ($unit === 'V') {
                $max = 400.0;
            } elseif (\in_array($unit, ['A', 'W', 'kWh'], true)) {
                $max = 1000.0;
            }
        }

        if ($min > $max) {
            [$min, $max] = [$max, $min];
        }
        if ($min === $max) {
            $max = $min + 1.0;
        }

        return [$min, $max];
    }

    /**
     * Ermittelt sinnvolle Nachkommastellen fuer generische Wertanzeigen.
     */
    private function GetNumericPresentationDigits(array $feature): int
    {
        if (isset($feature['value_step'])) {
            return $this->GetDigitsFromStepSize((float) $feature['value_step']);
        }

        $property = strtolower((string) ($feature['property'] ?? $feature['name'] ?? ''));
        $unit = $this->GetNumericPresentationUnit($feature);

        if ($unit === '°C') {
            return 1;
        }
        if (\in_array($unit, ['Hz', 'm', 'V', 'A', 'W', 'kWh'], true)) {
            return 2;
        }
        if (
            strpos($property, 'temperature') !== false
            || strpos($property, 'distance') !== false
            || strpos($property, 'factor') !== false
            || strpos($property, 'frequency') !== false
            || strpos($property, 'power') !== false
            || strpos($property, 'current') !== false
            || strpos($property, 'voltage') !== false
        ) {
            return 2;
        }

        return 0;
    }

    /**
     * Ermittelt eine Einheit fuer generische Wertanzeigen, auch wenn Z2M sie
     * nur ueber die Property erkennen laesst.
     */
    private function GetNumericPresentationUnit(array $feature): string
    {
        if (isset($feature['unit']) && \is_string($feature['unit']) && trim($feature['unit']) !== '') {
            return trim($feature['unit']);
        }

        $property = strtolower((string) ($feature['property'] ?? $feature['name'] ?? ''));
        if (strpos($property, 'temperature') !== false || strpos($property, 'dewpoint') !== false) {
            return '°C';
        }
        if (strpos($property, 'frequency') !== false) {
            return 'Hz';
        }
        if (strpos($property, 'distance') !== false) {
            return 'm';
        }
        if ($property === 'battery' || strpos($property, 'humidity') !== false || strpos($property, 'moisture') !== false || strpos($property, 'factor') !== false) {
            return '%';
        }

        return '';
    }

    /**
     * Erkennt Solltemperaturen, die in Symcon als Raumtemperatur-Slider dargestellt werden sollen.
     */
    private function IsRoomTemperatureSetpoint(array $feature, ?string $groupType = null): bool
    {
        $effectiveGroupType = $groupType ?? ($feature['group_type'] ?? null);
        $property = (string) ($feature['property'] ?? '');

        if ($effectiveGroupType !== 'climate') {
            return false;
        }

        return \in_array($property, [
            'occupied_heating_setpoint',
            'current_heating_setpoint',
            'occupied_cooling_setpoint'
        ], true);
    }

    /**
     * Erkennt reine Thermometerwerte, die als Symcon-Temperatur-Wertkachel dargestellt werden sollen.
     */
    private function IsThermometerValue(array $feature, ?string $groupType = null): bool
    {
        $effectiveGroupType = $groupType ?? ($feature['group_type'] ?? null);
        $property = (string) ($feature['property'] ?? '');
        $unit = isset($feature['unit']) && \is_string($feature['unit']) ? $feature['unit'] : '';

        if (($feature['type'] ?? '') !== 'numeric') {
            return false;
        }
        if ($effectiveGroupType === 'climate') {
            return false;
        }
        if ($property !== 'temperature') {
            return false;
        }
        if ($unit !== '' && $unit !== '°C') {
            return false;
        }

        return !$this->IsWritableFeature($feature);
    }

    /**
     * Erstellt fuer Cover-Positionswerte die native Symcon-Rollladen-Darstellung.
     */
    protected function BuildShutterFeaturePresentation(array $feature, ?string $groupType = null): ?array
    {
        $effectiveGroupType = $groupType ?? ($feature['group_type'] ?? null);
        $property = (string) ($feature['property'] ?? '');

        if ($effectiveGroupType !== 'cover' || !\in_array($property, ['position', 'position_left', 'position_right'], true)) {
            return null;
        }
        if (($feature['type'] ?? '') !== 'numeric') {
            return null;
        }
        if (!$this->SupportsShutterPresentation()) {
            return null;
        }

        $min = isset($feature['value_min']) ? (float) $feature['value_min'] : 0.0;
        $max = isset($feature['value_max']) ? (float) $feature['value_max'] : 100.0;

        return [
            'PRESENTATION'        => \constant('VARIABLE_PRESENTATION_SHUTTER'),
            'USAGE_TYPE'          => 0,
            'OPEN_OUTSIDE_VALUE'  => $max,
            'CLOSE_INSIDE_VALUE'  => $min,
            'SUN_POSITION'        => 2
        ];
    }

    /**
     * Erstellt fuer reine Temperaturmesswerte die native Symcon-Temperatur-Wertanzeige.
     */
    private function BuildTemperatureValuePresentation(array $feature): ?array
    {
        if (!$this->SupportsValuePresentation()) {
            return null;
        }

        [$min, $max] = $this->GetTemperaturePresentationRange($feature);

        $unit = isset($feature['unit']) && \is_string($feature['unit']) ? $feature['unit'] : '°C';
        return [
            'PRESENTATION'        => \constant('VARIABLE_PRESENTATION_VALUE_PRESENTATION'),
            'ICON'                => 'temperature-half',
            'COLOR'               => -1,
            'PREFIX'              => '',
            'SUFFIX'              => $unit === '' ? ' °C' : ' ' . $unit,
            'USAGE_TYPE'          => 1,
            'PERCENTAGE'          => false,
            'MIN'                 => $min,
            'MAX'                 => $max,
            'THOUSANDS_SEPARATOR' => '',
            'DIGITS'              => isset($feature['value_step']) ? $this->GetDigitsFromStepSize((float) $feature['value_step']) : 1,
            'DECIMAL_SEPARATOR'   => 'Client',
            'INTERVALS_ACTIVE'    => false,
            'INTERVALS'           => '[]'
        ];
    }

    /**
     * Liefert den Temperaturbereich aus dem Expose oder aus dem konfigurierten Fallback.
     */
    private function GetTemperaturePresentationRange(array $feature): array
    {
        if (isset($feature['value_min'], $feature['value_max'])) {
            $min = (float) $feature['value_min'];
            $max = (float) $feature['value_max'];
        } else {
            $min = $this->ReadTemperaturePresentationFallback(self::PROPERTY_TEMPERATURE_PRESENTATION_FALLBACK_MIN, -40.0);
            $max = $this->ReadTemperaturePresentationFallback(self::PROPERTY_TEMPERATURE_PRESENTATION_FALLBACK_MAX, 80.0);
        }

        if ($min > $max) {
            [$min, $max] = [$max, $min];
        }
        if ($min === $max) {
            $max = $min + 1.0;
        }

        return [$min, $max];
    }

    /**
     * Liest Fallback-Grenzen robust, damit bestehende Instanzen beim Modulupdate weiterlaufen.
     */
    private function ReadTemperaturePresentationFallback(string $property, float $default): float
    {
        try {
            return $this->ReadPropertyFloatSafe($property, $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    /** Represents a write-only command as a button rather than an on/off switch. */
    protected function BuildCommandTriggerPresentation(array $feature): ?array
    {
        return $this->BuildWritableEnumerationPresentation($feature, [[
            'Value'      => true,
            'Caption'    => $this->Translate($this->convertLabelToName((string) $feature['property'])),
            'IconActive' => false,
            'IconValue'  => ''
        ]]);
    }

    /**
     * Erstellt fuer Enum-Exposes eine passende native Darstellung.
     *
     * Beschreibbare Enums erhalten die interaktive Aufzaehlung. Reine
     * Statuswerte verwenden dagegen die normale Wertanzeige, weil die
     * Aufzaehlungsdarstellung in Symcon eine Variablenaktion voraussetzt.
     */
    protected function BuildEnumerationPresentation(array $feature): ?array
    {
        if (!isset($feature['values']) || !\is_array($feature['values'])) {
            return null;
        }

        $options = $this->BuildEnumerationPresentationOptions($feature['values']);
        if ($this->IsWritableFeature($feature)) {
            return $this->BuildWritableEnumerationPresentation($feature, $options);
        }

        return $this->BuildReadOnlyEnumerationPresentation($feature, $options);
    }

    /**
     * Erstellt fuer Zigbee2MQTT-Presets eine native Aufzaehlungsdarstellung.
     *
     * Presets werden bewusst nicht mehr als Variablenprofil angelegt. Die
     * Darstellung wird als Modul-Standarddarstellung registriert, damit
     * benutzerdefinierte Darstellungen in Symcon unangetastet bleiben.
     */
    protected function BuildPresetPresentation(array $presets, string $variableType, array $feature): ?array
    {
        if (!$this->SupportsEnumerationPresentation()) {
            return null;
        }

        $options = $this->BuildPresetPresentationOptions($presets, $variableType, $feature);
        if ($options === []) {
            return null;
        }

        // Symcon validiert auch JSON-Optionswerte: 20.0 muss fuer Float erhalten bleiben.
        return [
            'PRESENTATION' => \constant('VARIABLE_PRESENTATION_ENUMERATION'),
            'OPTIONS'      => json_encode($options, JSON_PRESERVE_ZERO_FRACTION),
            'LAYOUT'       => count($options) <= 3 ? 1 : 0,
            'DISPLAY'      => 0,
            'ICON'         => $this->GetEnumerationPresentationIcon($feature)
        ];
    }

    /**
     * Erstellt die Optionsliste fuer Enum-Darstellungen.
     */
    private function BuildEnumerationPresentationOptions(array $values): array
    {
        $options = [];
        foreach ($values as $value) {
            $options[] = [
                'Value'      => (string) $value,
                'Caption'    => $this->CreatePresentationCaption((string) $value),
                'IconActive' => false,
                'IconValue'  => '',
                'Color'      => -1
            ];
        }

        return $options;
    }

    /**
     * Erstellt die Optionsliste fuer Preset-Darstellungen.
     */
    private function BuildPresetPresentationOptions(array $presets, string $variableType, array $feature): array
    {
        $property = (string) ($feature['property'] ?? '');
        if ($property !== '' && isset(self::$presetDefinitions[$property]['values']) && \is_array(self::$presetDefinitions[$property]['values'])) {
            $options = [];
            foreach (self::$presetDefinitions[$property]['values'] as $value => $caption) {
                $options[] = $this->BuildPresetPresentationOption($value, (string) $caption, $variableType);
            }
            return $this->NormalizePresetPresentationOptions($options, $variableType, $feature);
        }

        $options = [];
        foreach ($presets as $preset) {
            if (!\is_array($preset) || !\array_key_exists('value', $preset)) {
                continue;
            }

            $caption = isset($preset['name'])
                ? ucwords(str_replace('_', ' ', (string) $preset['name']))
                : (string) $preset['value'];

            $options[] = $this->BuildPresetPresentationOption($preset['value'], $caption, $variableType);
        }

        return $this->NormalizePresetPresentationOptions($options, $variableType, $feature);
    }

    /**
     * Verhindert doppelte Enum-Werte, ohne gueltige Z2M-Sonderwerte zu veraendern.
     *
     * Kollidierende Optionen innerhalb des Expose-Bereichs werden zwischen ihren
     * benachbarten Stufen interpoliert. Werte ausserhalb des Bereichs, beispielsweise
     * `previous = 65535`, bleiben als eigenstaendige Befehlswerte erhalten.
     */
    private function NormalizePresetPresentationOptions(array $options, string $variableType, array $feature): array
    {
        if ($options === []) {
            return [];
        }

        $hasRange = isset($feature['value_min'], $feature['value_max'])
            && \is_numeric($feature['value_min'])
            && \is_numeric($feature['value_max']);
        if (!$hasRange) {
            return $this->RemoveDuplicatePresetPresentationOptions($options);
        }

        $minimum = (float) $feature['value_min'];
        $maximum = (float) $feature['value_max'];
        if ($maximum <= $minimum) {
            return $this->RemoveDuplicatePresetPresentationOptions($options);
        }

        $rangeOptions = [];
        $rangeIndexes = [];
        foreach ($options as $index => $option) {
            $value = (float) $option['Value'];
            if ($value < $minimum || $value > $maximum) {
                continue;
            }
            $rangeOptions[] = $option;
            $rangeIndexes[] = $index;
        }

        if (!$this->HasDuplicatePresetPresentationValues($rangeOptions)) {
            return $this->RemoveDuplicatePresetPresentationOptions($options);
        }

        $step = isset($feature['value_step']) && \is_numeric($feature['value_step'])
            ? abs((float) $feature['value_step'])
            : ($variableType === 'float' ? 0.0 : 1.0);
        $rangeOptions = $this->InterpolateDuplicatePresetPresentationOptions(
            $rangeOptions,
            $minimum,
            $maximum,
            $step,
            $variableType
        );
        foreach ($rangeIndexes as $rangeIndex => $optionIndex) {
            $options[$optionIndex] = $rangeOptions[$rangeIndex];
        }

        return $this->RemoveDuplicatePresetPresentationOptions($options);
    }

    /**
     * Verteilt aufeinanderfolgende gleiche Presets zwischen den Nachbarwerten.
     */
    private function InterpolateDuplicatePresetPresentationOptions(
        array $options,
        float $minimum,
        float $maximum,
        float $step,
        string $variableType
    ): array {
        $lastIndex = count($options) - 1;
        for ($startIndex = 0; $startIndex <= $lastIndex; $startIndex++) {
            $endIndex = $startIndex;
            while ($endIndex < $lastIndex && $options[$endIndex + 1]['Value'] === $options[$startIndex]['Value']) {
                $endIndex++;
            }
            if ($endIndex === $startIndex) {
                continue;
            }

            $runLength = $endIndex - $startIndex + 1;
            $lowerValue = $startIndex > 0 ? (float) $options[$startIndex - 1]['Value'] : $minimum;
            $upperValue = $endIndex < $lastIndex ? (float) $options[$endIndex + 1]['Value'] : $maximum;

            for ($runIndex = 0; $runIndex < $runLength; $runIndex++) {
                if ($startIndex === 0 && $endIndex === $lastIndex) {
                    $divisor = max(1, $runLength - 1);
                    $position = $runIndex;
                } elseif ($startIndex === 0) {
                    $divisor = $runLength;
                    $position = $runIndex;
                } elseif ($endIndex === $lastIndex) {
                    $divisor = $runLength;
                    $position = $runIndex + 1;
                } else {
                    $divisor = $runLength + 1;
                    $position = $runIndex + 1;
                }

                $value = $lowerValue + (($upperValue - $lowerValue) * $position / $divisor);
                if ($step > 0.0 && $value > $minimum && $value < $maximum) {
                    $value = $minimum + round(($value - $minimum) / $step) * $step;
                }
                $options[$startIndex + $runIndex]['Value'] = $this->NormalizePresetPresentationValue($value, $variableType);
            }

            $startIndex = $endIndex;
        }

        return $options;
    }

    /**
     * Entfernt doppelte Werte, da Symcon diese in Aufzaehlungen nicht akzeptiert.
     */
    private function RemoveDuplicatePresetPresentationOptions(array $options): array
    {
        $uniqueOptions = [];
        $knownValues = [];
        foreach ($options as $option) {
            $valueKey = \gettype($option['Value']) . ':' . (string) $option['Value'];
            if (isset($knownValues[$valueKey])) {
                continue;
            }
            $knownValues[$valueKey] = true;
            $uniqueOptions[] = $option;
        }
        return $uniqueOptions;
    }

    /**
     * Prueft die Optionsliste auf doppelte Werte.
     */
    private function HasDuplicatePresetPresentationValues(array $options): bool
    {
        return count($this->RemoveDuplicatePresetPresentationOptions($options)) !== count($options);
    }

    /**
     * Normalisiert einen berechneten Preset-Wert auf den Variablentyp.
     */
    private function NormalizePresetPresentationValue(float $value, string $variableType): int|float
    {
        return $variableType === 'float' ? $value : (int) round($value);
    }

    /**
     * Normalisiert einen einzelnen Preset-Wert fuer die native Darstellung.
     */
    private function BuildPresetPresentationOption(mixed $value, string $caption, string $variableType): array
    {
        $this->isValueInLocaleJson($caption, 'value');

        return [
            'Value'      => $variableType === 'float' ? (float) $value : (int) $value,
            'Caption'    => $this->Translate($caption),
            'IconActive' => false,
            'IconValue'  => '',
            'Color'      => -1
        ];
    }

    /**
     * Erstellt fuer beschreibbare Enums die interaktive Aufzaehlung.
     */
    private function BuildWritableEnumerationPresentation(array $feature, array $options): ?array
    {
        if (!$this->SupportsEnumerationPresentation()) {
            return null;
        }

        return [
            'PRESENTATION' => \constant('VARIABLE_PRESENTATION_ENUMERATION'),
            'OPTIONS'      => json_encode($options),
            'LAYOUT'       => count($options) <= 3 ? 1 : 0,
            'DISPLAY'      => 0,
            'ICON'         => $this->GetEnumerationPresentationIcon($feature)
        ];
    }

    /**
     * Erstellt fuer nicht beschreibbare Enums eine reine Wertanzeige.
     */
    private function BuildReadOnlyEnumerationPresentation(array $feature, array $options): ?array
    {
        if (!$this->SupportsValuePresentation()) {
            return null;
        }

        $valueOptions = array_map(static fn (array $option): array => [
            'Value'       => $option['Value'],
            'Caption'     => $option['Caption'],
            'IconActive'  => $option['IconActive'],
            'IconValue'   => $option['IconValue'],
            'ColorActive' => false,
            'ColorValue'  => -1
        ], $options);

        return [
            'PRESENTATION' => \constant('VARIABLE_PRESENTATION_VALUE_PRESENTATION'),
            'ICON'         => $this->GetEnumerationPresentationIcon($feature),
            'COLOR'        => -1,
            'PREFIX'       => '',
            'SUFFIX'       => '',
            'OPTIONS'      => json_encode($valueOptions)
        ];
    }

    /** Returns a light-specific switch role, or null for devices without a light expose. */
    protected function GetLightBinaryUsage(array $feature): ?int
    {
        $hasLight = false;
        $stateProperties = [];
        $exposes = $this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES);
        // Retain the container context when restoring a catalog entry on its own.
        if (($feature['group_type'] ?? '') === 'light') {
            $exposes[] = ['type' => 'light', 'features' => [$feature]];
        }
        foreach ($exposes as $expose) {
            if (!\is_array($expose) || ($expose['type'] ?? '') !== 'light') {
                continue;
            }
            $hasLight = true;
            foreach ($expose['features'] ?? [] as $candidate) {
                if (!\is_array($candidate) || ($candidate['type'] ?? '') !== 'binary') {
                    continue;
                }
                $property = (string) ($candidate['property'] ?? $candidate['name'] ?? '');
                $name = (string) ($candidate['name'] ?? $property);
                $endpoint = (string) ($candidate['endpoint'] ?? $expose['endpoint'] ?? '');
                if ($property !== '' && ($name === 'state' || $property === 'state'
                    || ($endpoint !== '' && $property === 'state_' . $endpoint))) {
                    $stateProperties[] = $property;
                }
            }
        }
        if (!$hasLight) {
            return null;
        }
        return \in_array((string) ($feature['property'] ?? ''), $stateProperties, true) ? 0 : 2;
    }

    /**
     * Erstellt eine native Darstellung fuer Binary-Exposes.
     */
    protected function BuildBinaryFeaturePresentation(array $feature, string $profileName = ''): ?array
    {
        if (!$this->IsWritableFeature($feature)) {
            return $this->BuildBinaryValuePresentation($feature);
        }
        if (!$this->SupportsSwitchPresentation()) {
            return null;
        }

        return [
            'PRESENTATION'     => \constant('VARIABLE_PRESENTATION_SWITCH'),
            'USE_ICON_FALSE'   => true,
            'ICON_TRUE'        => $this->GetBinaryPresentationIcon($feature, true),
            'ICON_FALSE'       => $this->GetBinaryPresentationIcon($feature, false),
            'GLOW_COLOR'       => $this->GetBinaryGlowColor($feature),
            'GLOW_INTENSITY'   => 60,
            'USAGE_TYPE'       => $this->GetLightBinaryUsage($feature) ?? 0
        ];
    }

    /**
     * Erstellt fuer nicht beschreibbare Binary-Exposes eine reine Wertanzeige.
     */
    private function BuildBinaryValuePresentation(array $feature): ?array
    {
        if (!$this->SupportsValuePresentation()) {
            return null;
        }

        return [
            'PRESENTATION' => \constant('VARIABLE_PRESENTATION_VALUE_PRESENTATION'),
            'ICON'         => $this->GetBinaryPresentationIcon($feature, true),
            'COLOR'        => -1,
            'PREFIX'       => '',
            'SUFFIX'       => '',
            'OPTIONS'      => json_encode($this->BuildBinaryPresentationOptions($feature))
        ];
    }

    /**
     * Erstellt die Optionsliste fuer Binary-Wertanzeigen.
     */
    private function BuildBinaryPresentationOptions(array $feature): array
    {
        return [
            [
                'Value'       => false,
                'Caption'     => $this->Translate($this->GetBinaryPresentationCaption($feature['value_off'] ?? false, 'Off')),
                'IconActive'  => false,
                'IconValue'   => '',
                'ColorActive' => false,
                'ColorValue'  => -1
            ],
            [
                'Value'       => true,
                'Caption'     => $this->Translate($this->GetBinaryPresentationCaption($feature['value_on'] ?? true, 'On')),
                'IconActive'  => false,
                'IconValue'   => '',
                'ColorActive' => false,
                'ColorValue'  => -1
            ]
        ];
    }

    /**
     * Normalisiert Binary-Beschriftungen.
     */
    private function GetBinaryPresentationCaption(mixed $value, string $fallback): string
    {
        if (\is_bool($value)) {
            return $fallback;
        }

        $caption = trim((string) $value);
        if ($caption === '') {
            return $fallback;
        }

        return $this->CreatePresentationCaption($caption);
    }

    /**
     * Erstellt die native Wertanzeige fuer die Verfuegbarkeitsvariable.
     */
    protected function BuildDeviceStatusPresentation(): ?array
    {
        if (!$this->SupportsValuePresentation()) {
            return null;
        }

        return [
            'PRESENTATION' => \constant('VARIABLE_PRESENTATION_VALUE_PRESENTATION'),
            'ICON'         => 'chart-network',
            'COLOR'        => -1,
            'PREFIX'       => '',
            'SUFFIX'       => '',
            'OPTIONS'      => json_encode([
                [
                    'Value'      => false,
                    'Caption'    => $this->Translate('Offline'),
                    'IconActive' => false,
                    'IconValue'  => '',
                    'ColorActive' => true,
                    'ColorValue'  => 0xFF0000
                ],
                [
                    'Value'      => true,
                    'Caption'    => $this->Translate('Online'),
                    'IconActive' => false,
                    'IconValue'  => '',
                    'ColorActive' => true,
                    'ColorValue'  => 0x00FF00
                ]
            ])
        ];
    }

    /**
     * Prueft, ob ein Expose durch den Anwender beschreibbar ist.
     */
    private function IsWritableFeature(array $feature): bool
    {
        return isset($feature['access']) && (((int) $feature['access'] & 2) === 2);
    }

    /**
     * Erkennt die echte Licht-Helligkeit, nicht andere *_brightness-Konfigurationswerte.
     */
    private function IsBrightnessFeature(array $feature): bool
    {
        $property = \strtolower((string) ($feature['property'] ?? $feature['name'] ?? ''));
        return $property === 'brightness';
    }

    /**
     * Erkennt einfache ON/OFF- und true/false-Schalter ohne semantisches Sonderprofil.
     */
    private function IsStandardBinaryPresentationFeature(array $feature): bool
    {
        if (!isset($feature['value_on'], $feature['value_off'])) {
            return true;
        }

        $valueOn = $feature['value_on'];
        $valueOff = $feature['value_off'];

        if (\is_bool($valueOn) && \is_bool($valueOff)) {
            return $valueOn !== $valueOff;
        }
        if (!\is_string($valueOn) || !\is_string($valueOff)) {
            return false;
        }

        $normalizedOn = strtoupper($valueOn);
        $normalizedOff = strtoupper($valueOff);

        return ($normalizedOn === 'ON' && $normalizedOff === 'OFF')
            || ($normalizedOn === 'TRUE' && $normalizedOff === 'FALSE');
    }

    /**
     * Prueft, ob die laufende Symcon-Version moderne Variablendarstellungen unterstuetzt.
     */
    private function SupportsCustomPresentation(): bool
    {
        return \defined('VARIABLE_PRESENTATION_SLIDER');
    }

    /**
     * Prueft, ob Aufzaehlungs-Darstellungen verfuegbar sind.
     */
    private function SupportsEnumerationPresentation(): bool
    {
        return \defined('VARIABLE_PRESENTATION_ENUMERATION');
    }

    /**
     * Prueft, ob Schalter-Darstellungen verfuegbar sind.
     */
    private function SupportsSwitchPresentation(): bool
    {
        return \defined('VARIABLE_PRESENTATION_SWITCH');
    }

    /**
     * Prueft, ob Wertanzeige-Darstellungen verfuegbar sind.
     */
    private function SupportsValuePresentation(): bool
    {
        return \defined('VARIABLE_PRESENTATION_VALUE_PRESENTATION');
    }

    /**
     * Prueft, ob Rollladen-Darstellungen verfuegbar sind.
     */
    private function SupportsShutterPresentation(): bool
    {
        return \defined('VARIABLE_PRESENTATION_SHUTTER');
    }

    /**
     * Prueft, ob Dauerdarstellungen verfuegbar sind.
     */
    private function SupportsDurationPresentation(): bool
    {
        return \defined('VARIABLE_PRESENTATION_DURATION');
    }

    /**
     * Prueft, ob Datum/Uhrzeit-Darstellungen verfuegbar sind.
     */
    private function SupportsDateTimePresentation(): bool
    {
        return \defined('VARIABLE_PRESENTATION_DATE_TIME');
    }

    /**
     * Prueft, ob Textbox-Darstellungen verfuegbar sind.
     */
    private function SupportsValueInputPresentation(): bool
    {
        return \defined('VARIABLE_PRESENTATION_VALUE_INPUT');
    }

    /**
     * Ermittelt Nachkommastellen aus der Schrittweite.
     */
    private function GetDigitsFromStepSize(float $stepSize): int
    {
        $stepText = rtrim(rtrim(sprintf('%.6F', $stepSize), '0'), '.');
        $decimalPosition = strpos($stepText, '.');

        if ($decimalPosition === false) {
            return 0;
        }

        return strlen($stepText) - $decimalPosition - 1;
    }

    /**
     * Ermittelt ein Standard-Icon fuer numerische Darstellungen.
     */
    private function GetNumericPresentationIcon(array $feature): string
    {
        $property = $feature['property'] ?? '';
        $unit = $feature['unit'] ?? '';

        if ($unit === '°C') {
            return 'temperature-half';
        }

        if ($unit === '%') {
            return 'gauge';
        }

        if ($unit === 's') {
            return 'clock';
        }

        if (strpos((string) $property, 'brightness') !== false) {
            return 'sun';
        }

        return '';
    }

    /**
     * Ermittelt ein Standard-Icon fuer Enum-Darstellungen.
     */
    private function GetEnumerationPresentationIcon(array $feature): string
    {
        $property = (string) ($feature['property'] ?? '');

        if (strpos($property, 'mode') !== false) {
            return 'bars';
        }

        if (strpos($property, 'orientation') !== false) {
            return 'rotate-cw';
        }

        return 'list';
    }

    /**
     * Ermittelt Icons fuer Standard-Schalter.
     */
    private function GetBinaryPresentationIcon(array $feature, bool $active): string
    {
        $property = (string) ($feature['property'] ?? '');

        if (strpos($property, 'boost') !== false || strpos($property, 'heating') !== false) {
            return 'flame';
        }

        return 'power-off';
    }

    /**
     * Ermittelt die aktive Leuchtfarbe fuer Standard-Schalter.
     */
    private function GetBinaryGlowColor(array $feature): int
    {
        $property = (string) ($feature['property'] ?? '');

        if (strpos($property, 'boost') !== false || strpos($property, 'heating') !== false) {
            return 0xFF8A00;
        }

        return 0x00C853;
    }

    protected static function PresentationCaptionKey(string $value): string
    {
        return ucwords(str_replace('_', ' ', $value));
    }

    /**
     * Erstellt und uebersetzt eine lesbare Beschriftung aus einem Expose-Wert.
     *
     * Fehlende Uebersetzungen werden wie bei den frueheren Enum-Profilen fuer
     * die Diagnose in der Geraete- und Gruppenkonfiguration gesammelt.
     */
    private function CreatePresentationCaption(string $value): string
    {
        $caption = self::PresentationCaptionKey($value);
        $this->isValueInLocaleJson($caption, 'value');

        return $this->Translate($caption);
    }

    /**
     * Erstellt einen benutzerdefinierten Farbtemperaturverlauf fuer den konkreten Kelvin-Bereich.
     */
    private function CreateColorTemperatureGradient(int $minKelvin, int $maxKelvin): string
    {
        $anchors = [
            ['Value' => 2200, 'Color' => 0xFFB36B],
            ['Value' => 2700, 'Color' => 0xFFD19A],
            ['Value' => 3000, 'Color' => 0xFFE1B8],
            ['Value' => 3500, 'Color' => 0xFFF0D6],
            ['Value' => 4000, 'Color' => 0xFFF8EB],
            ['Value' => 4500, 'Color' => 0xF4FAFF],
            ['Value' => 5000, 'Color' => 0xE6F3FF],
            ['Value' => 6500, 'Color' => 0xD6ECFF]
        ];

        $gradient = [];
        foreach ($anchors as $anchor) {
            if ($anchor['Value'] >= $minKelvin && $anchor['Value'] <= $maxKelvin) {
                $gradient[] = $anchor;
            }
        }

        if (empty($gradient) || $gradient[0]['Value'] !== $minKelvin) {
            array_unshift($gradient, [
                'Value' => $minKelvin,
                'Color' => $this->InterpolateColorTemperatureColor($minKelvin, $anchors)
            ]);
        }

        $lastIndex = count($gradient) - 1;
        if ($gradient[$lastIndex]['Value'] !== $maxKelvin) {
            $gradient[] = [
                'Value' => $maxKelvin,
                'Color' => $this->InterpolateColorTemperatureColor($maxKelvin, $anchors)
            ];
        }

        return json_encode($gradient);
    }

    /**
     * Interpoliert die Farbe zwischen den bekannten Farbtemperatur-Ankerpunkten.
     */
    private function InterpolateColorTemperatureColor(int $kelvin, array $anchors): int
    {
        if ($kelvin <= $anchors[0]['Value']) {
            return $anchors[0]['Color'];
        }

        $lastIndex = count($anchors) - 1;
        if ($kelvin >= $anchors[$lastIndex]['Value']) {
            return $anchors[$lastIndex]['Color'];
        }

        for ($i = 1; $i <= $lastIndex; $i++) {
            if ($kelvin > $anchors[$i]['Value']) {
                continue;
            }

            $lower = $anchors[$i - 1];
            $upper = $anchors[$i];
            $factor = ($kelvin - $lower['Value']) / ($upper['Value'] - $lower['Value']);

            return $this->InterpolateHexColor($lower['Color'], $upper['Color'], $factor);
        }

        return $anchors[$lastIndex]['Color'];
    }

    /**
     * Interpoliert zwei SelectColor-Hexwerte.
     */
    private function InterpolateHexColor(int $fromColor, int $toColor, float $factor): int
    {
        $fromR = ($fromColor >> 16) & 0xFF;
        $fromG = ($fromColor >> 8) & 0xFF;
        $fromB = $fromColor & 0xFF;

        $toR = ($toColor >> 16) & 0xFF;
        $toG = ($toColor >> 8) & 0xFF;
        $toB = $toColor & 0xFF;

        $red = (int) round($fromR + (($toR - $fromR) * $factor));
        $green = (int) round($fromG + (($toG - $fromG) * $factor));
        $blue = (int) round($fromB + (($toB - $fromB) * $factor));

        return ($red << 16) | ($green << 8) | $blue;
    }
}

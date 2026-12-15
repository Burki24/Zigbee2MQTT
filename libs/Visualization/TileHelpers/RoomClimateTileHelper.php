<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/**
 * Stellt die Messwerte und Anzeigeskalen fuer die Raumklima-Kachel bereit.
 */
trait RoomClimateTileHelper
{
    private const ROOM_CLIMATE_LABELS = [
        'co2'         => 'CO₂',
        'temperature' => 'Temperature',
        'humidity'    => 'Relative humidity',
        'air_quality' => 'Air Quality'
    ];

    protected function ShouldUseRoomClimateTile(): bool
    {
        return $this->GetRoomClimateVariableID('co2') !== false
            || $this->GetRoomClimateVariableID('air_quality') !== false;
    }

    protected function BuildRoomClimatePrimaryOptions(): array
    {
        $options = [['caption' => $this->Translate('Automatic'), 'value' => '']];
        foreach (self::ROOM_CLIMATE_LABELS as $ident => $label) {
            if ($this->GetRoomClimateVariableID($ident) !== false) {
                $options[] = ['caption' => $this->Translate($label), 'value' => $ident];
            }
        }

        return $options;
    }

    protected function BuildRoomClimateTileData(): array
    {
        $values = [];
        foreach (self::ROOM_CLIMATE_LABELS as $ident => $label) {
            $variableID = $this->GetRoomClimateVariableID($ident);
            if ($variableID === false) {
                continue;
            }

            $value = null;
            if (IPS_GetVariable($variableID)['VariableUpdated'] > 0) {
                $value = $this->ReadRoomClimateValue($ident, $variableID);
            }

            [$unit, $range] = match ($ident) {
                'co2'         => ['ppm', [0, 2000]],
                'temperature' => ['°C', $this->GetSensorTileTemperatureRange($this->FindSensorTileFeature($ident))],
                'humidity'    => ['%', [0, 100]],
                default       => ['', null]
            };
            $values[$ident] = [
                'label' => $this->Translate($label),
                'value' => $value,
                'unit'  => $unit,
                'range' => $range
            ];
        }

        $preferred = $this->ReadPropertyStringSafe(self::PROPERTY_ROOM_CLIMATE_PRIMARY, '');
        $primary = match (true) {
            isset($values[$preferred])    => $preferred,
            isset($values['co2'])         => 'co2',
            isset($values['air_quality']) => 'air_quality',
            default                       => array_key_first($values)
        };

        return [
            'type'          => 'roomClimate',
            'name'          => IPS_GetName($this->InstanceID),
            'locale'        => str_replace('_', '-', IPS_GetSystemLanguage()),
            'secondary'     => $this->Translate('Other measurements'),
            'selectPrimary' => $this->Translate('Show as primary value'),
            'primary'       => $primary,
            'values'        => $values
        ];
    }

    protected function UpdateRoomClimateTileValue(): void
    {
        $this->UpdateCustomTileVisualizationValue(json_encode(
            $this->BuildRoomClimateTileData(),
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        ));
    }

    protected function UpdateRoomClimateTileValueIfRelevant(string $ident): void
    {
        if (isset(self::ROOM_CLIMATE_LABELS[$ident])) {
            $this->ScheduleStateTileUpdate($this->UpdateRoomClimateTileValue(...));
        }
    }

    private function GetRoomClimateVariableID(string $ident): int|false
    {
        $variableID = $this->GetObjectIDByIdent($ident);
        return $variableID !== false && IPS_VariableExists($variableID) ? $variableID : false;
    }

    private function ReadRoomClimateValue(string $ident, int $variableID): string|float|null
    {
        $value = GetValue($variableID);
        if ($ident === 'air_quality') {
            $text = trim($this->GetValueFormattedSafe($variableID) ?? (string) $value);
            return $text === '' ? null : $this->Translate(ucwords(str_replace('_', ' ', $text)));
        }

        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }
}

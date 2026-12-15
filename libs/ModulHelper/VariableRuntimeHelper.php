<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/**
 * Kapselt die Symcon-Laufzeitoperationen fuer Modulvariablen.
 */
trait VariableRuntimeHelper
{
    /** @var array<string, true>|null Idents, die bei der Bridge-Aktualisierung erhalten bleiben. */
    protected ?array $preservedVariableIdents = null;
    /** @var array|null Leeres Array vor der ersten Kachelprüfung, null außerhalb einer Meldung. */
    private ?array $payloadTile = null;

    /**
     * Bereinigt bei Bedarf eine verwaiste Registrierung und registriert eine boolesche Variable.
     */
    protected function RegisterVariableBoolean(string $Ident, string $Name, string|array $ProfileOrPresentation = '', int $Position = 0): bool
    {
        if (isset($this->preservedVariableIdents[$Ident])) {
            return true;
        }
        $this->PrepareVariableRegistration($Ident);
        return parent::RegisterVariableBoolean($Ident, $Name, $ProfileOrPresentation, $Position);
    }

    /**
     * Bereinigt bei Bedarf eine verwaiste Registrierung und registriert eine Integer-Variable.
     */
    protected function RegisterVariableInteger(string $Ident, string $Name, string|array $ProfileOrPresentation = '', int $Position = 0): bool
    {
        if (isset($this->preservedVariableIdents[$Ident])) {
            return true;
        }
        $this->PrepareVariableRegistration($Ident);
        $ProfileOrPresentation = $this->NormalizeNumericPresentationParameters($ProfileOrPresentation, VARIABLETYPE_INTEGER);
        return parent::RegisterVariableInteger($Ident, $Name, $ProfileOrPresentation, $Position);
    }

    /**
     * Bereinigt bei Bedarf eine verwaiste Registrierung und registriert eine Float-Variable.
     */
    protected function RegisterVariableFloat(string $Ident, string $Name, string|array $ProfileOrPresentation = '', int $Position = 0): bool
    {
        if (isset($this->preservedVariableIdents[$Ident])) {
            return true;
        }
        $this->PrepareVariableRegistration($Ident);
        $ProfileOrPresentation = $this->NormalizeNumericPresentationParameters($ProfileOrPresentation, VARIABLETYPE_FLOAT);
        return parent::RegisterVariableFloat($Ident, $Name, $ProfileOrPresentation, $Position);
    }

    /**
     * Bereinigt bei Bedarf eine verwaiste Registrierung und registriert eine String-Variable.
     */
    protected function RegisterVariableString(string $Ident, string $Name, string|array $ProfileOrPresentation = '', int $Position = 0): bool
    {
        if (isset($this->preservedVariableIdents[$Ident])) {
            return true;
        }
        $this->PrepareVariableRegistration($Ident);
        return parent::RegisterVariableString($Ident, $Name, $ProfileOrPresentation, $Position);
    }

    /**
     * Symcon 9.1 validiert variableType-Parameter gegen den registrierten Typ.
     * Erst hier steht dieser auch fuer Spezialzuordnungen und Payloadwerte fest.
     * Nur Modul-Darstellungsgrenzen werden angepasst, keine Variablenwerte,
     * Profilnamen oder benutzerdefinierten Darstellungen.
     */
    private function NormalizeNumericPresentationParameters(string|array $presentation, int $variableType): string|array
    {
        if (!\is_array($presentation)) {
            return $presentation;
        }

        foreach (['MIN', 'MAX', 'STEP_SIZE', 'OPEN_OUTSIDE_VALUE', 'CLOSE_INSIDE_VALUE'] as $parameter) {
            if (isset($presentation[$parameter]) && (\is_int($presentation[$parameter]) || \is_float($presentation[$parameter]))) {
                $presentation[$parameter] = $variableType === VARIABLETYPE_INTEGER
                    ? (int) $presentation[$parameter]
                    : (float) $presentation[$parameter];
            }
        }

        return $presentation;
    }

    /**
     * Aktualisiert ausschliesslich die aktuell ausgewaehlte HTML-SDK-Kachel.
     *
     * Die Reihenfolge muss der Auswahl in Device::GetVisualizationTileDefinition()
     * entsprechen. Andernfalls kann eine weitere kompatible Kachel ihren anders
     * aufgebauten Datensatz an dieselbe Visualisierung senden und deren Zustand
     * ueberschreiben.
     */
    private function UpdateCustomTileValuesIfRelevant(string $ident): void
    {
        // Die Fenstergriff-Erkennung kann vom gerade geschriebenen Positionswert abhängen.
        if ($ident === 'position' && $this->payloadTile !== null) {
            $this->payloadTile = [];
        }
        if ($this->payloadTile === null || $this->payloadTile === []) {
            $tile = match (true) {
                $this->ShouldForceSensorTile()      => 'sensor',
                $this->ShouldUseHeatingTile()       => 'heating',
                $this->ShouldUseMeteredSwitchTile() => 'switch',
                $this->ShouldUseWindowHandleTile()  => 'window',
                $this->ShouldUseSecurityTile()      => 'security',
                $this->ShouldUseActionTile()        => 'action',
                $this->ShouldUseRoomClimateTile()   => 'climate',
                $this->ShouldUseSensorTile()        => 'sensor',
                default                             => ''
            };
            if ($this->payloadTile !== null) {
                $this->payloadTile = ['type' => $tile];
                if ($tile === 'action') {
                    $this->payloadTile['idents'] = array_fill_keys($this->GetActionTileIdents(), true);
                }
            }
        } else {
            $tile = $this->payloadTile['type'];
        }

        // Nur die Zuordnung puffern. Relevante Werte und Aktionen sofort weitergeben.
        if ($tile === 'action' && $this->payloadTile !== null && !isset($this->payloadTile['idents'][$ident])) {
            return;
        }
        match ($tile) {
            'sensor'   => $this->UpdateSensorTileValueIfRelevant($ident),
            'heating'  => $this->UpdateHeatingTileValueIfRelevant($ident),
            'switch'   => $this->UpdateMeteredSwitchTileValueIfRelevant($ident),
            'window'   => $this->UpdateWindowHandleTileValueIfRelevant($ident),
            'security' => $this->UpdateSecurityTileValueIfRelevant($ident),
            'action'   => $this->UpdateActionTileValueIfRelevant($ident),
            'climate'  => $this->UpdateRoomClimateTileValueIfRelevant($ident),
            default    => null
        };
    }

    /**
     * Setzt einen Variablenwert module-strict-konform.
     */
    private function SetModuleValue(string $ident, int $variableID, mixed $value): bool
    {
        if (\defined('PHPUNIT_TESTSUITE') && \constant('PHPUNIT_TESTSUITE')) {
            \SetValue($variableID, $value);
            return true;
        }

        set_error_handler(static function (): bool
        {
            return true;
        });
        try {
            return parent::SetValue($ident, $value);
        } catch (\Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * IPSModuleStrict deklariert GetIDForIdent() als int. Für Existenzprüfungen
     * nutzen wir die globale Funktion, weil sie bei fehlendem Ident false liefern darf.
     */
    private function GetObjectIDByIdent(string $ident): int|false
    {
        return @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
    }

    /**
     * Entfernt verwaiste interne Variablenregistrierungen vor einer Neuanlage.
     *
     * Bei Modul-Updates kann Symcon noch eine alte Maintained-Variable kennen,
     * obwohl das Objekt bereits geloescht wurde. Ein RegisterVariable*-Aufruf
     * wuerde dann mit "Variable #... existiert nicht" abbrechen.
     */
    private function PrepareVariableRegistration(string $ident): void
    {
        if ($this->payloadTile !== null) {
            $this->payloadTile = [];
        }
        if ($this->GetObjectIDByIdent($ident) !== false) {
            return;
        }

        set_error_handler(static function (): bool
        {
            return true;
        });
        try {
            parent::UnregisterVariable($ident);
        } catch (\Throwable $exception) {
            $this->SendDebug(__FUNCTION__, 'Verwaiste Variablenregistrierung konnte nicht bereinigt werden: ' . $exception->getMessage(), 0);
        } finally {
            restore_error_handler();
        }
    }

}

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
    /** @var array<string, \Closure> Nur die passende Kachel darf den Endzustand senden. */
    private array $pendingTileUpdates = [];
    /** @var array<string, int|false>|null Auch fehlende Idents nur bis zur nächsten Registrierung merken. */
    private ?array $payloadVariableIDs = null;
    private ?array $payloadKnownVariables = null;
    /** @var array|null Gilt nur für den nächsten SetValue-Aufruf derselben Variable. */
    private ?array $payloadWriteVariable = null;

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

    /** Beim initialen Kachelaufbau gelten Treffer und Fehltreffer nur für diesen Aufruf. */
    protected function WithTileMetadata(\Closure $operation): mixed
    {
        $ownsCache = $this->payloadVariableIDs === null;
        $this->payloadVariableIDs ??= [];
        try {
            return $this->WithVariableMetadata($operation);
        } finally {
            if ($ownsCache) {
                $this->payloadVariableIDs = null;
                $this->payloadKnownVariables = null;
            }
        }
    }

    /** Gemeinsame Priorität für HTML-Vorlage und laufende Aktualisierungen. */
    protected function GetCustomTileType(): string
    {
        return match (true) {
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

    private function UpdateCustomTileValuesIfRelevant(string $ident): void
    {
        if (!method_exists($this, 'GetVisualizationTile')) {
            return;
        }

        // Die Fenstergriff-Erkennung kann vom gerade geschriebenen Positionswert abhängen.
        if ($ident === 'position' && $this->payloadTile !== null) {
            $this->payloadTile = [];
        }
        if (!isset($this->payloadTile['type'])) {
            $tile = $this->GetCustomTileType();
            if ($this->payloadTile !== null) {
                $this->payloadTile['type'] = $tile;
                if ($tile === 'action') {
                    $this->payloadTile['idents'] = array_fill_keys($this->GetActionTileIdents(), true);
                }
            }
        } else {
            $tile = $this->payloadTile['type'];
        }

        // Aktionen sofort senden. Die Zustandskachel liest am Ende alle aktuellen Werte.
        if (isset($this->pendingTileUpdates[$tile])) {
            return;
        }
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

    private function ScheduleStateTileUpdate(\Closure $update): void
    {
        if ($this->payloadTile === null) {
            $update();
            return;
        }
        $this->pendingTileUpdates[$this->payloadTile['type']] = $update;
    }

    /**
     * Setzt einen Variablenwert module-strict-konform.
     */
    private function SetModuleValue(string $ident, int $variableID, mixed $value): bool
    {
        if ($this instanceof \Zigbee2MQTTDevice && str_ends_with($ident, '_report_status')
            && $value !== 'unknown' && !$this->CanPublishListStatus()) {
            return false;
        }
        if (\defined('PHPUNIT_TESTSUITE') && \constant('PHPUNIT_TESTSUITE')) {
            \SetValue($variableID, $value);
            return true;
        }

        set_error_handler(static function (): bool
        {
            return true;
        });
        try {
            $written = parent::SetValue($ident, $value);
        } catch (\Throwable $exception) {
            $written = false;
        } finally {
            restore_error_handler();
        }
        if (!$written) {
            $this->SendDebug(
                __FUNCTION__,
                'Schreiben fehlgeschlagen: ' . $ident . ' (ID: ' . $variableID . ')' . (isset($exception) ? ' | ' . $exception::class : ''),
                0
            );
        }
        return $written;
    }

    /**
     * IPSModuleStrict deklariert GetIDForIdent() als int. Für Existenzprüfungen
     * nutzen wir die globale Funktion, weil sie bei fehlendem Ident false liefern darf.
     */
    private function GetObjectIDByIdent(string $ident): int|false
    {
        if ($this->payloadVariableIDs !== null) {
            return $this->payloadVariableIDs[$ident] ??= @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        }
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
        $this->payloadWriteVariable = null;
        unset($this->payloadVariableIDs[$ident]);
        if (@IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false) {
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

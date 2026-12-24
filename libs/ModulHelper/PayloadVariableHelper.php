<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/**
 * Dynamische Registrierung und Aktualisierung von Payload-Variablen.
 */
trait PayloadVariableHelper
{
    /**
     * getOrRegisterVariable
     *
     * Holt oder registriert eine Variable basierend auf dem Identifikator.
     *
     * Diese Methode prüft, ob eine Variable mit dem angegebenen Identifikator existiert. Wenn nicht,
     * wird die Variable registriert und die ID der neu registrierten Variable zurückgegeben.
     *
     * @param string $ident Der Identifikator der Variable.
     * @param array|null $variableProps Die Eigenschaften der Variable, die registriert werden sollen, falls sie nicht existiert.
     * @param string|null $formattedLabel Das formatierte Label der Variable, falls vorhanden.
     *
     * @return ?int Die ID der Variable oder NULL, wenn die Registrierung fehlschlägt.
     *
     * @see \Zigbee2MQTT\ModulBase::registerVariable()
     * @see \IPSModule::GetBuffer()
     * @see \IPSModule::SendDebug()
     * @see \IPSModule::GetIDForIdent()
     */
    protected function getOrRegisterVariable(string $ident, ?array $variableProps = null, ?string $formattedLabel = null): ?int
    {
        // Während Migration keine Variablen erstellen
        if ($this->BUFFER_PROCESSING_MIGRATION) {
            return null;
        }

        $variableID = $this->GetObjectIDByIdent($ident);
        if (!$variableID && $variableProps !== null) {
            if (!$this->CanCreateVariable($ident, $variableProps, 'payload')) {
                return null;
            }
            $this->SendDebug(__FUNCTION__, 'Variable nicht gefunden, Registrierung: ' . $ident, 0);
            $this->registerVariable($variableProps, $formattedLabel);
            $variableID = $this->GetObjectIDByIdent($ident);
            if (!$variableID) {
                $this->SendDebug(__FUNCTION__, 'Fehler beim Registrieren der Variable: ' . $ident, 0);
                return null;
            }
        }
        $this->SendDebug(__FUNCTION__, 'Variable gefunden: ' . $ident . ' (ID: ' . $variableID . ')', 0);
        return $variableID;
    }

    protected function GetDynamicPayloadFeature(string $ident): ?array
    {
        return null;
    }

    /** JSON ohne skalare Umrechnung oder Ersetzung durch Profilassoziationen schreiben. */
    protected function WriteListSnapshot(string $path, int $id, string $json): bool
    {
        return $this->SetModuleValue($path, $id, $json);
    }

    /**
     * processVariable
     *
     * Verarbeitet eine einzelne Variable mit ihrem Wert.
     *
     * Diese Methode wird aufgerufen, um eine einzelne Variable aus dem empfangenen Payload zu verarbeiten.
     * Sie prüft, ob die Variable bekannt ist, registriert sie gegebenenfalls und setzt den Wert.
     *
     * @param string $key Der Schlüssel im empfangenen Payload.
     * @param mixed $value Der Wert, der mit dem Schlüssel verbunden ist.
     *
     * @return void
     *
     * @see \Zigbee2MQTT\ModulBase::SetValue()
     * @see \Zigbee2MQTT\ModulBase::processSpecialVariable()
     * @see \Zigbee2MQTT\ModulBase::getOrRegisterVariable()
     * @see \Zigbee2MQTT\ModulBase::handleColorVariable()
     * @see \Zigbee2MQTT\ModulBase::VoltageInVolts()
     * @see \Zigbee2MQTT\ModulBase::getKnownVariables()
     * @see \IPSModule::SendDebug()
     * @see \IPSModule::GetIDForIdent()
     * @see strtolower()
     * @see is_array()
     * @see strpos()
     */
    private function processVariable(string $key, mixed $value): void
    {
        if ($this->processCompositeKeyVariable($key, $value)) {
            return;
        }

        if ($this->processStructuredArrayVariable($key, $value)) {
            return;
        }

        $ident = $key;

        if ($this->updateExistingPayloadVariable($ident, $value)) {
            return;
        }

        // Bekannte Variablen laden und prüfen
        $lowerKey = strtolower($key);
        $variableProps = $this->getKnownVariables()[$lowerKey] ?? $this->GetDynamicPayloadFeature($ident);
        if ($variableProps === null) {
            $this->RememberVariableDefinition($ident, ['property' => $ident, 'type' => $this->GetPayloadValueTypeName($value)], 'payload', $value);
            $this->CanCreateVariable($ident, ['property' => $ident, 'type' => $this->GetPayloadValueTypeName($value)], 'payload', $value);
            $this->SendDebug(__FUNCTION__, 'Variable nicht bekannt: ' . $key, 0);
            return;
        }

        $this->RememberVariableDefinition($ident, $variableProps, 'payload', $value);

        // Array-Werte verarbeiten
        if (\is_array($value)) {
            $this->processArrayValue($ident, $value);
            return;
        }

        // Spezialbehandlungen durchführen
        if ($this->processSpecialCases($key, $value, $lowerKey, $variableProps)) {
            return;
        }

        $this->registerKnownPayloadVariable($ident, $value, $variableProps);
        $this->updatePayloadPresetVariable($ident, $value);
    }

    /** Positionsvariablen niemals umregistrieren. Insbesondere ältere String-Archive behalten ihre Rohwerte. */
    private function processListPosition(string $key, array $feature, mixed $value): bool
    {
        $id = $this->GetObjectIDByIdent($key);
        if ($id === false) {
            $feature['property'] = $key;
            $feature['access'] = 1;
            $type = match ($feature['type']) {
                'binary'  => 'bool',
                'numeric' => isset($feature['value_step']) && floor($feature['value_step']) == $feature['value_step']
                    && floor($feature['value_min'] ?? 0) == ($feature['value_min'] ?? 0) ? 'int' : 'float',
                default => 'string'
            };
            $feature['listPosition'] = $type;
            if (!$this->CanCreateVariable($key, $feature, 'payload', $value)) {
                return true;
            }
            $this->registerFeatureVariableByType($feature, $key, $key, $type, $this->BuildFeaturePresentation($feature) ?? '', null);
            $this->DisableAction($key);
            $id = $this->GetObjectIDByIdent($key);
        }
        $type = IPS_GetVariable($id)['VariableType'];
        if ($type === VARIABLETYPE_BOOLEAN && $feature['type'] === 'binary') {
            $value = $value === ($feature['value_on'] ?? true);
        }
        $compatible = match ($type) {
            VARIABLETYPE_BOOLEAN => \is_bool($value),
            VARIABLETYPE_INTEGER => \is_int($value) || (\is_float($value) && (int) $value == $value),
            VARIABLETYPE_FLOAT   => \is_int($value) || \is_float($value),
            default              => true
        };
        return $compatible && $this->SetValue($key, $value);
    }

    /**
     * Verarbeitet Composite-Key-Variablen wie color_options__execute_if_off.
     */
    private function processCompositeKeyVariable(string $key, mixed $value): bool
    {
        if (!$this->isCompositeKey($key)) {
            return false;
        }

        $varType = $this->getPayloadVariableTypeDefinition($value, $key);
        if (!$this->GetObjectIDByIdent($key)) {
            if (!$this->CanCreateVariable($key, ['property' => $key, 'type' => $this->GetPayloadValueTypeName($value)], 'payload', $value)) {
                return true;
            }
            $registerFunc = $varType['registerFunc'];
            $this->$registerFunc(
                $key,
                $this->Translate($this->convertLabelToName($key)),
                $varType['presentation']
            );
            $this->MarkVariableCreated($key);
            $this->synchronizeVariableAction($key);
        }

        $this->SetValue($key, $value);
        return true;
    }

    /**
     * Ermittelt Registrierungsdaten fuer dynamisch angelegte Payload-Variablen.
     *
     * Bekannte Feature-Idents werden auch dann fuer den Variablentyp beruecksichtigt,
     * wenn Zigbee2MQTT einen Wert nur im Payload liefert und keine vollstaendigen
     * Expose-Metadaten vorliegen. Eine Profilzuweisung erfolgt hier bewusst nicht.
     */
    private function getPayloadVariableTypeDefinition(mixed $value, string $ident = ''): array
    {
        if ($ident !== '') {
            $payloadType = $this->GetPayloadValueTypeName($value);
            $registerFunc = match ($this->getVariableTypeFromFeature($payloadType, $ident)) {
                'bool'  => 'RegisterVariableBoolean',
                'int'   => 'RegisterVariableInteger',
                'float' => 'RegisterVariableFloat',
                default => 'RegisterVariableString'
            };

            return [
                'presentation' => '',
                'registerFunc' => $registerFunc
            ];
        }

        return match (true) {
            \is_bool($value) => [
                'presentation' => '',
                'registerFunc' => 'RegisterVariableBoolean'
            ],
            \is_int($value) => [
                'presentation' => '',
                'registerFunc' => 'RegisterVariableInteger'
            ],
            \is_float($value) => [
                'presentation' => '',
                'registerFunc' => 'RegisterVariableFloat'
            ],
            default => [
                'presentation' => '',
                'registerFunc' => 'RegisterVariableString'
            ]
        };
    }

    /**
     * Verarbeitet Array-Werte mit besonderer Zigbee2MQTT-Struktur.
     */
    private function processStructuredArrayVariable(string $key, mixed $value): bool
    {
        if (!\is_array($value)) {
            return false;
        }

        if (strpos($key, 'color') === 0) {
            $this->handleColorVariable($key, $value);
            return true;
        }

        if (isset($value['composite'])) {
            foreach ($value['composite'] as $compositeKey => $compositeValue) {
                $this->processVariable($compositeKey, $compositeValue);
            }
            return true;
        }

        if (isset($value['type']) && $value['type'] === 'list') {
            $this->processListPayloadVariable($key, $value);
            return true;
        }

        return false;
    }

    /**
     * Speichert Listen als JSON und verarbeitet deren Items einzeln.
     */
    private function processListPayloadVariable(string $key, array $value): void
    {
        $this->SetValueDirect($key, json_encode($value));
        if (!isset($value['items']) || !\is_array($value['items'])) {
            return;
        }

        foreach ($value['items'] as $index => $item) {
            $this->processVariable($key . '_item_' . $index, $item);
        }
    }

    /**
     * Aktualisiert eine bereits vorhandene Variable aus einem Payload-Wert.
     * true bedeutet, dass der Eintrag behandelt wurde. Auch nach einem fehlgeschlagenen
     * Schreibversuch darf die weitere Payload-Verarbeitung ihn nicht erneut schreiben.
     */
    private function updateExistingPayloadVariable(string $ident, mixed $value): bool
    {
        $variableID = $this->GetObjectIDByIdent($ident);
        if ($variableID === false) {
            return false;
        }

        $this->WritePayloadVariable($ident, $variableID, $value);
        return true;
    }

    /** Liefert das Schreibergebnis der Hauptvariable für abgeleitete Statuswerte. */
    private function WritePayloadVariable(string $ident, int $variableID, mixed $value): bool
    {
        if ($this->HasVariableTypeConflict($ident, $variableID)) {
            return false;
        }
        $this->payloadWriteVariable = $this->EnsureExistingPayloadVariablePresentation($ident, $variableID);
        try {
            $written = $this->SetValue($ident, $value);
        } finally {
            $this->payloadWriteVariable = null;
        }
        if ($written && $ident === 'action' && $this instanceof \Zigbee2MQTTDevice && \is_string($value)) {
            $this->LearnButtonAction($this->reportPolicy, $variableID, $value);
        }
        $this->updatePresetVariable($ident, $value);
        return $written;
    }

    /**
     * Ergaenzt eine fehlende Modul-Standarddarstellung bei numerischen Variablen.
     *
     * Expose-Metadaten aus dem Variablenkatalog haben Vorrang. Fehlen sie, kann
     * die Darstellungslogik bekannte Einheiten wie Temperatur anhand des Idents
     * ableiten. Benutzerdefinierte Darstellungen werden von RegisterVariable*
     * nicht veraendert.
     *
     * @return array|null Metadaten für den unmittelbar folgenden Schreibvorgang, nach Registrierung neu lesen.
     */
    private function EnsureExistingPayloadVariablePresentation(string $ident, int $variableID): ?array
    {
        $variable = IPS_GetVariable($variableID);
        if (($variable['VariablePresentation'] ?? []) !== []) {
            return $variable;
        }
        if (!\in_array($variable['VariableType'] ?? null, [VARIABLETYPE_INTEGER, VARIABLETYPE_FLOAT], true)) {
            return $variable;
        }

        $catalog = $this->ReadVariableCatalog();
        $entry = \is_array($catalog[$ident] ?? null) ? $catalog[$ident] : [];
        $feature = $this->BuildPresentationFeatureFromCatalogEntry($ident, $entry);
        if ($feature === null) {
            $feature = [
                'property' => $ident,
                'type'     => 'numeric'
            ];
        }

        $presentation = $this->BuildStoredFeaturePresentation($feature);
        if ($presentation === null || (string) ($presentation['SUFFIX'] ?? '') === '') {
            return $variable;
        }

        $name = IPS_GetName($variableID);
        if (($variable['VariableType'] ?? null) === VARIABLETYPE_FLOAT) {
            $this->RegisterVariableFloat($ident, $name, $presentation);
        } else {
            $this->RegisterVariableInteger($ident, $name, $presentation);
        }
        return null;
    }

    /**
     * Registriert eine bekannte Variable bei Bedarf und setzt ihren Wert.
     */
    private function registerKnownPayloadVariable(string $ident, mixed $value, array $variableProps): void
    {
        $variableID = $this->getOrRegisterVariable($ident, $variableProps);
        if (!$variableID) {
            return;
        }

        $this->synchronizeVariableAction($ident, $variableProps);
        $this->SetValue($ident, $value);
    }

    /**
     * Aktualisiert die zugehoerige Preset-Variable, wenn sie vorhanden ist.
     */
    private function updatePayloadPresetVariable(string $ident, mixed $value): void
    {
        $presetIdent = $ident . '_presets';
        if ($this->GetObjectIDByIdent($presetIdent) !== false) {
            $this->SetValue($presetIdent, $value);
        }
    }

    /**
     * Verarbeitet Array-Werte aus dem Payload, die keine eigene Variable abbilden.
     *
     * Farb-Arrays werden an die Farbverarbeitung weitergereicht; andere Array-Werte
     * werden nur ins Debug geschrieben, damit sie nicht ungefiltert serialisiert werden.
     *
     * @param string $ident Ident der Payload-Variable.
     * @param array $value Array-Wert aus dem Zigbee2MQTT-Payload.
     */
    private function processArrayValue(string $ident, array $value): void
    {
        if (strpos($ident, 'color') === 0) {
            $this->handleColorVariable($ident, $value);
            return;
        }

        $this->SendDebug(__FUNCTION__, 'Array-Wert für: ' . $ident, 0);
        $this->SendDebug(__FUNCTION__, 'Inhalt: ' . json_encode($value), 0);
    }

}

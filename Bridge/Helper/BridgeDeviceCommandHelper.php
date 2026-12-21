<?php

declare(strict_types=1);

/**
 * Geraetebezogene Wartungs-, Reporting- und Optionsbefehle der Bridge.
 */
trait BridgeDeviceCommandHelper
{
    /** Liefert nur Listen, die von der aktuellen Verbindung und dem aktuellen Basistopic stammen. */
    public function GetConfiguratorSnapshot(): string
    {
        $current = $this->NetworkSource();
        $result = [];
        foreach (['devices' => self::ATTRIBUTE_NETWORK_SOURCE, 'groups' => self::ATTRIBUTE_NETWORK_GROUPS] as $key => $attribute) {
            $source = $this->ReadCurrentNetworkSource($attribute, $current);
            if ($source === null) {
                continue;
            }
            $list = $key === 'devices' ? $this->ReadAttributeArray(self::ATTRIBUTE_NETWORK_DEVICES) : $source['groups'];
            foreach ($list as $index => $entry) {
                if (!\is_array($entry)) {
                    unset($list[$index]);
                    continue;
                }
                if ($key === 'devices' && ($entry['interview_state'] ?? '') === 'SUCCESSFUL') {
                    $list[$index]['endpoint_ids'] = \Zigbee2MQTT\DeviceInterview::EndpointIDs($entry['endpoints'] ?? []) ?? [];
                }
                // Keine Cluster- und Endpoint-Definitionen an das Listenformular übertragen.
                unset($list[$index]['endpoints']);
            }
            $result[$key] = ['received' => $source['received'], 'list' => $list];
            if ($key === 'devices' && !empty($source['retained'])) {
                $result[$key]['retained'] = true;
            }
        }
        return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
    }

    /**
     * Liefert die aus bridge/devices bekannten Endpoint-Daten eines Geraets.
     *
     * @param string $DeviceName Friendly Name oder IEEE-Adresse.
     *
     * @return string JSON-Daten mit Endpoint-Daten oder leeres JSON-Array.
     */
    public function GetCachedDeviceEndpoints(string $DeviceName): string
    {
        $DeviceName = trim($DeviceName);
        if ($DeviceName === '') {
            return '[]';
        }

        foreach ($this->CurrentNetworkDevices() as $device) {
            if (!\is_array($device)) {
                continue;
            }

            $friendlyName = trim((string) ($device['friendly_name'] ?? $device['friendlyName'] ?? ''));
            $ieeeAddress = trim((string) ($device['ieee_address'] ?? $device['ieeeAddr'] ?? ''));
            if ($DeviceName !== $friendlyName && strcasecmp($DeviceName, $ieeeAddress) !== 0) {
                continue;
            }

            $endpoints = \is_array($device['endpoints'] ?? null) ? $device['endpoints'] : [];
            $json = json_encode($endpoints, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            return \is_string($json) ? $json : '[]';
        }

        return '[]';
    }

    /**
     * Liefert die aus bridge/devices bekannten Geraete aus dem Bridge-Cache.
     *
     * @return string JSON-Liste der gecachten Geraete oder leeres JSON-Array.
     */
    public function GetCachedNetworkDevices(): string
    {
        $json = json_encode($this->CurrentNetworkDevices(offlineDisplay: true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return \is_string($json) ? $json : '[]';
    }

    /**
     * ConfigureReporting
     *
     * @param string $DeviceName            Friendly Name oder IEEE-Adresse.
     * @param string $Endpoint              Endpoint-ID oder Endpoint-Name.
     * @param string $Cluster               Zigbee-Cluster, z.B. genOnOff.
     * @param string $Attribute             Cluster-Attribut, z.B. onOff.
     * @param int    $MinimumReportInterval Minimales Reporting-Intervall in Sekunden.
     * @param int    $MaximumReportInterval Maximales Reporting-Intervall in Sekunden.
     * @param string $ReportableChange      Optionaler reportable_change-Wert.
     * @param string $OptionsJSON           Optionales JSON-Objekt fuer ZCL-Optionen.
     *
     * @return bool
     */
    public function ConfigureReporting(
        string $DeviceName,
        string $Endpoint,
        string $Cluster,
        string $Attribute,
        int $MinimumReportInterval,
        int $MaximumReportInterval,
        string $ReportableChange,
        string $OptionsJSON
    ): bool {
        $payload = $this->BuildReportingPayload($DeviceName, $Endpoint, $Cluster);
        $payload['attribute'] = $Attribute;
        $payload['minimum_report_interval'] = $MinimumReportInterval;
        $payload['maximum_report_interval'] = $MaximumReportInterval;

        $ReportableChange = trim($ReportableChange);
        if ($ReportableChange !== '') {
            $payload['reportable_change'] = $this->ParseBridgeScalarValue($ReportableChange);
        }

        $options = $this->ParseOptionalJsonObject($OptionsJSON);
        if ($options !== []) {
            $payload['options'] = $options;
        }

        return $this->SendCheckedBridgeRequest('/bridge/request/device/reporting/configure', $payload, 10000) !== false;
    }

    /**
     * ReadReporting
     *
     * @param string $DeviceName       Friendly Name oder IEEE-Adresse.
     * @param string $Endpoint         Endpoint-ID oder Endpoint-Name.
     * @param string $Cluster          Zigbee-Cluster, z.B. genOnOff.
     * @param string $AttributesJSON   JSON-Array oder kommaseparierte Attributliste.
     * @param string $ManufacturerCode Optionaler Hersteller-Code.
     *
     * @return string JSON-kodierte Antwortdaten oder leer bei Fehler.
     */
    public function ReadReporting(string $DeviceName, string $Endpoint, string $Cluster, string $AttributesJSON, string $ManufacturerCode): string
    {
        $payload = $this->BuildReportingPayload($DeviceName, $Endpoint, $Cluster);
        $payload['configs'] = $this->BuildReportingConfigList($AttributesJSON);

        $ManufacturerCode = trim($ManufacturerCode);
        if ($ManufacturerCode !== '') {
            $payload['manufacturer_code'] = $this->ParseBridgeScalarValue($ManufacturerCode);
        }

        $data = $this->SendCheckedBridgeRequest('/bridge/request/device/reporting/read', $payload, 10000);
        if ($data === false) {
            return '';
        }

        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * RenameDevice
     *
     * @param  string $OldDeviceName
     * @param  string $NewDeviceName
     *
     * @return bool
     *
     * @uses Zigbee2MQTTBridge::SendData()
     * @uses trigger_error()
     * @uses isset()
     */
    public function RenameDevice(string $OldDeviceName, string $NewDeviceName): bool
    {
        $Topic = '/bridge/request/device/rename';
        $Payload = ['from' => $OldDeviceName, 'to' => $NewDeviceName];
        return $this->SendCheckedBridgeRequest($Topic, $Payload) !== false;
    }

    /**
     * RemoveDevice
     *
     * @param string $DeviceName Friendly Name oder IEEE-Adresse.
     * @param bool   $Force      Entfernt das Geraet nur aus der Zigbee2MQTT-Datenbank.
     * @param bool   $Block      Blockiert das Geraet nach dem Entfernen.
     *
     * @return bool
     *
     * @uses Zigbee2MQTTBridge::SendData()
     * @uses trigger_error()
     * @uses isset()
     */
    public function RemoveDevice(string $DeviceName, bool $Force = false, bool $Block = false): bool
    {
        $Topic = '/bridge/request/device/remove';
        $Payload = ['id' => $DeviceName];
        if ($Force) {
            $Payload['force'] = true;
        }
        if ($Block) {
            $Payload['block'] = true;
        }

        return $this->SendCheckedBridgeRequest($Topic, $Payload, 11000) !== false;
    }

    /**
     * SetDeviceOptions
     *
     * @param string $DeviceName  Friendly Name oder IEEE-Adresse.
     * @param string $OptionsJSON JSON-Objekt mit den zu setzenden Geraeteoptionen.
     *
     * @return bool
     */
    public function SetDeviceOptions(string $DeviceName, string $OptionsJSON): bool
    {
        $options = json_decode($OptionsJSON, true);
        if (!\is_array($options) || !str_starts_with(ltrim($OptionsJSON), '{')) {
            trigger_error($this->Translate('Device options must be a JSON object.'), E_USER_NOTICE);
            return false;
        }

        $data = $this->SendCheckedBridgeRequest('/bridge/request/device/options', [
            'id'      => $DeviceName,
            'options' => $options
        ]);
        if ($data === false) {
            return false;
        }
        if (($data['restart_required'] ?? false) === true) {
            $this->LogMessage($this->Translate('Zigbee2MQTT restart is required for the changed device options.'), KL_NOTIFY);
        }

        return true;
    }

    /** Erst den ganzen Bestand prüfen, bevor Diagnose, Verfügbarkeit oder Empfänger geändert werden. */
    private function IsValidNetworkInventory(string $kind, string $json, mixed $rows): bool
    {
        // json_decode(..., true) macht auch aus {} und {"0": ...} PHP-Listen.
        // Das erste JSON-Zeichen unterscheidet sie ohne zweite Dekodierung großer Gerätelisten.
        if (!\is_array($rows) || !str_starts_with(ltrim($json, " \t\r\n"), '[')) {
            return false;
        }

        $addressed = null;
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                return false;
            }
            $name = $row['friendly_name'] ?? ($kind === 'devices' ? $row['friendlyName'] ?? null : null);
            if (!\is_string($name) || trim($name) === '' || ($row['friendlyName'] ?? $name) !== $name) {
                return false;
            }
            if ($kind === 'groups') {
                if (!$this->IsValidNetworkGroup($row)) {
                    return false;
                }
                continue;
            }

            $hasAddress = \array_key_exists('ieee_address', $row) || \array_key_exists('ieeeAddr', $row);
            if (($addressed !== null && $addressed !== $hasAddress) || !$this->IsValidNetworkDevice($row, $hasAddress)) {
                return false;
            }
            $addressed = $hasAddress;
        }

        // Verkürzte OTA-Listen ohne Adressen dürfen bekannte IEEE-Zuordnungen nicht verdrängen.
        if ($addressed === false) {
            foreach ($this->CurrentNetworkDevices() as $device) {
                if (($device['ieee_address'] ?? $device['ieeeAddr'] ?? '') !== '') {
                    return false;
                }
            }
        }
        return true;
    }

    private function IsValidNetworkDevice(array $device, bool $hasAddress): bool
    {
        if ($hasAddress) {
            $ieee = $device['ieee_address'] ?? $device['ieeeAddr'] ?? null;
            if (!\is_string($ieee) || !preg_match('/^0x[0-9a-f]{1,16}\z/i', $ieee)
                || !\is_string($device['ieeeAddr'] ?? $ieee) || strcasecmp($device['ieeeAddr'] ?? $ieee, $ieee) !== 0) {
                return false;
            }
        } elseif (!\is_bool($device['supports_ota'] ?? null)) {
            return false;
        }

        $definition = $device['definition'] ?? [];
        if (!\is_array($definition) || !\is_array($device['endpoints'] ?? [])) {
            return false;
        }
        foreach ($device['endpoints'] ?? [] as $endpoint) {
            if (!\is_array($endpoint)) {
                return false;
            }
        }
        foreach ([
            'type', 'model', 'vendor', 'description', 'modelID', 'model_id', 'manufacturerName', 'manufacturer_name',
            'powerSource', 'power_source', 'networkAddress', 'network_address'
        ] as $key) {
            if (isset($device[$key]) && !\is_scalar($device[$key])) {
                return false;
            }
        }
        foreach (['model', 'vendor', 'description'] as $key) {
            if (isset($definition[$key]) && !\is_scalar($definition[$key])) {
                return false;
            }
        }
        return true;
    }

    private function IsValidNetworkGroup(array $group): bool
    {
        $id = $group['id'] ?? $group['ID'] ?? null;
        if (!\is_int($id) && !(\is_string($id) && ctype_digit($id))) {
            return false;
        }
        // Zigbee Herdsman verwendet für Gruppen die Adressen 0x0001 bis 0xfff7.
        if ((int) $id < 1 || (int) $id > 0xfff7) {
            return false;
        }
        if (isset($group['ID']) && $group['ID'] !== (string) $id && $group['ID'] !== (int) $id) {
            return false;
        }
        foreach (['members', 'devices'] as $key) {
            $members = $group[$key] ?? [];
            if (!\is_array($members) || !array_is_list($members)) {
                return false;
            }
            foreach ($members as $member) {
                // Ältere Listen enthalten anstelle von Objekten auch Gerätenamen oder IDs.
                if (!\is_array($member) && !\is_string($member) && !\is_int($member)) {
                    return false;
                }
            }
        }
        return true;
    }

    private function CurrentNetworkDevices(bool $offlineDisplay = false): array
    {
        $current = $this->NetworkSource();
        if ($this->ReadCurrentNetworkSource(self::ATTRIBUTE_NETWORK_SOURCE, $current) === null) {
            if (!$offlineDisplay || $this->HasActiveParent()) {
                return [];
            }
            $source = $this->ReadAttributeArray(self::ATTRIBUTE_NETWORK_SOURCE);
            if (($source['legacy_display'] ?? null) !== [$current['connection'], $current['base_topic']]
                && !($source === [] && $current['connection'] === 0)) {
                return [];
            }
        }
        return $this->ReadAttributeArray(self::ATTRIBUTE_NETWORK_DEVICES);
    }

    private function ReadCurrentNetworkSource(string $attribute, array $current): ?array
    {
        $source = $this->ReadAttributeArray($attribute);
        if (($source['base_topic'] ?? null) !== $current['base_topic'] || ($source['connection'] ?? null) !== $current['connection']) {
            return null;
        }

        return $source;
    }

    private function NetworkSource(): array
    {
        return [
            'base_topic' => $this->MQTTBaseTopic(),
            'connection' => IPS_InstanceExists($this->InstanceID) ? IPS_GetInstance($this->InstanceID)['ConnectionID'] : 0,
            'received'   => time()
        ];
    }

    /**
     * Baut die gemeinsamen Reporting-Payload-Felder.
     */
    private function BuildReportingPayload(string $DeviceName, string $Endpoint, string $Cluster): array
    {
        $payload = [
            'id'      => $DeviceName,
            'cluster' => $Cluster
        ];

        $Endpoint = trim($Endpoint);
        if ($Endpoint !== '') {
            $payload['endpoint'] = is_numeric($Endpoint) ? (int) $Endpoint : $Endpoint;
        }

        return $payload;
    }

    /**
     * Baut die configs-Liste fuer Reporting-Read-Requests.
     */
    private function BuildReportingConfigList(string $AttributesJSON): array
    {
        $decoded = json_decode(trim($AttributesJSON), true);
        if (\is_array($decoded) && array_is_list($decoded)) {
            $configs = [];
            foreach ($decoded as $entry) {
                if (\is_array($entry)) {
                    $configs[] = $entry;
                    continue;
                }
                $attribute = trim((string) $entry);
                if ($attribute !== '') {
                    $configs[] = ['attribute' => $attribute];
                }
            }

            return $configs;
        }

        $attributes = $this->ParseStringList($AttributesJSON);
        if ($attributes === []) {
            return [];
        }

        $configs = [];
        foreach ($attributes as $attribute) {
            $configs[] = ['attribute' => $attribute];
        }

        return $configs;
    }
}

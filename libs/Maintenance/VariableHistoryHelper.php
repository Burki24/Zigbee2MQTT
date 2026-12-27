<?php

declare(strict_types=1);

namespace Zigbee2MQTT\Maintenance;

/** Empfangsnachweise bleiben unabhängig von Katalogaufbau, Sitzungen und Wertänderungen erhalten. */
trait VariableHistoryHelper
{
    private const VARIABLE_HISTORY = 'VariableReportHistory';

    protected function RecordVariableExposes(array $exposes): void
    {
        $this->RecordVariableHistory([], StaleVariableCleanupHelper::HistorySources($exposes, []));
    }

    private function VariableHistoryIdentity(): string
    {
        $scope = $this instanceof \Zigbee2MQTTDevice
            ? $this->AvailabilityScope()
            : [IPS_GetInstance($this->InstanceID)['ConnectionID'], $this->MQTTBaseTopic(),
                $this->ReadPropertyString(self::MQTT_TOPIC), $this->ReadPropertyInteger('GroupId')];
        return hash('sha256', serialize([$this->InstanceID, $scope]));
    }

    private function ReadVariableHistory(): array
    {
        if (!IPS_InstanceExists($this->InstanceID)) {
            return [];
        }
        $history = $this->ReadAttributeArray(self::VARIABLE_HISTORY);
        return ($history['identity'] ?? '') === $this->VariableHistoryIdentity() ? $history : [];
    }

    /** Nur beim ersten Aufbau übernehmen. Alte Werte und Schreibzeiten belegen keinen MQTT-Empfang. */
    private function InitialVariableHistory(string $identity, int $now, bool $migrate): array
    {
        $history = ['identity' => $identity, 'started' => $now, 'fields' => []];
        if (!$migrate) {
            return $history;
        }
        $catalog = $this->ReadVariableCatalog();
        $known = StaleVariableCleanupHelper::HistorySources($this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES), $this->lastPayload);
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
            $object = IPS_GetObject($child);
            $ident = $object['ObjectIdent'] ?? '';
            if ($object['ObjectType'] !== OBJECTTYPE_VARIABLE || $ident === '') {
                continue;
            }
            $history['fields'][$ident] = ['source' => $known[$ident] ?? ($catalog[$ident]['source'] ?? 'existing')];
        }
        return $history;
    }

    /** $reports enthält ausschließlich die Schlüssel der aktuellen, akzeptierten Meldung. */
    private function RecordVariableHistory(array $reports = [], array $exposes = []): void
    {
        if (!IPS_InstanceExists($this->InstanceID) || !$this->lock(self::VARIABLE_HISTORY)) {
            return;
        }
        try {
            $now = time();
            $identity = $this->VariableHistoryIdentity();
            $stored = $this->ReadAttributeArray(self::VARIABLE_HISTORY);
            $history = ($stored['identity'] ?? '') === $identity
                ? $stored : $this->InitialVariableHistory($identity, $now, $stored === []);
            foreach ($exposes as $ident => $source) {
                if ($source === 'system') {
                    continue;
                }
                $history['fields'][$ident]['source'] = $source;
                if ($source === 'expose' && $now - ($history['fields'][$ident]['lastExposeSeen'] ?? 0) >= 86400) {
                    $history['fields'][$ident]['lastExposeSeen'] = $now;
                }
            }
            foreach ($reports as $ident) {
                if (!\is_string($ident) || $ident === '' || $this->IsLocalStatusIdent($ident)) {
                    continue;
                }
                $ident = $this->NormalizeVariableIdent($ident);
                $field = $history['fields'][$ident] ?? [];
                $field['firstSeen'] ??= $now;
                if ($now - ($field['lastSeen'] ?? 0) >= 86400) {
                    $field['lastSeen'] = $now;
                }
                if (!\in_array($field['source'] ?? '', ['derived', 'expose'], true)) {
                    $field['source'] = 'mqtt';
                }
                $history['fields'][$ident] = $field;
            }
            if ($history !== $stored && $identity === $this->VariableHistoryIdentity()) {
                $this->WriteAttributeArray(self::VARIABLE_HISTORY, $history);
            }
        } finally {
            $this->unlock(self::VARIABLE_HISTORY);
        }
    }
}

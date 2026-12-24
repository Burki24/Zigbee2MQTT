<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Gemeinsame Zuordnung für Discovery, Formulare und Empfängerschutz. */
trait MQTTAssignment
{
    protected function MQTTBaseTopic(?int $instanceID = null): string
    {
        $base = $instanceID === null
            ? $this->ReadPropertyString(self::MQTT_BASE_TOPIC)
            : @IPS_GetProperty($instanceID, self::MQTT_BASE_TOPIC);
        return \is_string($base) ? self::NormalizeMQTTBaseTopic($base) : '';
    }

    /** Nur Basistopics vergleichen. Empfangene MQTT-Nachrichten bleiben unverändert. */
    private static function NormalizeMQTTBaseTopic(string $topic): string
    {
        return trim($topic, '/');
    }

    private function MatchesMQTTAssignment(int $id, int $gateway, string $base): bool
    {
        return $base !== '' && IPS_InstanceExists($id) && IPS_GetInstance($id)['ConnectionID'] === $gateway
            && $this->MQTTBaseTopic($id) === $base;
    }

    private function MatchingMQTTInstances(array $ids, int $gateway, string $topic): array
    {
        $base = self::NormalizeMQTTBaseTopic($topic);
        if ($base === '') {
            return [];
        }
        $matches = [];
        foreach ($ids as $id) {
            if ($this->MatchesMQTTAssignment($id, $gateway, $base)) {
                $matches[] = $id;
            }
        }
        return $matches;
    }

    private function MatchingMQTTBridges(int $splitterID, string $baseTopic): array
    {
        return $this->MatchingMQTTInstances(IPS_GetInstanceListByModuleID(self::GUID_MODULE_BRIDGE), $splitterID, $baseTopic);
    }

    private function MQTTAssignmentNames(array $ids): string
    {
        $names = [];
        foreach ($ids as $id) {
            $names[] = '#' . $id . ' ' . str_replace(["\r", "\n"], ' ', (string) @IPS_GetName($id));
        }
        return implode("\n", $names);
    }
}

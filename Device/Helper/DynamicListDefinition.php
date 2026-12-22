<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Optionale Auswertung gemeldeter Listen. native_zones bleibt dem FP400-Editor vorbehalten. */
final class DynamicListDefinition
{
    // Elementtyp, Identität innerhalb einer Meldung und gegebenenfalls das vollständige Feldschema.
    private const FORMATS = [
        'faults'                  => ['enum', 'code'],
        'alarms'                  => ['enum', 'code'],
        'weather_alerts_interest' => ['enum', 'code'],
        'mmwave_targets'          => ['composite', 'target', ['id', 'x', 'y', 'z', 'dop']],
        'targets'                 => ['composite', 'target', ['id', 'x', 'y', 'zone']],
        'schedule'                => ['composite', 'position', ['days', 'hour', 'minute', 'size']],
        'gradient'                => ['text', 'position']
    ];

    private function __construct(
        public readonly string $path,
        public readonly string $identity,
        private readonly array $fields,
        private readonly array $codes,
        private readonly int $minLength,
        private readonly int $maxLength,
        public readonly array $alarmValues
    ) {
    }

    public static function IsRelevant(array $payload): bool
    {
        return array_key_exists('alarm_active', $payload) || array_intersect_key($payload, self::FORMATS) !== [];
    }

    /** Das Modell gehört zum Gerätekontext. Das Listenformat ergibt sich allein aus den Exposes. */
    public static function Resolve(array $exposes): ?self
    {
        $definition = null;
        $seen = [];
        foreach ($exposes as $feature) {
            $path = $feature['property'] ?? null;
            if (!\is_string($path) || !isset(self::FORMATS[$path])) {
                continue;
            }
            if (isset($seen[$path])) {
                return null;
            }
            $seen[$path] = true;
            $candidate = self::FromExpose($path, $feature, $exposes);
            if ($candidate !== null) {
                // Der Meldepuffer kann genau eine Liste eindeutig zuordnen.
                if ($definition !== null) {
                    return null;
                }
                $definition = $candidate;
            }
        }
        return $definition;
    }

    /** Die Position beschreibt die MQTT-Variable, eine Ziel-ID nur das jeweilige Telegramm. */
    public function Inspect(mixed $entries, mixed $active): array
    {
        if (!\is_array($entries) || !array_is_list($entries)
            || \count($entries) < $this->minLength || \count($entries) > $this->maxLength) {
            return ['status' => 'invalid'];
        }

        $slots = [];
        $seen = [];
        $status = 'reported';
        foreach ($entries as $position => $entry) {
            $fields = [];
            $id = $position;
            if ($this->identity === 'code') {
                if (!\is_string($entry) || $entry === '' || !\in_array($entry, $this->codes, true)) {
                    return ['status' => 'invalid'];
                }
                $id = $entry;
            } elseif ($this->path === 'gradient') {
                if (!\is_string($entry) || !preg_match('/\A#[0-9a-f]{6}\z/i', $entry)) {
                    return ['status' => 'invalid'];
                }
            } else {
                if (!$entry instanceof \stdClass) {
                    return ['status' => 'invalid'];
                }
                foreach ($this->fields as $field => $feature) {
                    if (!isset($entry->$field)) {
                        $status = 'incomplete';
                        continue;
                    }
                    if (!self::AcceptField($feature, $entry->$field)) {
                        return ['status' => 'invalid'];
                    }
                    $fields[] = $field;
                }
                if ($this->identity === 'target') {
                    $id = $entry->id ?? null;
                }
            }
            if ($id !== null) {
                if (isset($seen[$id])) {
                    return ['status' => 'invalid'];
                }
                $seen[$id] = true;
            }
            $slots[] = ['id' => $id, 'fields' => $fields];
        }

        if ($this->alarmValues !== []) {
            if ($active === null) {
                $status = 'incomplete';
            } elseif (!\in_array($active, $this->alarmValues, true)) {
                return ['status' => 'invalid'];
            } elseif ($active !== $this->alarmValues[$entries === [] ? 'off' : 'on']) {
                return ['status' => 'conflicting'];
            }
        }
        return ['status' => $status, 'mqttSlots' => $slots];
    }

    private static function FromExpose(string $path, array $list, array $exposes): ?self
    {
        $format = self::FORMATS[$path];
        [$type, $identity] = $format;
        $item = $list['item_type'] ?? [];
        $min = $list['length_min'] ?? 0;
        $max = $list['length_max'] ?? PHP_INT_MAX;
        if (!self::Matches($list, 'list') || !self::Matches($item, $type)
            || !\is_int($min) || !\is_int($max) || $min < 0 || $max < $min
            || ($path === 'gradient' && ($item['name'] ?? null) !== 'hex')) {
            return null;
        }
        $fields = [];
        if ($type === 'composite') {
            $features = $item['features'] ?? null;
            if (!\is_array($features) || \count($features) !== \count($format[2])) {
                return null;
            }
            foreach ($features as $feature) {
                $field = $feature['property'] ?? null;
                if (!\in_array($field, $format[2], true) || isset($fields[$field])
                    || !self::Matches($feature, $field === 'days' ? 'enum' : 'numeric')) {
                    return null;
                }
                $fields[$field] = $feature;
            }
        }
        $alarmValues = [];
        if ($path === 'alarms') {
            foreach ($exposes as $feature) {
                if (($feature['property'] ?? null) === 'alarm_active' && self::Matches($feature, 'binary')
                    && isset($feature['value_off'], $feature['value_on']) && $feature['value_off'] !== $feature['value_on']) {
                    $alarmValues = ['off' => $feature['value_off'], 'on' => $feature['value_on']];
                    break;
                }
            }
        }
        return new self($path, $identity, $fields, $type === 'enum' ? $item['values'] : [], $min, $max, $alarmValues);
    }

    private static function Matches(mixed $feature, string $type): bool
    {
        $access = $feature['access'] ?? null;
        if (($feature['type'] ?? null) !== $type || !\is_int($access) || $access < 1 || $access > 7 || ($access & 1) === 0) {
            return false;
        }
        $values = $feature['values'] ?? [];
        return $type !== 'enum' || (\is_array($values) && array_is_list($values) && $values !== [] && array_filter($values, 'is_string') === $values);
    }

    private static function AcceptField(array $feature, mixed $value): bool
    {
        if ($feature['type'] === 'enum') {
            return \in_array($value, $feature['values'], true);
        }
        return (\is_int($value) || ($feature['property'] !== 'id' && \is_float($value) && is_finite($value)))
            && (!isset($feature['value_min']) || $value >= $feature['value_min'])
            && (!isset($feature['value_max']) || $value <= $feature['value_max']);
    }
}

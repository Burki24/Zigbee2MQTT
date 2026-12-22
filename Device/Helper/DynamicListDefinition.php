<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Ein lesbares Listen-Expose. Die MQTT-Position ist der einzige Schlüssel einer Zeile. */
final class DynamicListDefinition
{
    private function __construct(
        public readonly string $path,
        private readonly array $schema
    ) {
    }

    /** @return array<string, ?self> Bei mehrdeutiger Property schützt die Wartung nur die vorhandenen Positionen. */
    public static function Resolve(array $exposes, array &$properties = []): array
    {
        $definitions = [];
        $properties = [];
        self::Collect($exposes, '', $definitions, $properties);
        return $definitions;
    }

    public function Label(): string
    {
        $label = $this->schema['label'] ?? '';
        return \is_string($label) && $label !== '' ? $label : ucfirst(preg_replace('/_+/', ' ', $this->path));
    }

    public function Structured(): bool
    {
        return \in_array($this->schema['item_type']['type'], ['composite', 'list'], true);
    }

    /** Unterscheidet eine fehlende Property von einem expliziten null. */
    public function Read(array|\stdClass $payload, mixed &$value): bool
    {
        $value = $payload;
        foreach (explode('__', $this->path) as $key) {
            if ($value instanceof \stdClass) {
                $value = (array) $value;
            }
            if (!\is_array($value) || !array_key_exists($key, $value)) {
                return false;
            }
            $value = $value[$key];
        }
        return true;
    }

    public function Remove(array &$payload): void
    {
        $keys = explode('__', $this->path);
        $key = array_pop($keys);
        foreach ($keys as $parent) {
            $payload = &$payload[$parent];
        }
        unset($payload[$key]);
    }

    /** Nur die Metadaten werden gepuffert. Die Werte gehen in MQTT-Reihenfolge an die Payload-Verarbeitung. */
    public function Inspect(mixed $entries, array &$positions): array
    {
        $positions = [];
        if (!\is_array($entries)) {
            return ['status' => 'invalid'];
        }
        $slots = [];
        $valid = self::ValidList($this->schema, $entries);
        $complete = true;
        foreach ($entries as $position => $entry) {
            $fields = [];
            $valid = self::Visit($this->schema['item_type'], $entry, '', $fields, $complete) && $valid;
            foreach ($fields as $field => $pair) {
                $positions[$this->path . '__' . $position . $field] = $pair;
            }
            $slots[] = ['id' => $position, 'fields' => $this->Structured()
                ? array_map(static fn ($field) => substr($field, 2), array_keys($fields)) : []];
        }
        if (!$valid) {
            return ['status' => 'invalid'];
        }
        return ['status' => $complete ? 'reported' : 'incomplete', 'mqttSlots' => $slots];
    }

    private static function Collect(array $features, string $prefix, array &$definitions, array &$seen): void
    {
        foreach ($features as $feature) {
            $type = $feature['type'] ?? null;
            $key = $feature['property'] ?? $feature['name'] ?? null;
            $path = self::Key($key) ? $prefix . $key : null;
            if ($path !== null) {
                if (isset($definitions[$path])) {
                    $definitions[$path] = null;
                }
                if ($type === 'list' && ($prefix !== '' || isset($feature['access'])) && self::ValidSchema($feature)) {
                    $definitions[$path] = isset($seen[$path]) ? null : new self($path, $feature);
                }
                $seen[$path] = $type === 'list' || ($seen[$path] ?? false);
            }
            // Funktionsgruppen bündeln Exposes, nur Composites bilden ein JSON-Objekt.
            if (\is_array($feature['features'] ?? null) && ($type !== 'composite' || ($path !== null && self::Readable($feature)))) {
                self::Collect($feature['features'], $type === 'composite' ? $path . '__' : $prefix, $definitions, $seen);
            }
        }
    }

    private static function Key(mixed $key): bool
    {
        return \is_string($key) && !str_contains($key, '__') && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $key);
    }

    private static function Readable(array $feature): bool
    {
        return !array_key_exists('access', $feature) || \in_array($feature['access'], [1, 3, 5, 7], true);
    }

    private static function ValidSchema(mixed &$feature): bool
    {
        if (!\is_array($feature) || !self::Readable($feature)) {
            return false;
        }
        switch ($feature['type'] ?? '') {
            case 'list':
                $min = $feature['length_min'] ?? 0;
                $max = $feature['length_max'] ?? PHP_INT_MAX;
                return \is_int($min) && \is_int($max) && $min >= 0 && $max >= $min
                    && isset($feature['item_type']) && self::ValidSchema($feature['item_type']);
            case 'composite':
                $children = $feature['features'] ?? [];
                if (!\is_array($children) || !$children || !array_is_list($children)) {
                    return false;
                }
                $fields = [];
                foreach ($children as $child) {
                    $key = $child['property'] ?? $child['name'] ?? null;
                    if (!self::Key($key) || isset($fields[$key]) || !self::ValidSchema($child)) {
                        return false;
                    }
                    $fields[$key] = $child;
                }
                $feature['features'] = $fields;
                return true;
            case 'enum':
                $values = $feature['values'] ?? [];
                return \is_array($values) && $values && array_is_list($values) && array_filter($values, 'is_string') === $values;
            case 'binary':
                $on = $feature['value_on'] ?? true;
                $off = $feature['value_off'] ?? false;
                return isset($feature['value_on']) === isset($feature['value_off']) && \is_scalar($on) && \is_scalar($off) && $on !== $off;
            case 'numeric':
                foreach (['value_min', 'value_max', 'value_step'] as $limit) {
                    if (isset($feature[$limit]) && !self::Number($feature[$limit])) {
                        return false;
                    }
                }
                return ($feature['value_min'] ?? -INF) <= ($feature['value_max'] ?? INF) && ($feature['value_step'] ?? 1) > 0;
            default:
                return ($feature['type'] ?? '') === 'text';
        }
    }

    private static function Number(mixed $value): bool
    {
        return \is_int($value) || (\is_float($value) && is_finite($value));
    }

    private static function ValidList(array $feature, mixed $value): bool
    {
        return \is_array($value) && array_is_list($value)
            && \count($value) >= ($feature['length_min'] ?? 0) && \count($value) <= ($feature['length_max'] ?? PHP_INT_MAX);
    }

    private static function Visit(array $feature, mixed $value, string $suffix, array &$fields, bool &$complete): bool
    {
        if ($feature['type'] === 'composite') {
            if (!$value instanceof \stdClass) {
                return false;
            }
            $valid = true;
            $children = $feature['features'];
            foreach ($value as $key => $child) {
                if (isset($children[$key]) && $child !== null) {
                    $valid = self::Visit($children[$key], $child, $suffix . '__' . $key, $fields, $complete) && $valid;
                    unset($children[$key]);
                }
            }
            $complete = $complete && !$children;
            return $valid;
        }
        if ($feature['type'] === 'list') {
            if (!\is_array($value)) {
                return false;
            }
            $valid = self::ValidList($feature, $value);
            foreach ($value as $key => $child) {
                $valid = self::Visit($feature['item_type'], $child, $suffix . '__' . $key, $fields, $complete) && $valid;
            }
            return $valid;
        }
        // Typgerechte Rohwerte bleiben für Automationen sichtbar, auch wenn ein Grenzwert verletzt ist.
        $compatible = match ($feature['type']) {
            'enum', 'text' => \is_string($value),
            'binary'       => $value === ($feature['value_on'] ?? true) || $value === ($feature['value_off'] ?? false),
            'numeric'      => self::Number($value)
        };
        if (!$compatible) {
            return false;
        }
        $fields[$suffix] = [$feature, $value];
        return match ($feature['type']) {
            'enum'    => \in_array($value, $feature['values'], true),
            'numeric' => $value >= ($feature['value_min'] ?? -INF) && $value <= ($feature['value_max'] ?? INF)
                && (!isset($feature['value_step']) || self::OnStep($value - ($feature['value_min'] ?? 0), $feature['value_step'])),
            default => true
        };
    }

    private static function OnStep(float $offset, float $step): bool
    {
        $steps = $offset / $step;
        return abs($steps - round($steps)) < 1E-8;
    }
}

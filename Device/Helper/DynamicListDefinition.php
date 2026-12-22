<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Ein Listen-Expose für eine Zugriffsrichtung. Die MQTT-Position ist der einzige Schlüssel einer Zeile. */
final class DynamicListDefinition
{
    private function __construct(
        public readonly string $path,
        private readonly array $schema
    ) {
    }

    /**
     * @param array<string, bool>  $properties Alle Pfade mit Kennzeichen für Listen.
     * @param array<string, ?self> $commands   Schreibschema je Liste oder null bei gesperrtem Zugriff.
     * @return array<string, ?self> Leseschema oder nur Wartungsschutz bei mehrdeutiger Property.
     */
    public static function Resolve(array $exposes, array &$properties = [], array &$commands = []): array
    {
        $definitions = [];
        $properties = [];
        $commands = [];
        self::Collect($exposes, '', 7, $definitions, $properties, $commands);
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

    /** Schreibaufträge sind vollständige Listen. Es werden keine gespeicherten Positionswerte ergänzt. */
    public function DecodeCommand(mixed $value): ?array
    {
        if (\is_array($value)) {
            $value = json_encode($value);
        }
        // Objekte mit numerischen Schlüsseln und leere Objekte sind keine JSON-Listen.
        $entries = \is_string($value) ? json_decode($value) : null;
        $fields = null;
        $complete = true;
        return self::Visit($this->schema, $entries, '', $fields, $complete) && $complete ? $entries : null;
    }

    private static function Collect(array $features, string $prefix, int $parentAccess, array &$definitions, array &$seen, array &$commands): void
    {
        foreach ($features as $feature) {
            if (!\is_array($feature)) {
                continue;
            }
            $type = $feature['type'] ?? null;
            $key = $feature['property'] ?? $feature['name'] ?? null;
            $path = self::Key($key) ? $prefix . $key : null;
            $default = $type === 'composite' ? 1 : 0;
            $access = $parentAccess & self::Access($feature, $prefix === '' ? $default : $parentAccess);
            if ($path !== null) {
                if ($type === 'list' && ($access & 1)) {
                    $schema = $feature;
                    if (self::PrepareSchema($schema, 1)) {
                        $definitions[$path] = new self($path, $schema);
                    }
                }
                if ($type === 'list' || !empty($seen[$path])) {
                    $commands[$path] = !isset($seen[$path]) && ($access & 2) && self::PrepareSchema($feature, 2)
                        ? new self($path, $feature) : null;
                    if (isset($seen[$path], $definitions[$path])) {
                        $definitions[$path] = null;
                    }
                }
                $seen[$path] = array_key_exists($path, $commands);
            }
            // Funktionsgruppen bündeln Exposes, nur Composites bilden ein JSON-Objekt.
            if (\is_array($feature['features'] ?? null) && ($type !== 'composite' || $path !== null)) {
                $composite = $type === 'composite';
                self::Collect($feature['features'], $composite ? $path . '__' : $prefix, $composite ? $access : $parentAccess, $definitions, $seen, $commands);
            }
        }
    }

    private static function Key(mixed $key): bool
    {
        return \is_string($key) && !str_contains($key, '__') && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $key);
    }

    private static function Access(array $feature, int $default = 7): int
    {
        $access = array_key_exists('access', $feature) ? $feature['access'] : $default;
        return \is_int($access) && $access >= 0 && $access <= 7 ? $access : 0;
    }

    private static function PrepareSchema(mixed &$feature, int $right): bool
    {
        if (!\is_array($feature) || !(self::Access($feature) & $right)) {
            return false;
        }
        switch ($feature['type'] ?? '') {
            case 'list':
                $min = $feature['length_min'] ?? 0;
                $max = $feature['length_max'] ?? PHP_INT_MAX;
                return \is_int($min) && \is_int($max) && $min >= 0 && $max >= $min
                    && isset($feature['item_type']) && self::PrepareSchema($feature['item_type'], $right);
            case 'composite':
                $children = $feature['features'] ?? [];
                if (!\is_array($children) || !$children || !array_is_list($children)) {
                    return false;
                }
                $fields = [];
                foreach ($children as $child) {
                    $key = $child['property'] ?? $child['name'] ?? null;
                    if (!self::Key($key) || array_key_exists($key, $fields)) {
                        return false;
                    }
                    if ($right === 2 && \in_array(self::Access($child), [1, 5], true)) {
                        $fields[$key] = null;
                        continue;
                    }
                    if (!self::PrepareSchema($child, $right)) {
                        return false;
                    }
                    $fields[$key] = $child;
                }
                $feature['features'] = array_filter($fields);
                return $feature['features'] !== [];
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

    /** Beim Schreiben ($fields === null) sind unbekannte, gesperrte und fehlende Felder unzulässig. */
    private static function Visit(array $feature, mixed $value, string $suffix, ?array &$fields, bool &$complete): bool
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
                } elseif ($fields === null) {
                    return false;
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
        if ($fields !== null) {
            $fields[$suffix] = [$feature, $value];
        }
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

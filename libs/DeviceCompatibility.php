<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Gemeinsame Zugriffsprüfung für Variablen, Skripte und weitergeleitete MQTT-Aufträge. */
final class DeviceCompatibility
{
    /** Nur die für Aktionen und Änderungen der Definition relevanten Expose-Angaben speichern. */
    public static function Features(array $exposes): ?array
    {
        if (!$exposes || !array_is_list($exposes)) {
            return null;
        }
        $fields = [];
        foreach ($exposes as $group) {
            if (!\is_string($group['type'] ?? null)) {
                return null;
            }
            $items = !isset($group['property']) && isset($group['features']) ? $group['features'] : [$group];
            if (!\is_array($items) || !$items) {
                return null;
            }
            foreach ($items as $item) {
                $key = $item['property'] ?? $item['name'] ?? null;
                $endpoint = $item['endpoint'] ?? $group['endpoint'] ?? '';
                if (($item['type'] ?? '') === 'composite' && !isset($item['access'])) {
                    $item['access'] = 1;
                }
                if (!\is_string($key) || $key === '' || !isset($item['access']) || !\is_string($item['type'] ?? null)
                    || (!\is_string($endpoint) && !\is_int($endpoint)) || (string) ($group['endpoint'] ?? $endpoint) !== (string) $endpoint) {
                    return null;
                }
                if (($item['name'] ?? '') === 'state' && $endpoint !== '' && str_starts_with($key, 'state_') && $key !== 'state_' . $endpoint) {
                    return null;
                }
                $field = self::Field($item);
                if ($field === null) {
                    return null;
                }
                $field['endpoint'] = (string) $endpoint;
                if ($group['type'] === 'lock' && $key === 'state' && $field['type'] === 'binary') {
                    $field['lock'] = true;
                }
                // Ein Licht kann dieselbe Farb-Property mit mehreren Teilmengen anbieten.
                if (isset($fields[$key])) {
                    $previous = $fields[$key];
                    if (isset($previous['children'], $field['children'])) {
                        foreach (array_intersect_key($field['children'], $previous['children']) as $name => $part) {
                            if ($part !== $previous['children'][$name]) {
                                return null;
                            }
                        }
                        $field['children'] += $previous['children'];
                        $previous['children'] = $field['children'];
                    }
                    if ($previous !== $field) {
                        return null;
                    }
                }
                $fields[$key] = $field;
            }
        }
        ksort($fields);
        return $fields;
    }

    /** Auch das Entfernen eines einzelnen Teilfelds muss die bisherige Aktion stilllegen. */
    public static function VariableFields(array $fields, string $prefix = ''): array
    {
        $paths = [];
        foreach ($fields as $key => $field) {
            $ident = $prefix . $key;
            // Die erste Version speicherte für Teilfelder nur die Zugriffsmaske.
            if (\is_int($field)) {
                $field = ['access' => $field];
            }
            if (isset($field['children'])) {
                $paths += self::VariableFields($field['children'], $ident . '__');
                unset($field['children']);
            }
            $paths[$ident] = $field;
        }
        return $paths;
    }

    /** Einzelaktionen dürfen niemals einen unvollständigen Benutzerauftrag erzeugen. */
    public static function IsUserCode(string $ident): bool
    {
        return \in_array(explode('__', $ident, 2)[0], ['pin_code', 'rfid_code'], true);
    }

    public static function ProtectedIdent(array $policy, string $ident): bool
    {
        $root = explode('__', $ident, 2)[0];
        if (!empty($policy['blocked']) || isset($policy['retired'][$root]) || isset($policy['retired'][$ident])) {
            return true;
        }
        $fields = $policy['fields'] ?? [];
        if (isset($fields[$root])) {
            return false;
        }
        if (!empty($fields['state']['lock']) && str_starts_with($root, 'lock_state_')) {
            return true;
        }
        if ($root === 'state' || str_starts_with($root, 'state_')) {
            foreach ($fields + ($policy['retired'] ?? []) as $name => $field) {
                if ($name === 'state' || str_starts_with((string) $name, 'state_')) {
                    return true;
                }
            }
        }
        return false;
    }

    public static function ValidValue(array $field, mixed $value, bool $write): bool
    {
        return match ($field['type']) {
            'numeric'   => \is_int($value) || \is_float($value),
            'binary'    => \in_array($value, $write ? $field['tokens'] : array_slice($field['tokens'], 0, 2), true),
            'enum'      => \in_array($value, $field['values'], true),
            'composite' => \is_array($value) && !array_is_list($value),
            default     => true
        };
    }

    public static function FilterReport(array $fields, array $values): array
    {
        foreach ($values as $key => $value) {
            $field = $fields[$key] ?? null;
            if (!$field || !($field['access'] & 1) || !self::ValidValue($field, $value, false)) {
                unset($values[$key]);
            } elseif (isset($field['children'])) {
                $values[$key] = self::FilterReport($field['children'], $value);
            }
        }
        return $values;
    }

    public static function RejectReason(array $policy, string $operation, array $payload, string $endpoint = ''): ?string
    {
        if (!$policy) {
            return null;
        }
        if (!empty($policy['blocked'])) {
            return 'definition unavailable';
        }
        $fields = $policy['fields'];
        foreach ($payload as $key => $value) {
            $key = (string) $key;
            if ($endpoint !== '' && (isset($fields[$key . '_' . $endpoint]) || isset($policy['retired'][$key . '_' . $endpoint]))) {
                $key .= '_' . $endpoint;
                if (array_key_exists($key, $payload)) {
                    return 'duplicate endpoint command';
                }
            }
            if (self::ProtectedIdent($policy, $key)) {
                return 'retired property';
            }
            $field = $fields[$key] ?? null;
            if (!$field) {
                if (isset($fields[explode('__', $key, 2)[0]])) {
                    return 'undeclared channel or composite path';
                }
                // Freie Skriptbefehle ohne Bezug zu einer bekannten Variable bleiben möglich.
                continue;
            }
            if ($operation === 'set' && $endpoint === '' && str_starts_with($key, 'state_') && array_key_exists('state', $payload)) {
                return 'ambiguous global and channel command';
            }
            if ($endpoint !== '' && ($field['endpoint'] ?? '') !== $endpoint) {
                return 'endpoint mismatch';
            }
            if (!($field['access'] & ($operation === 'get' ? 4 : 2))) {
                return 'missing access';
            }
            if ($operation === 'get') {
                continue;
            }
            if (!empty($field['lock']) && \is_array($value)) {
                if (array_diff_key($value, ['state' => true, 'code' => true])
                    || (array_key_exists('code', $value) && !\is_string($value['code']))) {
                    return 'invalid lock command';
                }
                $value = $value['state'] ?? null;
            }
            if (!self::ValidValue($field, $value, true)) {
                return 'invalid value';
            }
            if (isset($field['children']) && (array_diff_key($value, $field['children'])
                || self::RejectReason(['fields' => $field['children']], $operation, $value) !== null)) {
                return 'invalid composite value';
            }
        }
        return null;
    }

    private static function Field(array $item, int $parentAccess = 7): ?array
    {
        $access = $item['access'] ?? $parentAccess;
        if (!\is_int($access) || $access < 0 || $access > 7 || !\is_string($item['type'] ?? null)) {
            return null;
        }
        $field = ['type' => $item['type'], 'access' => $access & $parentAccess];
        if ($field['type'] === 'composite') {
            if (!\is_array($item['features'] ?? null) || !$item['features']) {
                return null;
            }
            foreach ($item['features'] as $child) {
                $name = $child['property'] ?? $child['name'] ?? null;
                if (!\is_string($name) || $name === '' || isset($field['children'][$name])) {
                    return null;
                }
                $part = self::Field($child, $field['access']);
                if ($part === null) {
                    return null;
                }
                $field['children'][$name] = $part;
            }
        }
        if ($field['type'] === 'binary') {
            if (!is_scalar($item['value_on'] ?? null) || !is_scalar($item['value_off'] ?? null)
                || $item['value_on'] === $item['value_off'] || (isset($item['value_toggle']) && !is_scalar($item['value_toggle']))) {
                return null;
            }
            $field['tokens'] = [$item['value_on'], $item['value_off']];
            if (isset($item['value_toggle'])) {
                $field['tokens'][] = $item['value_toggle'];
            }
        }
        if ($field['type'] === 'enum') {
            if (!\is_array($item['values'] ?? null) || !array_is_list($item['values']) || !$item['values']) {
                return null;
            }
            $field['values'] = $item['values'];
        }
        return $field;
    }
}

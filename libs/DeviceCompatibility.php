<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

require_once __DIR__ . '/CompositeCommand.php';

/** Gemeinsame Zugriffsprüfung für Variablen, Skripte und weitergeleitete MQTT-Aufträge. */
final class DeviceCompatibility
{
    public const POWER_ON_DELAY = 'delayed_power_on_time';
    public const VALIDITY_LABELS = [
        'credential_id'          => 'Credential ID Valid',
        'credential_code'        => 'Credential Result Code Valid',
        'timer_mode_target_temp' => 'Timer Mode Target Temp Valid',
        self::POWER_ON_DELAY     => 'Delayed Power On Time Valid'
    ];

    public static function ValiditySource(string $ident): ?string
    {
        if (!str_ends_with($ident, '_valid')) {
            return null;
        }
        $source = substr($ident, 0, -6);
        return isset(self::VALIDITY_LABELS[$source]) ? $source : null;
    }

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
                if (self::NativeBrightness($group)) {
                    $field['range'] = self::NumericRange($group);
                } elseif ($key === self::POWER_ON_DELAY && $field['type'] === 'numeric') {
                    $field['delayRange'] = self::NumericRange($item);
                } else {
                    self::AddWriteRange($field, $item);
                }
                if ($group['type'] === 'lock' && $key === 'state' && $field['type'] === 'binary') {
                    $field['lock'] = true;
                }
                // Ein Licht kann dieselbe Farb-Property mit mehreren Teilmengen anbieten.
                if (isset($fields[$key])) {
                    $previous = $fields[$key];
                    if (isset($previous['children'], $field['children'])) {
                        if (!$previous['children'] || !$field['children']) {
                            return null;
                        }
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
        // Manche Panels melden die Nummer weiter, obwohl nur das Antwortfeld im Expose steht.
        $panel = $fields['arm_mode'] ?? [];
        if (($panel['access'] ?? 0) === 2 && $panel['endpoint'] === ''
            && ($panel['children']['transaction']['type'] ?? '') === 'numeric'
            && ($panel['children']['mode']['type'] ?? '') === 'enum'
            && ($fields['action']['access'] ?? 0) === 1 && $fields['action']['endpoint'] === '') {
            $fields['action_transaction'] ??= ['type' => 'numeric', 'access' => 1, 'endpoint' => '', 'panel' => true];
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

    public static function IsUserCode(string $ident): bool
    {
        return \in_array(explode('__', $ident, 2)[0], ['pin_code', 'rfid_code'], true);
    }

    /** Einzelaktionen dürfen niemals einen unvollständigen Benutzerauftrag erzeugen. */
    public static function RequiresCompleteCommand(string $ident): bool
    {
        $root = explode('__', $ident, 2)[0];
        return self::IsUserCode($root)
            || (CompositeCommand::Handles($root) && ($root !== 'arm_mode' || $root !== $ident));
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

    /** Ohne Lichtgruppe gilt die eigene Skala. Alte Statusmeldungen ohne Bereich bleiben prozentual. */
    public static function NativeBrightness(array $feature): bool
    {
        return ($feature['property'] ?? '') === 'brightness' && ($feature['type'] ?? '') === 'numeric'
            && !isset($feature['group_type'])
            && ((($feature['access'] ?? 0) & 2) || isset($feature['value_min']) || isset($feature['value_max'])
                || isset($feature['value_step']) || !empty($feature['unit']) || ($feature['category'] ?? '') === 'config');
    }

    public static function InRange(array $range, mixed $value, ?int $defaultStep = 1): bool
    {
        if (!(\is_int($value) || \is_float($value)) || !is_finite($value)
            || !is_numeric($range['value_min'] ?? 0) || !is_numeric($range['value_max'] ?? 0)
            || (isset($range['value_min']) && $value < $range['value_min'])
            || (isset($range['value_max']) && $value > $range['value_max'])) {
            return false;
        }
        $step = $range['value_step'] ?? $defaultStep;
        if ($step === null) {
            return true;
        }
        if (!is_numeric($step) || $step <= 0) {
            return false;
        }
        $steps = ($value - ($range['value_min'] ?? 0)) / $step;
        return abs($steps - round($steps)) < 1e-8;
    }

    public static function ValidValue(array $field, mixed $value, bool $write): bool
    {
        if (isset($field['delayRange'])) {
            return self::InRange($field['delayRange'], $value, null);
        }
        if ($field['type'] === 'numeric') {
            if (isset($field['range'])) {
                return self::InRange($field['range'], $value);
            }
            if (!\is_int($value) && !\is_float($value)) {
                return false;
            }
            $range = $field['writeRange'] ?? [];
            return !$write || self::InRange($range, $value, null) || \in_array($value, $range['presets'] ?? []);
        }
        return match ($field['type']) {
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
                $source = self::ValiditySource($key);
                if ($source !== null && ($fields[$source]['type'] ?? '') === 'numeric') {
                    return 'local validity status';
                }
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
            if (($field['children'] ?? null) === []) {
                // {} ist ein expliziter parameterloser Auftrag. [] und null haben andere Bedeutungen.
                if (!$value instanceof \stdClass || (array) $value !== []) {
                    return 'expected empty command object';
                }
                continue;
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

    private static function NumericRange(array $feature): array
    {
        return array_intersect_key($feature, array_flip(['value_min', 'value_max', 'value_step']));
    }

    private static function AddWriteRange(array &$field, array $feature): void
    {
        if ($field['type'] !== 'numeric' || !($field['access'] & 2)) {
            return;
        }
        $range = self::NumericRange($feature);
        if (!$range) {
            return;
        }
        // Spezielle Gerätewerte wie „vorherige Farbtemperatur“ liegen außerhalb des Reglers.
        if (\is_array($feature['presets'] ?? null)) {
            foreach ($feature['presets'] as $preset) {
                $value = $preset['value'] ?? null;
                if ((\is_int($value) || \is_float($value)) && is_finite($value) && !self::InRange($range, $value, null)) {
                    $range['presets'][] = $value;
                }
            }
        }
        $field['writeRange'] = $range;
    }

    private static function Field(array $item, int $parentAccess = 7, bool $nested = false): ?array
    {
        $access = $item['access'] ?? $parentAccess;
        if (!\is_int($access) || $access < 0 || $access > 7 || !\is_string($item['type'] ?? null)) {
            return null;
        }
        $field = ['type' => $item['type'], 'access' => $access & $parentAccess];
        if ($field['type'] === 'composite') {
            if (!\is_array($item['features'] ?? null) || !array_is_list($item['features'])
                || (!$item['features'] && ($field['access'] !== 2 || $nested || !isset($item['property'])))) {
                return null;
            }
            $field['children'] = [];
            foreach ($item['features'] as $child) {
                $name = $child['property'] ?? $child['name'] ?? null;
                if (!\is_string($name) || $name === '' || isset($field['children'][$name])) {
                    return null;
                }
                $part = self::Field($child, $field['access'], true);
                if ($part === null) {
                    return null;
                }
                if (CompositeCommand::Handles($item['property'] ?? '')) {
                    if (!empty($child['endpoint'])) {
                        $part['endpoint'] = (string) $child['endpoint'];
                    }
                    if ($part['type'] === 'numeric' && self::NumericRange($child)) {
                        $part['range'] = self::NumericRange($child);
                    }
                } else {
                    self::AddWriteRange($part, $child);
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

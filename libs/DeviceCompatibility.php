<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Nur nachgewiesene Geräteverträge. Freie Eigenschaften anderer Converter bleiben unberührt. */
final class DeviceCompatibility
{
    private const PROPERTIES = [
        'SR-ZG9092A'   => ['child_lock'],
        'SR-ZG9095B'   => ['child_lock'],
        'S60ZBTPF'     => ['child_lock'],
        'S60ZBTPG'     => ['child_lock'],
        'BHT-002'      => ['program', 'max_temperature_limit', 'floor_temperature', 'sensor'],
        'ZYA-C4-MOD-S' => ['state', 'lock_state', 'action'],
        'ZD1-EN'       => ['alarm', 'contact', 'tamper', 'battery_low'],
        'ZD2-EN'       => ['contact', 'tamper', 'battery_low']
    ];
    private const SINGLE_COMMAND = ['TS0601_switch', 'TS0601_switch_2_gang', 'TS0601_switch_3_gang'];
    private const CHANNELS = [
        ...self::SINGLE_COMMAND,
        'TS0601_switch_4_gang_1', 'TS0601_switch_4_gang_2', 'TS0601_switch_5_gang',
        'TS0601_switch_6_gang', 'TS0601_switch_8', 'TS0601_switch_8_2',
        'TS0601_switch_10', 'TS0601_switch_12', 'ZMS-206EU-3'
    ];

    public static function Supports(string $model): bool
    {
        return isset(self::PROPERTIES[$model]) || \in_array($model, self::CHANNELS, true);
    }

    public static function Applies(string $model, string $key): bool
    {
        if (isset(self::PROPERTIES[$model])) {
            return \in_array($key, self::PROPERTIES[$model], true)
                || ($model === 'BHT-002' && str_starts_with($key, 'program__'))
                || ($model === 'ZYA-C4-MOD-S' && preg_match('/^(?:lock_)?state_\d+$/D', $key));
        }
        return \in_array($model, self::CHANNELS, true) && preg_match('/^state(?:_l\d+){0,2}$/D', $key);
    }

    /** Eine leere oder strukturell defekte Beschreibung belegt keinen Funktionsverlust. */
    public static function Features(string $model, array $exposes): ?array
    {
        if (!$exposes || !array_is_list($exposes)) {
            return null;
        }
        $fields = [];
        $hasSwitch = false;
        foreach ($exposes as $expose) {
            if (!\is_array($expose) || !\is_string($expose['type'] ?? null)) {
                return null;
            }
            $group = \in_array($expose['type'], ['switch', 'lock', 'climate'], true);
            $items = $group ? ($expose['features'] ?? null) : [$expose];
            if (!\is_array($items) || !$items) {
                return null;
            }
            foreach ($items as $item) {
                $key = $item['property'] ?? $item['name'] ?? null;
                if (!\is_string($key) || $key === '' || !\is_string($item['type'] ?? null)) {
                    return null;
                }
                $hasSwitch = $hasSwitch || ($key === 'state' && $item['type'] === 'binary');
                if (!self::Applies($model, $key)) {
                    continue;
                }
                $access = $item['access'] ?? null;
                if (isset($fields[$key]) || !\is_int($access) || $access < 0 || $access > 7) {
                    return null;
                }
                $endpoint = $item['endpoint'] ?? $expose['endpoint'] ?? '';
                if (!\is_string($endpoint) && !\is_int($endpoint)) {
                    return null;
                }
                $field = ['type' => $item['type'], 'access' => $access, 'endpoint' => (string) $endpoint];
                $expectedType = match ($key) {
                    'program'                                    => 'composite',
                    'floor_temperature', 'max_temperature_limit' => 'numeric',
                    'sensor', 'lock_state', 'action'             => 'enum',
                    default                                      => 'binary'
                };
                if ($field['type'] !== $expectedType) {
                    return null;
                }
                if ($field['type'] === 'composite') {
                    $children = $item['features'] ?? null;
                    if (!\is_array($children) || !array_is_list($children) || !$children) {
                        return null;
                    }
                    foreach ($children as $child) {
                        $name = $child['property'] ?? $child['name'] ?? null;
                        $childAccess = $child['access'] ?? $access;
                        if (!\is_string($name) || $name === '' || isset($field['children'][$name])
                            || ($child['type'] ?? null) !== 'numeric' || !\is_int($childAccess) || $childAccess < 0 || $childAccess > 7) {
                            return null;
                        }
                        $field['children'][$name] = $childAccess & $access;
                    }
                    ksort($field['children']);
                }
                if ($field['type'] === 'binary') {
                    if (!is_scalar($item['value_on'] ?? null) || !is_scalar($item['value_off'] ?? null)
                        || $item['value_on'] === $item['value_off'] || (isset($item['value_toggle']) && !is_scalar($item['value_toggle']))) {
                        return null;
                    }
                    $field['tokens'] = [$item['value_on'], $item['value_off']];
                    if ($key === 'child_lock' && $field['tokens'] !== ['LOCK', 'UNLOCK']
                        && !(str_starts_with($model, 'SR-') && $field['tokens'] === ['UNLOCK', 'LOCK'])) {
                        return null;
                    }
                    if (isset($item['value_toggle'])) {
                        $field['tokens'][] = $item['value_toggle'];
                    }
                }
                if ($field['type'] === 'enum') {
                    if (!\is_array($item['values'] ?? null) || !array_is_list($item['values']) || $item['values'] === []) {
                        return null;
                    }
                    foreach ($item['values'] as $value) {
                        if (!\is_string($value) || $value === '') {
                            return null;
                        }
                    }
                    $field['values'] = $item['values'];
                }
                $fields[$key] = $field;
            }
        }
        if (($fields === [] && !$hasSwitch)
            || ($model === 'ZYA-C4-MOD-S' && array_slice($fields['state']['tokens'] ?? [], 0, 2) !== ['LOCK', 'UNLOCK'])) {
            return null;
        }
        ksort($fields);
        return $fields;
    }

    /** Auch Skripte mit fest eingetragenen IDs können eine entfallene Variable noch verwenden. */
    public static function ProtectedIdent(array $policy, string $ident): bool
    {
        if (!$policy || !self::Applies($policy['model'], $ident)) {
            return false;
        }
        $root = explode('__', $ident, 2)[0];
        return !empty($policy['blocked']) || isset($policy['retired'][$root]) || self::IsEcho($policy, $ident);
    }

    /** Ein doppeltes Suffix muss aus zwei echten Kanälen stammen. Explizite Eigenschaften gehen vor. */
    public static function IsEcho(array $policy, string $key): bool
    {
        return !isset($policy['fields'][$key]) && preg_match('/^(state_l\d+)_(l\d+)$/D', $key, $parts)
            && isset($policy['fields'][$parts[1]], $policy['fields']['state_' . $parts[2]]);
    }

    /** Gemeinsame Prüfung von typisierten und freien MQTT-Aufträgen, ohne Umschreiben der Nutzlast. */
    public static function RejectReason(array $policy, string $operation, array $payload, string $endpoint = ''): ?string
    {
        if (!$policy) {
            return null;
        }
        $model = $policy['model'];
        $fields = $policy['fields'];
        $channels = 0;
        foreach ($payload as $key => $value) {
            $key = (string) $key;
            if (!self::Applies($model, $key)) {
                continue;
            }
            if (!empty($policy['blocked'])) {
                return 'definition unavailable';
            }
            if ($endpoint !== '') {
                if ($key === 'state' && isset($fields['state_' . $endpoint])) {
                    $key .= '_' . $endpoint;
                } elseif (($fields[$key]['endpoint'] ?? '') !== $endpoint && !($model === 'ZYA-C4-MOD-S' && $endpoint === '1')) {
                    return 'endpoint mismatch';
                }
            }
            $root = explode('__', $key, 2)[0];
            $field = $fields[$root] ?? null;
            if (!$field || !($field['access'] & ($operation === 'get' ? 4 : 2))) {
                return 'missing property or access';
            }
            if ($operation === 'get') {
                continue;
            }
            if (str_starts_with($key, 'state_l') && \in_array($model, self::CHANNELS, true)) {
                ++$channels;
                if (($channels > 1 && \in_array($model, self::SINGLE_COMMAND, true))
                    || ($model === 'ZMS-206EU-3' && $endpoint === '' && array_key_exists('state', $payload))) {
                    return 'incompatible channel combination';
                }
            }
            if ($field['type'] === 'numeric' && !\is_int($value) && !\is_float($value)) {
                return 'invalid numeric value';
            }
            if ($field['type'] === 'composite') {
                if ($root !== $key || !\is_array($value) || array_is_list($value)) {
                    return 'invalid composite value';
                }
                foreach ($value as $name => $part) {
                    if (!(($field['children'][$name] ?? 0) & 2) || (!\is_int($part) && !\is_float($part))) {
                        return 'invalid schedule field';
                    }
                }
            }
            if ($field['type'] === 'binary') {
                $token = $model === 'ZYA-C4-MOD-S' && \is_array($value) ? ($value['state'] ?? null) : $value;
                if ($model === 'ZYA-C4-MOD-S' && $token === 'TOGGLE') {
                    continue;
                }
                if (!\in_array($token, $field['tokens'], true)) {
                    return 'invalid binary token';
                }
            }
            if ($field['type'] === 'enum' && !\in_array($value, $field['values'], true)) {
                return 'invalid enum value';
            }
        }
        return null;
    }
}

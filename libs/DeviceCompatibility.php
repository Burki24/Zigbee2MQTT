<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Nur nachgewiesene Geräteverträge. Freie Eigenschaften anderer Converter bleiben unberührt. */
final class DeviceCompatibility
{
    /** Reine Meldungen dieser Converter. Kein Eingriff in eingehende Werte oder in die Variablenmigration. */
    private const READ_ONLY = [
        'S1-TL'                => ['smoke', 'alarm_state', 'test', 'battery_low', 'temperature', 'humidity'],
        'micro-duo'            => ['last_alarm', 'overheat_threshold', 'power_overload_threshold', 'device_temperature_relay', 'device_temperature'],
        '3RSP02028BZ'          => ['ac_frequency', 'power', 'power_factor', 'energy', 'current', 'voltage'],
        'TS0601_thermostat_14' => ['state'],
        'GM25TEQ-TYZ-2/25'     => ['fault']
    ];
    private const PROPERTIES = [
        'SR-ZG9092A'            => ['child_lock'],
        'SR-ZG9095B'            => ['child_lock'],
        'S60ZBTPF'              => ['child_lock'],
        'S60ZBTPG'              => ['child_lock'],
        'BHT-002'               => ['program', 'max_temperature_limit', 'floor_temperature', 'sensor'],
        'ZYA-C4-MOD-S'          => ['state', 'lock_state', 'action'],
        'ZD1-EN'                => ['alarm', 'contact', 'tamper', 'battery_low'],
        'ZD2-EN'                => ['contact', 'tamper', 'battery_low'],
        'TS0601_thermostat_14'  => ['boost_heating', 'scale_protection', 'state'],
        'TS011F_with_threshold' => ['backlight_mode'],
        '9290019758'            => ['motion_sensitivity'],
        'GW003-AS-IN-TE-FC'     => ['quiet_fan'],
        'GM25TEQ-TYZ-2/25'      => ['fault', 'calibration']
    ];
    // SML002 meldet auch mit der alten Dreierauswahl alle fünf Stufen über denselben Converter.
    private const HUE_SENSITIVITY = ['low', 'medium', 'high', 'very_high', 'max'];
    private const SINGLE_COMMAND = ['TS0601_switch', 'TS0601_switch_2_gang', 'TS0601_switch_3_gang'];
    private const CHANNELS = [
        ...self::SINGLE_COMMAND,
        'TS0601_switch_4_gang_1', 'TS0601_switch_4_gang_2', 'TS0601_switch_5_gang',
        'TS0601_switch_6_gang', 'TS0601_switch_8', 'TS0601_switch_8_2',
        'TS0601_switch_10', 'TS0601_switch_12', 'ZMS-206EU-3'
    ];

    public static function HasReadOnlyFields(string $model): bool
    {
        return isset(self::READ_ONLY[$model]);
    }

    public static function IsReadOnly(string $model, string $key): bool
    {
        return \in_array($key, self::READ_ONLY[$model] ?? [], true);
    }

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
        return \in_array($model, self::CHANNELS, true) && preg_match('/^state(?:_l\d+)*$/D', $key);
    }

    /** Andere TS011F-Varianten und alte, freie Aliase ohne eigenen Diagnosedatenpunkt erhalten. */
    public static function HasTongouBacklight(array $info): bool
    {
        $manufacturer = $info['manufacturerName'] ?? '';
        if ($manufacturer !== '' && $manufacturer !== '_TZ3000_cayepv1a') {
            return false;
        }
        foreach ($info['exposes'] as $item) {
            if (($item['property'] ?? $item['name'] ?? '') === 'backlight_mode'
                && ($manufacturer !== '' || (($item['type'] ?? '') === 'binary' && ($item['access'] ?? null) === 5))) {
                return true;
            }
        }
        return false;
    }

    /** Eine leere oder strukturell defekte Beschreibung belegt keinen Funktionsverlust. */
    public static function Features(string $model, array $exposes): ?array
    {
        if (!$exposes || !array_is_list($exposes)) {
            return null;
        }
        $fields = [];
        $hasBaseFeature = false;
        foreach ($exposes as $expose) {
            if (!\is_array($expose) || !\is_string($expose['type'] ?? null)) {
                return null;
            }
            $group = \in_array($expose['type'], ['switch', 'lock', 'climate'], true)
                || ($model === 'GM25TEQ-TYZ-2/25' && $expose['type'] === 'cover');
            $items = $group ? ($expose['features'] ?? null) : [$expose];
            if (!\is_array($items) || !$items) {
                return null;
            }
            foreach ($items as $item) {
                $key = $item['property'] ?? $item['name'] ?? null;
                if (!\is_string($key) || $key === '' || !\is_string($item['type'] ?? null)) {
                    return null;
                }
                $hasBaseFeature = $hasBaseFeature || ($key === 'state' && $item['type'] === 'binary')
                    || ($model === 'TS011F_with_threshold' && $key === 'indicator_mode' && $item['type'] === 'enum')
                    || ($model === 'GM25TEQ-TYZ-2/25' && $key === 'position' && $item['type'] === 'numeric');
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
                if (\in_array($model, self::CHANNELS, true) && $endpoint !== ''
                    && ($key !== 'state_' . $endpoint || ($expose['endpoint'] ?? $endpoint) !== $endpoint)) {
                    return null;
                }
                $field = ['type' => $item['type'], 'access' => $access, 'endpoint' => (string) $endpoint];
                $expectedType = match ($key) {
                    'program'                                              => 'composite',
                    'floor_temperature', 'max_temperature_limit'           => 'numeric',
                    'sensor', 'lock_state', 'action', 'motion_sensitivity' => 'enum',
                    default                                                => 'binary'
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
                    if (\in_array($model, ['ZD1-EN', 'ZD2-EN'], true)
                        && $field['tokens'] !== ($key === 'contact' ? [false, true] : [true, false])) {
                        return null;
                    }
                    if (isset($item['value_toggle'])) {
                        $field['tokens'][] = $item['value_toggle'];
                    }
                    if ((\in_array($key, ['calibration', 'backlight_mode'], true) && $field['tokens'] !== ['ON', 'OFF'])
                        || (\in_array($key, ['quiet_fan', 'fault'], true) && $field['tokens'] !== [true, false])) {
                        return null;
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
        if (($fields === [] && !$hasBaseFeature)
            || ($model === 'ZYA-C4-MOD-S' && array_slice($fields['state']['tokens'] ?? [], 0, 2) !== ['LOCK', 'UNLOCK'])) {
            return null;
        }
        ksort($fields);
        return $fields;
    }

    /** Zusätzliche Geräteinformationen dürfen einen Expose-Zugriff nur einschränken. */
    public static function ReconcileAccess(string $model, array $fields, array $info): array
    {
        if (\in_array($model, ['S60ZBTPF', 'S60ZBTPG'], true) && isset($fields['child_lock'])) {
            foreach (['softwareBuildID', 'software_build_id'] as $name) {
                $version = $info[$name] ?? '';
                if ($version !== '' && (!\is_string($version) || !preg_match('/^\d+\.\d+\.\d+$/D', $version)
                    || version_compare($version, '2.1.4', '<'))) {
                    $fields['child_lock']['access'] &= ~2;
                    $fields['child_lock']['conflict'] = true;
                }
            }
        }
        if ($model === 'TS011F_with_threshold' && isset($fields['backlight_mode'])) {
            $fields['backlight_mode']['access'] &= 5;
            $fields['backlight_mode']['conflict'] = true;
        }
        if ($model === 'GM25TEQ-TYZ-2/25') {
            if (isset($fields['fault'])) {
                $fields['fault']['access'] &= 1;
                $fields['fault']['conflict'] = true;
            }
            if (isset($fields['calibration'])) {
                $fields['calibration']['access'] &= 3;
            }
        }
        if ($model === '9290019758' && isset($fields['motion_sensitivity'])) {
            $values = $fields['motion_sensitivity']['values'];
            if (!array_diff(['low', 'medium', 'high'], $values)) {
                $fields['motion_sensitivity']['values'] = array_values(array_unique(array_merge($values, self::HUE_SENSITIVITY)));
            }
        }
        // Der vorgeschlagene DP 101 schaltet das Ventil unabhängig vom Heizmodus.
        // Bestehende Automationen dürfen dadurch keine neue Schaltfunktion erhalten.
        if ($model === 'TS0601_thermostat_14' && isset($fields['state'])) {
            $fields['state']['access'] &= 1;
            $fields['state']['conflict'] = true;
        }
        if ($model === 'BHT-002' && isset($fields['floor_temperature'])) {
            if ($fields['floor_temperature']['access'] & 2) {
                $fields['floor_temperature']['access'] &= ~2;
                $fields['floor_temperature']['conflict'] = true;
            }
            // Beim Bodenfühler ist DP 101 ein Messwert. Alte Zeitpläne nicht zurückschreiben.
            if (\in_array($info['manufacturerName'] ?? '', ['', '_TZE284_ye5jkfsb'], true)) {
                foreach (['program', 'max_temperature_limit'] as $key) {
                    if (isset($fields[$key])) {
                        $fields[$key]['access'] = 0;
                        $fields[$key]['conflict'] = true;
                    }
                }
            }
        }
        return $fields;
    }

    /** Auch Skripte mit fest eingetragenen IDs können eine entfallene Variable noch verwenden. */
    public static function ProtectedIdent(array $policy, string $ident): bool
    {
        if (!$policy || !self::Applies($policy['model'], $ident)) {
            return false;
        }
        $root = explode('__', $ident, 2)[0];
        return !empty($policy['blocked']) || isset($policy['retired'][$root]) || self::IsEcho($policy, $ident)
            || ($policy['model'] === 'ZYA-C4-MOD-S' && \in_array($ident, ['state_1', 'lock_state_1'], true))
            || (!isset($policy['fields'][$root]) && \in_array($policy['model'], ['BHT-002', 'S60ZBTPF', 'S60ZBTPG', 'TS0601_thermostat_14'], true));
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
            if ($operation === 'set' && self::IsReadOnly($model, $key)) {
                return 'read-only measurement or alarm';
            }
            if (!self::Applies($model, $key)) {
                continue;
            }
            if (!empty($policy['blocked'])) {
                return 'definition unavailable';
            }
            if ($model === 'ZYA-C4-MOD-S' && ($endpoint !== '' && $endpoint !== '1' || !empty($fields[$key]['conflict']))) {
                return 'unverified lock endpoint';
            }
            if ($endpoint !== '') {
                if ($key === 'state' && isset($fields['state_' . $endpoint])) {
                    $key .= '_' . $endpoint;
                    if (array_key_exists($key, $payload)) {
                        return 'duplicate endpoint command';
                    }
                } elseif ($model === '9290019758' && ($fields[$key]['endpoint'] ?? '') === '') {
                    // SML002 ordnet default und ep2 dem Belegungssensor auf Endpunkt 2 zu.
                    if (!\in_array($endpoint, ['2', 'ep2', 'default'], true)) {
                        return 'endpoint mismatch';
                    }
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
            // Das generische Switch-Expose nennt TOGGLE. Die geprüften Tuya-Converter kennen nur ON/OFF.
            if (\in_array($model, self::CHANNELS, true) && $value === 'TOGGLE') {
                return 'unsupported switch toggle';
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
                if ($model === 'ZYA-C4-MOD-S') {
                    if (\is_array($value)) {
                        if (array_diff_key($value, ['state' => true, 'code' => true])
                            || (array_key_exists('code', $value) && !\is_string($value['code']))) {
                            return 'invalid lock command';
                        }
                        $value = $value['state'] ?? null;
                    }
                    if (!\is_string($value) || !\in_array(strtoupper($value), ['LOCK', 'UNLOCK', 'TOGGLE'], true)) {
                        return 'invalid lock token';
                    }
                    continue;
                }
                if (!\in_array($value, $field['tokens'], true)) {
                    return 'invalid binary token';
                }
            }
            if ($model === '9290019758' && $key === 'motion_sensitivity' && \is_string($value)
                && !\in_array($value, $field['values'], true)) {
                // getFromLookup akzeptiert auch abweichende Großschreibung. Die Nutzlast bleibt unverändert.
                $value = strtolower($value);
            }
            if ($field['type'] === 'enum' && !\in_array($value, $field['values'], true)) {
                return 'invalid enum value';
            }
        }
        return null;
    }
}

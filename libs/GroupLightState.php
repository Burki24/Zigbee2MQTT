<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Z2M filtert nur diese Lichtwerte. Ein fehlender Schlüssel in einer Teilmeldung ist kein Widerruf. */
final class GroupLightState
{
    private const FEATURES = ['brightness', 'color_temp', 'color_xy', 'color_hs', 'color'];

    /** Nur die Extension kennt auch nicht aufgelöste Mitglieder und doppelte Farb-Properties. */
    public static function Capabilities(array $reply): ?array
    {
        $names = $reply['light']['group_capabilities'] ?? null;
        $features = $reply['light']['features'] ?? null;
        $members = $reply['members'] ?? null;
        if (!\is_array($names) || !array_is_list($names) || !\is_array($features) || !array_is_list($features)
            || !\is_array($members) || !array_is_list($members) || ($reply['light']['type'] ?? '') !== 'light') {
            return null;
        }
        if (self::MemberKeys($members) === null) {
            return null;
        }
        foreach ($names as $name) {
            if (!\in_array($name, self::FEATURES, true)) {
                return null;
            }
        }
        $supported = array_fill_keys($names, true);
        $seen = [];
        foreach ($features as $feature) {
            if (!\is_array($feature) || !\is_string($feature['property'] ?? null)) {
                return null;
            }
            $name = $feature['name'] ?? $feature['property'];
            if (!\is_string($name) || $name === '') {
                return null;
            }
            if (\in_array($name, self::FEATURES, true)) {
                if (!isset($supported[$name])) {
                    return null;
                }
                $seen[$name] = true;
            }
        }
        // color_xy und color_hs teilen sich dieselbe Property. Die Extension führt sie zusammen.
        if (self::HasColor($supported) !== self::HasColor($seen)
            || isset($supported['brightness']) !== isset($seen['brightness'])
            || isset($supported['color_temp']) !== isset($seen['color_temp'])
            || ($members === [] && $features !== [])) {
            return null;
        }
        return $supported;
    }

    /** Die Extension kann SET beim Zusammenführen mehrerer Mitglieder entziehen. */
    public static function Writable(array $supported, array $features): array
    {
        foreach ($features as $feature) {
            if (!isset($feature['access']) || ((int) $feature['access'] & 2)) {
                continue;
            }
            $property = $feature['property'];
            if ($property === 'color') {
                unset($supported['color'], $supported['color_xy'], $supported['color_hs']);
            } else {
                unset($supported[$property]);
            }
        }
        return $supported;
    }

    /** Namen und Reihenfolge können abweichen. Die Paarung aus IEEE und Endpoint muss identisch sein. */
    public static function MemberKeys(array $members): ?array
    {
        $keys = [];
        foreach ($members as $member) {
            $address = $member['ieee_address'] ?? null;
            $endpoint = $member['endpoint'] ?? null;
            if (!\is_string($address) || !preg_match('/^0x(?!0{16}$)[a-f0-9]{16}$/iD', $address)
                || (!\is_string($endpoint) && !\is_int($endpoint)) || !ctype_digit((string) $endpoint)
                || (int) $endpoint < 1 || (int) $endpoint > 255) {
                return null;
            }
            $key = strtolower($address) . '/' . (int) $endpoint;
            if (isset($keys[$key])) {
                return null;
            }
            $keys[$key] = true;
        }
        ksort($keys);
        return array_keys($keys);
    }

    public static function Filter(array $payload, array $supported): array
    {
        foreach (['brightness', 'color_temp'] as $name) {
            if (!isset($supported[$name])) {
                unset($payload[$name]);
            }
        }
        $color = self::HasColor($supported);
        $mode = $payload['color_mode'] ?? null;
        $valid = match ($mode) {
            'xy', 'hs'   => isset($supported['color_' . $mode]) || isset($supported['color']),
            'color_temp' => isset($supported['color_temp']),
            default      => $color || isset($supported['color_temp'])
        };
        if (!$valid) {
            unset($payload['color_mode']);
        }
        if (!$color || (!$valid && \in_array($mode, ['xy', 'hs'], true))) {
            unset($payload['color']);
        }
        return $payload;
    }

    /** Entfallene Variablen behalten ihre IDs, Archive und benutzerdefinierten Aktionen. */
    public static function ProtectedIdents(array $supported): array
    {
        $idents = [];
        if (!isset($supported['brightness'])) {
            array_push($idents, 'brightness', 'brightness_presets');
        }
        if (!isset($supported['color_temp'])) {
            array_push($idents, 'color_temp', 'color_temp_kelvin', 'color_temp_presets');
        }
        if (!self::HasColor($supported)) {
            array_push($idents, 'color', 'color_xy', 'color_hs', 'color_rgb');
            if (!isset($supported['color_temp'])) {
                $idents[] = 'color_mode';
            }
        }
        return $idents;
    }

    private static function HasColor(array $supported): bool
    {
        return isset($supported['color_xy']) || isset($supported['color_hs']) || isset($supported['color']);
    }
}

<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Namen aus dem MQTT-Vertrag, unabhängig von Hersteller und Modell. */
final class PayloadPrivacy
{
    // Mehrdeutige Felder dürfen in der Diagnose strenger behandelt werden als in Zustandsmeldungen.
    public const DEBUG_KEYS = [...self::CREDENTIALS, ...self::CONTEXT_KEYS, 'username'];
    private const CREDENTIALS = [
        'arm_code', 'pin_code', 'rfid_code', 'card_code', 'card_number',
        'ephemeral_pin_code', 'unlock_door_with_timeout', 'integration_code', 'install_code',
        'network_key', 'password', 'passphrase', 'access_token', 'api_key', 'client_secret'
    ];

    private const CONTEXT_KEYS = ['action_code', 'code', 'pin'];

    /** Schneller Pfad für häufige Messwerte. Escapes erfordern eine Prüfung der dekodierten Schlüssel. */
    public static function NeedsInspection(string $json): bool
    {
        if (str_contains($json, '\\u')) {
            return true;
        }
        static $keys = null;
        $keys ??= array_map(self::Normalize(...), [...self::CREDENTIALS, ...self::CONTEXT_KEYS]);
        $normalized = self::Normalize($json);
        foreach ($keys as $key) {
            if (str_contains($normalized, $key)) {
                return true;
            }
        }
        return false;
    }

    /** Auch abgeflachte Composite-Idents prüfen. Ein error_code oder IR-Code ist kein Zugangscode. */
    public static function Sensitive(string $key, bool $access): bool
    {
        static $credentials = null;
        static $context = null;
        $credentials ??= array_map(self::Normalize(...), self::CREDENTIALS);
        $context ??= array_map(self::Normalize(...), self::CONTEXT_KEYS);
        foreach (explode('__', $key) as $segment) {
            $name = self::Normalize($segment);
            if (\in_array($name, $credentials, true) || ($access && \in_array($name, $context, true))) {
                return true;
            }
        }
        return false;
    }

    /** Bereinigt nur Zustandsdaten. JSON-Objekte und Listen müssen unterscheidbar bleiben. */
    public static function Filter(array|\stdClass &$data, bool $access): bool
    {
        $fields = (array) $data;
        $access = $access || array_intersect_key($fields, [
            'arm_action' => true, 'arm_code' => true, 'action_transaction' => true, 'action_zone' => true,
            'lock_state' => true, 'pin_code' => true, 'rfid_code' => true
        ]) !== [] || \in_array($fields['state'] ?? null, ['LOCK', 'UNLOCK'], true)
            || \in_array($fields['action'] ?? null, ['disarm', 'arm_day_zones', 'arm_night_zones', 'arm_all_zones'], true);
        $changed = false;
        foreach ($fields as $key => $value) {
            if (\is_string($key) && self::Sensitive($key, $access)) {
                unset($fields[$key]);
                $changed = true;
            } elseif ((\is_array($value) || $value instanceof \stdClass) && self::Filter($value, $access)) {
                $fields[$key] = $value;
                $changed = true;
            }
        }
        if ($changed) {
            $data = $data instanceof \stdClass ? (object) $fields : $fields;
        }
        return $changed;
    }

    private static function Normalize(string $name): string
    {
        return strtolower(str_replace(['_', '-'], '', $name));
    }
}

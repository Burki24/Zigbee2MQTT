<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Pflichtfelder und optionale Felder ergeben sich aus dem Converter-Format, nicht aus der Anzahl der Exposes. */
final class CompositeCommand
{
    public const ENROLL = 'credential_enroll';
    public const DELETE = 'credential_delete';
    public const CLEAR = 'ephemeral_clear_pin_code';
    public const CLEAR_ALL = 'ephemeral_clear_all_pin_code';

    // Die Zeitfelder werden als vorzeichenlose Sekunden seit dem 01.01.2000 übertragen.
    private const ZIGBEE_EPOCH = 946684800;
    private const KEYS = [self::ENROLL, self::DELETE, 'ephemeral_pin_code', 'card_code', 'unlock_door_with_timeout', self::CLEAR, self::CLEAR_ALL, 'arm_mode'];

    public static function Handles(string $key): bool
    {
        return \in_array($key, self::KEYS, true);
    }

    public static function Contains(array $payload): bool
    {
        return (bool) array_intersect(self::KEYS, array_keys($payload));
    }

    public static function Valid(string $key, mixed $value, bool $confirmedRemoval): bool
    {
        if (!self::Handles($key)) {
            return false;
        }
        if ($key === self::CLEAR_ALL) {
            return $confirmedRemoval && $value instanceof \stdClass && (array) $value === [];
        }
        if (!\is_array($value)) {
            return false;
        }
        if ($key === self::ENROLL || $key === self::DELETE) {
            $allowed = ['type', 'member_id', 'administrator'];
            if ($key === self::DELETE) {
                $allowed[] = 'credential_id';
                if (!self::Integer($value['credential_id'] ?? null, 1, 998)) {
                    return false;
                }
            }
            return !array_diff(array_keys($value), $allowed)
                && \in_array($value['type'] ?? null, ['pin', 'fingerprint'], true)
                && self::Integer($value['member_id'] ?? null, 1, 999)
                && (!array_key_exists('administrator', $value) || \is_bool($value['administrator']));
        }
        if ($key === self::CLEAR) {
            return $confirmedRemoval && count($value) === 1 && self::Integer($value['userid'] ?? null, 1, 20);
        }
        if ($key === 'arm_mode') {
            return self::Panel($value);
        }
        if ($key === 'unlock_door_with_timeout') {
            return count($value) === 2 && self::Integer($value['timeout'] ?? null, 0, 0xFFFFFFFF)
                && self::Digits($value['pin_code'] ?? null);
        }

        $card = $key === 'card_code';
        $code = $card ? 'card_number' : 'pincode';
        $offset = array_key_exists('timezone', $value) ? $value['timezone'] : 0;
        if (array_diff(array_keys($value), ['start_time', 'end_time', 'userid', 'valid_times', $code, 'timezone'])
            || !self::Integer($value['userid'] ?? null, $card ? 501 : 1, $card ? 520 : 20)
            || !self::Integer($value['valid_times'] ?? null, 0, 255)
            || !(\is_int($offset) || \is_float($offset)) || !is_finite($offset) || $offset < -12 || $offset > 14
            || fmod($offset * 4, 1) !== 0.0
            || !\is_int($value['start_time'] ?? null) || !\is_int($value['end_time'] ?? null)
            || $value['start_time'] >= $value['end_time'] || $value['start_time'] + $offset * 3600 < self::ZIGBEE_EPOCH
            || $value['end_time'] + $offset * 3600 > self::ZIGBEE_EPOCH + 0xFFFFFFFF) {
            return false;
        }

        return $card ? \is_string($value[$code] ?? null) && preg_match('/^(?:0x)?[0-9a-f]{8}$/iD', $value[$code]) === 1
            : self::Digits($value[$code] ?? null);
    }

    private static function Digits(mixed $value): bool
    {
        return \is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1;
    }

    private static function Integer(mixed $value, int $min, int $max): bool
    {
        return \is_int($value) && $value >= $min && $value <= $max;
    }

    private static function Panel(array $value): bool
    {
        $mode = $value['mode'] ?? null;
        if (array_key_exists('transaction', $value)) {
            return count($value) === 2 && self::Integer($value['transaction'], 0, 255)
                && \in_array($mode, ['disarm', 'arm_day_zones', 'arm_night_zones', 'arm_all_zones', 'invalid_code', 'not_ready', 'already_disarmed'], true);
        }
        return !array_diff(array_keys($value), ['mode', 'seconds', 'audible_notif', 'delay'])
            && \in_array($mode, ['disarm', 'arm_day_zones', 'arm_night_zones', 'arm_all_zones', 'exit_delay', 'entry_delay', 'not_ready', 'in_alarm', 'arming_stay', 'arming_night', 'arming_away'], true)
            && (!array_key_exists('delay', $value) || (!isset($value['seconds']) && self::Integer($value['delay'], 0, 255)))
            && (!array_key_exists('seconds', $value) || self::Integer($value['seconds'], 0, 255))
            && (!array_key_exists('audible_notif', $value) || self::Integer($value['audible_notif'], 0, 1));
    }
}

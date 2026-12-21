<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

require_once dirname(__DIR__) . '/libs/FP400Zone.php';

/** Both versions hash the compact JSON in its original field order, without the checksum. */
final class NativeZoneBackupFormat
{
    public const MAX_BYTES = 32768;
    public const IEEE = '/\A0x(?!0{16})[a-f0-9]{16}\z/';
    public const COMMENT = '/\A[^\x00-\x1f]{0,200}\z/u';

    public static function Decode(string $bytes): ?array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        // Decode objects separately so that {} or {"0": ...} cannot stand in for an array.
        $data = json_decode($bytes, false, 10);
        $keys = ['format', 'version', 'created', 'comment', 'device', 'mounting', 'zones', 'checksum'];
        if (($data->version ?? null) === 2) {
            $keys[] = 'areas';
            if (!self::HasFields($data->areas ?? null, FP400Zone::AREA_KEYS) || FP400Zone::NormalizeAreas((array) $data->areas) === null) {
                return null;
            }
        } elseif (($data->version ?? null) !== 1) {
            return null;
        }
        if (!self::HasFields($data, $keys) || $data->format !== 'Zigbee2MQTT.FP400.NativeZones'
            || !\is_string($data->created) || strlen($data->created) !== 25 || str_contains($data->created, "\0")
            || !\is_string($data->comment) || !preg_match(self::COMMENT, $data->comment)
            || !\is_string($data->checksum) || !\is_array($data->zones) || \count($data->zones) > 8) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat(DATE_ATOM, $data->created);
        $device = $data->device;
        if (!$date || $date->format(DATE_ATOM) !== $data->created || abs($date->getOffset()) > 14 * 3600
            || !self::HasFields($device, ['model', 'ieee', 'name', 'firmware']) || $device->model !== 'FP400'
            || !\is_string($device->ieee) || !preg_match(self::IEEE, $device->ieee)
            || !\is_string($device->name) || !preg_match('/\A[^\x00-\x1f]*\z/u', $device->name)
            || ($device->firmware !== null && !\is_int($device->firmware) && !\is_string($device->firmware))
            || !self::ValidMounting($data->mounting)) {
            return null;
        }
        $fields = \count($keys) + \count((array) $device) + \count((array) $data->mounting) + \count((array) ($data->areas ?? []));
        $seen = [];
        foreach ($data->zones as $zone) {
            if (!self::HasFields($zone, ['zone_id', 'mask_hex', 'enabled', 'label'])
                || FP400Zone::Normalize((array) $zone) === null || isset($seen[$zone->zone_id])
                || !\is_string($zone->label) || strlen($zone->label) > 160 || preg_match('/[\x00-\x1f]/', $zone->label)) {
                return null;
            }
            $seen[$zone->zone_id] = true;
            $fields += \count((array) $zone);
        }

        // json_decode keeps only the last occurrence of a key. Count separators outside
        // JSON strings in the validated input to detect duplicates before hashing.
        if (preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*F)|:/s', $bytes) !== $fields) {
            return null;
        }
        $checksum = $data->checksum;
        unset($data->checksum);
        if (!hash_equals(hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)), $checksum)) {
            return null;
        }
        return json_decode($bytes, true, 10, JSON_THROW_ON_ERROR);
    }

    private static function HasFields(mixed $value, array $fields): bool
    {
        return $value instanceof \stdClass && \count((array) $value) === \count($fields)
            && array_diff($fields, array_keys((array) $value)) === [];
    }

    private static function ValidMounting(mixed $mounting): bool
    {
        if (!self::HasFields($mounting, ['mode', 'side', 'height', 'editor_mode', 'direction'])
            || !\in_array($mounting->mode, [null, 'wall', 'ceiling'], true)
            || !\in_array($mounting->editor_mode, [null, 'wall', 'ceiling'], true)
            || !\in_array($mounting->side, [null, 'wall', 'left_corner', 'right_corner'], true)
            || ($mounting->height !== null && (!\is_int($mounting->height) || $mounting->height < 1 || $mounting->height > 65535))) {
            return false;
        }
        $direction = $mounting->direction;
        if ($direction === null) {
            return true;
        }
        if (!\is_array($direction) || \count($direction) !== 2) {
            return false;
        }
        foreach ($direction as $value) {
            if ((!\is_int($value) && !\is_float($value)) || abs($value) > 1) {
                return false;
            }
        }
        return hypot(...$direction) > 0;
    }
}

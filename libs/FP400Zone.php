<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

final class FP400Zone
{
    public const AREA_KEYS = ['entry_exit_mask_hex', 'interference_mask_hex', 'edge_mask_hex'];

    /** An all-zero area clears a configuration mask. Numbered zones must remain nonempty. */
    public static function NormalizeAreas(mixed $areas): ?array
    {
        if (!\is_array($areas) || \count($areas) !== \count(self::AREA_KEYS)) {
            return null;
        }
        $normalized = [];
        foreach (self::AREA_KEYS as $key) {
            $mask = $areas[$key] ?? null;
            if (!\is_string($mask) || preg_match('/\A[0-9a-f]{80}\z/i', $mask) !== 1) {
                return null;
            }
            $normalized[$key] = strtolower($mask);
        }
        return $normalized;
    }

    public static function Normalize(array $entry): ?array
    {
        $id = $entry['zone_id'] ?? null;
        $mask = $entry['mask_hex'] ?? null;
        $enabled = $entry['enabled'] ?? null;
        if (!\is_int($id) || $id < 1 || $id > 8 || !\is_string($mask) || preg_match('/\A[0-9a-f]{80}\z/i', $mask) !== 1
            || $mask === str_repeat('0', 80) || !\is_bool($enabled)) {
            return null;
        }
        return ['zone_id' => $id, 'mask_hex' => strtolower($mask), 'enabled' => $enabled];
    }
}

<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

final class FP400Zone
{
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

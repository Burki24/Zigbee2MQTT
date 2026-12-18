<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/**
 * Empfangene Listen ohne direkte Bestätigung. Modell und Expose müssen zusammenpassen.
 * native_zones behält den eigenen transaktionsgebundenen FP400-Vertrag.
 */
final class DynamicListDefinition
{
    // Modelle mit gradient: true in zigbee-herdsman-converters 26.143.0.
    private const HUE_GRADIENT = [
        '046677590161', '4080248U9', '8719514434479', '8719514434530', '8719514434592', '915005986901',
        '915005987001', '915005987101', '915005987301', '915005987401', '915005987501', '915005987601',
        '915005987701', '915005987801', '915005987901', '915005988001', '915005988101', '915005988201',
        '915005988401', '915005988501', '915005988502', '915005988602', '929002422702', '929002422801',
        '929002422901', '929002994901', '929003116301', '929003116501', '929003479901', '929003498601',
        '929003516101', '929003674601', '929003693901', '929003711201', '929003858301', '929004276802',
        '929004277102', '929004284702', '929004320801', '929004320901', '929004321001', '929004440102',
        '929004456604', '929004581801', '929004581901', '929004582001', '929004608001', '929004610401',
        '929004611102'
    ];

    private const NEGATIVE_POWER = ['SPM01', 'SPM02', 'SPM01V2.5'];

    private function __construct(
        public readonly string $path,
        public readonly string $identity,
        private readonly array $fields,
        private readonly array $codes
    ) {
    }

    /** Nur diese MQTT-Felder können den Zustand einer unterstützten Liste ändern. */
    public static function IsRelevant(array $payload): bool
    {
        foreach (['faults', 'alarms', 'alarm_active', 'targets', 'mmwave_targets', 'schedule', 'gradient', 'weather_alerts_interest'] as $key) {
            if (array_key_exists($key, $payload)) {
                return true;
            }
        }
        return false;
    }

    public static function Resolve(string $model, array $exposes): ?self
    {
        $spec = match ($model) {
            'TS0601_din_1', 'TS0601_din_4', 'RMDZB-1PNL63', 'STB3L-125-ZJ', 'ZXB3-125',
            'SMKG-2KNL-SD', 'SPM01', 'SPM02', 'SPM01V2.5' => ['faults', 1, 'enum', 'code'],
            'amina S'                                     => ['alarms', 5, 'enum', 'code'],
            'HALO+'                                       => ['weather_alerts_interest', 3, 'enum', 'code'],
            'VZM32-SN'                                    => ['mmwave_targets', 1, 'composite', 'target', ['id', 'x', 'y', 'z', 'dop']],
            'FP400'                                       => ['targets', 1, 'composite', 'target', ['id', 'x', 'y', 'zone']],
            'ZNCWWSQ01LM'                                 => ['schedule', 3, 'composite', 'position', ['days', 'hour', 'minute', 'size']],
            default                                       => \in_array($model, self::HUE_GRADIENT, true) ? ['gradient', 7, 'text', 'position'] : null
        };
        if ($spec === null) {
            return null;
        }
        [$path, $access, $type, $identity] = $spec;
        $list = null;
        foreach ($exposes as $feature) {
            if (($feature['property'] ?? null) !== $path) {
                continue;
            }
            if ($list !== null || ($feature['type'] ?? null) !== 'list' || ($feature['access'] ?? null) !== $access) {
                return null;
            }
            $list = $feature;
        }
        $item = $list['item_type'] ?? null;
        if (($item['type'] ?? null) !== $type || ($item['access'] ?? null) !== $access) {
            return null;
        }
        $fields = $spec[4] ?? [];
        if ($fields !== []) {
            if (!\is_array($item['features'] ?? null)) {
                return null;
            }
            $seen = [];
            foreach ($item['features'] as $feature) {
                $field = $feature['property'] ?? null;
                if (!\in_array($field, $fields, true) || isset($seen[$field])
                    || ($feature['access'] ?? null) !== $access
                    || ($feature['type'] ?? null) !== ($field === 'days' ? 'enum' : 'numeric')) {
                    return null;
                }
                $seen[$field] = true;
            }
            if (\count($seen) !== \count($fields)) {
                return null;
            }
        }

        $codes = [];
        if ($type === 'enum') {
            $codes = $item['values'] ?? [];
            if (!\is_array($codes) || !array_is_list($codes) || $codes === [] || array_filter($codes, 'is_string') !== $codes) {
                return null;
            }
            // Diese Converter verwenden denselben Expose, melden aber einen anderen Fehlercode.
            if (\in_array($model, self::NEGATIVE_POWER, true)) {
                $codes[] = 'negative_power';
            }
        }
        return new self($path, $identity, $fields, $codes);
    }

    /** Die Position beschreibt die MQTT-Variable, eine Ziel-ID nur das jeweilige Telegramm. */
    public function Inspect(mixed $entries, mixed $active): array
    {
        if (!\is_array($entries) || !array_is_list($entries)
            || ($this->path === 'gradient' && ($entries === [] || \count($entries) > 9))
            || ($this->path === 'mmwave_targets' && \count($entries) > 4)) {
            return ['status' => 'invalid'];
        }

        $slots = [];
        $seen = [];
        // HALO+ kombiniert bis zu drei unabhängig eintreffende Bitfelder.
        $status = $this->path === 'weather_alerts_interest' ? 'incomplete' : 'reported';
        foreach ($entries as $position => $entry) {
            $fields = [];
            $id = $position;
            if ($this->identity === 'code') {
                if (!\is_string($entry) || $entry === '' || !\in_array($entry, $this->codes, true)) {
                    return ['status' => 'invalid'];
                }
                $id = $entry;
            } elseif ($this->path === 'gradient') {
                if (!\is_string($entry) || !preg_match('/\A#[0-9a-f]{6}\z/i', $entry)) {
                    return ['status' => 'invalid'];
                }
            } else {
                if (!$entry instanceof \stdClass) {
                    return ['status' => 'invalid'];
                }
                foreach ($this->fields as $field) {
                    if (!isset($entry->$field)) {
                        $status = 'incomplete';
                        continue;
                    }
                    if (!$this->AcceptField($field, $entry->$field)) {
                        return ['status' => 'invalid'];
                    }
                    $fields[] = $field;
                }
                if ($this->identity === 'target') {
                    $id = $entry->id ?? null;
                }
            }
            if ($id !== null) {
                if (isset($seen[$id])) {
                    return ['status' => 'invalid'];
                }
                $seen[$id] = true;
            }
            $slots[] = ['id' => $id, 'fields' => $fields];
        }

        if ($this->path === 'alarms') {
            if ($active === null) {
                $status = 'incomplete';
            } elseif (!\is_bool($active)) {
                return ['status' => 'invalid'];
            } elseif ($active !== ($entries !== [])) {
                return ['status' => 'conflicting'];
            }
        }
        return ['status' => $status, 'mqttSlots' => $slots];
    }

    private function AcceptField(string $field, mixed $value): bool
    {
        if ($field === 'days') {
            return \in_array($value, [
                'everyday', 'workdays', 'weekend', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun',
                'mon-wed-fri-sun', 'tue-thu-sat'
            ], true);
        }
        return \is_int($value) && match ($field) {
            'hour'   => $value >= 0 && $value < 24,
            'minute' => $value >= 0 && $value < 60,
            'size'   => $value >= 0,
            'zone'   => $value >= 0 && $value <= 8,
            default  => true
        };
    }
}

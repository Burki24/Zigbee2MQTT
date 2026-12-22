<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Gemeinsame Namensbildung für die Registrierung und die lokale Prüfung vorhandener Variablen. */
final class VariableNameCatalog
{
    public static function Label(string $property): string
    {
        $label = ucwords(preg_replace('/_+/', ' ', $property));
        foreach (['HS', 'RGB', 'XY', 'HSV', 'HSL', 'LED'] as $word) {
            $label = str_ireplace(" $word", " $word", $label);
        }
        return $label;
    }

    public static function NumberedKey(string $text): array
    {
        if (str_starts_with($text, 'Software Zone ') && preg_match('/\ASoftware Zone ([1-9]\d*) (Occupancy|Count)\z/', $text, $parts) === 1) {
            return ['Software Zone {n} ' . $parts[2], $parts[1]];
        }
        return [$text, '{n}'];
    }

    /** Gleiche Priorität wie beim Gerät. Ein fehlender Katalog darf keinen Massenexport auslösen. */
    public static function ForDevice(string $language): array
    {
        $code = explode('_', $language)[0];
        $catalog = [];
        foreach ([dirname(__DIR__, 2) . '/Device/locale.json', dirname(__DIR__) . '/locale.json', dirname(__DIR__) . '/locale_z2m.json'] as $path) {
            $translations = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['translations'];
            $entries = $translations[$language] ?? $translations[$code] ?? [];
            if ($entries === [] && str_ends_with($path, '/locale_z2m.json')) {
                return [];
            }
            $catalog = array_replace($catalog, $entries);
        }
        return $catalog;
    }

    /** Weder nach Teilstrings suchen noch den gespeicherten Namen als freien Übersetzungsschlüssel exportieren. */
    public static function MatchName(array $catalog, string $ident, string $source): ?array
    {
        if ($ident === '' || $source === '' || !preg_match('/[a-z]/i', $ident)) {
            return null;
        }
        $label = self::Label($ident);
        $exact = $source === $label;
        if (!$exact && (!preg_match('/_|  /', $source) || strcasecmp(preg_replace('/[ _]+/', ' ', $source), $label) !== 0)) {
            return null;
        }
        [$key, $number] = self::NumberedKey($label);
        $target = str_replace('{n}', $number, $catalog[$key] ?? '');
        if (trim($target) === '') {
            return $exact ? ['kind' => 'missing', 'key' => $key, 'target' => ''] : null;
        }
        if ($source === $target || $label === $target) {
            return null;
        }
        return ['kind' => $exact ? 'exact' : 'legacy', 'key' => $key, 'target' => $target];
    }
}

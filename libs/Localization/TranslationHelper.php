<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/**
 * Trait fuer globale Moduluebersetzungen und fehlende Zigbee2MQTT-Uebersetzungen.
 */
trait TranslationHelper
{
    /** @var array<string, array{type: string, value: string}>|null Fehlende Übersetzungen der aktuellen Bridge-Prüfung. */
    protected ?array $refreshMissingTranslations = null;
    /** @var array<string, array>|null Dateien und zusammengeführte Übersetzungen für den laufenden Aufruf. */
    private ?array $translationCache = null;

    protected function WithTranslationCache(\Closure $operation): mixed
    {
        if ($this->translationCache !== null) {
            return $operation();
        }

        $this->translationCache = [];
        try {
            return $operation();
        } finally {
            $this->translationCache = null;
        }
    }

    /**
     * Nutzt globale Uebersetzungen und faellt auf die Modul-Lokalisierung zurueck.
     */
    public function Translate(string $Text): string
    {
        [$key, $zone] = $this->GetNumberedTranslationKey($Text);
        $translation = $this->translationCache['merged'] ?? null;
        if ($translation === null) {
            $translation = array_replace_recursive(
                $this->readTranslationFile('locale.json'),
                $this->readTranslationFile('locale_z2m.json')
            );
            if ($this->translationCache !== null) {
                $this->translationCache['merged'] = $translation;
            }
        }

        $language = IPS_GetSystemLanguage();
        $code = explode('_', $language)[0];
        if (isset($translation['translations'])) {
            if (isset($translation['translations'][$language])) {
                if (isset($translation['translations'][$language][$key])) {
                    return str_replace('{n}', $zone, $translation['translations'][$language][$key]);
                }
            } elseif (isset($translation['translations'][$code])) {
                if (isset($translation['translations'][$code][$key])) {
                    return str_replace('{n}', $zone, $translation['translations'][$code][$key]);
                }
            }
        }

        return parent::Translate($Text);
    }

    /**
     * Zeigt die gesammelten fehlenden Uebersetzungen in der Konfigurationsform.
     */
    protected function ShowMissingTranslations(): bool
    {
        $this->UpdateFormField('ShowMissingTranslations', 'visible', true);
        $values = [];
        foreach ($this->missingTranslations as $translation) {
            $key = array_key_first($translation);
            $values[] = [
                'type'  => $key,
                'value' => $translation[$key]
            ];
        }
        $this->UpdateFormField('MissingTranslationsList', 'values', json_encode($values));

        return true;
    }

    /**
     * Prueft, ob ein Wert in locale_z2m.json vorhanden ist.
     */
    private function isValueInLocaleJson(string $Text, string $Type): bool
    {
        if ($this->isLanguageNeutralTranslationValue($Text, $Type)) {
            return true;
        }

        $translation = $this->readTranslationFile('locale_z2m.json');
        [$key] = $this->GetNumberedTranslationKey($Text);
        $language = IPS_GetSystemLanguage();
        $code = explode('_', $language)[0];
        if (isset($translation['translations'])) {
            if (isset($translation['translations'][$language])) {
                if (isset($translation['translations'][$language][$key])) {
                    return true;
                }
            } elseif (isset($translation['translations'][$code])) {
                if (isset($translation['translations'][$code][$key])) {
                    return true;
                }
            }
        }

        $this->addValueToTranslationsBuffer($Text, $Type);
        return false;
    }

    private function GetNumberedTranslationKey(string $text): array
    {
        if (str_starts_with($text, 'Software Zone ') && preg_match('/\ASoftware Zone ([1-9]\d*) (Occupancy|Count)\z/', $text, $parts) === 1) {
            return ['Software Zone {n} ' . $parts[2], $parts[1]];
        }
        return [$text, '{n}'];
    }

    /**
     * Prueft, ob ein Wert sprachneutral ist und deshalb keine Uebersetzung benoetigt.
     */
    private function isLanguageNeutralTranslationValue(string $Text, string $Type): bool
    {
        if ($Type !== 'value') {
            return false;
        }

        $value = trim($Text);
        if ($value === '') {
            return true;
        }

        return preg_match('/^\d+(?:[.,]\d+)?x?$/', $value) === 1;
    }

    /**
     * Fuegt einen Wert zum Missing-Translations-Buffer hinzu.
     */
    private function addValueToTranslationsBuffer(string $value, string $type): void
    {
        if ($this->refreshMissingTranslations !== null && $this->Translate($value) === $value) {
            [$key] = $this->GetNumberedTranslationKey($value);
            $this->refreshMissingTranslations[$type . ':' . $key] = ['type' => $type, 'value' => $key];
        }
        $translations = $this->missingTranslations;
        $missingKVP = [$type => $value];
        if (!\in_array($missingKVP, $translations)) {
            $translations[] = $missingKVP;
            $this->missingTranslations = $translations;
        }
    }

    /**
     * Liefert den absoluten Pfad zu einer globalen Uebersetzungsdatei.
     */
    private function getTranslationFilePath(string $filename): string
    {
        return dirname(__DIR__) . '/' . $filename;
    }

    /**
     * Liest eine globale Uebersetzungsdatei mit einem sicheren Fallback waehrend Modul-Updates.
     */
    private function readTranslationFile(string $filename): array
    {
        if (isset($this->translationCache[$filename])) {
            return $this->translationCache[$filename];
        }
        $content = @file_get_contents($this->getTranslationFilePath($filename));
        if (!\is_string($content)) {
            return [];
        }

        $translation = json_decode($content, true);
        if (!\is_array($translation)) {
            return [];
        }
        if ($this->translationCache !== null) {
            $this->translationCache[$filename] = $translation;
        }
        return $translation;
    }
}

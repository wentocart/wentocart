<?php

namespace Modules\Weblytic\Wtspaypal\Support;

use App\Domain\Localization\Models\Language;
use App\Domain\Plugin\PageDocument;

/**
 * Locale maps for merchant-facing checkout copy ({ "en": "…", "fr": "…" }).
 * Platform convention: settings field localized => true + pickLocalized().
 */
final class LocalizedText
{
    /**
     * @return array<string, string>
     */
    public static function map(mixed $value, string $fallback = ''): array
    {
        if ((is_string($value) || is_numeric($value)) && trim((string) $value) === '' && $fallback !== '') {
            $value = $fallback;
        }
        $map = PageDocument::localizedMap($value);
        if ($map === [] && $fallback !== '') {
            $map = PageDocument::localizedMap($fallback);
        }

        return $map;
    }

    public static function pick(mixed $value, string $default = '', ?string $locale = null): string
    {
        return trim(PageDocument::pickLocalized($value, $locale, $default));
    }

    public static function pickDefault(mixed $value, string $default = ''): string
    {
        return self::pick($value, $default, Language::defaultCode());
    }

    /**
     * Longest translated value length (for max-length checks).
     *
     * @param  array<string, string>  $map
     */
    public static function maxLength(array $map): int
    {
        $max = 0;
        foreach ($map as $text) {
            $max = max($max, mb_strlen(trim((string) $text)));
        }

        return $max;
    }
}

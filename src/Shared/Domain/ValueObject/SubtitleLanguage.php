<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

final class SubtitleLanguage
{
    public static function normalize(string $language): string
    {
        $language = trim($language);
        $language = str_replace('_', '-', $language);
        $language = strtolower($language);
        $parts = explode('-', $language);
        $parts[0] = match ($parts[0]) {
            'eng' => 'en', 'dan' => 'da', 'deu', 'ger' => 'de', 'fra', 'fre' => 'fr',
            'spa' => 'es', 'ita' => 'it', 'por' => 'pt', 'nld', 'dut' => 'nl',
            'nor' => 'no', 'nob' => 'nb', 'nno' => 'nn', 'swe' => 'sv', 'fin' => 'fi',
            'isl', 'ice' => 'is', 'pol' => 'pl', 'ces', 'cze' => 'cs', 'slk', 'slo' => 'sk',
            'hun' => 'hu', 'ron', 'rum' => 'ro', 'ell', 'gre' => 'el', 'tur' => 'tr',
            'rus' => 'ru', 'ukr' => 'uk', 'ara' => 'ar', 'heb' => 'he', 'hin' => 'hi',
            'jpn' => 'ja', 'kor' => 'ko', 'zho', 'chi' => 'zh',
            '' => 'und',
            default => $parts[0],
        };

        $normalized = implode('-', $parts);

        return preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/D', $normalized) === 1 ? $normalized : 'und';
    }
}

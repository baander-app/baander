<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

/** What the tag of a language, such as `ar-EG`, says about its writing. */
final class Language
{
    /** Languages written from right to left, by the codes of two letters and by those of three, which old books use. */
    private const array RIGHT_TO_LEFT = [
        'ar', 'arc', 'ckb', 'dv', 'fa', 'he', 'iw', 'ps', 'sd', 'syr', 'ug', 'ur', 'yi',
        'ara', 'div', 'fas', 'per', 'heb', 'pus', 'snd', 'uig', 'urd', 'yid',
    ];

    private const array SCRIPTS = ['arab', 'aran', 'hebr', 'thaa', 'syrc', 'nkoo', 'adlm', 'mand', 'samr', 'rohg'];

    /** A script in the tag counts more than the language, since most languages can be written in Latin letters, too. */
    public static function isRightToLeft(?string $tag): bool
    {
        $tag = trim($tag ?? '') |> strtolower(...);
        $parts = preg_split('/[-_]/', $tag) ?: [''];
        // It stands behind the language, before the region and any extension of four letters.
        $script = array_find(array_slice($parts, 1, 2), static fn(string $part): bool => preg_match('/^[a-z]{4}$/D', $part) === 1);

        return $script === null ? in_array($parts[0], self::RIGHT_TO_LEFT, true) : in_array($script, self::SCRIPTS, true);
    }

    /** Whether most letters of a text go from right to left. */
    public static function isWrittenRightToLeft(string $text): bool
    {
        return 2 * (int) preg_match_all('/[\p{Arabic}\p{Hebrew}\p{Syriac}\p{Thaana}\p{Nko}\p{Adlam}]/u', $text) > (int) preg_match_all('/\p{L}/u', $text);
    }
}

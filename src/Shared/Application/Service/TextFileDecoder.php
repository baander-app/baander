<?php

declare(strict_types=1);

namespace App\Shared\Application\Service;

use UConverter;

/** Reads a text file beside media into UTF-8. Such files name their encoding, if at all, with a byte order mark. */
final class TextFileDecoder
{
    /** The marks and their encodings; UTF-32's little-endian mark begins with UTF-16's. */
    private const array BYTE_ORDER_MARKS = [
        "\xEF\xBB\xBF" => 'UTF-8',
        "\xFF\xFE\0\0" => 'UTF-32LE',
        "\0\0\xFE\xFF" => 'UTF-32BE',
        "\xFF\xFE" => 'UTF-16LE',
        "\xFE\xFF" => 'UTF-16BE',
    ];

    /** What ICU writes for bytes that mean nothing in an encoding: a control character of theirs or a replacement character. */
    private const string DAMAGE = '/[\x{1A}\x{80}-\x{9F}\x{FFFD}]/u';

    /** @param string $language the text's language as SubtitleLanguage writes it, `und` when unknown */
    public static function utf8(string $contents, string $language = 'und'): string
    {
        foreach (self::BYTE_ORDER_MARKS as $mark => $encoding) {
            if (str_starts_with($contents, $mark)) {
                $text = substr($contents, strlen($mark));

                return self::convert($text, $encoding) |> self::markDamage(...);
            }
        }
        // A subtitle or lyrics file begins with an ASCII character: a digit, a letter or a bracket.
        $encodings = match (true) {
            "\0" === ($contents[1] ?? '') => ['UTF-16LE'],
            str_starts_with($contents, "\0") => ['UTF-16BE'],
            mb_check_encoding($contents, 'UTF-8') => [],
            self::isDamagedUtf8($contents) => ['UTF-8'],
            default => self::legacyEncodings($contents, $language),
        };
        if ($encodings === []) {
            return $contents;
        }
        // DOS editors end a file with a Ctrl-Z.
        $text = rtrim($contents, "\x1A");
        $texts = array_map(static fn (string $encoding): string => self::convert($text, $encoding), $encodings);
        $damage = array_map(static fn (string $text): int => (int) preg_match_all(self::DAMAGE, $text), $texts);

        return $texts[(int) array_search(min($damage), $damage, true)] |> self::markDamage(...);
    }

    /**
     * The encodings from before Unicode that a text in the language may have. The one that leaves the
     * fewest bytes unread wins, and the earlier one at a tie.
     *
     * @return non-empty-list<string>
     */
    private static function legacyEncodings(string $contents, string $language): array
    {
        return match (explode('-', $language)[0]) {
            'ja' => ['EUC-JP', 'windows-31j'],
            'ko' => ['windows-949'],
            'zh' => ['GB2312', 'Big5-HKSCS', 'GB18030'],
            'ru', 'uk', 'be', 'bel', 'bg', 'bul', 'mk', 'mkd' => ['windows-1251'],
            'sr', 'srp' => [self::isMostlyForeign($contents) ? 'windows-1251' : 'windows-1250'],
            'pl', 'cs', 'sk', 'hu', 'ro', 'hr', 'hrv', 'sl', 'slv', 'bs', 'bos', 'sq', 'sqi', 'alb' => ['windows-1250'],
            'el' => ['windows-1253'],
            'tr', 'az', 'aze' => ['windows-1254'],
            'he' => ['windows-1255'],
            'ar', 'fa', 'fas', 'per', 'ur', 'urd' => ['windows-1256'],
            'et', 'est', 'lv', 'lav', 'lt', 'lit' => ['windows-1257'],
            'vi', 'vie' => ['windows-1258'],
            'th', 'tha' => ['windows-874'],
            'und' => [self::isMostlyForeign($contents) ? self::likelyEncoding($contents) : 'windows-1252'],
            default => ['windows-1252'],
        };
    }

    /** Whether most characters outside ASCII are sound UTF-8, which the bytes of another encoding seldom are. */
    private static function isDamagedUtf8(string $contents): bool
    {
        $text = self::convert($contents, 'UTF-8');

        return 2 * substr_count($text, "\u{FFFD}") < preg_match_all('/[^\x00-\x7F]/u', $text);
    }

    /** Whether most letters lie outside ASCII, which no language in the Latin script reaches. */
    private static function isMostlyForeign(string $contents): bool
    {
        $counts = count_chars($contents, 0);
        $count = static fn (int $from, int $to): int => array_slice($counts, $from, $to - $from + 1) |> array_sum(...);

        return $count(0x80, 0xFF) > $count(0x41, 0x5A) + $count(0x61, 0x7A);
    }

    /** What a text in no known language and no Latin script most likely is. */
    private static function likelyEncoding(string $contents): string
    {
        return match (mb_detect_encoding($contents, ['EUC-JP', 'SJIS-win', 'EUC-CN', 'BIG-5', 'CP936', 'Windows-1251'], true)) {
            'EUC-JP' => 'EUC-JP',
            'SJIS-win' => 'windows-31j',
            'EUC-CN', 'CP936' => 'GB18030',
            'BIG-5' => 'Big5-HKSCS',
            default => 'windows-1251',
        };
    }

    private static function markDamage(string $text): string
    {
        return preg_replace(self::DAMAGE, "\u{FFFD}", $text) ?? $text;
    }

    private static function convert(string $contents, string $encoding): string
    {
        return UConverter::transcode($contents, 'UTF-8', $encoding) ?: '';
    }
}

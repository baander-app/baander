<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Pdf;

use App\Transcode\Application\Port\Document\PageWordsInterface;
use RuntimeException;

/**
 * Reads what `tesseract … tsv` wrote: a row per page, block, paragraph, line and word, each with the numbers of
 * those that it belongs to, its box in pixels, and for a word how sure the program is of it and the text.
 */
final readonly class RecognizedWords
{
    private const string WORD = '5';

    /**
     * Of 100. Over 47 magazine pages the words above it held 91.3 percent of those in the text layer, all words
     * 91.6 percent, and the share of wrong ones fell from 5.0 to 4.4 percent.
     */
    private const float SURE = 60.0;

    /**
     * @return list<array{text: string, box: array{int, int, int, int}, line: int, block: int}>
     *
     * @throws RuntimeException when the file is not there or has no heading
     */
    public static function read(string $file, int $width, int $height): array
    {
        $rows = @fopen($file, 'rb');
        if ($rows === false || !str_starts_with((string) fgets($rows), "level\t")) {
            throw new RuntimeException('The recognized words of a page are missing.');
        }
        $words = [];
        $lines = $blocks = [];
        while (($row = fgets($rows)) !== false && count($words) < PageWordsInterface::MAX_WORDS) {
            $columns = explode("\t", rtrim($row, "\n"), 12);
            if (count($columns) !== 12 || $columns[0] !== self::WORD || (float) $columns[10] < self::SURE) {
                continue;
            }
            [, $page, $block, $paragraph, $line, , $left, $top, $wide, $high, , $text] = $columns;
            $text = trim(mb_scrub($text, 'UTF-8'));
            $box = self::box((int) $left, (int) $top, (int) $wide, (int) $high, $width, $height);
            if ($text === '' || $box === null) {
                continue;
            }
            $words[] = [
                'text' => $text,
                'box' => $box,
                'line' => $lines["$page $block $paragraph $line"] ??= count($lines),
                'block' => $blocks["$page $block $paragraph"] ??= count($blocks),
            ];
        }
        fclose($rows);

        return $words;
    }

    /** @return array{int, int, int, int}|null null for a word outside of the picture */
    private static function box(int $left, int $top, int $wide, int $high, int $width, int $height): ?array
    {
        $share = static fn (int $at, int $length): int => (int) round(max(0.0, min(1.0, $at / $length)) * 10_000);
        $box = [$share($left, $width), $share($top, $height), $share($left + $wide, $width), $share($top + $high, $height)];

        return $box[0] < $box[2] && $box[1] < $box[3] ? $box : null;
    }
}

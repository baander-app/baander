<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Pdf;

use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Application\Port\Document\PageWordsInterface;
use RuntimeException;

/**
 * Reads what `pdftotext -bbox-layout` wrote: an element per line, whose text is escaped, so that no word of
 * the document can pass for one. The file is read by the line, because the document decides how long it is.
 */
final readonly class PlacedWords
{
    /** Longer lines hold no word that somebody would mark. */
    private const int LINE_BYTES = 8192;

    private const string WORD = '~^\s*<word xMin="(-?[\d.]+)" yMin="(-?[\d.]+)" xMax="(-?[\d.]+)" yMax="(-?[\d.]+)">(.*)</word>$~';

    private const string END = "</html>\n";

    /**
     * @param list<PageSize>                                                                                    $sizes of the pages as they are drawn. The file states
     *                                                                                                                    those before a turn, while its boxes are turned
     * @param callable(int, list<array{text: string, box: array{int, int, int, int}, line: int, block: int}>): void $keep  gets the words of each page
     *
     * @return bool false when the document has not all of the pages
     *
     * @throws RuntimeException when the program could not write the whole file, which it does not report
     */
    public static function each(string $file, int $first, int $last, array $sizes, callable $keep): bool
    {
        $lines = fopen($file, 'rb');
        if ($lines === false || fseek($lines, -strlen(self::END), SEEK_END) !== 0 || fgets($lines) !== self::END) {
            throw new RuntimeException('The words of a PDF did not fit in the scratch folder.');
        }
        rewind($lines);
        $page = $first - 1;
        $words = [];
        $line = $block = -1;
        while (($row = fgets($lines, self::LINE_BYTES)) !== false) {
            $element = ltrim($row);
            if (str_starts_with($element, '<page ')) {
                ++$page;
                $words = [];
                $line = $block = -1;
            } elseif (str_starts_with($element, '<block ')) {
                ++$block;
            } elseif (str_starts_with($element, '<line ')) {
                ++$line;
            } elseif (str_starts_with($element, '</page>') && isset($sizes[$page - $first])) {
                $keep($page, $words);
            } elseif (isset($sizes[$page - $first]) && count($words) < PageWordsInterface::MAX_WORDS && preg_match(self::WORD, rtrim($row, "\n"), $parts) === 1) {
                $box = self::box($sizes[$page - $first], (float) $parts[1], (float) $parts[2], (float) $parts[3], (float) $parts[4]);
                if ($box !== null) {
                    $text = html_entity_decode($parts[5], ENT_QUOTES | ENT_XML1, 'UTF-8') |> mb_scrub(...);
                    $words[] = ['text' => $text, 'box' => $box, 'line' => $line, 'block' => $block];
                }
            }
        }
        fclose($lines);

        return $page === $last && count($sizes) === $last - $first + 1;
    }

    /** @return array{int, int, int, int}|null null for a word outside of the page */
    private static function box(PageSize $size, float $left, float $top, float $right, float $bottom): ?array
    {
        $share = static fn (float $at, float $length): int => (int) round(max(0.0, min(1.0, $at / $length)) * 10_000);
        $box = [$share($left, $size->width), $share($top, $size->height), $share($right, $size->width), $share($bottom, $size->height)];

        return $box[0] < $box[2] && $box[1] < $box[3] ? $box : null;
    }
}

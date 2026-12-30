<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\PagePicture;

use RuntimeException;

/**
 * The words of one page as they are kept beside the page pictures: compressed JSON with a list per word of
 * its text, the four edges of its box, its line and its block.
 *
 * @phpstan-type Word array{text: string, box: array{int, int, int, int}, line: int, block: int}
 */
final readonly class PageWordsFile
{
    /** @param list<Word> $words */
    public static function write(string $file, array $words): void
    {
        $rows = array_map(static fn (array $word): array => [$word['text'], ...$word['box'], $word['line'], $word['block']], $words);
        $json = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($file, gzencode($json)) === false) {
            throw new RuntimeException('The words of a page could not be stored.');
        }
    }

    /** @return list<Word>|null null when the file left the cache */
    public static function read(string $file): ?array
    {
        $contents = @file_get_contents($file);
        $json = $contents === false ? false : gzdecode($contents);
        if ($json === false) {
            return null;
        }

        return array_map(
            static fn (array $row): array => ['text' => $row[0], 'box' => [$row[1], $row[2], $row[3], $row[4]], 'line' => $row[5], 'block' => $row[6]],
            json_decode($json, true, flags: JSON_THROW_ON_ERROR),
        );
    }
}

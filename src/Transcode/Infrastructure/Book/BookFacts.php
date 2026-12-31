<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book;

use App\Transcode\Application\Port\Document\BookChapter;
use App\Transcode\Application\Port\Document\BookContents;
use App\Transcode\Application\Port\Document\BookPlace;
use App\Transcode\Application\Port\Document\BookSection;
use App\Transcode\Application\Port\Document\BookStatement;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Infrastructure\Book\Reader\BookReader;
use Error;

/** Takes over what the reader of books says of a book. */
final class BookFacts
{
    private const int MAX_SECTIONS = 10_000;
    private const int MAX_CHAPTERS = 10_000;

    /** The longest lines: a description of 20,000 characters and 100 authors, a title of 1,000 characters, and five numbers. */
    private const int STATEMENT_BYTES = 768 * 1024;
    private const int CHAPTER_BYTES = 16_384;
    private const int SECTION_BYTES = 1_024;

    /** @param string $folder where the reader wrote its answers */
    public static function read(DocumentOutcome $outcome, string $folder): BookContents
    {
        try {
            return is_file($folder . '/' . BookReader::BOOK) ? self::contents($outcome, $folder) : new BookContents($outcome);
        } catch (Error $wrongType) {
            throw Answers::refusal($wrongType);
        }
    }

    private static function contents(DocumentOutcome $outcome, string $folder): BookContents
    {
        $statement = new BookStatement();
        foreach (Answers::lines($folder . '/' . BookReader::BOOK, 1, self::STATEMENT_BYTES) as $facts) {
            $statement = new BookStatement(...$facts);
        }
        if ($outcome !== DocumentOutcome::Done) {
            return new BookContents($outcome, $statement);
        }
        $backMatter = null;
        $chapters = [];
        $left = BookReader::MAX_CHAPTER_BYTES;
        foreach (Answers::lines($folder . '/' . BookReader::CHAPTERS, self::MAX_CHAPTERS + 1, self::CHAPTER_BYTES) as $number => $chapter) {
            if ($number === 0) {
                $backMatter = self::place($chapter);
                continue;
            }
            $left -= strlen($chapter['title']);
            $chapters[] = $left < 0 ? throw Answers::refusal() : new BookChapter($chapter['title'], $chapter['depth'], self::place($chapter['place']));
        }

        return new BookContents($outcome, $statement, self::sections($folder . '/' . BookReader::SECTIONS), $chapters, $backMatter);
    }

    /** @return list<BookSection> */
    private static function sections(string $file): array
    {
        $handle = Answers::open($file);
        $sections = [];
        [$textLeft, $blocksLeft] = [BookReader::MAX_TEXT_BYTES, BookReader::MAX_BLOCKS];
        try {
            while (($line = fgets($handle, self::SECTION_BYTES + 1)) !== false) {
                $section = Answers::value($line);
                $textLeft -= $section['text'];
                $blocksLeft -= $section['blocks'];
                if (min($textLeft, $blocksLeft, $section['text'], $section['blocks']) < 0 || count($sections) >= self::MAX_SECTIONS) {
                    throw Answers::refusal();
                }
                $text = self::bytes($handle, $section['text']);
                $blocks = unpack('V*', self::bytes($handle, 4 * $section['blocks']));
                $sections[] = new BookSection(
                    text: mb_check_encoding($text, 'UTF-8') ? $text : throw Answers::refusal(),
                    blocks: array_values($blocks ?: []),
                    linear: $section['linear'],
                    fixedSize: $section['size'] === null ? null : new PageSize((float) $section['size'][0], (float) $section['size'][1]),
                    side: $section['side'],
                );
            }
        } finally {
            fclose($handle);
        }

        return $sections;
    }

    /** @param resource $handle */
    private static function bytes(mixed $handle, int $count): string
    {
        $bytes = $count === 0 ? '' : (string) stream_get_contents($handle, $count);

        return strlen($bytes) === $count ? $bytes : throw Answers::refusal();
    }

    /** @param array{int, int}|null $place */
    private static function place(?array $place): ?BookPlace
    {
        return $place === null ? null : new BookPlace($place[0], $place[1]);
    }
}

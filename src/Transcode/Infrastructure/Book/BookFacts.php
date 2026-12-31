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
use RuntimeException;

/** Takes over what the reader of books wrote. */
final class BookFacts
{
    /**
     * @param string $book     the answer that every book has which holds a package
     * @param string $sections the file with a line for each section
     */
    public static function read(DocumentOutcome $outcome, string $book, string $sections): BookContents
    {
        if (!is_file($book)) {
            return new BookContents($outcome);
        }
        $facts = json_decode((string) file_get_contents($book), true, flags: JSON_THROW_ON_ERROR);
        $statement = new BookStatement(...$facts['statement']);
        if ($outcome !== DocumentOutcome::Done) {
            return new BookContents($outcome, $statement);
        }

        return new BookContents(
            outcome: $outcome,
            statement: $statement,
            sections: self::sections($sections),
            chapters: array_map(
                static fn(array $chapter): BookChapter => new BookChapter($chapter['title'], $chapter['depth'], self::place($chapter['place'])),
                $facts['chapters'],
            ),
            backMatter: self::place($facts['backMatter']),
        );
    }

    /** @return list<BookSection> */
    private static function sections(string $file): array
    {
        $handle = @fopen($file, 'rb') ?: throw new RuntimeException('The sections of a book could not be read.');
        $sections = [];
        try {
            // By the line: the text of a book can take 64 MiB.
            while (($line = fgets($handle)) !== false) {
                $section = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $sections[] = new BookSection(
                    text: $section['text'],
                    blocks: $section['blocks'],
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

    /** @param array{int, int}|null $place */
    private static function place(?array $place): ?BookPlace
    {
        return $place === null ? null : new BookPlace($place[0], $place[1]);
    }
}

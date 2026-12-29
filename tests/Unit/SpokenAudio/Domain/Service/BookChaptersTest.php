<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\BookChapters;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Domain\ValueObject\PlayedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookChaptersTest extends TestCase
{
    /**
     * @param list<PlayedFile>                 $files
     * @param list<array{?string, int, int}> $chapters
     */
    #[DataProvider('books')]
    public function testListsTheChaptersWithTimesInTheBook(array $files, array $chapters): void
    {
        self::assertSame($chapters, array_map(
            static fn (Chapter $chapter): array => [$chapter->title, $chapter->start, $chapter->end],
            new BookChapters()->of($files),
        ));
    }

    /** @return iterable<string, array{list<PlayedFile>, list<array{?string, int, int}>}> */
    public static function books(): iterable
    {
        yield 'a single file with a list' => [
            [new PlayedFile(9000, 'Salt Road', 'Salt Road', [new Chapter('Arrival', 0, 4000), new Chapter('Winter', 4000, 9000)])],
            [['Arrival', 0, 4000], ['Winter', 4000, 9000]],
        ];
        yield 'a single file without one' => [[new PlayedFile(9000, 'Salt Road', 'Salt Road')], []];
        yield 'files that are a chapter each, by their title tags' => [
            [new PlayedFile(4000, 'Arrival', '01'), new PlayedFile(5000, 'Winter', '02')],
            [['Arrival', 0, 4000], ['Winter', 4000, 9000]],
        ];
        yield 'title tags that name the book' => [
            [new PlayedFile(4000, 'Salt Road', '01 - Arrival'), new PlayedFile(5000, 'Salt Road', '02 Winter')],
            [['Arrival', 0, 4000], ['Winter', 4000, 9000]],
        ];
        yield 'nothing that names a chapter' => [
            [new PlayedFile(4000, null, 'saltroad_01_ellis_64kb'), new PlayedFile(5000, null, '02')],
            [[null, 0, 4000], [null, 4000, 9000]],
        ];
        yield 'files with lists beside one without' => [
            [
                new PlayedFile(4000, 'One', '1', [new Chapter('Arrival', 0, 1000), new Chapter('Pier', 1000, 4000)]),
                new PlayedFile(5000, 'Two', '2'),
                new PlayedFile(3000, 'Three', '3', [new Chapter('Winter', 0, 3000)]),
            ],
            [['Arrival', 0, 1000], ['Pier', 1000, 4000], ['Two', 4000, 9000], ['Winter', 9000, 12000]],
        ];
        $wholeBook = [new Chapter('Arrival', 0, 4000), new Chapter('Pier', 4000, 6000), new Chapter('Winter', 6000, 9000)];
        yield 'the list of the book in each of its files' => [
            [new PlayedFile(4000, 'One', '1', $wholeBook), new PlayedFile(5000, 'Two', '2', $wholeBook)],
            [['Arrival', 0, 4000], ['Pier', 4000, 6000], ['Winter', 6000, 9000]],
        ];
        yield 'chapters that reach past the end, start behind it or are too short' => [
            [new PlayedFile(9000, null, 'x', [new Chapter('Arrival', 0, 4000), new Chapter('Blip', 4000, 4099), new Chapter('Winter', 4099, 9400), new Chapter('Gone', 9400, 9900)])],
            [['Arrival', 0, 4000], ['Winter', 4099, 9000]],
        ];
        yield 'no files' => [[], []];
    }
}

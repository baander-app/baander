<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\ValueObject;

use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListeningPlace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookTimelineTest extends TestCase
{
    private const array FILES = ['first' => 1000, 'second' => 2000, 'third' => 500];

    #[DataProvider('places')]
    public function testAStoredPlaceIsFoundByItsFileAndElseByItsTime(?string $file, int $offset, int $time, ListeningPlace $expected): void
    {
        self::assertEquals($expected, new BookTimeline(self::FILES)->locate($file, $offset, $time));
    }

    /** @return iterable<string, array{?string, int, int, ListeningPlace}> */
    public static function places(): iterable
    {
        yield 'in its file' => ['second', 700, 1700, new ListeningPlace('second', 700, 1700)];
        yield 'in its file, which began earlier when it was stored' => ['second', 700, 700, new ListeningPlace('second', 700, 1700)];
        yield 'the file does not play' => ['gone', 700, 1200, new ListeningPlace('second', 200, 1200)];
        yield 'the file was deleted' => [null, 700, 3100, new ListeningPlace('third', 100, 3100)];
        yield 'the end of a file' => ['first', 1000, 1000, new ListeningPlace('second', 0, 1000)];
        yield 'past the end of its file' => ['first', 9000, 1000, new ListeningPlace('second', 0, 1000)];
        yield 'past the end of a book that lost files' => [null, 0, 9000, new ListeningPlace('third', 500, 3500)];
    }

    public function testABookWithoutFilesThatPlayHasNoPlaces(): void
    {
        $empty = new BookTimeline([]);

        self::assertTrue($empty->isEmpty());
        self::assertSame(0, $empty->length());
        self::assertNull($empty->locate('first', 0, 0));
        self::assertNull($empty->timeOf('first', 0));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Domain\ValueObject;

use App\Books\Domain\ValueObject\BookLayout;
use App\Books\Domain\ValueObject\Chapter;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\Section;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookLayoutTest extends TestCase
{
    public function testAStoredLayoutComesBackAsItWas(): void
    {
        $layout = new BookLayout(
            [new Section(1), new Section(400, isLinear: false), new Section(0, fixedSize: [1200.0, 1600.5], side: 'left'), new Section(0, side: 'center')],
            [new Chapter('Første aften', 0, new Place(1, 0)), new Chapter('Del to', 1, null)],
            new Place(2, 17),
            isRightToLeft: true,
        );

        $stored = json_encode($layout->toArray(), JSON_THROW_ON_ERROR);
        $read = json_decode($stored, true);

        self::assertEquals($layout, BookLayout::fromArray($read));
        self::assertEquals(new BookLayout(), BookLayout::fromArray(new BookLayout()->toArray()));
    }

    public function testASectionThatOnlyALinkReachesIsNoPartOfTheWay(): void
    {
        $layout = new BookLayout([new Section(100), new Section(900, isLinear: false), new Section(300)]);

        self::assertSame(400, $layout->characterCount());
        self::assertSame(0.125, $layout->share(new Place(1, 50)));
        self::assertSame(0.25, $layout->share(new Place(2, 700)));
        self::assertSame(1.0, $layout->share(new Place(3, 300)));
        self::assertSame(0.0, new BookLayout()->share(new Place(1, 0)));
        self::assertSame(0.2899, BookLayout::shareOf(28_996, 100_000), 'The reader says 28 % there.');
    }

    public function testAPlaceStandsBeforeACharacterOrBehindTheLastOne(): void
    {
        $layout = new BookLayout([new Section(10), new Section(0)]);

        self::assertTrue($layout->has(new Place(1, 10)));
        self::assertTrue($layout->has(new Place(2, 0)));
        foreach ([new Place(1, 11), new Place(2, 1), new Place(3, 0), new Place(0, 0), new Place(1, -1)] as $place) {
            self::assertFalse($layout->has($place));
        }
        self::assertEquals(new Place(1, 10), $layout->nearest(new Place(1, 90)));
        self::assertEquals(new Place(2, 0), $layout->nearest(new Place(7, 90)));
    }

    public function testAPlaceLiesInTheInnermostChapterThatBeginsBeforeIt(): void
    {
        $layout = new BookLayout([new Section(500), new Section(500)], [
            new Chapter('Del et', 0, new Place(1, 100)),
            new Chapter('Kapitel 1', 1, new Place(1, 100)),
            new Chapter('Uden sted', 1, null),
            new Chapter('Kapitel 3', 1, new Place(2, 300)),
            new Chapter('Kapitel 2', 1, new Place(2, 20)),
        ]);

        self::assertNull($layout->chapterAt(new Place(1, 99)));
        self::assertSame('Kapitel 1', $layout->chapterAt(new Place(1, 100)));
        self::assertSame('Kapitel 1', $layout->chapterAt(new Place(2, 19)));
        self::assertSame('Kapitel 2', $layout->chapterAt(new Place(2, 299)));
        self::assertSame('Kapitel 3', $layout->chapterAt(new Place(2, 499)));
    }

    /** @return iterable<string, array{?Place, Place, bool}> */
    public static function endsInSight(): iterable
    {
        yield 'the last page' => [null, new Place(2, 200), true];
        yield 'the last page but its last character' => [null, new Place(2, 199), false];
        yield 'an empty document behind the last page' => [null, new Place(4, 0), true];
        yield 'a note that only a link reaches' => [null, new Place(3, 50), false];
        yield 'the first words of the back matter' => [new Place(2, 120), new Place(2, 121), true];
        yield 'the last words before the back matter' => [new Place(2, 120), new Place(2, 120), true];
        yield 'the last words before the back matter but one character' => [new Place(2, 120), new Place(2, 119), false];
        yield 'back matter that only a link reaches, and the last page' => [new Place(3, 0), new Place(2, 200), true];
        yield 'back matter that only a link reaches, and an earlier page' => [new Place(3, 0), new Place(2, 199), false];
        yield 'back matter that begins a section, seen up to the section' => [new Place(2, 0), new Place(1, 100), true];
        yield 'back matter that begins a section, and an earlier page' => [new Place(2, 0), new Place(1, 99), false];
        yield 'back matter that begins a section, seen into it' => [new Place(2, 0), new Place(2, 1), true];
    }

    #[DataProvider('endsInSight')]
    public function testABookIsReadWhenAllOfItsTextHasBeenInSight(?Place $backMatter, Place $end, bool $isRead): void
    {
        $layout = new BookLayout([new Section(100), new Section(200), new Section(50, isLinear: false), new Section(0)], backMatter: $backMatter);

        self::assertSame($isRead, $layout->isReadAt($end));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Domain\Service;

use App\Books\Domain\Service\BookFileName;
use App\Books\Domain\Service\StatedFacts;
use App\Books\Domain\ValueObject\BookFacts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class StatedFactsTest extends TestCase
{
    public function testWhatAPackageStatesBecomesFacts(): void
    {
        self::assertEquals(
            new BookFacts('Fyrmesteren', ['Ghita Nørby', 'Ove Sprogøe'], 'Havnen', '2', 2019, 'Strandforlaget', 'da-DK', "Første afsnit.\n\nAndet afsnit."),
            StatedFacts::of("  Fyrmesteren\u{7}\n", ['Ghita Nørby', 'GHITA NØRBY', ' ', 'Ove Sprogøe'], 'Havnen', '2.0', 2019, 'Strandforlaget', 'da_DK', "Første afsnit.\r\n\r\n\r\n\r\nAndet afsnit.\u{7}"),
        );
    }

    public function testWhatSaysNothingIsNoFact(): void
    {
        self::assertEquals(new BookFacts(), StatedFacts::of(" \u{200B} ", ['Unknown', 'Ukendt', '-'], '', '3', 101, null, 'und', " \n"));
    }

    #[TestWith(['1.50', '1.5'])]
    #[TestWith(['010', '10'])]
    #[TestWith(['II', 'II'])]
    #[TestWith(['a number that nobody would write', null])]
    public function testANumberIsWrittenAsAPersonWritesIt(string $stated, ?string $expected): void
    {
        self::assertSame($expected, StatedFacts::of(null, [], 'Havnen', $stated, null, null, null, null)->number);
    }

    public function testALongTextIsCut(): void
    {
        self::assertSame(BookFacts::LINE_LENGTH, mb_strlen((string) StatedFacts::line(str_repeat('ø', 9000))));
    }

    /** @return iterable<string, array{string, BookFacts}> */
    public static function names(): iterable
    {
        yield 'a title' => ['Fyrmesteren.epub', new BookFacts('Fyrmesteren')];
        yield 'a title with a year and underscores' => ['2026/Den_sidste_færge (1987).epub', new BookFacts('Den sidste færge', year: 1987)];
        yield 'an author that nothing tells from the title' => ['Ghita Nørby - Fyrmesteren.epub', new BookFacts('Ghita Nørby - Fyrmesteren')];
        yield 'an author whose folder it is, first' => ['Ghita Nørby/Ghita Nørby - Fyrmesteren.epub', new BookFacts('Fyrmesteren', ['Ghita Nørby'])];
        yield 'an author whose folder it is, last' => ['Ghita Noerby/Fyrmesteren (12)/Fyrmesteren - Ghita Nørby.epub', new BookFacts('Fyrmesteren', ['Ghita Nørby'])];
        yield 'a name without letters' => ['__.epub', new BookFacts('__.epub')];
    }

    #[DataProvider('names')]
    public function testAFileNameSaysWhatTheFileDoesNot(string $path, BookFacts $expected): void
    {
        self::assertEquals($expected, BookFileName::read($path));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Domain\Service;

use App\Books\Domain\Service\Finds;
use App\Books\Domain\ValueObject\Find;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\SectionText;
use App\Shared\Domain\ValueObject\SearchedWords;
use PHPUnit\Framework\TestCase;

final class FindsTest extends TestCase
{
    private const string FILLER = 'Der skete ikke noget særligt den dag, og ingen kom forbi. ';

    public function testEachWordIsAFindWithItsPlaceAndTheLineAroundIt(): void
    {
        $text = "Fyr\u{AD}tårnet stod der. " . str_repeat(self::FILLER, 3) . 'Så blinkede fyrtårnet.';
        $finds = self::find($text, 'fyrtaarnet', start: 1000);

        self::assertCount(2, $finds);
        self::assertEquals(new Place(3, 1000), $finds[0]->place());
        self::assertSame(["Fyr\u{AD}tårnet", 'fyrtårnet'], self::words($text, $finds, 1000));
        self::assertSame('Fyrtårnet', array_column(array_filter($finds[0]->line->pieces, static fn (array $piece): bool => $piece['match']), 'text')[0]);
    }

    public function testWordsThatOneLineShowsAreOneFind(): void
    {
        $text = 'Skibet gik ud, og skibet kom hjem. ' . str_repeat(self::FILLER, 3) . 'Skibet sank.';

        self::assertSame([2, 1], array_map(static fn (Find $find): int => count($find->words), self::find($text, 'skibet')));
    }

    public function testOfSeveralTermsOnlyTheFindsWithTheMostOfThemCount(): void
    {
        $text = 'Skibet lå stille. ' . str_repeat(self::FILLER, 3) . 'Kaptajnen kom om bord på skibet. ' . str_repeat(self::FILLER, 3) . 'Kaptajnen sov.';

        self::assertSame(['Kaptajnen', 'skibet'], self::words($text, self::find($text, 'skibet kaptajnen')));
    }

    public function testTermsThatStandApartAreFoundAtTheFirstOfThem(): void
    {
        $text = 'Skibet lå stille. ' . str_repeat(self::FILLER, 3) . 'Kaptajnen sov. ' . str_repeat(self::FILLER, 3) . 'Skibet sejlede.';

        self::assertSame(['Skibet'], self::words($text, self::find($text, 'skibet kaptajnen')));
    }

    public function testAPhraseReachesOverTheEndOfAParagraph(): void
    {
        $text = 'Han gik til havnen.Der var stille.';

        self::assertSame(['havnen.Der'], self::words($text, self::find($text, '"havnen. der"', blocks: [0, 19])));
    }

    public function testAWordThatBeginsAParagraphIsAWord(): void
    {
        self::assertCount(1, self::find('Slut medUgle kom', '"ugle"', blocks: [0, 8]));
        self::assertSame([], self::find('Slut medUgle kom', '"ugle"'));
    }

    /**
     * @param list<int> $blocks
     *
     * @return list<Find>
     */
    private static function find(string $text, string $query, int $start = 0, array $blocks = []): array
    {
        return Finds::in(new SectionText($text, $blocks), 3, $start, SearchedWords::in($query));
    }

    /**
     * @param list<Find> $finds
     *
     * @return list<string> what stands at the places of the words
     */
    private static function words(string $text, array $finds, int $start = 0): array
    {
        $words = array_map(static fn (Find $find): array => $find->words, $finds);

        return array_map(static fn (array $word): string => mb_substr($text, $word[0] - $start, $word[1] - $word[0]), array_merge(...$words));
    }
}

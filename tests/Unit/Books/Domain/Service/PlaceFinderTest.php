<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Domain\Service;

use App\Books\Domain\Service\PlaceFinder;
use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\BookLayout;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\Section;
use App\Books\Domain\ValueObject\SectionText;
use PHPUnit\Framework\TestCase;

final class PlaceFinderTest extends TestCase
{
    private const string TEXT = 'Den første aften kom færgen sent. Fyret blinkede to gange, og så var der stille på øen. Næste morgen lå skibet der endnu.';

    public function testAPlaceStaysAtItsWordsWhenTextComesBeforeIt(): void
    {
        $anchor = self::anchor(self::TEXT, 'Fyret');

        self::assertEquals(new Place(1, mb_strpos('Ny indledning. ' . self::TEXT, 'Fyret')), self::finder('Ny indledning. ' . self::TEXT)->place($anchor));
    }

    public function testAPlaceIsFoundInAnotherSectionWhenTheBookIsDividedInAnotherWay(): void
    {
        [$before, $after] = explode(' Næste', self::TEXT);

        self::assertEquals(new Place(3, 0), self::finder('Forord uden de samme ord.', $before, 'Næste' . $after)->place(self::anchor(self::TEXT, 'Næste')));
    }

    public function testOfSeveralPlacesWithTheSameWordsTheNearestIsMeant(): void
    {
        $verse = 'Omkvæd om havet og de lange nætter ved fyret derude. ';
        $text = $verse . str_repeat('x', 500) . ' ' . $verse . str_repeat('y', 500) . ' ' . $verse;
        $third = mb_strrpos($text, 'Omkvæd') + 11;
        $anchor = Anchor::in(new SectionText($text), new Place(1, $third), 'old');

        self::assertEquals(new Place(1, $third + 3), self::finder('Ny ' . $text)->place(new Anchor($anchor->place, 'old', mb_substr($anchor->before, -11), $anchor->after)));
    }

    public function testThePlaceNearestToTheOldShareOfTheBookIsMeantInWhateverSectionItStands(): void
    {
        $verse = 'Omkvæd om havet og de lange nætter ved fyret derude. ';
        $parts = array_map(static fn (string $letter): string => $verse . str_repeat($letter, 1000), ['a', 'b', 'c', 'd']);
        $anchor = Anchor::in(new SectionText(implode('', $parts)), new Place(1, 2106 + 11), 'old', share: 2117 / 4212);

        self::assertEquals(new Place(3, 11), self::finder(...$parts)->place(new Anchor($anchor->place, 'old', 'x', mb_substr($anchor->after, 0, 30), $anchor->share)));
        self::assertEquals(new Place(5, 11), self::finder('Forord.', 'Mere forord.', ...$parts)->place(new Anchor(new Place(1, 2117), 'old', 'x', mb_substr($anchor->after, 0, 30), $anchor->share)));
    }

    /** The first words of a section are often those of all, so more of them are kept. */
    public function testTheBeginningOfAChapterStaysInItsChapterBehindARunningTitle(): void
    {
        $chapters = array_map(
            static fn (string $number, string $text): string => 'FYRMESTEREN OG HAVNEN AF GHITA NØRBY Kapitel ' . $number . '. ' . str_repeat($text, 30),
            ['et', 'to', 'tre'],
            ['Natten var stille. ', 'Skibet gik. ', 'Fyret lyste. '],
        );
        $layout = new BookLayout(array_map(static fn (string $text): Section => new Section(mb_strlen($text)), $chapters));

        foreach ([1, 2, 3] as $section) {
            $place = new Place($section, 0);
            $anchor = Anchor::in(new SectionText($chapters[$section - 1]), $place, 'old', share: $layout->shareOfAll($place));
            self::assertEquals(new Place($section + 1, 0), self::finder('Ny udgave.', ...$chapters)->place($anchor));
        }
        $corrected = str_replace('Fyret lyste.', 'Fyret slukkedes.', $chapters);
        self::assertEquals(new Place(4, 0), self::finder('Ny udgave.', ...$corrected)->place($anchor), 'The first of the words are still there.');
    }

    public function testOneSideIsEnoughWhereTheOtherChanged(): void
    {
        $anchor = self::anchor(self::TEXT, 'Fyret');
        $corrected = str_replace('sent. ', 'for sent! ', self::TEXT);
        $cut = mb_substr(self::TEXT, 0, $anchor->place->character) . 'Lampen gik ud.';

        self::assertEquals(new Place(1, mb_strpos($corrected, 'Fyret')), self::finder($corrected)->place($anchor));
        self::assertEquals($anchor->place, self::finder($cut)->place($anchor));
    }

    public function testAPlaceWhoseWordsAreGoneKeepsItsNumberAsFarAsTheBookHasIt(): void
    {
        $anchor = self::anchor(self::TEXT, 'Fyret');

        self::assertEquals($anchor->place, self::finder(str_repeat('z', 200))->place($anchor));
        self::assertEquals(new Place(1, 5), self::finder('Kort.')->place($anchor));
    }

    public function testAPassageMovesWithItsWords(): void
    {
        $anchor = self::anchor(self::TEXT, 'Fyret', $passage = 'Fyret blinkede to gange');

        self::assertEquals([new Place(1, 4 + $anchor->place->character), $passage], self::finder('Ja. ' . self::TEXT)->passage($anchor, $passage));
    }

    public function testAPassageInWhichSomethingWasCorrectedLiesBetweenTheSameNeighbours(): void
    {
        $anchor = self::anchor(self::TEXT, 'Fyret', $passage = 'Fyret blinkede to gange');

        self::assertEquals(
            [$anchor->place, 'Fyret blinkede tre gange'],
            self::finder(str_replace('to gange', 'tre gange', self::TEXT))->passage($anchor, $passage),
        );
    }

    public function testAPassageThatIsGoneKeepsItsNumberAndItsWords(): void
    {
        $anchor = self::anchor(self::TEXT, 'Fyret', $passage = 'Fyret blinkede to gange');

        self::assertEquals([$anchor->place, $passage], self::finder(str_repeat('z', 200))->passage($anchor, $passage));
    }

    private static function anchor(string $text, string $word, string $passage = ''): Anchor
    {
        return Anchor::in(new SectionText($text), new Place(1, (int) mb_strpos($text, $word)), 'old', mb_strlen($passage));
    }

    private static function finder(string ...$sections): PlaceFinder
    {
        $texts = array_map(static fn (string $text): SectionText => new SectionText($text), $sections) |> array_values(...);

        return new PlaceFinder(
            new BookLayout(array_map(static fn (string $text): Section => new Section(mb_strlen($text)), $sections) |> array_values(...)),
            array_combine(range(1, count($texts)), $texts),
        );
    }
}

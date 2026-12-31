<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Domain\Service;

use App\Books\Domain\Service\SearchPassages;
use App\Books\Domain\ValueObject\SearchPassage;
use App\Books\Domain\ValueObject\SectionText;
use PHPUnit\Framework\TestCase;

final class SearchPassagesTest extends TestCase
{
    public function testPassagesCoverTheSectionEndAtAParagraphAndRepeatTheEndOfTheOneBefore(): void
    {
        $text = '';
        $blocks = [];
        for ($paragraph = 1; $paragraph <= 150; ++$paragraph) {
            $blocks[] = mb_strlen($text);
            $text .= "Afsnit {$paragraph} " . trim(str_repeat('om et fyr på øen ', 1 + $paragraph % 9)) . '.';
        }
        $passages = self::passages(new SectionText($text, $blocks));

        self::assertGreaterThan(2, count($passages));
        self::assertSame(0, $passages[0]->start);
        self::assertSame(mb_strlen($text), array_last($passages)->end);
        foreach (array_slice($passages, 1) as $index => $passage) {
            $former = $passages[$index];
            self::assertContains($former->end, $blocks);
            self::assertLessThan($former->end, $passage->start);
            self::assertGreaterThanOrEqual($former->end - SearchPassages::REPEATED, $passage->start);
            self::assertSame(' ', mb_substr($text, $passage->start - 1, 1), 'It begins with a word.');
            self::assertLessThanOrEqual(SearchPassages::LENGTH, $passage->end - $passage->start);
        }
    }

    public function testAPhraseAtAnyBorderIsWholeInOnePassage(): void
    {
        $words = [];
        for ($number = 0; $number < 2000; ++$number) {
            $words[] = 'ord' . $number;
        }
        $passages = self::passages(new SectionText(implode(' ', $words)));

        for ($number = 0; $number < 1999; ++$number) {
            $phrase = "ord{$number} ord" . ($number + 1);
            self::assertTrue(array_any($passages, static fn (SearchPassage $passage): bool => str_contains($passage->text->text . ' ', $phrase . ' ')), $phrase);
        }
    }

    public function testATextWithoutSpacesIsDividedToo(): void
    {
        $text = str_repeat('灯台は二度光った', 700);
        $passages = self::passages(new SectionText($text));

        self::assertSame(mb_strlen($text), array_last($passages)->end);
        self::assertSame(SearchPassages::LENGTH, $passages[0]->end);
        self::assertSame(SearchPassages::LENGTH - SearchPassages::REPEATED, $passages[1]->start);
    }

    /** Thai has spaces between sentences alone, so that the first one can stand anywhere in what is repeated. */
    public function testATextWithFewSpacesRepeatsAsMuch(): void
    {
        $sentence = str_repeat('ฉันจะกลับบ้าน', 14);
        $passages = self::passages(new SectionText(trim(str_repeat($sentence . ' ', 40))));

        foreach (array_slice($passages, 1) as $index => $passage) {
            self::assertGreaterThanOrEqual(SearchPassages::REPEATED - 60, $passages[$index]->end - $passage->start);
        }
    }

    public function testASectionWithoutWordsHasNone(): void
    {
        self::assertSame([], self::passages(new SectionText('')));
        self::assertSame([], self::passages(new SectionText("\u{FFFC} * * *")));
    }

    /** @return list<SearchPassage> */
    private static function passages(SectionText $section): array
    {
        return iterator_to_array(SearchPassages::of($section), false);
    }
}

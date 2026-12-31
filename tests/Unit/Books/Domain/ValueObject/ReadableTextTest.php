<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Domain\ValueObject;

use App\Books\Domain\ValueObject\ReadableText;
use App\Books\Domain\ValueObject\SectionText;
use Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReadableTextTest extends TestCase
{
    /** @return iterable<string, array{SectionText, string}> */
    public static function texts(): iterable
    {
        yield 'hyphens inside of a word' => [new SectionText("Donau\u{AD}dampf\u{AD}skib"), 'Donaudampfskib'];
        yield 'letters with marks of their own' => [new SectionText("Cafe\u{301} pa\u{30A} o\u{FB03}ce"), 'Café på office'];
        yield 'a paragraph without a space before it' => [new SectionText('Fyret slukkede.Næste aften', [0, 15]), "Fyret slukkede.\nNæste aften"];
        yield 'a paragraph behind a space' => [new SectionText('Fyret slukkede. Næste aften', [0, 16]), "Fyret slukkede. \nNæste aften"];
        yield 'a picture' => [new SectionText("Et\u{FFFC}skib"), 'Et skib'];
        yield 'characters that turn the direction of writing' => [new SectionText("a\u{202E}b\u{202C}c"), 'abc'];
        yield 'the joiner of a Persian word' => [new SectionText("می\u{200C}روم"), "می\u{200C}روم"];
        yield 'a Thai vowel of two characters' => [new SectionText("น\u{E49}\u{E33}"), "น\u{E49}\u{E4D}\u{E32}"];
        yield 'Korean letters of one syllable' => [new SectionText("\u{1109}\u{1165}\u{110B}\u{116E}\u{11AF}"), '서울'];
        yield 'nothing' => [new SectionText(''), ''];
    }

    #[DataProvider('texts')]
    public function testReads(SectionText $section, string $expected): void
    {
        self::assertSame($expected, ReadableText::of($section)->text);
    }

    public function testEveryWordLeadsBackToItsCharacters(): void
    {
        $counted = "En\u{AD}som ka\u{308}rlighed.Fyrets o\u{FB03}ce\u{FFFC}og skibet\u{2026} slut";
        $section = new SectionText($counted, [0, mb_strpos($counted, 'Fyrets')]);
        $text = ReadableText::of($section);

        foreach (['Ensom' => "En\u{AD}som", 'kärlighed' => "ka\u{308}rlighed", 'Fyrets' => 'Fyrets', 'office' => "o\u{FB03}ce", 'og' => 'og', 'skibet...' => "skibet\u{2026}", 'slut' => 'slut'] as $read => $stands) {
            $start = mb_strpos($text->text, $read);
            self::assertIsInt($start, $read);
            [$from, $to] = $text->placesOf($start, $start + mb_strlen($read));
            self::assertSame($stands, mb_substr($counted, $from, $to - $from));
        }
    }

    /** Whatever the normalizer changes has to be a piece of its own, or the places behind it would be wrong. */
    public function testEveryCharacterIsReadAsTheIndexReadsIt(): void
    {
        // All but the surrogates.
        $others = array_filter([...range(0x20, 0xD7FF), ...range(0xE000, 0x1FFFF)], static function (int $code): bool {
            $character = mb_chr($code);

            return preg_match('/^[\p{Cf}\p{Co}\p{Cn}\x{FFFC}]$/u', $character) !== 1
                && Normalizer::normalize('a' . $character, Normalizer::FORM_KC) !== ReadableText::of(new SectionText('a' . $character))->text;
        });

        self::assertSame([], array_values($others));
    }

    public function testTheComparedTextHasACharacterForEachOfTheText(): void
    {
        $text = ReadableText::of(new SectionText("Café på Ærø, \u{1E69}, ёлка, άνθρωπος, x\u{30C}, \u{01FB}"));

        self::assertSame("Cafe på Ærø, s, елка, ανθρωπος, x\u{30C}, å", $text->compared);
        self::assertSame(mb_strlen($text->text), mb_strlen($text->compared));
    }

    public function testAPartOfACharacterThatStandsForSeveralIsAllOfIt(): void
    {
        $text = ReadableText::of(new SectionText("o\u{FB03}ce"));

        self::assertSame('office', $text->text);
        self::assertSame([1, 2], $text->placesOf(2, 3));
        self::assertSame([0, 2], $text->placesOf(0, 2));
    }
}

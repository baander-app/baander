<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Domain\ValueObject;

use App\Books\Domain\ValueObject\ReadableText;
use App\Books\Domain\ValueObject\SectionText;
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

    public function testAPartOfACharacterThatStandsForSeveralIsAllOfIt(): void
    {
        $text = ReadableText::of(new SectionText("o\u{FB03}ce"));

        self::assertSame('office', $text->text);
        self::assertSame([1, 2], $text->placesOf(2, 3));
        self::assertSame([0, 2], $text->placesOf(0, 2));
    }
}

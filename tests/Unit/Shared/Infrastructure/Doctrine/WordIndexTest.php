<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Doctrine;

use App\Shared\Domain\ValueObject\SearchedWords;
use App\Shared\Infrastructure\Doctrine\IndexedText;
use App\Shared\Infrastructure\Doctrine\WordIndex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WordIndexTest extends TestCase
{
    #[DataProvider('queries')]
    public function testAWordIsAskedForAsTheTableKeepsIt(string $query, string $asked): void
    {
        self::assertSame($asked, WordIndex::query(SearchedWords::in($query)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function queries(): iterable
    {
        yield 'words' => ['fyr 12', '(fyr OR fyr*) (12)'];
        yield 'an accent' => ['café', '(cafe OR cafe*)'];
        yield 'a phrase' => ['"to søm"', '("to søm" OR "to soem" OR "to söm")'];
        yield 'Japanese' => ['東京駅', '(東京駅)'];
        yield 'Thai' => ['บ้าน', "(\"บ \u{E49} า น\")"];
    }

    public function testWhatNobodySeesIsNotKept(): void
    {
        self::assertSame('Harbour office cafe', IndexedText::ofAny("Har\u{AD}bour\u{202E} o\u{FB03}ce cafe\u{301}"));
    }

    public function testATextOfAScriptWithoutSpacesIsKeptCharacterByCharacter(): void
    {
        self::assertSame("Pa cafe i ไ ท ย og 東京", (string) preg_replace('/ +/', ' ', IndexedText::of('Pa café i ไทย og 東京')));
    }
}

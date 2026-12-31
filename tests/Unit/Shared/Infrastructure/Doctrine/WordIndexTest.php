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
    public function testAWordIsAskedForAsTheTableKeepsIt(string $query, string $asText, string $asIndexedText): void
    {
        $words = SearchedWords::in($query);

        self::assertSame([$asText, $asIndexedText], [WordIndex::query($words), WordIndex::query($words, isIndexedText: true)]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function queries(): iterable
    {
        yield 'words' => ['fyr 12', '(fyr OR fyr*) (12)', '(fyr OR fyr*) (12)'];
        yield 'an accent' => ['café', '(café OR café* OR cafe OR cafe*)', '(cafe OR cafe*)'];
        yield 'a phrase' => ['"to søm"', '("to søm" OR "to soem" OR "to söm")', '("to søm" OR "to soem" OR "to söm")'];
        yield 'Japanese' => ['東京駅', '(東京駅)', '(東京駅)'];
        yield 'Thai' => ['บ้าน', '(บ้าน)', "(\"บ \u{E49} า น\")"];
    }

    public function testATextOfAScriptWithoutSpacesIsKeptCharacterByCharacter(): void
    {
        self::assertSame("Pa cafe i ไ ท ย og 東京", (string) preg_replace('/ +/', ' ', IndexedText::of('Pa café i ไทย og 東京')));
    }
}

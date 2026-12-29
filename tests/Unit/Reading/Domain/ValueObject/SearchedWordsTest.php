<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\ValueObject;

use App\Reading\Domain\ValueObject\SearchedWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SearchedWordsTest extends TestCase
{
    public function testWordsAreReadWithoutCasePunctuationAndRepetition(): void
    {
        self::assertSame(
            [['harbour'], ['kiosk'], ['2026']],
            SearchedWords::in(' “Harbour” - KIOSK, (2026) harbour* ')->spellings,
        );
        self::assertTrue(SearchedWords::in(' "*" ')->isEmpty());
    }

    /** @param list<string> $spellings */
    #[DataProvider('spellings')]
    public function testAWordIsSearchedInEverySpellingThatTitlesTreatAsOne(string $word, array $spellings): void
    {
        self::assertSame([], array_diff($spellings, SearchedWords::in($word)->spellings[0]));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function spellings(): iterable
    {
        yield 'Danish and Norwegian, transcribed' => ['oekonomi', ['oekonomi', 'økonomi', 'ökonomi']];
        yield 'Danish and Norwegian, native' => ['ÅRHUS', ['århus', 'aarhus']];
        yield 'Swedish' => ['aengaa', ['ängå', 'ængå', 'aengaa']];
        yield 'German' => ['Groesse', ['groesse', 'grösse', 'größe']];
        yield 'an accent' => ['idé', ['idé', 'ide']];
        yield 'letters in decomposed form' => ["ko\u{308}ln", ['köln', 'koeln']];
    }

    public function testOnlyWordsOfThreeLettersFindLongerOnes(): void
    {
        self::assertTrue(SearchedWords::findsBeginnings('kaf'));
        self::assertFalse(SearchedWords::findsBeginnings('eu'));
        self::assertFalse(SearchedWords::findsBeginnings('202'));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\ValueObject;

use App\Reading\Domain\ValueObject\SearchedTerm;
use App\Reading\Domain\ValueObject\SearchedWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SearchedWordsTest extends TestCase
{
    public function testWordsAreReadWithoutCasePunctuationAndRepetition(): void
    {
        self::assertSame(
            [['harbour'], ['kiosk'], ['2026']],
            array_column(SearchedWords::in(' Harbour - KIOSK, (2026) harbour* ')->terms, 'spellings'),
        );
        self::assertTrue(SearchedWords::in(' "*" ')->isEmpty());
    }

    /** @param list<string> $spellings */
    #[DataProvider('spellings')]
    public function testAWordIsSearchedInEverySpellingThatTitlesTreatAsOne(string $word, array $spellings): void
    {
        self::assertSame([], array_diff($spellings, SearchedWords::in($word)->terms[0]->spellings));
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
        self::assertTrue(self::finds('kaf', 'kaffe'));
        self::assertFalse(self::finds('eu', 'eupsykisk'));
        self::assertFalse(self::finds('202', '2026'));
    }

    /** @param list<string> $terms */
    #[DataProvider('quotations')]
    public function testWhatStandsInQuotationMarksIsOneTerm(string $query, array $terms): void
    {
        self::assertSame($terms, array_map(
            static fn (SearchedTerm $term): string => ($term->isQuoted ? '= ' : '') . $term->spellings[0],
            SearchedWords::in($query)->terms,
        ));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function quotations(): iterable
    {
        yield 'words before and after' => ['ny "Grøn  Energi" nu', ['ny', '= grøn energi', 'nu']];
        yield 'the marks of phones and of print' => ['“en to” „tre fire“ »fem seks« «syv otte»', ['= en to', '= tre fire', '= fem seks', '= syv otte']];
        yield 'while somebody types' => ['"grøn ener', ['grøn', 'ener']];
        yield 'one closed and one not' => ['"grøn energi" "ny', ['= grøn energi', 'ny']];
        yield 'nothing in them' => ['"" " " energi', ['energi']];
    }

    #[DataProvider('phrases')]
    public function testAPhraseIsFoundWhereItsWordsStandNextToEachOther(string $query, string $text, bool $found): void
    {
        self::assertSame($found, self::finds($query, $text));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function phrases(): iterable
    {
        yield 'in any case, over the end of a line' => ['"grøn energi"', "Om Grøn\nENERGI.", true];
        yield 'in the other order' => ['"grøn energi"', 'energi grøn', false];
        yield 'with a word between' => ['"grøn energi"', 'grøn ny energi', false];
        yield 'with a comma between' => ['"grøn energi"', 'grøn, energi', false];
        yield 'with the comma that is asked for' => ['"grøn, energi"', 'grøn, energi', true];
        yield 'with a hyphen' => ['"e-mail"', 'en e-mail', true];
        yield 'without the hyphen' => ['"e-mail"', 'en e mail', false];
        yield 'as a part of longer words' => ['"grøn energi"', 'grøn energipolitik', false];
        yield 'in another spelling' => ['"roedgroed med floede"', 'rødgrød med fløde', true];
        yield 'with a pattern in it' => ['"hvad (nu)?"', 'hvad (nu)?', true];
    }

    private static function finds(string $query, string $text): bool
    {
        return array_all(SearchedWords::in($query)->patterns(), static fn (string $pattern): bool => preg_match('/' . $pattern . '/iu', $text) === 1);
    }
}

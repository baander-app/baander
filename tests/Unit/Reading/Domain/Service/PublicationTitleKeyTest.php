<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\Service;

use App\Reading\Domain\Service\PublicationTitleKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicationTitleKeyTest extends TestCase
{
    /** @param list<string> $spellings */
    #[DataProvider('spellingsOfOneTitle')]
    public function testSpellingsOfOneTitleShareAKey(string $key, array $spellings): void
    {
        foreach ($spellings as $spelling) {
            self::assertSame($key, new PublicationTitleKey()->of($spelling), $spelling);
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function spellingsOfOneTitle(): iterable
    {
        yield 'ø' => ['soendagsbladet', ['SØNDAGSBLADET', 'Soendagsbladet', 'Søndagsbladet']];
        yield 'æ and å' => ['aeble paa gren', ['Æble på gren', 'AEBLE PAA GREN', "Æble pa\u{030A} gren"]];
        yield 'ä, ö, ü and ß' => ['schoene gaerten fuer strassen', ['Schöne Gärten für Straßen', 'Schoene Gaerten fuer Strassen']];
        yield 'accents' => ['cafe sample', ['Café Sample', "Cafe\u{0301} sample", 'CAFE SAMPLE']];
        yield 'separators' => ['sci fi og co', ['Sci-Fi og Co', 'Sci Fi  og Co.', 'sci.fi_og.co']];
        yield 'apostrophes' => ['mens sample', ["Men's Sample", 'Men’s Sample', 'Mens Sample']];
    }

    public function testDifferentTitlesHaveDifferentKeys(): void
    {
        $titles = ['Sample Weekly', 'Sample Weekly 2', 'Samples Weekly', 'Пример', '!!!', '???'];
        $keys = array_map(new PublicationTitleKey()->of(...), $titles);

        self::assertSame($keys, array_unique($keys));
    }

    #[DataProvider('preferredSpellings')]
    public function testPrefersOneSpellingInEitherOrder(string $preferred, string $other): void
    {
        $titles = new PublicationTitleKey();

        self::assertSame($preferred, $titles->preferredSpelling($preferred, $other));
        self::assertSame($preferred, $titles->preferredSpelling($other, $preferred));
    }

    /** @return iterable<string, array{string, string}> */
    public static function preferredSpellings(): iterable
    {
        yield 'native letters' => ['Søndagsbladet', 'Soendagsbladet'];
        yield 'native letters before mixed case' => ['SØNDAGSBLADET', 'Soendagsbladet'];
        yield 'more native letters' => ['Æble på gren', 'AEble på gren'];
        yield 'mixed case before all capitals' => ['Sample Weekly', 'SAMPLE WEEKLY'];
        yield 'mixed case before all lower case' => ['Sample weekly', 'sample weekly'];
        yield 'mixed case among native letters' => ['Søndagsbladet', 'SØNDAGSBLADET'];
    }

    public function testKeepsTheCurrentSpellingWhenNeitherIsBetter(): void
    {
        self::assertSame('Sample Weekly', new PublicationTitleKey()->preferredSpelling('Sample Weekly', 'Sample weekly'));
    }
}

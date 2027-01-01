<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain\ValueObject;

use App\Shared\Domain\ValueObject\FoundLine;
use App\Shared\Domain\ValueObject\SearchedWords;
use PHPUnit\Framework\TestCase;

final class FoundLineTest extends TestCase
{
    private const string FILLER = 'Nothing of note is printed in this column today. ';

    public function testAMatchStandsNearTheBeginningOfTheLineAndIsAPieceOfItsOwn(): void
    {
        $text = str_repeat(self::FILLER, 10) . "The old\nharbour   master retires. " . str_repeat(self::FILLER, 10);

        self::assertSame(
            [
                ['text' => '…this column today. The old ', 'match' => false],
                ['text' => 'harbour', 'match' => true],
                ['text' => ' master retires. Nothing of note is printed in this column today. Nothing of note…', 'match' => false],
            ],
            self::line($text, 'harbour'),
        );
    }

    public function testALineIsTakenWhereMostOfTheWordsStandTogether(): void
    {
        $text = 'The harbour is quiet. ' . str_repeat(self::FILLER, 10) . 'At the kiosk of the harbour one buys tea.';

        self::assertSame(['kiosk', 'harbour'], self::marked($text, 'harbour kiosk'));
    }

    public function testTheWholeWordIsMarkedAndAnySpellingCounts(): void
    {
        self::assertSame(['Harbourmasters', 'Århus'], self::marked('Harbourmasters of Århus, unlike the unharboured', 'harbour aarhus'));
        self::assertSame(['EU'], self::marked('A neutral Europe and the EU', 'eu'));
        self::assertSame(['Café', 'café'], self::marked('Café Norden and another café', 'cafe'));
    }

    public function testTheTextOfAPdfStaysPlainAndLosesWhatWouldChangeTheTextAroundIt(): void
    {
        $text = "<b>Har\u{AD}bour</b> \u{202E}olleh\u{202C} o\u{FB03}ce\u{7}\t&amp;";

        self::assertSame('<b>Harbour</b> olleh office &amp;', implode('', array_column(self::line($text, 'harbour'), 'text')));
    }

    public function testATextWithoutAMatchAnswersWithItsBeginning(): void
    {
        self::assertSame([['text' => 'Short notice', 'match' => false]], self::line('Short notice', 'harbour'));
        self::assertSame([['text' => 'Short notice', 'match' => false]], self::line('Short notice', ''));
    }

    /** @return list<array{text: string, match: bool}> */
    private static function line(string $text, string $query): array
    {
        return FoundLine::around($text, SearchedWords::in($query))->pieces;
    }

    /** @return list<string> */
    private static function marked(string $text, string $query): array
    {
        $matches = array_filter(self::line($text, $query), static fn (array $piece): bool => $piece['match']);

        return array_column($matches, 'text');
    }
}

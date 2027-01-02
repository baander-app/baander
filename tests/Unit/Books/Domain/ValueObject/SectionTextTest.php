<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Domain\ValueObject;

use App\Books\Domain\ValueObject\SectionText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SectionTextTest extends TestCase
{
    private const string LONG = 'Fyret blinkede to gange, og skibet vendte om i den stille nat, mens Ghita stod i døren og talte sekunderne.';

    /** @return iterable<string, array{list<string>, int, ?string, ?string}> the blocks, the character, the chapter and the words */
    public static function places(): iterable
    {
        yield 'up to a whole word' => [[self::LONG], 0, null, 'Fyret blinkede to gange, og skibet vendte om i den stille nat, mens Ghita stod i døren og…'];
        yield 'near the end of the section' => [[self::LONG], (int) mb_strpos(self::LONG, 'talte'), null, 'talte sekunderne.'];
        yield 'at the end of the section' => [[self::LONG], mb_strlen(self::LONG), null, null];
        yield 'over the end of a paragraph' => [['Så var der stille.', 'Næste morgen kom færgen.'], 7, null, 'der stille. Næste morgen kom færgen.'];
        yield 'behind the heading that the list names' => [['Anden aften', 'Fyret blinkede.'], 0, 'Anden aften', 'Fyret blinkede.'];
        yield 'with a heading of another name' => [['Anden aften', 'Fyret blinkede.'], 0, 'Første aften', 'Anden aften Fyret blinkede.'];
        yield 'with nothing but the heading' => [['Anden aften'], 0, 'Anden aften', 'Anden aften'];
        yield 'with words that begin like the chapter' => [['I', 'Inger kom hjem.'], 1, 'I', 'Inger kom hjem.'];
        yield 'with a word that is the chapter' => [['I går kom færgen.'], 0, 'I', 'I går kom færgen.'];
        yield 'around a picture' => [["\u{FFFC} Fyret \u{FFFC} blinkede"], 0, null, 'Fyret blinkede'];
        yield 'with hyphens inside of a word' => [["Fy\u{AD}ret blin\u{AD}kede."], 0, null, 'Fyret blinkede.'];
        yield 'in a script without spaces' => [[str_repeat('雪', 120)], 10, null, str_repeat('雪', 90) . '…'];
        yield 'behind the end of a Japanese paragraph' => [["た。\u{3000}" . str_repeat('雪', 120)], 0, null, 'た。 ' . str_repeat('雪', 87) . '…'];
    }

    /** @param list<string> $blocks */
    #[DataProvider('places')]
    public function testTheFirstWordsTellAPlaceFromTheOthers(array $blocks, int $character, ?string $chapter, ?string $expected): void
    {
        $starts = [];
        $at = 0;
        foreach ($blocks as $block) {
            $starts[] = $at;
            $at += mb_strlen($block);
        }

        self::assertSame($expected, new SectionText(implode('', $blocks), $starts)->firstWords($character, $chapter));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Domain\ValueObject;

use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\SectionText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnchorTest extends TestCase
{
    private const string TEXT = 'Anden aften Fyret blinkede to gange, og skibet vendte om i den stille nat.';

    /** @return iterable<string, array{string, int, ?string, ?string}> */
    public static function places(): iterable
    {
        $middle = (int) mb_strpos(self::TEXT, 'skibet');
        yield 'in the middle, up to a whole word' => [self::TEXT . ' Ingen så det.', $middle, null, 'skibet vendte om i den stille…'];
        yield 'near the end of the section' => [self::TEXT, (int) mb_strpos(self::TEXT, 'stille'), null, 'stille nat.'];
        yield 'at the end of the section' => [self::TEXT, mb_strlen(self::TEXT), null, null];
        yield 'behind the heading that the list names' => [self::TEXT, 0, 'Anden aften', 'Fyret blinkede to gange, og skibet vendte om i den stille nat.'];
        yield 'with a heading of another name' => [self::TEXT, 0, 'Første aften', self::TEXT];
        yield 'with nothing but the heading' => ['Anden aften', 0, 'Anden aften', null];
        yield 'before a picture' => ["\u{FFFC} Fyret", 0, null, 'Fyret'];
        yield 'with hyphens inside of a word' => ["Fy\u{AD}ret blin\u{AD}kede.", 0, null, 'Fyret blinkede.'];
        yield 'in a script without spaces' => [str_repeat('雪', 80), 40, null, str_repeat('雪', 32) . '…'];
    }

    #[DataProvider('places')]
    public function testTheFirstWordsTellAPlaceFromTheOthers(string $text, int $character, ?string $chapter, ?string $expected): void
    {
        self::assertSame($expected, Anchor::in(new SectionText($text), new Place(1, $character), 'numbering')->firstWords($chapter));
    }
}

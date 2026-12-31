<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Book\Reader;

use App\Transcode\Infrastructure\Book\Reader\CharacterCount;
use Dom\XMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CharacterCountTest extends TestCase
{
    #[DataProvider('sections')]
    public function testASectionCountsAsTheEngineOfTheClientsCountsIt(string $xhtml, string $text): void
    {
        $body = XMLDocument::createFromString($xhtml)->getElementsByTagName('body')->item(0);
        self::assertNotNull($body);

        $count = CharacterCount::of($body);

        self::assertSame($text, $count->contents());
        self::assertSame(mb_strlen($text), $count->length());
    }

    /** @return iterable<string, array{string, string}> */
    public static function sections(): iterable
    {
        $file = (string) file_get_contents(__DIR__ . '/../../../../../Fixtures/Books/character-count.json');
        foreach (json_decode($file, true, flags: JSON_THROW_ON_ERROR) as $case) {
            yield $case['name'] => [$case['xhtml'], $case['text']];
        }
    }

    public function testBlocksAndElementsStandBeforeTheirFirstCharacterThatIsNoSpace(): void
    {
        $count = new CharacterCount();
        $count->text(' ');
        $count->block();
        $count->mark('first');
        $count->text("\n One");
        $count->block();
        $count->text(' ');
        $count->block();
        $count->mark('second');
        $count->mark('twin');
        $count->text(' Two');
        $count->mark('picture');
        $count->picture();
        $count->mark('twin');
        $count->mark('end');

        self::assertSame("One Two\u{FFFC}", $count->contents());
        self::assertSame([0, 4], $count->blocks());
        self::assertSame([0, 4, 4, 7, 7, null], array_map($count->place(...), ['first', 'second', 'twin', 'picture', 'end', 'nowhere']));
    }
}

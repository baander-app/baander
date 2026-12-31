<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\ValueObject;

use App\Reading\Domain\ValueObject\RecognizedText;
use PHPUnit\Framework\TestCase;

final class RecognizedTextTest extends TestCase
{
    public function testWordsBecomeLinesAndParagraphsAndADividedWordIsOne(): void
    {
        $text = RecognizedText::of(1, [
            self::word('Rødgrød', line: 0, block: 0),
            self::word('med', line: 0, block: 0),
            self::word('flø-', line: 1, block: 0),
            self::word('de', line: 2, block: 0),
            self::word('nord-', line: 3, block: 1),
            self::word('og', line: 4, block: 1),
        ]);

        self::assertSame("Rødgrød med\nfløde\n\nnord-\nog", $text);
    }

    public function testAPageWithoutWordsHasNoText(): void
    {
        self::assertSame('', RecognizedText::of(1, []));
        self::assertSame('', RecognizedText::of(1, [self::word("\u{200B}", line: 0, block: 0)]));
    }

    /** @return array{text: string, box: array{int, int, int, int}, line: int, block: int} */
    private static function word(string $text, int $line, int $block): array
    {
        return ['text' => $text, 'box' => [1, 2, 3, 4], 'line' => $line, 'block' => $block];
    }
}

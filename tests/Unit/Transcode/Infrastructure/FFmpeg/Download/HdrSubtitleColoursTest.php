<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\Download\HdrSubtitleColours;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HdrSubtitleColoursTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}> a colour as BBGGRR with its PQ and HLG signals, from a
     *     separate calculation: a display of gamma 2.4 with white at 203 cd/m², BT.709 converted to BT.2020
     */
    public static function colours(): iterable
    {
        yield 'white' => ['FFFFFF', '949494', 'BFBFBF'];
        yield 'yellow' => ['00FFFF', '5C9493', '4ABFBE'];
        yield 'red' => ['0000FF', '385388', '2144B5'];
        yield 'grey' => ['808080', '6A6A6A', '727272'];
        yield 'black' => ['000000', '000000', '000000'];
    }

    #[DataProvider('colours')]
    public function testAScriptsColoursBecomeThePicturesSignal(string $colour, string $pq, string $hlg): void
    {
        $script = static fn (string $colour, string $matrix, string $alpha = '40'): string => <<<ASS
            [Script Info]
            {$matrix}ScriptType: v4.00+

            [V4+ Styles]
            Format: Name, Fontname, PrimaryColour, OutlineColour, BackColour, Bold
            Style: Default,Arial,&H{$alpha}{$colour},&H00{$colour},&HFF{$colour},0

            [Events]
            Format: Layer, Start, End, Style, Text
            Dialogue: 0,0:00:01.00,0:00:02.00,Default,{\\1c&H{$colour}&\\3c&H{$colour}&\\fs20}Read &H112233& aloud{\\c&H{$colour}&}
            ASS;

        self::assertSame($script($pq, "YCbCr Matrix: None\n"), HdrSubtitleColours::script($script($colour, "YCbCr Matrix: TV.709\n"), false));
        self::assertSame($script($hlg, "YCbCr Matrix: None\n"), HdrSubtitleColours::script($script($colour, ''), true));
    }

    public function testAStylesColourInDecimalIsMapped(): void
    {
        $script = "[Script Info]\n\n[V4 Styles]\nFormat: Name, PrimaryColour\nStyle: Default,16777215";

        self::assertStringEndsWith('Style: Default,&H00949494', HdrSubtitleColours::script($script, false));
    }
}

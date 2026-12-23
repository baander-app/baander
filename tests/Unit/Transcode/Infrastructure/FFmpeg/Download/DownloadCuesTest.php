<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DownloadCuesTest extends TestCase
{
    /** @return iterable<string, array{string, string}> the cues of a file, and those of a video from 10 s to 70 s */
    public static function files(): iterable
    {
        yield 'a cue moves to the video\'s timeline' => ["00:00:12.500 --> 00:00:14.000\nHej", "00:00:02.500 --> 00:00:04.000\nHej\n"];
        yield 'cues are cut to the video' => [
            "00:08.000 --> 00:11.000\nBefore\n\n00:01:09.000 --> 00:01:12.000\nAfter",
            "00:00:00.000 --> 00:00:01.000\nBefore\n\n00:00:59.000 --> 00:01:00.000\nAfter\n",
        ];
        yield 'a cue that ends where the video starts and one that starts where it ends are left out' => ["00:08.000 --> 00:10.000\nBefore\n\n00:01:10.000 --> 00:01:12.000\nAfter", ''];
        yield 'an identifier, cue settings, a note and a style are left out' => [
            "STYLE\n::cue { color: red }\n\nNOTE 00:00:11.000 --> 00:00:12.000\n\n17\n00:00:12.000 --> 00:00:13.000 align:start position:10%\nFirst\nSecond",
            "00:00:02.000 --> 00:00:03.000\nFirst\nSecond\n",
        ];
        yield 'overlapping cues become a cue for each stretch' => [
            "00:12.000 --> 00:15.000\nLong\n\n00:13.000 --> 00:14.000\nShort",
            "00:00:02.000 --> 00:00:03.000\nLong\n\n00:00:03.000 --> 00:00:04.000\nLong\nShort\n\n00:00:04.000 --> 00:00:05.000\nLong\n",
        ];
        yield 'a line repeated over the same stretch is written once' => ["00:12.000 --> 00:13.000\nTwice\n\n00:12.000 --> 00:13.000\nTwice", "00:00:02.000 --> 00:00:03.000\nTwice\n"];
        yield 'cues that touch stay apart, in the order of their times' => [
            "00:13.000 --> 00:14.000\nSecond\n\n00:12.000 --> 00:13.000\nFirst",
            "00:00:02.000 --> 00:00:03.000\nFirst\n\n00:00:03.000 --> 00:00:04.000\nSecond\n",
        ];
        yield 'a cue without text is left out' => ["00:12.000 --> 00:13.000\n ", ''];
    }

    #[DataProvider('files')]
    public function testTheCuesAreCutToTheVideo(string $cues, string $expected): void
    {
        $cut = "WEBVTT\n" . ($expected === '' ? '' : "\n" . $expected);

        self::assertSame($cut, DownloadCues::cut("WEBVTT\n\n" . $cues . "\n", 10.0, 60.0));
        $windows = str_replace("\n", "\r\n", "\u{FEFF}WEBVTT - Dansk\n\n" . $cues);
        self::assertSame($cut, DownloadCues::cut($windows, 10.0, 60.0));
    }
}

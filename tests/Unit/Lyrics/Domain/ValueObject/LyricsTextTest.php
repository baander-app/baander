<?php

declare(strict_types=1);

namespace App\Tests\Unit\Lyrics\Domain\ValueObject;

use App\Lyrics\Domain\ValueObject\LyricsLine;
use App\Lyrics\Domain\ValueObject\LyricsText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LyricsTextTest extends TestCase
{
    /** @return iterable<string, array{string, string, string|null}> the text, its plain form and its synced form */
    public static function texts(): iterable
    {
        yield 'an LRC file' => [
            "[ar:ABBA]\r\n[offset:250]\r\n[00:10.50]First line\r\n[00:12.00]\r\n[00:14.25] Second line\r\n",
            "First line\n\nSecond line",
            "[ar:ABBA]\r\n[offset:250]\r\n[00:10.50]First line\r\n[00:12.00]\r\n[00:14.25] Second line",
        ];
        yield 'lines sung more than once, in the order they are sung' => [
            "[00:10.00][01:10.00]Chorus\n[00:40]Verse",
            "Chorus\nVerse\nChorus",
            "[00:10.00][01:10.00]Chorus\n[00:40]Verse",
        ];
        yield 'the other forms of a time' => [
            "[1:02:50]Later\n[ 0 : 59.999 ]Sooner\n[75:00]Last",
            "Sooner\nLater\nLast",
            "[1:02:50]Later\n[ 0 : 59.999 ]Sooner\n[75:00]Last",
        ];
        yield 'times before single words and syllables' => [
            '[00:12.00] <00:12.00> Naku <00:12.50> Pen<00:12.80>da',
            'Naku Penda',
            '[00:12.00] Naku Penda',
        ];
        yield 'square brackets in a line' => ["[00:01.00][Chorus] Hey [hey]", '[Chorus] Hey [hey]', "[00:01.00][Chorus] Hey [hey]"];
        yield 'plain text keeps its headings and blank lines' => [
            "\n[ti:Waterloo]\n[Verse 1: Agnetha]\nMy, my\n\n[Chorus]\nWaterloo\n",
            "[Verse 1: Agnetha]\nMy, my\n\n[Chorus]\nWaterloo",
            null,
        ];
        yield 'old Mac line ends' => ["[00:01]One\r[00:02]Two", "One\nTwo", "[00:01]One\r[00:02]Two"];
        yield 'text that is not Latin' => ['[00:01.00]ฉันรักเธอ', 'ฉันรักเธอ', '[00:01.00]ฉันรักเธอ'];
    }

    #[DataProvider('texts')]
    public function testATextHasAPlainFormAndAnLrcFileASyncedOneToo(string $text, string $plain, ?string $synced): void
    {
        $lyrics = LyricsText::parse($text);

        self::assertSame($plain, $lyrics?->plain);
        self::assertSame($synced, $lyrics->synced);
    }

    public function testTheLinesStartAtTheirTimesMovedByTheOffset(): void
    {
        $lines = static fn (string $text): array => array_map(
            static fn (LyricsLine $line): array => [$line->startMilliseconds, $line->text],
            LyricsText::parse($text)->lines ?? [],
        );

        self::assertSame([[10_000, 'Chorus'], [40_000, ''], [70_250, 'Chorus']], $lines("[00:10.00][01:10.250]Chorus\n[00:40]"));
        self::assertSame([[0, 'Early'], [1_500, 'Sooner']], $lines("[offset:+500]\r\n[00:00.30]Early\r\n[00:02]Sooner"));
        self::assertSame([[2_250, 'Later']], $lines("[00:02:00]Later\r[offset: -250 ]"));
        self::assertSame([], $lines("Waterloo\n[offset:500]"));
        self::assertSame([[2_000, 'Kept']], $lines("[offset:-99999999999999999999]\n[99999999999999999999:00.00]Lost\n[00:02]Kept"));
    }

    #[TestWith([''])]
    #[TestWith([" \r\n\t"])]
    #[TestWith(["[ti:Waterloo]\n[ar:ABBA]\n"])]
    #[TestWith(["[00:01.00]\n[00:02.00] "])]
    public function testATextWithoutWordsIsNoLyrics(string $text): void
    {
        self::assertNull(LyricsText::parse($text));
    }
}

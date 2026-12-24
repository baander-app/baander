<?php

declare(strict_types=1);

namespace App\Tests\Unit\Lyrics\Domain\ValueObject;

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

    #[TestWith([''])]
    #[TestWith([" \r\n\t"])]
    #[TestWith(["[ti:Waterloo]\n[ar:ABBA]\n"])]
    #[TestWith(["[00:01.00]\n[00:02.00] "])]
    public function testATextWithoutWordsIsNoLyrics(string $text): void
    {
        self::assertNull(LyricsText::parse($text));
    }
}

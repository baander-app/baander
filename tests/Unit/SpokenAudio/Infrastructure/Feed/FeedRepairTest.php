<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Infrastructure\Feed;

use App\SpokenAudio\Infrastructure\Feed\FeedRepair;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class FeedRepairTest extends TestCase
{
    /** A part ends at every 262,144 bytes, wherever that is in an entity or in the signs around a marked text. */
    public function testAMistakeIsMendedWhereverTwoPartsOfTheFileMeet(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'feed-') ?: throw new \RuntimeException('No temporary file.');
        $broken = '&eacute;<![CDATA[a&b&nbsp;]]>&amp; & &#248;' . "\x0B" . '<![CDATA[&]]>';
        $mended = 'é<![CDATA[a&b&nbsp;]]>&amp; &amp; &#248;<![CDATA[&]]>';
        for ($shift = 0; $shift <= strlen($broken) + 42; ++$shift) {
            $before = str_repeat('x', 262_144 - $shift);
            file_put_contents($path, $before . $broken . 'y');
            FeedRepair::mend($path, static function (): void {});

            $after = (string) file_get_contents($path);
            self::assertStringEndsWith("x{$mended}y", $after, "{$shift} bytes before the end of a part");
        }
        unlink($path);
    }

    /** A sign takes up to four bytes, and the end of a part can divide it. */
    #[TestWith(['UTF-16LE', "\xFF\xFE"])]
    #[TestWith(['UTF-16BE', "\xFE\xFF"])]
    #[TestWith(['SJIS', '<?xml version="1.0" encoding="Shift_JIS"?>'])]
    public function testASignStaysWholeWhereverTwoPartsOfTheFileMeet(string $encoding, string $head): void
    {
        $path = tempnam(sys_get_temp_dir(), 'feed-') ?: throw new \RuntimeException('No temporary file.');
        $signs = $encoding === 'SJIS' ? 'ソ 表 示' : 'a🐎ø 🐎🐎';
        for ($shift = 0; $shift <= 14; ++$shift) {
            $text = '<a>' . str_repeat('x ', 65_530) . str_repeat('y', $shift) . $signs . str_repeat(' z', 65_530) . $signs;
            file_put_contents($path, $head . mb_convert_encoding($text, $encoding, 'UTF-8'));

            self::assertTrue(FeedRepair::toUtf8($path, static function (): void {}));
            self::assertSame($text, rtrim((string) file_get_contents($path)), "{$shift} further");
        }
        unlink($path);
    }

    public function testAnEmptyFileStaysEmpty(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'feed-') ?: throw new \RuntimeException('No temporary file.');
        $isRead = FeedRepair::toUtf8($path, static function (): void {});
        FeedRepair::mend($path, static function (): void {});

        self::assertFalse($isRead);
        self::assertSame('', file_get_contents($path));
        unlink($path);
    }
}

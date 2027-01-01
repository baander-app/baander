<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Infrastructure\Feed;

use App\SpokenAudio\Infrastructure\Feed\FeedRepair;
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

    public function testAnEmptyFileStaysEmpty(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'feed-') ?: throw new \RuntimeException('No temporary file.');
        FeedRepair::dropLeadingSpace($path);
        FeedRepair::mend($path, static function (): void {});

        self::assertSame('', file_get_contents($path));
        unlink($path);
    }
}

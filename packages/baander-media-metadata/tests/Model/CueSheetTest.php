<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Tests\Model;

use Baander\MediaMetadata\Model\Chapter;
use Baander\MediaMetadata\Model\CueSheet;
use PHPUnit\Framework\TestCase;

final class CueSheetTest extends TestCase
{
    public function testEachTrackIsAChapterAndTheLastOneEndsWithTheFile(): void
    {
        $sheet = (string) file_get_contents(__DIR__ . '/../Fixtures/spoken-audio/cue-sheet.cue');

        self::assertEquals(
            [new Chapter('Harbour', 0.0, 4.0), new Chapter('Ferry', 4.0, 9.0), new Chapter('Lamp Room', 9.0, 12.048)],
            CueSheet::chapters($sheet, 12.048),
        );
    }

    /** A track begins at its first index and not at the pause before it; minutes go past 99, and a second has 75 frames. */
    public function testReadsTheTimesAndTitlesThatToolsWrite(): void
    {
        $sheet = "\u{FEFF}FILE \"book.mp3\" MP3\r\n  TRACK 01 AUDIO\r\n    INDEX 01 00:00:00\r\n"
            . "  track 02 audio\r\n    TITLE Ferry\r\n    PERFORMER \"Noor Vale\"\r\n    INDEX 00 119:58:00\r\n    INDEX 01 120:00:30\r\n";

        self::assertEquals([new Chapter('', 0.0, 7200.4), new Chapter('Ferry', 7200.4, 9000.0)], CueSheet::chapters($sheet, 9000.0));
    }

    public function testReadsASheetInTheEncodingOfOldWindowsTools(): void
    {
        $sheet = mb_convert_encoding("FILE \"book.mp3\" MP3\nTRACK 01 AUDIO\nTITLE \"Færge – nat\"\nINDEX 01 00:00:00\n", 'Windows-1252', 'UTF-8');

        self::assertSame('Færge – nat', CueSheet::chapters($sheet, 60.0)[0]->title);
    }

    /** Its times count within each file, and the sheet cannot say which of them it is asked about. */
    public function testASheetForSeveralFilesHasNoChapters(): void
    {
        $sheet = "FILE \"one.mp3\" MP3\nTRACK 01 AUDIO\nINDEX 01 00:00:00\nFILE \"two.mp3\" MP3\nTRACK 02 AUDIO\nINDEX 01 00:00:00\n";

        self::assertSame([], CueSheet::chapters($sheet, 60.0));
    }
}

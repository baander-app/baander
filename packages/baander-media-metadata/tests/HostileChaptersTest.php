<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Tests;

use Baander\MediaMetadata\Model\CueSheet;
use Baander\MediaMetadata\Model\ExtractedMetadata;
use Baander\MediaMetadata\Reader\Id3Reader;
use Baander\MediaMetadata\Reader\Mp4Reader;
use Baander\MediaMetadata\Reader\OggReader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Files made to exhaust the memory of the process that reads them, which ends the process and not only the reading. */
final class HostileChaptersTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'baander-hostile-');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    /** The titles lie at one place, so a file of 106 KB can name 650 MB of them. */
    public function testSamplesThatShareOneLongTitle(): void
    {
        $count = 10_000;
        $title = pack('n', 65_535) . str_repeat('a', 65_535);
        $places = str_repeat(pack('N', 8), $count);
        $table = self::atom('stts', pack('N4', 0, 1, $count, 1000)) . self::atom('stsc', pack('N5', 0, 1, 1, 1, 1))
            . self::atom('stsz', pack('N3', 0, 65_537, $count)) . self::atom('stco', pack('N2', 0, $count) . $places);
        $text = self::atom('trak', self::atom('tkhd', pack('N4', 0, 0, 0, 2)) . self::atom('mdia', self::atom('mdhd', pack('N5', 0, 0, 0, 1000, 0))
            . self::atom('hdlr', pack('N2', 0, 0) . 'text') . self::atom('minf', self::atom('stbl', $table))));
        $reference = self::atom('chap', pack('N', 2));
        $sound = self::atom('trak', self::atom('tkhd', pack('N4', 0, 0, 0, 1)) . self::atom('tref', $reference));
        file_put_contents($this->path, self::atom('mdat', $title) . self::atom('moov', $sound . $text));

        [$metadata, $peak] = $this->read(new Mp4Reader(new NullLogger())->read(...));

        self::assertLessThan(16, $peak);
        self::assertSame(str_repeat('a', 500), $metadata->getChapters(INF)[0]->title);
    }

    /** Its size stands in the file, and the disk holds none of it. */
    public function testAListOfThreeHundredMebibytes(): void
    {
        $size = 300 << 20;
        file_put_contents($this->path, pack('Na4Na4Na4', $size + 24, 'moov', $size + 16, 'udta', $size + 8, 'chpl') . "\x01\0\0\0\0" . pack('N', 1_000_000));
        $file = fopen($this->path, 'r+b');
        self::assertIsResource($file);
        ftruncate($file, $size + 24);
        fclose($file);

        [$metadata, $peak] = $this->read(new Mp4Reader(new NullLogger())->read(...));

        self::assertLessThan(16, $peak);
        self::assertLessThanOrEqual(10_000, count($metadata->getChapters(INF)));
    }

    public function testATagWithHundredsOfThousandsOfChapters(): void
    {
        $frames = '';
        for ($index = 0; $index < 400_000; ++$index) {
            $frames .= 'CHAP' . pack('N', 17) . "\0\0\0" . pack('N4', $index * 1000, $index * 1000 + 1000, 0, 0);
        }
        $size = strlen($frames);
        file_put_contents($this->path, "ID3\x03\0\0" . pack('C4', $size >> 21 & 127, $size >> 14 & 127, $size >> 7 & 127, $size & 127) . $frames);
        unset($frames);

        [$metadata, $peak] = $this->read(new Id3Reader(new NullLogger())->read(...));

        self::assertLessThan(64, $peak, 'The tag itself has 11 MiB and is copied a few times.');
        self::assertCount(10_000, $metadata->getChapters(INF));
    }

    public function testACommentHeaderWithHundredsOfThousandsOfChapters(): void
    {
        $comments = '';
        for ($index = 0; $index < 400_000; ++$index) {
            $comment = "CHAPTER$index=00:00:00";
            $comments .= pack('V', strlen($comment)) . $comment;
        }
        $packet = 'OpusTags' . pack('V2', 0, 400_000) . $comments;
        unset($comments);
        $pages = '';
        foreach (str_split($packet, 255 * 255) as $page) {
            $segments = str_split($page, 255);
            $pages .= "OggS\0\0" . str_repeat("\0", 20) . chr(count($segments)) . implode('', array_map(static fn (string $segment): string => chr(strlen($segment)), $segments)) . $page;
        }
        file_put_contents($this->path, $pages);
        unset($packet, $pages);

        [$metadata, $peak] = $this->read(new OggReader(new NullLogger())->read(...));

        self::assertLessThan(64, $peak);
        self::assertLessThanOrEqual(10_000, count($metadata->getChapters(INF)));
    }

    /** Each zero ends a value. */
    public function testATextFrameOfNothingButZeros(): void
    {
        $size = 16 << 20;
        $frame = 'TPE1' . pack('N', $size - 10) . "\0\0" . str_repeat("\0", $size - 10);
        file_put_contents($this->path, "ID3\x03\0\0" . pack('C4', $size >> 21 & 127, $size >> 14 & 127, $size >> 7 & 127, $size & 127) . $frame);
        unset($frame);

        [$metadata, $peak] = $this->read(new Id3Reader(new NullLogger())->read(...));

        self::assertLessThan(128, $peak);
        self::assertSame([], $metadata->getArtists());
    }

    /** Copying the values read so far for each new one took 17 seconds for 80,000 of them, and a tag holds a million. */
    public function testATagThatRepeatsOneFrame(): void
    {
        $read = static function (int $count): int {
            $frames = str_repeat('TPE1' . pack('N', 2) . "\0\0\0a", $count);
            $size = strlen($frames);
            $tag = "ID3\x03\0\0" . pack('C4', $size >> 21 & 127, $size >> 14 & 127, $size >> 7 & 127, $size & 127) . $frames;
            $begin = hrtime(true);
            self::assertCount($count, new Id3Reader(new NullLogger())->readBytes($tag)->getArtists());

            return hrtime(true) - $begin;
        };
        $read(1_000);

        self::assertLessThan(10 * $read(10_000), $read(40_000), 'Four times the frames take about four times as long, not sixteen.');
    }

    public function testACueSheetWithTimesThatNoRecordingReaches(): void
    {
        $sheet = "FILE \"book.mp3\" MP3\nTRACK 01 AUDIO\nINDEX 01 00:00:00\nTRACK 02 AUDIO\nINDEX 01 153722867280913:00:00\nTRACK 03 AUDIO\nINDEX 01 99999999999999999999999:00:00\n";

        self::assertSame([0.0], array_column(CueSheet::chapters($sheet, INF), 'startSeconds'));
    }

    public function testACueSheetWithTooManyTracks(): void
    {
        $sheet = str_repeat("TRACK 01 AUDIO\nINDEX 01 00:00:00\n", 100_000);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        CueSheet::chapters($sheet, INF);

        self::assertLessThan(16 << 20, memory_get_peak_usage() - $before);
    }

    /**
     * @param \Closure(string): ExtractedMetadata $reader
     *
     * @return array{ExtractedMetadata, float} the metadata and the most memory that reading took, in MiB
     */
    private function read(\Closure $reader): array
    {
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $metadata = $reader($this->path);

        return [$metadata, (memory_get_peak_usage() - $before) / (1 << 20)];
    }

    private static function atom(string $type, string $data): string
    {
        return pack('N', strlen($data) + 8) . $type . $data;
    }
}

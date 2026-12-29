<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Tests;

use Baander\MediaMetadata\Tests\Support\SpokenAudioFiles;
use Baander\MediaMetadata\Tests\Support\TimeMarks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What FFprobe makes of the ways in which a spoken recording keeps its chapters and its length. Where it is wrong, the
 * package's own readers have to know better.
 */
final class SpokenAudioFilesTest extends TestCase
{
    private const string FILES = __DIR__ . '/Fixtures/spoken-audio/';

    private string $made;

    protected function setUp(): void
    {
        $this->made = (string) tempnam(sys_get_temp_dir(), 'baander-spoken-audio-');
    }

    protected function tearDown(): void
    {
        unlink($this->made);
    }

    /** @return iterable<string, array{string, float}> */
    public static function filesThatFfprobeReads(): iterable
    {
        yield 'chapters in a track' => ['chapter-track.m4b', 12.0];
        yield 'chapters in a list of the container' => ['chapter-list.m4b', 12.0];
        yield 'chapters in comments that cover two pages' => ['comment-chapters.opus', 12.007];
    }

    #[DataProvider('filesThatFfprobeReads')]
    public function testFfprobeReadsLengthAndChapters(string $file, float $length): void
    {
        $probe = self::probe(self::FILES . $file);

        self::assertEqualsWithDelta($length, $probe['length'], 0.001);
        self::assertChapters(SpokenAudioFiles::CHAPTERS, $probe['chapters']);
    }

    public function testFfprobeKeepsTheOrderInWhichId3ChaptersAreStored(): void
    {
        $probe = self::probe(self::FILES . 'id3-chapters.mp3');

        self::assertEqualsWithDelta(12.0, $probe['length'], 0.001);
        self::assertChapters(array_reverse(SpokenAudioFiles::CHAPTERS), $probe['chapters']);
    }

    public function testFfprobeReadsNoCueSheet(): void
    {
        $probe = self::probe(self::FILES . 'cue-sheet.mp3');

        self::assertEqualsWithDelta(12.0, $probe['length'], 0.001);
        self::assertSame([], $probe['chapters']);
        self::assertSame(3, substr_count((string) file_get_contents(self::FILES . 'cue-sheet.cue'), 'INDEX 01'));
    }

    /** The count in the file has 32 bits; FFprobe takes the lowest eight. */
    public function testFfprobeLosesChaptersOfALongList(): void
    {
        copy(self::FILES . 'chapter-list.m4b', $this->made);
        $chapters = array_map(static fn (int $part): array => ["Part $part", $part / 100, ($part + 1) / 100], range(0, 299));
        SpokenAudioFiles::tagMp4($this->made, '', $chapters);

        self::assertCount(300 % 256, self::probe($this->made)['chapters']);
    }

    /** @return iterable<string, array{int, float}> */
    public static function lengths(): iterable
    {
        yield 'two minutes' => [10, 120.48];
        yield 'an hour' => [300, 3614.4];
    }

    #[DataProvider('lengths')]
    public function testOnlyThePacketsTellTheLengthOfAnMp3WithoutALengthHeader(int $times, float $length): void
    {
        $stream = str_repeat((string) file_get_contents(self::FILES . 'no-length.mp3'), $times);
        file_put_contents($this->made, $stream);

        $probe = self::probe($this->made);

        self::assertEqualsWithDelta($length, SpokenAudioFiles::mp3Length($stream), 0.001);
        self::assertGreaterThan($length * 1.1, $probe['length']);
        self::assertEqualsWithDelta($length, $probe['packets'] * SpokenAudioFiles::MP3_FRAME / SpokenAudioFiles::RATE, 0.001);
    }

    public function testARecordingOfTheTimeMarksTellsItsPlace(): void
    {
        $marks = TimeMarks::source(70, TimeMarks::RATE);
        $recording = (string) shell_exec('ffmpeg -v error -f lavfi -ss 61.3 -t 3 -i ' . escapeshellarg($marks) . ' -f f32le -');

        $silence = str_repeat("\0", 4 * 5000);

        self::assertEqualsWithDelta(61.3, TimeMarks::begin($silence . $recording), 0.03);
        self::assertNull(TimeMarks::begin($silence));
    }

    /** @return array{length: float, packets: int, chapters: list<array{start_time: string, end_time: string, tags: array{title: string}}>} */
    private static function probe(string $path): array
    {
        $output = (string) shell_exec('ffprobe -v error -threads 2 -count_packets -select_streams a:0 -show_chapters -show_entries stream=duration,nb_read_packets -of json ' . escapeshellarg($path));
        $probe = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        return ['length' => (float) $probe['streams'][0]['duration'], 'packets' => (int) $probe['streams'][0]['nb_read_packets'], 'chapters' => $probe['chapters']];
    }

    /**
     * @param list<array{string, float, float}> $expected
     * @param list<array{start_time: string, end_time: string, tags: array{title: string}}> $actual
     */
    private static function assertChapters(array $expected, array $actual): void
    {
        self::assertSame(array_column($expected, 0), array_column(array_column($actual, 'tags'), 'title'));
        foreach ($expected as $index => [, $start, $end]) {
            self::assertEqualsWithDelta($start, (float) $actual[$index]['start_time'], 0.001);
            self::assertEqualsWithDelta($end, (float) $actual[$index]['end_time'], 0.01);
        }
    }
}

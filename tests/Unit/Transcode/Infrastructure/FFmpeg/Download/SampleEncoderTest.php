<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\SampleEncoder;
use App\Transcode\Infrastructure\FFmpeg\Download\SourceVideoIndex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SampleEncoderTest extends TestCase
{
    /** @return iterable<string, array{int, int}> a title's length in seconds and the samples it takes */
    public static function lengths(): iterable
    {
        yield 'a 22-minute episode' => [22 * 60, 6];
        yield 'a 2-hour film' => [120 * 60, 10];
        yield 'a 4-hour cut' => [240 * 60, 12];
    }

    #[DataProvider('lengths')]
    public function testATitleTakesOneSamplePerTwelveMinutesBetweenSixAndTwelve(int $seconds, int $count): void
    {
        $samples = SampleEncoder::samples(self::index($seconds), 'sha256:title');

        self::assertCount($count, $samples);
        foreach ($samples as $position => ['chunk' => $chunk, 'sourceBytes' => $bytes]) {
            self::assertSame($position, $chunk->index);
            self::assertSame(0, $chunk->start % 2_000_000, 'A sample starts at a keyframe.');
            self::assertSame(480, $chunk->frames, 'A sample holds 20 s of whole groups of pictures.');
            self::assertSame(10 * 48_000, $bytes, 'A sample counts the source bytes of its groups.');
        }
    }

    public function testTheSamplesSpreadAcrossTheTitleWithoutOverlapAndRepeatForTheSameSource(): void
    {
        $index = self::index(120 * 60);
        $samples = SampleEncoder::samples($index, 'sha256:title');
        $spacing = 120 * 60 * 1_000_000 / 10;

        foreach ($samples as $position => ['chunk' => $chunk]) {
            self::assertGreaterThanOrEqual($position * $spacing - 2_000_000, $chunk->start);
            self::assertLessThan(($position + 1) * $spacing, $chunk->start + 20_000_000);
        }
        self::assertEquals($samples, SampleEncoder::samples($index, 'sha256:title'), 'A repeat lands on the same samples.');
        self::assertNotEquals(self::starts($samples), self::starts(SampleEncoder::samples($index, 'sha256:another')), 'The content hash moves the samples.');
    }

    public function testATitleShorterThanItsSamplesIsSampledWhole(): void
    {
        $samples = SampleEncoder::samples(self::index(60), 'sha256:short');

        self::assertCount(6, $samples);
        $frames = array_map(static fn (array $sample): int => $sample['chunk']->frames, $samples) |> array_sum(...);
        self::assertSame(60 * 24, $frames);
    }

    public function testADvdTitlesSamplesStartAtItsChapterAndEntryStarts(): void
    {
        $entries = [0, 300_100_000, 900_000_000, 1_500_400_000];
        $samples = SampleEncoder::samples(self::index(30 * 60), 'sha256:disc', $entries);

        self::assertNotSame([], $samples);
        foreach ($samples as ['chunk' => $chunk]) {
            self::assertContains($chunk->start, $entries);
        }
        self::assertCount(count(array_unique(self::starts($samples))), $samples);
    }

    /**
     * A 24 fps title with a keyframe every 2 s and 48,000 bytes in each group of pictures.
     */
    private static function index(int $seconds): SourceVideoIndex
    {
        $groups = [];
        for ($start = 0; $start < $seconds * 1_000_000; $start += 2_000_000) {
            $groups[] = ['start' => $start, 'frames' => 48, 'bytes' => 48_000];
        }

        return new SourceVideoIndex($groups, count($groups) * 48_000 + 5_000, $seconds * 1_000_000 - 41_667);
    }

    /**
     * @param list<array{chunk: Chunk, sourceBytes: int}> $samples
     * @return list<int>
     */
    private static function starts(array $samples): array
    {
        return array_map(static fn (array $sample): int => $sample['chunk']->start, $samples);
    }
}

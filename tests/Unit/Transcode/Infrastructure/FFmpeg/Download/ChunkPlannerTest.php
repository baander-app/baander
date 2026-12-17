<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlan;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
use PHPUnit\Framework\TestCase;

final class ChunkPlannerTest extends TestCase
{
    public function testChunksRunTheChunkLengthAndShortenInTheTitlesLastTenth(): void
    {
        // Thirty minutes at 24 fps with a keyframe every second.
        [$times, $keyframes] = self::frames(1800 * 24, 24, 1_000_000 / 24);

        $plan = new ChunkPlanner()->fromTimes($times, $keyframes);

        self::assertSame([...range(0, 1680, 120), 1710, 1740, 1770], self::startSeconds($plan));
        self::assertSame([...array_fill(0, 14, 2880), 720, 720, 720, 720], self::frameCounts($plan));
    }

    public function testABoundaryLeavesHalfATailChunkAfterIt(): void
    {
        // 130 seconds: a boundary at 120 s would leave ten seconds, less than half a tail chunk.
        [$times, $keyframes] = self::frames(130 * 24, 24, 1_000_000 / 24);

        $plan = new ChunkPlanner()->fromTimes($times, $keyframes);

        self::assertSame([0], self::startSeconds($plan));
        self::assertSame([130 * 24], self::frameCounts($plan));
    }

    public function testFramesAreCountedByPresentationTimeAgainstTheNextChunksKeyframe(): void
    {
        // Decode order with B-frames: the frames before each keyframe in presentation order arrive after it.
        $times = [0, 3, 1, 2, 4, 7, 5, 6, 8, 9];
        $plan = new ChunkPlanner(chunkSeconds: 0.000_004, tailChunkSeconds: 0.000_002)->fromTimes($times, [0, 4, 8]);

        self::assertSame([[0, 0, 4], [1, 4, 4], [2, 8, 2]], array_map(
            static fn (Chunk $chunk): array => [$chunk->index, $chunk->start, $chunk->frames],
            $plan->chunks,
        ));
    }

    public function testThePacketIndexIsReadOnTheOriginsClockWithoutDiscardedOrEarlierPackets(): void
    {
        $index = <<<'INDEX'
            packet|pts=900000|dts=896246|flags=K__
            packet|pts=896246|dts=896246|flags=__D
            packet|pts=907507|dts=900000|flags=___|side_datum/side_data_type=New extradata
            packet|pts=903753|dts=903753|flags=___
            packet|pts=N/A|dts=907507|flags=___
            packet|pts=911261|dts=911261|flags=K__
            packet|pts=914264|dts=914264|flags=___
            stream|time_base=1/90000|
            format|start_time=9.958289
            INDEX;

        $plan = new ChunkPlanner(chunkSeconds: 0.08, tailChunkSeconds: 0.04)->fromPacketIndex(explode("\n", $index), 10.0);

        self::assertSame([[0, 0, 4], [1, 125_122, 2]], array_map(
            static fn (Chunk $chunk): array => [$chunk->index, $chunk->start, $chunk->frames],
            $plan->chunks,
        ));
        self::assertSame(6, new ChunkPlanner()->fromPacketIndex(explode("\n", $index))->frames(), 'Without an origin, times count from the container start.');
    }

    public function testADvdTitlesChunksStartAtItsEntriesNearAKeyframe(): void
    {
        // Ten minutes at 25 fps with a keyframe every second; each entry lies within half a second of one.
        [$times, $keyframes] = self::frames(600 * 25, 25, 40_000);

        $plan = new ChunkPlanner()->fromTimes($times, $keyframes, [0, 150_040_000, 299_480_000, 455_123_000]);

        self::assertSame([0, 150_040_000, 299_480_000, 455_123_000], array_map(static fn (Chunk $chunk): int => $chunk->start, $plan->chunks));
        self::assertSame([150 * 25, 149 * 25, 156 * 25, 145 * 25], self::frameCounts($plan), 'Frames are counted to the keyframe each entry is entered at.');
    }

    public function testADvdEntryFarFromEveryKeyframeIsNoChunkStart(): void
    {
        [$times] = self::frames(600 * 25, 25, 40_000);

        $plan = new ChunkPlanner()->fromTimes($times, [0, 200_000_000, 400_000_000], [130_000_000, 200_300_000, 401_000_000]);

        self::assertSame([0, 200_300_000], array_map(static fn (Chunk $chunk): int => $chunk->start, $plan->chunks));
    }

    /**
     * @return array{list<int>, list<int>} the frames' presentation times and the keyframes', in microseconds
     */
    private static function frames(int $count, int $keyframeInterval, float $frameDuration): array
    {
        $times = array_map(static fn (int $frame): int => (int) floor($frame * $frameDuration), range(0, $count - 1));

        return [$times, array_values(array_filter($times, static fn (int $frame): bool => $frame % $keyframeInterval === 0, ARRAY_FILTER_USE_KEY))];
    }

    /** @return list<int> each chunk's start, in whole seconds */
    private static function startSeconds(ChunkPlan $plan): array
    {
        return array_map(static fn (Chunk $chunk): int => (int) round($chunk->startSeconds()), $plan->chunks);
    }

    /** @return list<int> */
    private static function frameCounts(ChunkPlan $plan): array
    {
        return array_map(static fn (Chunk $chunk): int => $chunk->frames, $plan->chunks);
    }
}

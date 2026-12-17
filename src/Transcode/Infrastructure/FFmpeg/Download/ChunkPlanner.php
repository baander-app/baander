<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use InvalidArgumentException;
use RuntimeException;
use SplFileObject;

/**
 * Plans a download's chunks from the source's packet index, read by demuxing alone.
 *
 * Chunks run about the chunk length of source and start at keyframes; once a chunk would start in
 * the last TAIL_SHARE of the title they run about the tail chunk length, so the rate control corrects
 * in finer steps near the end. A boundary leaves at least half a tail chunk after it. A DVD title's
 * chunks start only at its chapter starts and the starts of its entry points, where the title is
 * entered exactly. A chunk holds the frames whose presentation time lies before the next chunk's
 * start, counted from the packets, so a chunk encode bounded to that many frames ends there.
 */
final readonly class ChunkPlanner
{
    public const float TAIL_SHARE = 0.1;

    /** How far a DVD entry may lie from the keyframe it is entered at, in microseconds. */
    private const int ENTRY_TOLERANCE = 500_000;

    private const int TIMEOUT_SECONDS = 3600;

    /**
     * @param float $chunkSeconds how much source a chunk holds, about
     * @param float $tailChunkSeconds how much source a chunk in the title's tail holds, about
     */
    public function __construct(
        private string $ffprobePath = '/usr/bin/ffprobe',
        private float $chunkSeconds = 120.0,
        private float $tailChunkSeconds = 30.0,
    ) {
        if ($chunkSeconds <= 0.0 || $tailChunkSeconds <= 0.0 || $tailChunkSeconds > $chunkSeconds) {
            throw new InvalidArgumentException('Chunks need a length, and tail chunks are no longer than the others.');
        }
    }

    /**
     * @param ?float $sourceTimestampOrigin the verified start of the source's video timestamps; without it,
     *                                      times count from the container's start, as FFmpeg's seek does
     * @param string $workDirectory where the packet index is written; ffprobe's standard output is bounded
     * @param null|callable(): bool $continue asked while ffprobe runs; false stops it, and the plan fails
     */
    public function plan(VideoSourceInput $source, ?float $sourceTimestampOrigin, string $workDirectory, ?callable $continue = null): ChunkPlan
    {
        $index = $workDirectory . '/packets.txt';
        $command = [
            $this->ffprobePath, '-v', 'error', '-select_streams', 'V:0',
            '-show_entries', 'stream=time_base:format=start_time:packet=pts,dts,flags',
            '-of', 'compact', '-o', $index,
            ...FFmpegArguments::videoSourceClause($source),
        ];
        $result = ProcessExecutor::exec(DiscInputConfinement::command($command, $source, [$workDirectory]), self::TIMEOUT_SECONDS, $continue);
        if ($result['code'] !== 0) {
            throw new RuntimeException('The source\'s packets could not be read: ' . trim($result['error']));
        }
        try {
            $entries = self::entries($source);

            return $this->fromPacketIndex(new SplFileObject($index), $sourceTimestampOrigin, $entries);
        } finally {
            @unlink($index);
        }
    }

    /**
     * @param iterable<string> $index the lines of ffprobe's compact listing of the stream's time base, the
     *                                container's start time and each packet's pts, dts and flags; a packet
     *                                without a pts is placed at its dts
     * @param ?list<int> $entries the positions a chunk may start at, in microseconds, or null for any keyframe
     */
    public function fromPacketIndex(iterable $index, ?float $sourceTimestampOrigin = null, ?array $entries = null): ChunkPlan
    {
        $timeBase = null;
        $startTime = 0.0;
        $timestamps = [];
        $keyframeTimestamps = [];
        // Read line by line into integer lists: a feature's index holds hundreds of thousands of packets.
        // A section may end in a separator or list side data after the requested fields.
        foreach ($index as $line) {
            if (preg_match('/^packet\|pts=(-?\d+|N\/A)\|dts=(-?\d+|N\/A)\|flags=([A-Z_]+)(?:\||$)/', $line, $packet) === 1) {
                $timestamp = $packet[1] === 'N/A' ? $packet[2] : $packet[1];
                if ($timestamp === 'N/A' || str_contains($packet[3], 'D')) {
                    continue;
                }
                $timestamps[] = (int) $timestamp;
                if (str_contains($packet[3], 'K')) {
                    $keyframeTimestamps[] = (int) $timestamp;
                }
            } elseif (preg_match('/^stream\|time_base=(\d+)\/(\d+)(?:\||$)/', $line, $match) === 1) {
                $timeBase = [(int) $match[1], (int) $match[2]];
            } elseif (preg_match('/^format\|start_time=(-?\d+(?:\.\d+)?)(?:\||$)/', $line, $match) === 1) {
                $startTime = (float) $match[1];
            }
        }
        if ($timeBase === null || $timeBase[0] < 1 || $timeBase[1] < 1) {
            throw new InvalidArgumentException('The packet index names no time base.');
        }
        $origin = (int) round(($sourceTimestampOrigin ?? $startTime) * 1_000_000);

        return $this->fromTimes(
            self::microseconds($timestamps, $timeBase, $origin),
            self::microseconds($keyframeTimestamps, $timeBase, $origin),
            $entries,
        );
    }

    /**
     * @param list<int> $times every frame's presentation time in microseconds
     * @param list<int> $keyframes the keyframes' presentation times
     * @param ?list<int> $entries the positions a chunk may start at, or null for any keyframe
     */
    public function fromTimes(array $times, array $keyframes, ?array $entries = null): ChunkPlan
    {
        sort($times);
        sort($keyframes);
        if ($keyframes === []) {
            throw new InvalidArgumentException('The source has no keyframe to start a chunk at.');
        }
        $starts = self::starts($keyframes, $entries);
        $first = $starts[0][1];
        $end = end($times);
        $tail = (1 - self::TAIL_SHARE) * ($end - $first);
        $chunkLength = $this->chunkSeconds * 1_000_000;
        $tailLength = $this->tailChunkSeconds * 1_000_000;
        $leastRemainder = $this->tailChunkSeconds * 500_000;
        $boundaries = [$starts[0]];
        $previous = $first;
        foreach ($starts as $start) {
            $length = $previous - $first >= $tail ? $tailLength : $chunkLength;
            if ($start[1] - $previous >= $length && $end - $start[1] >= $leastRemainder) {
                $boundaries[] = $start;
                $previous = $start[1];
            }
        }
        $frames = array_fill(0, count($boundaries), 0);
        $chunk = 0;
        foreach ($times as $time) {
            if ($time < $first) {
                continue;
            }
            while (isset($boundaries[$chunk + 1]) && $time >= $boundaries[$chunk + 1][1]) {
                $chunk++;
            }
            $frames[$chunk]++;
        }

        return new ChunkPlan(array_map(
            static fn (int $index, array $start): Chunk => new Chunk($index, $start[0], $frames[$index]),
            array_keys($boundaries),
            $boundaries,
        ));
    }

    /**
     * The positions chunks may start at, each with the keyframe a chunk that starts there opens
     * with: every keyframe at its own time, or each entry within ENTRY_TOLERANCE of a keyframe, the
     * title's start among them.
     *
     * @param non-empty-list<int> $keyframes
     * @param ?list<int> $entries
     * @return non-empty-list<array{int, int}>
     */
    public static function starts(array $keyframes, ?array $entries): array
    {
        if ($entries === null) {
            return array_map(static fn (int $keyframe): array => [$keyframe, $keyframe], $keyframes);
        }
        $starts = [[0, $keyframes[0]]];
        foreach (array_unique($entries) as $entry) {
            $nearest = array_reduce($keyframes, static fn (?int $best, int $keyframe): int => $best === null || abs($keyframe - $entry) < abs($best - $entry) ? $keyframe : $best);
            if ($entry > 0 && $nearest > $keyframes[0] && abs($nearest - $entry) <= self::ENTRY_TOLERANCE) {
                $starts[] = [$entry, $nearest];
            }
        }
        usort($starts, static fn (array $left, array $right): int => $left[0] <=> $right[0]);

        return $starts;
    }

    /**
     * A timestamp in a time base as microseconds from an origin. Floored to the microsecond, a
     * keyframe's time never passes its frame, which a seek to it keeps.
     *
     * @param array{int, int} $timeBase
     */
    public static function microsecond(int $timestamp, array $timeBase, int $origin): int
    {
        return intdiv($timestamp * $timeBase[0] * 1_000_000, $timeBase[1]) - $origin;
    }

    /**
     * Timestamps in a time base as microseconds from an origin, those before it left out.
     *
     * @param list<int> $timestamps
     * @param array{int, int} $timeBase
     * @return list<int>
     */
    private static function microseconds(array $timestamps, array $timeBase, int $origin): array
    {
        $times = [];
        foreach ($timestamps as $timestamp) {
            $time = self::microsecond($timestamp, $timeBase, $origin);
            if ($time >= 0) {
                $times[] = $time;
            }
        }

        return $times;
    }

    /**
     * The positions a chunk of the source may start at besides its keyframes: a DVD title's chapter
     * starts and entry point starts, in microseconds; null for any other source, which starts at any
     * keyframe.
     *
     * @return ?list<int>
     */
    public static function entries(VideoSourceInput $source): ?array
    {
        if (!$source->isDvdTitle()) {
            return null;
        }
        $entries = [
            ...$source->chapterStarts,
            ...array_column($source->entryPoints, 'start'),
        ];

        return array_map(static fn (float $start): int => (int) round($start * 1_000_000), $entries);
    }
}

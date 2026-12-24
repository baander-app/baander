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
 * start, counted from the packets, and lasts until that start.
 *
 * H.264 coded in fields takes a packet for each of a frame's two fields where the transport stream
 * was read or its packets were copied from one. FFmpeg gives such a packet half a frame's duration,
 * so the second of two in a row belongs to the frame of the first. In a variable-rate source two
 * short frames look the same, and the plan keeps the second fields' count so that no frame is cut.
 */
final readonly class ChunkPlanner
{
    public const float TAIL_SHARE = 0.1;

    /** How far a DVD entry may lie from the keyframe it is entered at, in microseconds. */
    private const int ENTRY_TOLERANCE = 500_000;

    /** How far, in frames, a frame may present from the beat of a constant frame rate; Matroska rounds times to the millisecond. */
    private const float BEAT_TOLERANCE = 0.25;

    /** The longest a packet that holds one field lasts, in frames. */
    private const float LONGEST_FIELD = 0.6;

    /** How far two times rounded to Matroska's millisecond can lie from their distance, in microseconds. */
    private const int ROUNDING = 1_000;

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
     * @param float $frameRate the frame rate the source states, zero when unknown
     */
    public function plan(VideoSourceInput $source, ?float $sourceTimestampOrigin, string $workDirectory, ?callable $continue = null, float $frameRate = 0.0): ChunkPlan
    {
        $index = $workDirectory . '/packets.txt';
        $command = [
            $this->ffprobePath, '-v', 'error', '-select_streams', 'V:0',
            '-show_entries', 'stream=time_base:format=start_time:packet=pts,dts,duration_time,size,flags',
            '-of', 'compact', '-o', $index,
            ...FFmpegArguments::videoSourceClause($source),
        ];
        $result = ProcessExecutor::exec(DiscInputConfinement::command($command, $source, [$workDirectory]), self::TIMEOUT_SECONDS, $continue);
        if (!self::listed($result)) {
            throw new RuntimeException('The source\'s packets could not be read: ' . trim($result['error']));
        }
        try {
            $entries = self::entries($source);

            return $this->fromPacketIndex(new SplFileObject($index), $sourceTimestampOrigin, $entries, $frameRate);
        } finally {
            @unlink($index);
        }
    }

    /**
     * Whether ffprobe wrote its whole listing: on a full disk it reports a cut one only as an error.
     *
     * @param array{code: int, output: string, error: string} $result
     */
    public static function listed(array $result): bool
    {
        return $result['code'] === 0 && !str_contains($result['error'], 'Writing output failed');
    }

    /**
     * @param iterable<string> $index the lines of ffprobe's compact listing of the stream's time base, the
     *                                container's start time and each packet's pts, dts, duration, size and
     *                                flags; a packet without a pts is placed at its dts. It can be iterated again.
     * @param ?list<int> $entries the positions a chunk may start at, in microseconds, or null for any keyframe
     * @param float $frameRate the frame rate the source states, zero when unknown
     */
    public function fromPacketIndex(iterable $index, ?float $sourceTimestampOrigin = null, ?array $entries = null, float $frameRate = 0.0): ChunkPlan
    {
        $timeBase = null;
        $startTime = 0.0;
        $timestamps = [];
        $keyframeTimestamps = [];
        $secondFieldTimestamps = [];
        $firstField = false;
        // Read line by line into integer lists: a feature's index holds hundreds of thousands of packets.
        // A section may end in a separator or list side data after the requested fields.
        foreach ($index as $line) {
            if (preg_match('/^packet\|pts=(-?\d+|N\/A)\|dts=(-?\d+|N\/A)(?:\|duration_time=([\d.]+|N\/A))?(?:\|size=\d+)?\|flags=([A-Z_]+)(?:\||$)/', $line, $packet) === 1) {
                $timestamp = $packet[1] === 'N/A' ? $packet[2] : $packet[1];
                $field = $frameRate > 0.0 && (float) $packet[3] > 0.0 && (float) $packet[3] * $frameRate <= self::LONGEST_FIELD;
                $secondField = $field && $firstField;
                $firstField = $field && !$firstField;
                if ($timestamp === 'N/A' || str_contains($packet[4], 'D')) {
                    continue;
                }
                if ($secondField) {
                    $secondFieldTimestamps[] = (int) $timestamp;
                    continue;
                }
                $timestamps[] = (int) $timestamp;
                if (str_contains($packet[4], 'K')) {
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

        $plan = $this->fromTimes(
            self::microseconds($timestamps, $timeBase, $origin),
            self::microseconds($keyframeTimestamps, $timeBase, $origin),
            $entries,
            $frameRate,
            self::microseconds($secondFieldTimestamps, $timeBase, $origin),
        );

        return self::withSourceBytes($plan, $index, $timeBase, $origin);
    }

    /**
     * The plan with the bytes its chunks' packets take in the source, from a second pass over the listing.
     *
     * @param iterable<string> $index
     * @param array{int, int} $timeBase
     */
    private static function withSourceBytes(ChunkPlan $plan, iterable $index, array $timeBase, int $origin): ChunkPlan
    {
        $starts = array_map(static fn (Chunk $chunk): int => $chunk->start, $plan->chunks);
        $bytes = array_fill(0, count($starts), 0);
        $chunk = 0;
        foreach ($index as $line) {
            if (preg_match('/^packet\|pts=(-?\d+|N\/A)\|dts=(-?\d+|N\/A)\|.*?size=(\d+)\|/', $line, $packet) !== 1) {
                continue;
            }
            $timestamp = $packet[1] === 'N/A' ? $packet[2] : $packet[1];
            if ($timestamp !== 'N/A') {
                $time = self::microsecond((int) $timestamp, $timeBase, $origin);
                // Packets come in decode order, so a time lies in the last packet's chunk or beside it.
                while (isset($starts[$chunk + 1]) && $time >= $starts[$chunk + 1]) {
                    $chunk++;
                }
                while ($chunk > 0 && $time < $starts[$chunk]) {
                    $chunk--;
                }
            }
            $bytes[$chunk] += (int) $packet[3];
        }

        return new ChunkPlan(array_map(static fn (Chunk $planned): Chunk => $planned->withSourceBytes($bytes[$planned->index]), $plan->chunks), $plan->constantRate);
    }

    /**
     * @param list<int> $times every frame's presentation time in microseconds
     * @param list<int> $keyframes the keyframes' presentation times
     * @param ?list<int> $entries the positions a chunk may start at, or null for any keyframe
     * @param float $frameRate the frame rate the source states, zero when unknown
     * @param list<int> $secondFields the presentation times of the packets that hold a frame's second field
     */
    public function fromTimes(array $times, array $keyframes, ?array $entries = null, float $frameRate = 0.0, array $secondFields = []): ChunkPlan
    {
        sort($times);
        sort($keyframes);
        sort($secondFields);
        if ($keyframes === []) {
            throw new InvalidArgumentException('The source has no keyframe to start a chunk at.');
        }
        $first = $keyframes[0];
        $end = end($times);
        $tail = (1 - self::TAIL_SHARE) * ($end - $first);
        $chunkLength = $this->chunkSeconds * 1_000_000;
        $tailLength = $this->tailChunkSeconds * 1_000_000;
        $leastRemainder = $this->tailChunkSeconds * 500_000;
        $boundaries = [[$entries === null ? $first : 0, $first]];
        $previous = $first;
        // A source without predicted frames has a keyframe for every frame, so each start is made as it is judged.
        foreach ($entries === null ? $keyframes : self::starts($keyframes, $entries) as $start) {
            $start = is_int($start) ? [$start, $start] : $start;
            $length = $previous - $first >= $tail ? $tailLength : $chunkLength;
            if ($start[1] - $previous >= $length && $end - $start[1] >= $leastRemainder) {
                $boundaries[] = $start;
                $previous = $start[1];
            }
        }
        $starts = array_column($boundaries, 1);
        $frames = self::countBetween($times, $starts);
        $fields = self::countBetween($secondFields, $starts);
        $constantRate = $secondFields === [] && self::keepsBeat($times, $starts, $frameRate);
        $frameLength = $frameRate > 0.0 ? 1_000_000 / $frameRate : max(1.0, ($end - $first) / count($times));
        // A constant rate's times go back on its beat, so that their rounding leaves no uneven step where two chunks join.
        $onBeat = static function (float $time) use ($constantRate, $frameLength): int {
            $beat = round($time / $frameLength) * $frameLength;

            return (int) round($constantRate && abs($time - $beat) <= self::ROUNDING ? $beat : $time);
        };
        $positions = array_map(static fn (int|float $start): int => $onBeat($start - $first), [...$starts, $end + $frameLength]);

        return new ChunkPlan(array_map(static fn (int $index, array $start): Chunk => new Chunk(
            $index,
            $start[0],
            $frames[$index],
            $positions[$index + 1] - $positions[$index],
            $fields[$index],
        ), array_keys($boundaries), $boundaries), $constantRate);
    }

    /**
     * How many of the times lie between each start and the next.
     *
     * @param list<int> $times in ascending order
     * @param non-empty-list<int> $starts in ascending order
     * @return non-empty-list<int>
     */
    private static function countBetween(array $times, array $starts): array
    {
        $counts = array_fill(0, count($starts), 0);
        $chunk = 0;
        foreach ($times as $time) {
            if ($time < $starts[0]) {
                continue;
            }
            while (isset($starts[$chunk + 1]) && $time >= $starts[$chunk + 1]) {
                $chunk++;
            }
            $counts[$chunk]++;
        }

        return $counts;
    }

    /**
     * Whether each frame presents near a beat of its own of the frame rate, counted from the first
     * frame of its chunk, as the chunk's encode counts.
     *
     * @param list<int> $times in ascending order
     * @param non-empty-list<int> $starts in ascending order
     */
    private static function keepsBeat(array $times, array $starts, float $frameRate): bool
    {
        if ($frameRate <= 0.0) {
            return false;
        }
        $chunk = -1;
        $anchor = 0;
        $previous = -1.0;
        foreach ($times as $time) {
            if (isset($starts[$chunk + 1]) && $time >= $starts[$chunk + 1]) {
                $chunk++;
                $anchor = $time;
                $previous = -1.0;
            }
            if ($chunk < 0) {
                continue;
            }
            $position = ($time - $anchor) * $frameRate / 1_000_000;
            $beat = round($position);
            if ($beat <= $previous || abs($position - $beat) > self::BEAT_TOLERANCE) {
                return false;
            }
            $previous = $beat;
        }

        return true;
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

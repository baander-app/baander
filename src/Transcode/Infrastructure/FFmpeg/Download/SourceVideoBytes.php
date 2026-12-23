<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use SplFileObject;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The bytes of a source's video, whole and per group of pictures, from one demux-only pass over its
 * packets. The index is cached by the source's content hash, so estimates of other selections of
 * the same source read no packet again.
 */
final readonly class SourceVideoBytes
{
    private const int TIMEOUT_SECONDS = 3600;

    /** A three-hour film with a keyframe every quarter of a second has 43,200 groups. */
    private const int MOST_GROUPS = 50_000;

    /** @param ?string $cacheDirectory where indexes are kept by content hash; null keeps none */
    public function __construct(
        private string $ffprobePath = '/usr/bin/ffprobe',
        #[Autowire('%env(CONVERT_STORAGE_PATH)%/downloads/sources')]
        private ?string $cacheDirectory = null,
    ) {
    }

    /**
     * @param ?float $sourceTimestampOrigin the verified start of the source's video timestamps; without it,
     *                                      times count from the container's start, as FFmpeg's seek does
     * @param string $workDirectory where the packet listing is written; ffprobe's standard output is bounded
     * @param null|callable(): bool $continue asked while ffprobe runs; false stops it
     * @return ?SourceVideoIndex null when $continue stopped the pass
     *
     * @throws RuntimeException when the packets cannot be read
     */
    public function index(VideoSourceInput $source, ?float $sourceTimestampOrigin, string $contentHash, string $workDirectory, ?callable $continue = null): ?SourceVideoIndex
    {
        $cached = $this->cached($contentHash);
        if ($cached !== null) {
            return $cached;
        }
        $listing = $workDirectory . '/source-packets.txt';
        $command = [
            $this->ffprobePath, '-v', 'error', '-select_streams', 'V:0',
            '-show_entries', 'stream=time_base:format=start_time:packet=pts,dts,size,flags',
            '-of', 'compact', '-o', $listing,
            ...FFmpegArguments::videoSourceClause($source),
        ];
        try {
            $result = ProcessExecutor::exec(DiscInputConfinement::command($command, $source, [$workDirectory]), self::TIMEOUT_SECONDS, $continue);
            if (!ChunkPlanner::listed($result)) {
                return $continue === null || $continue() ? throw new RuntimeException('The source\'s packets could not be read: ' . trim($result['error'])) : null;
            }
            $index = self::fromListing(new SplFileObject($listing), $sourceTimestampOrigin);
        } finally {
            @unlink($listing);
        }
        $this->cache($contentHash, $index);

        return $index;
    }

    /**
     * Reads the listing twice, first its keyframes and then the packets of their groups, so that its
     * memory grows with the groups and not with the packets.
     *
     * @param iterable<string> $listing the lines of ffprobe's compact listing of the stream's time base, the
     *                                  container's start time and each packet's pts, dts, size and flags; a
     *                                  packet without a pts is placed at its dts. It can be iterated again.
     *
     * @throws InvalidArgumentException when the listing names no time base or no keyframe
     */
    public static function fromListing(iterable $listing, ?float $sourceTimestampOrigin = null): SourceVideoIndex
    {
        $timeBase = null;
        $startTime = 0.0;
        $keyframes = [];
        foreach ($listing as $line) {
            if (str_starts_with($line, 'packet|')) {
                $packet = self::packet($line);
                if ($packet !== null && $packet[2]) {
                    $keyframes[] = $packet[0];
                }
            } elseif (preg_match('/^stream\|time_base=(\d+)\/(\d+)(?:\||$)/', $line, $match) === 1) {
                $timeBase = [(int) $match[1], (int) $match[2]];
            } elseif (preg_match('/^format\|start_time=(-?\d+(?:\.\d+)?)(?:\||$)/', $line, $match) === 1) {
                $startTime = (float) $match[1];
            }
        }
        if ($timeBase === null || $timeBase[0] < 1 || $timeBase[1] < 1) {
            throw new InvalidArgumentException('The packet listing names no time base.');
        }
        $origin = (int) round(($sourceTimestampOrigin ?? $startTime) * 1_000_000);
        $starts = self::starts($keyframes, $timeBase, $origin);
        $frames = $sizes = array_fill(0, count($starts), 0);
        $bytes = $end = 0;
        foreach ($listing as $line) {
            $packet = str_starts_with($line, 'packet|') ? self::packet($line) : null;
            if ($packet === null) {
                continue;
            }
            $bytes += $packet[1];
            $time = ChunkPlanner::microsecond($packet[0], $timeBase, $origin);
            $end = max($end, $time);
            $group = self::groupAt($starts, $time);
            if ($group >= 0) {
                $frames[$group]++;
                $sizes[$group] += $packet[1];
            }
        }

        return new SourceVideoIndex(
            array_map(static fn (int $start, int $count, int $size): array => ['start' => $start, 'frames' => $count, 'bytes' => $size], $starts, $frames, $sizes),
            $bytes,
            $end,
        );
    }

    /**
     * Where the groups start, in microseconds from the origin: at every keyframe, or at every nth one of
     * a source with more than MOST_GROUPS, such as one coded without predicted frames.
     *
     * @param list<int> $keyframes in the time base, in any order
     * @param array{int, int} $timeBase
     * @return non-empty-list<int>
     */
    private static function starts(array $keyframes, array $timeBase, int $origin): array
    {
        sort($keyframes);
        $every = max(1, (int) ceil(count($keyframes) / self::MOST_GROUPS));
        $starts = [];
        $seen = 0;
        foreach ($keyframes as $keyframe) {
            $time = ChunkPlanner::microsecond($keyframe, $timeBase, $origin);
            if ($time >= 0 && $seen++ % $every === 0 && $time !== end($starts)) {
                $starts[] = $time;
            }
        }

        return $starts === [] ? throw new InvalidArgumentException('The source has no keyframe.') : $starts;
    }

    /**
     * The last group that starts at or before a time, or -1.
     *
     * @param non-empty-list<int> $starts
     */
    private static function groupAt(array $starts, int $time): int
    {
        [$low, $high] = [0, count($starts)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            [$low, $high] = $starts[$middle] <= $time ? [$middle + 1, $high] : [$low, $middle];
        }

        return $low - 1;
    }

    /** @return ?array{int, int, bool} a packet's timestamp, bytes and whether it is a keyframe; null for a discarded one or one without a timestamp */
    private static function packet(string $line): ?array
    {
        $fields = self::fields($line);
        $timestamp = ($fields['pts'] ?? 'N/A') === 'N/A' ? ($fields['dts'] ?? 'N/A') : $fields['pts'];
        $flags = $fields['flags'] ?? '';

        return $timestamp === 'N/A' || str_contains($flags, 'D') ? null : [(int) $timestamp, (int) ($fields['size'] ?? 0), str_contains($flags, 'K')];
    }

    /** @return array<string, string> */
    private static function fields(string $line): array
    {
        $fields = [];
        $parts = explode('|', rtrim($line, "\r\n|"));
        foreach (array_slice($parts, 1) as $field) {
            [$name, $value] = array_pad(explode('=', $field, 2), 2, '');
            $fields[$name] = $value;
        }

        return $fields;
    }

    private function cached(string $contentHash): ?SourceVideoIndex
    {
        $json = $this->cacheDirectory === null ? false : @file_get_contents($this->cachePath($contentHash));
        if ($json === false) {
            return null;
        }
        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

            return is_array($data) ? SourceVideoIndex::fromArray($data) : null;
        } catch (JsonException|InvalidArgumentException) {
            return null;
        }
    }

    private function cache(string $contentHash, SourceVideoIndex $index): void
    {
        if ($this->cacheDirectory === null || (!is_dir($this->cacheDirectory) && !@mkdir($this->cacheDirectory, 0750, true) && !is_dir($this->cacheDirectory))) {
            return;
        }
        $path = $this->cachePath($contentHash);
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($temporary, json_encode($index->jsonSerialize(), JSON_THROW_ON_ERROR)) === false || !@rename($temporary, $path)) {
            @unlink($temporary);
        }
    }

    private function cachePath(string $contentHash): string
    {
        return sprintf('%s/%s.json', $this->cacheDirectory, hash('xxh128', $contentHash));
    }
}

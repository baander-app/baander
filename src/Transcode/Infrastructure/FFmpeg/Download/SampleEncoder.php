<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\OfflineEncodeStage;
use App\Transcode\Application\DTO\VmafModel;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use JsonException;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Measures a download's size and picture quality from sample encodes spread across the title.
 *
 * The title takes one sample per SECONDS_PER_SAMPLE of video, between FEWEST_SAMPLES and
 * MOST_SAMPLES but no more than fit into it, each about SAMPLE_SECONDS long and none overlapping:
 * evenly spaced, offset within their spacing by the source's content hash, so a repeat measures the
 * same frames. A title's bitrate changes with its scenes, so many short samples miss its size by
 * less than a few long ones of the same total length. A sample starts at a keyframe, or at a DVD
 * title's chapter or entry point start, and holds whole groups of pictures. Each sample is encoded
 * as a chunk of the download with its settings and scored with VMAF against its source frames. The
 * video's size is a ratio estimate: the source's video bytes times the encoded samples' bytes over
 * the source samples' bytes.
 *
 * Each finished sample's bytes and scores are recorded in the samples' directory, so a stopped
 * measurement resumes from them; a record made under other encode settings or another model is
 * measured again.
 */
final readonly class SampleEncoder
{
    public const int SAMPLE_SECONDS = 4;

    public const int SECONDS_PER_SAMPLE = 150;

    public const int FEWEST_SAMPLES = 32;

    public const int MOST_SAMPLES = 48;

    private const int COMMAND_TIMEOUT_SECONDS = 3600;

    private const string RECORDS = 'samples.json';

    public function __construct(
        private SourceVideoBytes $sourceBytes,
        private DownloadCommandBuilder $commands,
        private OfflineMuxer $muxer,
        private VmafScorer $scorer,
    ) {
    }

    /**
     * The samples of a source, each a chunk of its frames with the bytes those frames take in the source.
     *
     * @param ?list<int> $entries the positions a sample may start at, in microseconds, or null for any keyframe
     * @return list<array{chunk: Chunk, sourceBytes: int}>
     */
    public static function samples(SourceVideoIndex $index, string $contentHash, ?array $entries = null): array
    {
        $groups = $index->groups;
        $first = $groups[0]['start'];
        $wanted = max(self::FEWEST_SAMPLES, min(self::MOST_SAMPLES, (int) ceil($index->length() / (self::SECONDS_PER_SAMPLE * 1_000_000))));
        $fitting = max(1, (int) round($index->length() / (self::SAMPLE_SECONDS * 1_000_000)));
        $count = min($wanted, $fitting);
        $spacing = $index->length() / $count;
        $length = min(self::SAMPLE_SECONDS * 1_000_000, $spacing);
        $offset = (substr(hash('sha256', $contentHash), 0, 8) |> hexdec(...)) / 0x1_0000_0000 * ($spacing - $length);
        $groupAt = array_flip($index->keyframes());
        $starts = ChunkPlanner::starts($index->keyframes(), $entries);
        $samples = [];
        $free = $first;
        for ($position = 0; $position < $count; $position++) {
            $target = $first + $position * $spacing + $offset;
            $open = array_values(array_filter($starts, static fn (array $start): bool => $start[1] >= $free));
            $start = array_find(array_reverse($open), static fn (array $candidate): bool => $candidate[1] <= $target) ?? $open[0] ?? null;
            if ($start === null) {
                break;
            }
            $group = $groupAt[$start[1]];
            $frames = 0;
            $bytes = 0;
            do {
                $frames += $groups[$group]['frames'];
                $bytes += $groups[$group]['bytes'];
                $group++;
            } while (isset($groups[$group]) && $groups[$group]['start'] - $start[1] < $length);
            // Past the last frame, a sample needs no end.
            $end = $groups[$group]['start'] ?? $index->end + 1_000_000;
            $samples[] = ['chunk' => new Chunk(count($samples), $start[0], $frames, $end - $start[1]), 'sourceBytes' => $bytes];
            $free = $groups[$group]['start'] ?? PHP_INT_MAX;
        }

        return $samples;
    }

    /**
     * @param string $directory the samples' directory, which keeps their records between runs
     * @param int $threads the threads each sample's encode takes
     * @param ?LibplaceboDevice $scoring the device libplacebo tone-maps the scoring copies of a sample that keeps HDR on
     * @return ?SampleMeasurement null when the monitor stopped the measurement
     *
     * @throws RuntimeException when the source cannot be read, or a sample cannot be encoded or scored
     */
    public function measure(DownloadVideo $video, string $contentHash, ChunkRate $rate, VmafModel $model, string $directory, OfflineEncodeMonitorInterface $monitor, int $threads, ?LibplaceboDevice $scoring = null): ?SampleMeasurement
    {
        new Filesystem()->mkdir($directory, 0750);
        $index = $this->sourceBytes->index($video->source, $video->probe->sourceTimestampOrigin, $contentHash, $directory, $monitor->proceed(...));
        if ($index === null) {
            return null;
        }
        $video->assertReadWhole($index->length() / 1_000_000);
        $samples = self::samples($index, $contentHash, ChunkPlanner::entries($video->source));
        // The index does not tell whether the frames keep to the stated rate. Timed for a variable one, a sample loses none.
        $video = $video->withVariableRate();
        $scoring = $video->hdr ? $scoring : null;
        $settings = hash('xxh128', json_encode([
            $this->commands->parameterHash($video), $rate->quality, $rate->bitrate, $model->value, VmafScorer::frame($video, $model),
            ...($scoring === null ? [] : [$scoring->path()]),
        ], JSON_THROW_ON_ERROR));
        $records = self::records($directory, $settings);
        $count = count($samples);
        foreach ($samples as $sample) {
            $chunk = $sample['chunk'];
            $recorded = $chunk->jsonSerialize();
            if (($records[$chunk->index]['chunk'] ?? null) !== $recorded) {
                $measured = $this->sample($video, $chunk, $rate, $model, $scoring, $directory, $monitor, $threads);
                if ($measured === null) {
                    return null;
                }
                $records[$chunk->index] = ['chunk' => $recorded, 'sourceBytes' => $sample['sourceBytes'], ...$measured];
                self::save($directory, $settings, $records);
            }
            $monitor->progress(OfflineEncodeStage::Sampling, intdiv(100 * ($chunk->index + 1), $count));
        }
        $records = array_intersect_key($records, $samples);
        $encoded = array_sum(array_column($records, 'bytes'));
        $source = array_sum(array_column($records, 'sourceBytes'));

        return new SampleMeasurement(
            max(1, (int) round($index->bytes * $encoded / max(1, $source))),
            count($records),
            array_sum(array_column($index->groups, 'frames')),
            $index->length() / 1_000_000 + 1 / $video->probe->framerate,
            array_merge(...array_column($records, 'scores')),
        );
    }

    /**
     * Encodes one sample beside its records and scores it; the encoded file goes once it is scored.
     *
     * @return ?array{bytes: int, scores: list<float>} null when the monitor stopped it
     */
    private function sample(DownloadVideo $video, Chunk $chunk, ChunkRate $rate, VmafModel $model, ?LibplaceboDevice $scoring, string $directory, OfflineEncodeMonitorInterface $monitor, int $threads): ?array
    {
        if (!$monitor->proceed()) {
            return null;
        }
        if (!DolbyVisionMetadataCheck::run($this->commands, $video, $chunk, $threads, $monitor->proceed(...))) {
            return null;
        }
        $path = sprintf('%s/sample-%02d.mp4', $directory, $chunk->index);
        try {
            $result = ProcessExecutor::exec($this->commands->chunk($video, $chunk, $rate, $path, $threads), self::COMMAND_TIMEOUT_SECONDS, $monitor->proceed(...));
            if ($result['code'] !== 0) {
                return $monitor->proceed() ? throw new RuntimeException(sprintf('Sample %d failed: %s', $chunk->index, trim($result['error']))) : null;
            }
            $header = $this->muxer->chunkHeader($path, $monitor->proceed(...));
            // The packet index counts both fields of an H.264 frame coded in two packets.
            if (!$chunk->completes(min($chunk->frames, 2 * $header['frames']))) {
                throw DownloadJoinFailure::chunkFrames($chunk, $header['frames']);
            }
            $scores = $this->scorer->score($video, $chunk, $path, $model, $scoring, $monitor->proceed(...));
            clearstatcache(true, $path);

            return $scores === null ? null : ['bytes' => (int) filesize($path), 'scores' => $scores];
        } finally {
            @unlink($path);
        }
    }

    /** @return array<int, array{chunk: array{index: int, start: int, frames: int, length: int, secondFields: int}, sourceBytes: int, bytes: int, scores: list<float>}> */
    private static function records(string $directory, string $settings): array
    {
        $json = @file_get_contents($directory . '/' . self::RECORDS);
        try {
            $data = $json === false ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        /** @var array<int, array{chunk: array{index: int, start: int, frames: int, length: int, secondFields: int}, sourceBytes: int, bytes: int, scores: list<float>}> */
        return is_array($data) && ($data['settings'] ?? null) === $settings && is_array($data['samples'] ?? null) ? $data['samples'] : [];
    }

    /** @param array<int, array{chunk: array{index: int, start: int, frames: int, length: int, secondFields: int}, sourceBytes: int, bytes: int, scores: list<float>}> $records */
    private static function save(string $directory, string $settings, array $records): void
    {
        $json = json_encode(['settings' => $settings, 'samples' => $records], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        new Filesystem()->dumpFile($directory . '/' . self::RECORDS, $json);
    }
}

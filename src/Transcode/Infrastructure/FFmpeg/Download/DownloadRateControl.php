<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadRateMode;
use InvalidArgumentException;

/**
 * The budget loop of a download in the bitrate or the size mode. The bitrate mode's rate holds over
 * the whole file, its size × 8 / its duration; the size mode caps the whole file.
 *
 * The video budget is the target less a margin, the audio files, the other tracks and what the
 * joined file's index adds. Each chunk takes the budget its closed chunks left, in proportion to its
 * weight, so a chunk that overshoots lowers the chunks after it. Every answer follows from the plan,
 * the closed chunks' bytes and the measured non-video bytes alone, so a resumed download recomputes it.
 * A chunk's rate stays between FLOOR and CEILING times an average: the floor keeps a starved chunk
 * encodable, and the ceiling bounds the peak rate the codec level is pinned for.
 *
 * The weights make a chunk's rate follow the square root of its source's rate, about as the size of a
 * constant-quality encode does. Weighed by duration alone, closing credits take a share they cannot
 * spend, and no later chunk is left to spend it.
 *
 * A file in the size mode that ends more than SIZE_TOLERANCE over its target encodes its last chunk
 * again, lower, up to RETRIES times, then fails with `target_exceeded`. A file in the bitrate mode that
 * ends more than BITRATE_TOLERANCE off its target encodes its last chunk again too, higher or lower, and
 * stands after that: an encoder that gives a passage fewer bits than it was asked for leaves no later
 * chunk to spend them when the passage ends the title.
 */
final readonly class DownloadRateControl
{
    public const float MARGIN = 0.01;

    public const float SIZE_TOLERANCE = 0.02;

    public const float BITRATE_TOLERANCE = 0.05;

    public const int RETRIES = 2;

    /** The lowest chunk rate, as a share of the video's average rate. */
    private const float FLOOR = 0.25;

    /** The highest chunk rate, as a share of the whole file's average rate, which the measured tracks do not change. */
    private const float CEILING = 2.0;

    /**
     * What the joined MP4's index adds, per audio track, for each run of samples the muxer interleaves
     * with the video: a chunk offset and a samples-per-chunk entry in each track, about 9 to 10 bytes
     * measured with FFmpeg 8.1 under 4 GiB. Each chunk and audio file's own index is in its bytes, and
     * the join replaces them.
     */
    private const int INDEX_BYTES_PER_RUN = 10;

    private int $targetBytes;

    private int $videoBudget;

    private int $floor;

    private int $ceiling;

    /** Whether the plan holds the source bytes of every chunk; without them a chunk weighs its duration. */
    private bool $weighsSource;

    /**
     * @param int $target the average rate in bits per second in the bitrate mode, the file size in bytes in the size mode
     * @param float $frameRate the video's frames per second over its whole length
     * @param list<array{bytes: int, frames: int}> $audio each audio track's file size and packet count
     * @param int $otherBytes the subtitle tracks, the chapters, the tags and the cover art
     * @param ?int $highestBitrate the highest average rate the encoder and the codec's levels allow a chunk, in bits
     *                             per second; a target above it gives a file smaller than the target
     */
    public function __construct(
        private DownloadRateMode $mode,
        int $target,
        ChunkPlan $plan,
        float $frameRate,
        array $audio,
        int $otherBytes = 0,
        ?int $highestBitrate = null,
    ) {
        if ($mode === DownloadRateMode::Quality || $target < 1 || !is_finite($frameRate) || $frameRate <= 0.0) {
            throw new InvalidArgumentException('A video budget needs a positive rate or size and the frame rate.');
        }
        $frames = $plan->frames();
        $this->weighsSource = array_all($plan->chunks, static fn (Chunk $chunk): bool => $chunk->sourceBytes > 0);
        $this->targetBytes = $mode === DownloadRateMode::Bitrate ? (int) round($target * $frames / $frameRate / 8) : $target;
        $index = self::indexBytes($frames, $audio);
        $audioBytes = array_sum(array_column($audio, 'bytes'));
        $this->videoBudget = (int) round($this->targetBytes * (1 - self::MARGIN)) - $audioBytes - $otherBytes - $index;
        if ($this->videoBudget < 1) {
            throw new InvalidArgumentException(sprintf('The target of %d bytes leaves no room for video beside %d bytes of other tracks.', $this->targetBytes, $audioBytes + $otherBytes));
        }
        $this->floor = (int) round(self::FLOOR * $this->videoBudget * 8 * $frameRate / $frames);
        $ceiling = (int) round(self::CEILING * $this->targetBytes * 8 * $frameRate / $frames);
        $this->ceiling = min($ceiling, $highestBitrate ?? $ceiling);
    }

    /**
     * What the joined file's index adds beside the chunks' and audio files' own bytes.
     *
     * @param list<array{bytes: int, frames: int}> $audio each audio track's file size and packet count
     */
    public static function indexBytes(int $videoFrames, array $audio): int
    {
        return array_sum(array_map(static fn (array $track): int => self::INDEX_BYTES_PER_RUN * min($videoFrames, $track['frames']), $audio));
    }

    public function targetBytes(): int
    {
        return $this->targetBytes;
    }

    public function videoBudget(): int
    {
        return $this->videoBudget;
    }

    /** The highest peak rate a chunk can take, in bits per second, for the level every chunk pins. */
    public function peakBitrate(): int
    {
        return (int) ChunkRate::average($this->mode, $this->ceiling)->peak();
    }

    /**
     * The rate of the next chunk to encode.
     *
     * @param list<Chunk> $remaining the chunks still to encode, the chunk among them
     * @param int $spentBytes the bytes of the closed chunks
     */
    public function chunkRate(Chunk $chunk, array $remaining, int $spentBytes): ChunkRate
    {
        if (!array_any($remaining, static fn (Chunk $other): bool => $other->index === $chunk->index)) {
            throw new InvalidArgumentException(sprintf('Chunk %d is not among the chunks to encode.', $chunk->index));
        }
        $weights = array_sum(array_map($this->weight(...), $remaining));
        $bytes = ($this->videoBudget - $spentBytes) * $this->weight($chunk) / $weights;

        return ChunkRate::average($this->mode, $this->bounded((int) round($bytes * 8 / $chunk->seconds())));
    }

    /**
     * The rate the last chunk encodes at again when the joined file ends more than SIZE_TOLERANCE over
     * its target in the size mode or more than BITRATE_TOLERANCE off it in the bitrate mode, or null
     * when the file stands. The new rate scales the last one by the bytes the chunk needs, for a file
     * of the target less the margin, relative to the bytes it has.
     *
     * @param ChunkRate $previous the rate the last chunk was encoded at
     * @param int $previousBytes the bytes that encode gave the last chunk
     * @param int $retries how many times the last chunk has been encoded again
     * @throws DownloadJoinFailure with `target_exceeded` after RETRIES, or when the last chunk cannot shed the excess
     */
    public function retryRate(ChunkRate $previous, int $previousBytes, int $fileBytes, int $retries): ?ChunkRate
    {
        $needed = $previousBytes - ($fileBytes - $this->targetBytes * (1 - self::MARGIN));
        if ($this->mode === DownloadRateMode::Bitrate) {
            return $this->bitrateRetry($previous, $needed / $previousBytes, $fileBytes, $retries);
        }
        if ($fileBytes <= $this->targetBytes * (1 + self::SIZE_TOLERANCE)) {
            return null;
        }
        if ($retries >= self::RETRIES) {
            throw new DownloadJoinFailure(DownloadJoinError::TargetExceeded, sprintf(
                'the file holds %d bytes after %d retries of its last chunk, more than %d%% over its target of %d bytes',
                $fileBytes,
                $retries,
                (int) round(self::SIZE_TOLERANCE * 100),
                $this->targetBytes,
            ));
        }
        if ($needed < 1) {
            throw new DownloadJoinFailure(DownloadJoinError::TargetExceeded, sprintf(
                'the file holds %d bytes, over its target of %d bytes by more than its last chunk\'s %d',
                $fileBytes,
                $this->targetBytes,
                $previousBytes,
            ));
        }

        return ChunkRate::average($this->mode, max(1, (int) round(($previous->bitrate ?? 0) * $needed / $previousBytes)));
    }

    /**
     * No rate when the file stands, its retries are spent, the last chunk alone cannot shed the excess, or
     * the floor or the ceiling already holds the last chunk's rate.
     *
     * @param float $share the bytes the last chunk needs, relative to the bytes it has
     */
    private function bitrateRetry(ChunkRate $previous, float $share, int $fileBytes, int $retries): ?ChunkRate
    {
        if ($retries >= self::RETRIES || $share <= 0.0 || abs($fileBytes - $this->targetBytes) <= $this->targetBytes * self::BITRATE_TOLERANCE) {
            return null;
        }
        $rate = $this->bounded((int) round(($previous->bitrate ?? 0) * $share));

        return $rate === $previous->bitrate ? null : ChunkRate::average($this->mode, $rate);
    }

    private function bounded(int $rate): int
    {
        return min(max($rate, $this->floor), $this->ceiling);
    }

    private function weight(Chunk $chunk): float
    {
        return $this->weighsSource ? sqrt($chunk->sourceBytes * $chunk->seconds()) : $chunk->seconds();
    }
}

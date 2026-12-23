<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use JsonException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The chunk plan of a download and a record of each closed chunk, kept in its work directory: the
 * chunk's start, the frames it holds and its bytes, the encoder parameter hash it was encoded under,
 * its global header's hash and the average rate it was encoded at, if any; and how many times the
 * last chunk was encoded again to bring the file under its target size. A resume reads which chunks
 * remain, the bytes already spent and the retries already made from it alone.
 *
 * A chunk is encoded to a temporary name and renamed when it closes, so a chunk whose encode was
 * stopped leaves no file under its own name. The manifest is replaced by rename on every change.
 */
final class ChunkManifest
{
    private const string FILE = 'chunks.json';

    /**
     * @param array<int, array{start: int, frames: int, bytes: int, encoder: string, extradata: string, bitrate?: ?int}> $closed by chunk index
     */
    private function __construct(
        private readonly string $workDirectory,
        public readonly ChunkPlan $plan,
        private array $closed,
        private int $retries = 0,
    ) {
    }

    public static function create(string $workDirectory, ChunkPlan $plan): self
    {
        $manifest = new self($workDirectory, $plan, []);
        $manifest->save();

        return $manifest;
    }

    /** The work directory's manifest, or null when it has none or cannot read it. */
    public static function load(string $workDirectory): ?self
    {
        $json = @file_get_contents($workDirectory . '/' . self::FILE);
        if ($json === false) {
            return null;
        }
        try {
            /** @var array{plan: array<mixed>, closed: array<int, array{start: int, frames: int, bytes: int, encoder: string, extradata: string, bitrate?: ?int}>, retries?: int} $data */
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

            return new self($workDirectory, ChunkPlan::fromArray($data['plan']), $data['closed'], $data['retries'] ?? 0);
        } catch (JsonException|\TypeError|\InvalidArgumentException) {
            return null;
        }
    }

    public function chunkPath(int $index): string
    {
        return sprintf('%s/chunk-%05d.mp4', $this->workDirectory, $index);
    }

    /** Where a chunk's encode writes before the chunk closes. */
    public function temporaryPath(int $index): string
    {
        return $this->chunkPath($index) . '.part';
    }

    /**
     * The chunks still to encode under an encoder parameter hash: those not closed under it, or whose
     * file no longer holds the bytes recorded.
     *
     * @return list<Chunk>
     */
    public function remaining(string $encoderHash): array
    {
        return array_values(array_filter(
            $this->plan->chunks,
            fn (Chunk $chunk): bool => !$this->holds($chunk->index, $encoderHash),
        ));
    }

    /** The bytes of the chunks closed under an encoder parameter hash. */
    public function closedBytes(string $encoderHash): int
    {
        $bytes = 0;
        foreach ($this->plan->chunks as $chunk) {
            $bytes += $this->holds($chunk->index, $encoderHash) ? $this->closed[$chunk->index]['bytes'] : 0;
        }

        return $bytes;
    }

    /** The frames a closed chunk holds, which can be a few less than it was planned with; zero for one not closed. */
    public function chunkFrames(int $index): int
    {
        return $this->closed[$index]['frames'] ?? 0;
    }

    /** The frames the closed chunks hold. */
    public function closedFrames(): int
    {
        return array_sum(array_column($this->closed, 'frames'));
    }

    /** The bytes a closed chunk holds; zero for one not closed. */
    public function chunkBytes(int $index): int
    {
        return $this->closed[$index]['bytes'] ?? 0;
    }

    /** The average rate a closed chunk was encoded at, in bits per second; null for a constant-quality chunk or one not closed. */
    public function chunkBitrate(int $index): ?int
    {
        return $this->closed[$index]['bitrate'] ?? null;
    }

    /** How many times the last chunk was encoded again to bring the file under its target size. */
    public function retries(): int
    {
        return $this->retries;
    }

    /** Ends a count that did not bring the file under its target, so that the next run may encode the last chunk again. */
    public function forgetRetries(): void
    {
        $this->retries = 0;
        $this->save();
    }

    /**
     * Renames a chunk's finished temporary file to the chunk's name and records it.
     *
     * @param array{frames: int, extradata: string} $header what the temporary file's global header and index hold
     * @param ?int $bitrate the average rate the chunk was encoded at, in bits per second
     * @param bool $retry whether the chunk replaces the closed last chunk to bring the file under its target size
     */
    public function close(Chunk $chunk, string $encoderHash, array $header, ?int $bitrate = null, bool $retry = false): void
    {
        $temporary = $this->temporaryPath($chunk->index);
        if (!$chunk->completes($header['frames'])) {
            throw DownloadJoinFailure::chunkFrames($chunk, $header['frames']);
        }
        $bytes = @filesize($temporary);
        if ($bytes === false || !@rename($temporary, $this->chunkPath($chunk->index))) {
            throw new DownloadJoinFailure(DownloadJoinError::ChunkMissing, sprintf('chunk %d could not be closed', $chunk->index));
        }
        $this->closed[$chunk->index] = [
            'start' => $chunk->start,
            'frames' => $header['frames'],
            'bytes' => $bytes,
            'encoder' => $encoderHash,
            'extradata' => $header['extradata'],
            'bitrate' => $bitrate,
        ];
        $this->retries += $retry ? 1 : 0;
        $this->save();
    }

    private function holds(int $index, string $encoderHash): bool
    {
        $record = $this->closed[$index] ?? null;

        return $record !== null && $record['encoder'] === $encoderHash && @filesize($this->chunkPath($index)) === $record['bytes'];
    }

    private function save(): void
    {
        $json = json_encode(['plan' => $this->plan->jsonSerialize(), 'closed' => $this->closed, 'retries' => $this->retries], JSON_THROW_ON_ERROR);
        new Filesystem()->dumpFile($this->workDirectory . '/' . self::FILE, $json);
    }
}

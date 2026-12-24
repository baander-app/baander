<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkManifest;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlan;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadJoinError;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadJoinFailure;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ChunkManifestTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/baander-chunks-' . bin2hex(random_bytes(6));
        mkdir($this->work);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->work);
    }

    public function testAResumeEncodesOnlyTheChunksNotClosedUnderTheSameEncoderParameters(): void
    {
        $manifest = ChunkManifest::create($this->work, self::plan());
        $this->closeChunk($manifest, 0, 'abc', 'first');
        $this->closeChunk($manifest, 2, 'abc', 'third chunk');
        file_put_contents($manifest->temporaryPath(1), 'stopped midway');

        $resumed = ChunkManifest::load($this->work);

        self::assertNotNull($resumed);
        self::assertEquals(self::plan(), $resumed->plan);
        self::assertSame([1], self::indexes($resumed->remaining('abc')));
        self::assertSame(strlen('first') + strlen('third chunk'), $resumed->closedBytes('abc'));
        self::assertSame([0, 1, 2], self::indexes($resumed->remaining('def')), 'Chunks closed under other encoder parameters do not join.');
        self::assertFileExists($resumed->chunkPath(0));
        self::assertFileDoesNotExist($resumed->temporaryPath(0));
    }

    public function testAChunkWhoseFileChangedSinceItClosedIsEncodedAgain(): void
    {
        $manifest = ChunkManifest::create($this->work, self::plan());
        $this->closeChunk($manifest, 0, 'abc', 'first');
        file_put_contents($manifest->chunkPath(0), 'truncate');

        self::assertSame([0, 1, 2], self::indexes(ChunkManifest::load($this->work)?->remaining('abc') ?? []));
    }

    public function testAChunkShortOfAFewFramesClosesWithTheCountItHoldsAndAResumeReadsIt(): void
    {
        $manifest = ChunkManifest::create($this->work, self::plan());
        $this->closeChunk($manifest, 0, 'abc', 'first');
        file_put_contents($manifest->temporaryPath(1), 'short');
        $manifest->close($manifest->plan->chunks[1], 'abc', ['frames' => 2875, 'extradata' => 'SHA256:00']);
        $this->closeChunk($manifest, 2, 'abc', 'third chunk');

        $resumed = ChunkManifest::load($this->work);

        self::assertNotNull($resumed);
        self::assertSame([], $resumed->remaining('abc'));
        self::assertSame([2880, 2875, 720], array_map($resumed->chunkFrames(...), [0, 1, 2]));
        self::assertSame(2880 + 2875 + 720, $resumed->closedFrames());
        self::assertSame(270.27, $resumed->plan->duration(), 'The chunk keeps its place on the timeline.');
    }

    #[TestWith([2591])]
    #[TestWith([2881])]
    public function testAChunkWithoutATenthOfItsFramesOrWithMoreThanItsPlanDoesNotClose(int $frames): void
    {
        $manifest = ChunkManifest::create($this->work, self::plan());
        file_put_contents($manifest->temporaryPath(1), 'another count');

        try {
            $manifest->close($manifest->plan->chunks[1], 'abc', ['frames' => $frames, 'extradata' => 'SHA256:00']);
            self::fail('The chunk closed.');
        } catch (DownloadJoinFailure $failure) {
            self::assertSame(DownloadJoinError::ChunkFrames, $failure->error);
        }
        self::assertFileDoesNotExist($manifest->chunkPath(1));
        self::assertSame([0, 1, 2], self::indexes($manifest->remaining('abc')));
    }

    public function testAResumeReadsTheLastChunksRateAndTheRetriesMadeToBringTheFileUnderItsTarget(): void
    {
        $manifest = ChunkManifest::create($this->work, self::plan());
        $last = $manifest->plan->chunks[2];
        file_put_contents($manifest->temporaryPath(2), 'first encode of the last chunk');
        $manifest->close($last, 'abc', ['frames' => $last->frames, 'extradata' => 'SHA256:00'], 900_000);
        file_put_contents($manifest->temporaryPath(2), 'second');
        $manifest->close($last, 'abc', ['frames' => $last->frames, 'extradata' => 'SHA256:00'], 600_000, retry: true);

        $resumed = ChunkManifest::load($this->work);

        self::assertNotNull($resumed);
        self::assertSame(1, $resumed->retries());
        self::assertSame(600_000, $resumed->chunkBitrate(2));
        self::assertSame(strlen('second'), $resumed->chunkBytes(2));
        self::assertNull($resumed->chunkBitrate(0), 'A chunk not closed has no rate.');
        self::assertSame(0, $resumed->chunkBytes(0));
    }

    public function testAWorkDirectoryWithoutAReadableManifestHasNone(): void
    {
        self::assertNull(ChunkManifest::load($this->work));
        file_put_contents($this->work . '/chunks.json', '{"plan": [');
        self::assertNull(ChunkManifest::load($this->work));
        file_put_contents($this->work . '/chunks.json', '{"plan": [{"index": 0, "start": 0, "frames": 2880}], "chunks": []}');
        self::assertNull(ChunkManifest::load($this->work), 'A plan that does not state its chunks\' lengths is made again.');
    }

    private function closeChunk(ChunkManifest $manifest, int $index, string $encoderHash, string $bytes): void
    {
        file_put_contents($manifest->temporaryPath($index), $bytes);
        $chunk = $manifest->plan->chunks[$index];
        $manifest->close($chunk, $encoderHash, ['frames' => $chunk->frames, 'extradata' => 'SHA256:00']);
    }

    private static function plan(): ChunkPlan
    {
        return new ChunkPlan([new Chunk(0, 0, 2880, 120_120_000), new Chunk(1, 120_120_000, 2880, 120_120_000), new Chunk(2, 240_240_000, 720, 30_030_000, sourceBytes: 5_000_000)]);
    }

    /**
     * @param list<Chunk> $chunks
     * @return list<int>
     */
    private static function indexes(array $chunks): array
    {
        return array_map(static fn (Chunk $chunk): int => $chunk->index, $chunks);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Transcode;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Domain\Model\Video;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Tests\Support\PublishedPresentationFixture;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Repository\TranscodeJobRepositoryInterface;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\Packaging\PublishedPresentationReader;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
use App\Transcode\Infrastructure\Transcode\CompletedVideoArtifactAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CompletedVideoArtifactAdapterTest extends TestCase
{
    /** Whether the video's file still resolves inside one of its libraries. */
    private bool $contained = true;

    #[DataProvider('audioCorrections')]
    public function testCompletedAudioCorrectionMustMatchTheRequestedPresentation(
        int $requestedOffset,
        bool $matches,
    ): void {
        $video = Video::create('/media/source.mkv', 'source-hash');
        $video->updateProbe(['subtitleStreams' => []]);
        $owner = Uuid::generate();
        $selection = new PresentationSelection(
            'encode',
            'source-hash',
            3,
            7,
            'mp4',
            'encoding-settings',
            750,
        );
        $job = TranscodeJob::create(
            $video->getId(),
            QualityTier::p720(),
            '/cache',
            $owner,
            presentationSelection: $selection,
        );
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('findByUuid')->willReturn($video);
        $videos->method('getSourceMetadata')->willReturn(self::source($video));
        $jobs = $this->createStub(TranscodeJobRepositoryInterface::class);
        $jobs->method('findActiveByOwnerAndVideo')->willReturn([$job]);
        $runtime = $this->createMock(TranscodeExecutionOwnershipPort::class);
        $runtime->expects($matches ? self::once() : self::never())->method('find')->willReturn(null);
        $lookup = new CompletedVideoArtifactAdapter(
            $jobs,
            $videos,
            $runtime,
            new TranscodeFileStorage(new SegmentFileResolver('/cache')),
            new PublishedPresentationReader(),
        );
        self::assertSame([], $lookup->findComplete($owner, $video->getId(), 'source-hash', 3, 7, $requestedOffset));
    }

    /** @return iterable<string, array{int, bool}> */
    public static function audioCorrections(): iterable
    {
        yield 'uncorrected playback excludes corrected artifact' => [0, false];
        yield 'different correction excludes artifact' => [-750, false];
        yield 'matching correction may reuse artifact' => [750, true];
    }

    public function testOnlyCompleteCurrentSourceGenerationsCanBeReused(): void
    {
        $root = sys_get_temp_dir() . '/baander-copy-artifact-' . (random_bytes(8) |> bin2hex(...));
        mkdir($root);
        try {
            file_put_contents($root . '/source.mkv', 'source');
            $video = Video::create($root . '/source.mkv', 'source-hash');
            $video->updateProbe(['subtitleStreams' => []]);
            $owner = Uuid::generate();
            $selection = new PresentationSelection('copy', 'source-hash', 3, null, 'mp4');
            $job = TranscodeJob::createCopy($video->getId(), $root, $owner, $selection, 320, 180);
            $storage = new TranscodeFileStorage(new SegmentFileResolver($root));
            $scoped = $storage->forGeneration($video->getId(), 'copy', 1, $job->getId());
            $directory = $scoped->resolveJobDirectory($video->getId(), 'copy');
            mkdir($directory, 0700, true);
            PublishedPresentationFixture::write($directory);
            file_put_contents($directory . '/generation.json', json_encode(['complete' => true, 'generation' => 1, 'startTime' => 0,
                'presentationSelection' => $selection->jsonSerialize(), 'videoCodec' => 'h264',
                'sourceSize' => 6, 'sourceModified' => filemtime($video->getPath()), 'bitDepth' => 8, 'hdr' => false, 'pixelFormat' => 'yuv420p'], JSON_THROW_ON_ERROR));
            $videos = $this->createStub(VideoPortInterface::class);
            $videos->method('findByUuid')->willReturn($video);
            $videos->method('getSourceMetadata')->willReturnCallback(
                fn(): ?VideoSourceMetadata => $this->contained ? self::source($video) : null,
            );
            $jobs = $this->createMock(TranscodeJobRepositoryInterface::class);
            $jobs->method('findActiveByOwnerAndVideo')->willReturn([$job]);
            $jobs->expects(self::never())->method('save');
            $runtime = $this->createMock(TranscodeExecutionOwnershipPort::class);
            $runtime->method('find')->willReturn(new TranscodeRuntimeSnapshot(
                $job->getId(),
                Uuid::generate(),
                Uuid::generate()->toString(),
                new DesiredTranscodeState(AudioProfile::streamingStereo(), presentationSelection: $selection),
                1,
                1,
                1,
                'complete',
                $directory,
                null,
            ));
            $runtime->expects(self::never())->method('admit');
            $lookup = new CompletedVideoArtifactAdapter(
                $jobs,
                $videos,
                $runtime,
                $storage,
                new PublishedPresentationReader(),
            );
            $complete = $lookup->findComplete($owner, $video->getId(), 'source-hash', 3, null);
            self::assertCount(1, $complete);
            self::assertSame('hls', $complete[0]->transport);
            self::assertTrue($complete[0]->sourceCopy);
            self::assertSame('copy', $complete[0]->qualityTier);
            self::assertSame([], $lookup->findComplete($owner, $video->getId(), 'changed', 3, null));
            self::assertSame([], $lookup->findComplete($owner, $video->getId(), 'source-hash', 4, null));
            $video->updateProbe(['subtitleStreams' => [['codec' => 'subrip']]]);
            self::assertCount(1, $lookup->findComplete($owner, $video->getId(), 'source-hash', 3, null));
            self::assertSame([], $lookup->findComplete($owner, $video->getId(), 'source-hash', 3, null, 0, 's2', 'source-hash'));
            $video->updateProbe(['subtitleStreams' => []]);
            $this->contained = false;
            self::assertSame([], $lookup->findComplete($owner, $video->getId(), 'source-hash', 3, null), 'A source that left its library is not reused.');
            $this->contained = true;
            unlink($directory . '/track-0-seg-00001.m4s');
            self::assertSame([], $lookup->findComplete($owner, $video->getId(), 'source-hash', 3, null));
        } finally {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $root,
                    \FilesystemIterator::SKIP_DOTS,
                ),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }

    /** A completed copy names whether it kept its source audio, which decides the destinations it may serve. */
    public function testACompletedCopyNamesWhetherItKeptItsSourceAudio(): void
    {
        $root = sys_get_temp_dir() . '/baander-passthrough-artifact-' . (random_bytes(8) |> bin2hex(...));
        mkdir($root);
        try {
            file_put_contents($root . '/source.mkv', 'source');
            $video = Video::create($root . '/source.mkv', 'source-hash');
            $video->updateProbe(['subtitleStreams' => []]);
            $owner = Uuid::generate();
            $storage = new TranscodeFileStorage(new SegmentFileResolver($root));
            $jobs = [];
            $runtimes = [];
            foreach ([false, true] as $passthrough) {
                $selection = new PresentationSelection('copy', 'source-hash', 3, 4, 'mp4', audioPassthrough: $passthrough);
                $job = TranscodeJob::createCopy($video->getId(), $root, $owner, $selection, 320, 180);
                $directory = $storage->forGeneration($video->getId(), 'copy', 1, $job->getId())->resolveJobDirectory($video->getId(), 'copy');
                mkdir($directory, 0700, true);
                PublishedPresentationFixture::write($directory, audio: true);
                file_put_contents($directory . '/generation.json', json_encode(['complete' => true, 'generation' => 1, 'startTime' => 0,
                    'presentationSelection' => $selection->jsonSerialize(), 'videoCodec' => 'h264', 'audioCodec' => $passthrough ? 'truehd' : 'aac',
                    'audioChannels' => $passthrough ? 8 : 2, 'sourceSize' => 6, 'sourceModified' => filemtime($video->getPath()),
                    'bitDepth' => 8, 'hdr' => false, 'pixelFormat' => 'yuv420p'], JSON_THROW_ON_ERROR));
                $jobs[] = $job;
                $runtimes[$job->getId()->toString()] = new TranscodeRuntimeSnapshot($job->getId(), Uuid::generate(), Uuid::generate()->toString(),
                    new DesiredTranscodeState(AudioProfile::streamingStereo(), presentationSelection: $selection), 1, 1, 1, 'complete', $directory, null);
            }
            $videos = $this->createStub(VideoPortInterface::class);
            $videos->method('findByUuid')->willReturn($video);
            $videos->method('getSourceMetadata')->willReturn(self::source($video));
            $repository = $this->createStub(TranscodeJobRepositoryInterface::class);
            $repository->method('findActiveByOwnerAndVideo')->willReturn($jobs);
            $ownership = $this->createStub(TranscodeExecutionOwnershipPort::class);
            $ownership->method('find')->willReturnCallback(static fn(Uuid $job): ?TranscodeRuntimeSnapshot => $runtimes[$job->toString()] ?? null);

            $complete = new CompletedVideoArtifactAdapter($repository, $videos, $ownership, $storage, new PublishedPresentationReader())
                ->findComplete($owner, $video->getId(), 'source-hash', 3, 4);

            self::assertSame([['aac', false], ['truehd', true]], array_map(
                static fn($artifact): array => [$artifact->audioCodec, $artifact->audioPassthrough],
                $complete,
            ));
        } finally {
            new Filesystem()->remove($root);
        }
    }

    public function testADiscTitleArtifactIsReusedOnlyForTheSourceRevisionItWasEncodedFrom(): void
    {
        $root = sys_get_temp_dir() . '/baander-disc-artifact-' . (random_bytes(8) |> bin2hex(...));
        mkdir($root . '/Heat/VIDEO_TS', 0700, true);
        try {
            // The title's video keeps its stored hash while the disc's confirmed metadata changes revision.
            $video = Video::create($root . '/Heat/VIDEO_TS', 'stable-title-hash');
            $video->updateProbe(['subtitleStreams' => []]);
            $first = str_repeat('a', 32);
            $revision = $first;
            $owner = Uuid::generate();
            $selection = new PresentationSelection('encode', $first, 0, 1, 'mp4', 'encoding-settings');
            $job = TranscodeJob::create($video->getId(), QualityTier::p360(), $root, $owner, presentationSelection: $selection);
            $storage = new TranscodeFileStorage(new SegmentFileResolver($root));
            $scoped = $storage->forGeneration($video->getId(), QualityTier::p360()->name, 1, $job->getId());
            $directory = $scoped->resolveJobDirectory($video->getId(), QualityTier::p360()->name);
            mkdir($directory, 0700, true);
            PublishedPresentationFixture::write($directory, audio: true);
            file_put_contents($directory . '/generation.json', json_encode([
                'complete' => true, 'generation' => 1, 'startTime' => 0, 'presentationSelection' => $selection->jsonSerialize(),
                'videoCodec' => 'h264', 'audioCodec' => 'aac', 'audioChannels' => 2,
                'sourceSize' => filesize($video->getPath()), 'sourceModified' => filemtime($video->getPath()),
                'bitDepth' => 8, 'hdr' => false, 'pixelFormat' => 'yuv420p',
            ], JSON_THROW_ON_ERROR));
            $videos = $this->createStub(VideoPortInterface::class);
            $videos->method('findByUuid')->willReturn($video);
            $videos->method('getSourceMetadata')->willReturnCallback(static function () use ($video, &$revision): VideoSourceMetadata {
                return new VideoSourceMetadata(
                    videoId: $video->getId(),
                    publicId: $video->getPublicId()->toString(),
                    filePath: $video->getPath(),
                    filename: 'VIDEO_TS',
                    size: 0,
                    mimeType: 'application/octet-stream',
                    hash: $revision,
                    containerFormat: 'dvdvideo',
                    videoCodec: 'mpeg2video',
                    videoStreamIndex: 0,
                    audioStreams: [],
                    width: 720,
                    height: 480,
                    framerate: 29.97,
                    duration: 6.0,
                    discTitle: new DiscTitle(DiscFormat::Dvd, 1),
                );
            });
            $jobs = $this->createStub(TranscodeJobRepositoryInterface::class);
            $jobs->method('findActiveByOwnerAndVideo')->willReturn([$job]);
            $runtime = $this->createStub(TranscodeExecutionOwnershipPort::class);
            $runtime->method('find')->willReturn(new TranscodeRuntimeSnapshot(
                $job->getId(),
                Uuid::generate(),
                Uuid::generate()->toString(),
                new DesiredTranscodeState(AudioProfile::streamingStereo(), presentationSelection: $selection),
                1,
                1,
                1,
                'complete',
                $directory,
                null,
            ));
            $lookup = new CompletedVideoArtifactAdapter($jobs, $videos, $runtime, $storage, new PublishedPresentationReader());

            self::assertCount(1, $lookup->findComplete($owner, $video->getId(), $first, 0, 1));
            self::assertSame([], $lookup->findComplete($owner, $video->getId(), 'stable-title-hash', 0, 1));
            $revision = str_repeat('b', 32);
            self::assertSame([], $lookup->findComplete($owner, $video->getId(), $first, 0, 1), 'A changed disc revision does not reuse the earlier encode.');
            self::assertSame([], $lookup->findComplete($owner, $video->getId(), $revision, 0, 1));
        } finally {
            new Filesystem()->remove($root);
        }
    }

    private static function source(Video $video): VideoSourceMetadata
    {
        return new VideoSourceMetadata(
            videoId: $video->getId(),
            publicId: $video->getPublicId()->toString(),
            filePath: $video->getPath(),
            filename: basename($video->getPath()),
            size: 6,
            mimeType: 'video/x-matroska',
            hash: $video->getHash(),
            containerFormat: 'matroska,webm',
            videoCodec: 'h264',
            videoStreamIndex: 3,
            audioStreams: [],
            width: 320,
            height: 180,
            framerate: 25.0,
            duration: 6.0,
        );
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Transcode\Infrastructure\Transcode;

use App\Shared\Application\Http\PublicOrigins;
use App\Shared\Application\Port\PooledDatabaseInterface;
use App\Shared\Domain\Model\Uuid;
use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Service\VideoName\SidecarName;
use App\Catalog\Infrastructure\VideoSubtitleInventory;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Application\Port\VideoSidecarIndexInterface;
use App\Transcode\Application\Command\PrepareSubtitleAsset;
use App\Transcode\Infrastructure\Subtitle\SubtitleAssetPreparation;
use App\Transcode\Infrastructure\Subtitle\SubtitleAssetWorker;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\Port\SubtitleAssetPreparationPort;
use App\Transcode\Application\Port\LiveDeliveryAccessPort;
use App\Transcode\Interface\Controller\StreamSegmentController;
use App\Transcode\Interface\Security\SignedStreamRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\MediaTrack;
use App\Tests\Support\PublishedPresentationFixture;
use App\Transcode\Infrastructure\Packaging\PublishedPresentationReader;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Repository\TranscodeJobRepositoryInterface;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\Auth\HmacStreamAuthAdapter;
use App\Transcode\Infrastructure\DASH\DashManifestGenerator;
use App\Transcode\Infrastructure\HLS\ManifestGenerator;
use App\Transcode\Infrastructure\HLS\QualityLadderRenderer;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
use App\Transcode\Infrastructure\Transcode\TranscodeStreamingService;
use PHPUnit\Framework\TestCase;

final class GenerationDeliveryTest extends TestCase
{
    private string $root;
    private TranscodeJob $job;
    private TranscodeStreamingService $service;
    private TranscodeRuntimeSnapshot $runtime;
    private string $directory;
    private bool $retireAfterFirstRead = false;
    private bool $reviseAfterFirstRead = false;
    private ?TranscodeRuntimeSnapshot $advancedRuntime = null;
    private int $runtimeReads = 0;
    private TranscodeJobRepositoryInterface $jobs;
    private TranscodeExecutionOwnershipPort $ownership;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-generation-' . bin2hex(random_bytes(6));
        $this->job = TranscodeJob::create(Uuid::generate(), QualityTier::p720(), $this->root, Uuid::generate());
        $this->directory = $this->root . '/' . $this->job->getVideoId() . '/720p/job-' . $this->job->getId() . '/generation-3';
        mkdir($this->directory, 0700, true);
        file_put_contents($this->directory . '/generation.json', json_encode([
            'schemaVersion' => 2, 'generation' => 3, 'videoCodec' => 'h264', 'videoEncoder' => 'libx264',
            'audioCodec' => 'aac', 'audioProfile' => AudioProfile::streamingStereo()->jsonSerialize(),
            'duration' => 10.0, 'startTime' => 0.0, 'nativeAvailabilityStartTime' => '2026-10-22T10:00:00Z',
        ], JSON_THROW_ON_ERROR));
        PublishedPresentationFixture::write($this->directory, 2, audio: true);
        $this->runtime = $this->snapshot();
        $ownership = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $find = function (): TranscodeRuntimeSnapshot {
            ++$this->runtimeReads;
            if ($this->advancedRuntime !== null && $this->runtimeReads > 1) {
                return $this->advancedRuntime;
            }
            if ($this->reviseAfterFirstRead && $this->runtimeReads > 1) {
                $runtime = $this->runtime;
                return new TranscodeRuntimeSnapshot($runtime->jobId, $runtime->sessionId, $runtime->requestId, new DesiredTranscodeState(AudioProfile::opusStereo()), $runtime->desiredRevision + 1, $runtime->observedRevision, $runtime->generation, $runtime->outcome, $runtime->outputDirectory, null, true);
            }
            if ($this->retireAfterFirstRead && $this->runtimeReads > 1) {
                return $this->snapshot(live: false);
            }
            return $this->runtime;
        };
        $ownership->method('find')->willReturnCallback($find);
        // A group read is one statement: it counts as one read whatever the number of jobs.
        $ownership->method('findGroup')->willReturnCallback(fn(array $ids): array => [$this->job->getId()->toString() => $find()]);
        $jobs = $this->createStub(TranscodeJobRepositoryInterface::class);
        $jobs->method('findByPublicId')->willReturn($this->job);
        $jobs->method('findActiveByVideo')->willReturn([$this->job]);
        $this->jobs = $jobs;
        $this->ownership = $ownership;
        $this->service = new TranscodeStreamingService($jobs, new TranscodeFileStorage(new SegmentFileResolver($this->root)), new ManifestGenerator(), new DashManifestGenerator(), new QualityLadderRenderer(), new HmacStreamAuthAdapter('generation-secret'), $ownership, new PublishedPresentationReader());
    }

    private static function availableSubtitlePath(bool $ready, string $path): ?string
    {
        return $ready ? $path : null;
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            !$file->isLink() && $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testManifestsPinGenerationBeforeSigningAndUsePublishedEncoder(): void
    {
        $expiresAt = time() + 3600;
        $master = $this->service->getMasterManifest($this->job->getVideoId(), [['jobId' => $this->job->getPublicId()->toString(), 'generation' => 3]], $expiresAt);
        self::assertStringContainsString('CODECS="avc1.64001f,mp4a.40.2"', $master);
        self::assertStringNotContainsString('hvc1.', $master);
        self::assertStringContainsString('generation=3', $master);
        $media = $this->service->getMediaManifest($this->job->getPublicId(), MediaTrack::Video, 3, $expiresAt);
        preg_match_all('~(/api/transcode/[^"\s]+)~', $media, $matches);
        self::assertCount(3, $matches[1]);
        $auth = new HmacStreamAuthAdapter('generation-secret');
        foreach ($matches[1] as $url) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame('3', $query['generation']);
            $signature = $query['sig'];
            $expiry = (int) $query['exp'];
            unset($query['sig'], $query['exp']);
            self::assertTrue($auth->validateUrl(parse_url($url, PHP_URL_PATH) . '?' . http_build_query($query), $signature, $expiry));
            self::assertFalse($auth->validateUrl(str_replace('/tracks/video/', '/tracks/audio/', parse_url($url, PHP_URL_PATH)) . '?' . http_build_query($query), $signature, $expiry));
            self::assertFalse($auth->validateUrl(parse_url($url, PHP_URL_PATH) . '?' . http_build_query(array_replace($query, ['generation' => 2])), $signature, $expiry));
            self::assertFalse($auth->validateUrl(parse_url($url, PHP_URL_PATH) . '?' . http_build_query(array_replace($query, ['index' => 99])), $signature, $expiry));
        }
    }

    public function testManifestsFetchedAtAListedOriginLeadToThatOrigin(): void
    {
        mkdir($this->directory . '/subtitles/s2', 0700, true);
        file_put_contents($this->directory . '/subtitles/s2/full.vtt', 'WEBVTT');
        $this->job->updateProbeData(['subtitleStreams' => [['index' => 2, 'language' => 'eng', 'codec' => 'subrip']]]);
        $requests = new RequestStack();
        $requests->push(Request::create('http://192.168.1.20:8080/api/transcode/video/master.m3u8'));
        $signer = new HmacStreamAuthAdapter('generation-secret', new PublicOrigins('https://media.baander.app', ['http://192.168.1.20:8080']), $requests);
        $service = new TranscodeStreamingService($this->jobs, new TranscodeFileStorage(new SegmentFileResolver($this->root)), new ManifestGenerator(), new DashManifestGenerator(), new QualityLadderRenderer(), $signer, $this->ownership, new PublishedPresentationReader());
        $set = [['jobId' => $this->job->getPublicId()->toString(), 'generation' => 3]];
        $expiresAt = time() + 3600;
        $master = $service->getMasterManifest($this->job->getVideoId(), $set, $expiresAt);

        foreach ([
            '/tracks/video/media.m3u8' => $master,
            '/subtitles/s2/media.m3u8' => $master,
            '/tracks/video/segment.m4s' => $service->getMediaManifest($this->job->getPublicId(), MediaTrack::Video, 3, $expiresAt),
            '/tracks/audio/segment.m4s' => $service->getDashManifest($this->job->getVideoId(), $set, $expiresAt),
            '/subtitles/s2/full.vtt' => $service->getSubtitleManifest($this->job->getPublicId(), 's2', 3, $expiresAt),
        ] as $resource => $manifest) {
            self::assertStringContainsString($resource, $manifest);
            preg_match_all('~([^"\s>]*)/api/transcode/~', $manifest, $origins);
            self::assertSame(['http://192.168.1.20:8080'], array_unique($origins[1]), $resource);
        }
    }

    public function testExpiredOwnershipAndOldGenerationCannotResolveEvenExistingInit(): void
    {
        self::assertSame($this->directory . '/init-0.mp4', $this->service->getInitSegmentPath($this->job->getPublicId(), MediaTrack::Video, 3));
        self::assertNull($this->service->getInitSegmentPath($this->job->getPublicId(), MediaTrack::Video, 2));
        $this->runtime = $this->snapshot(live: false);
        self::assertNull($this->service->getInitSegmentPath($this->job->getPublicId(), MediaTrack::Video, 3));
        $this->runtime = $this->snapshot(live: false, outcome: 'complete');
        self::assertSame($this->directory . '/init-0.mp4', $this->service->getInitSegmentPath($this->job->getPublicId(), MediaTrack::Video, 3));
    }

    public function testAudioProfileChangedDuringNativeIndexReadRejectsDelivery(): void
    {
        $this->reviseAfterFirstRead = true;
        self::assertNull($this->service->getInitSegmentPath($this->job->getPublicId(), MediaTrack::Video, 3));
        self::assertSame(2, $this->runtimeReads);
    }

    public function testPositionTelemetryDuringNativeIndexReadPreservesPublishedAudioResources(): void
    {
        $runtime = $this->runtime;
        $this->advancedRuntime = new TranscodeRuntimeSnapshot(
            $runtime->jobId,
            $runtime->sessionId,
            $runtime->requestId,
            new DesiredTranscodeState(AudioProfile::streamingStereo(), position: 1.0),
            $runtime->desiredRevision + 1,
            $runtime->observedRevision,
            $runtime->generation,
            $runtime->outcome,
            $runtime->outputDirectory,
            null,
            true,
        );
        self::assertSame($this->directory . '/init-1.mp4', $this->service->getInitSegmentPath($this->job->getPublicId(), MediaTrack::Audio, 3));
        self::assertSame(2, $this->runtimeReads);
        $this->runtimeReads = 0;
        self::assertSame($this->directory . '/track-1-seg-00001.m4s', $this->service->getSegmentPath($this->job->getPublicId(), MediaTrack::Audio, 0, 3));
        self::assertSame(2, $this->runtimeReads);
    }

    public function testTelemetryRevisionCannotBypassGenerationLifecycleOrOwnershipFences(): void
    {
        $runtime = $this->runtime;
        foreach ([[4, 'ready', true], [3, 'cancelled', true], [3, 'ready', false]] as [$generation, $outcome, $live]) {
            $this->runtimeReads = 0;
            $this->advancedRuntime = new TranscodeRuntimeSnapshot(
                $runtime->jobId,
                $runtime->sessionId,
                $runtime->requestId,
                new DesiredTranscodeState(AudioProfile::streamingStereo(), position: 1.0),
                $runtime->desiredRevision + 1,
                $runtime->observedRevision,
                $generation,
                $outcome,
                $runtime->outputDirectory,
                null,
                $live,
            );
            self::assertNull($this->service->getSegmentPath($this->job->getPublicId(), MediaTrack::Audio, 0, 3));
            self::assertSame(2, $this->runtimeReads);
        }
    }

    public function testUntrustedPublishedDirectoryAndMetadataGenerationAreRejected(): void
    {
        $this->runtime = $this->snapshot(directory: $this->root . '/other/generation-3');
        self::assertNull($this->service->getInitSegmentPath($this->job->getPublicId(), MediaTrack::Video, 3));
        $this->runtime = $this->snapshot();
        file_put_contents($this->directory . '/generation.json', '{"schemaVersion":2,"generation":2}');
        self::assertNull($this->service->getInitSegmentPath($this->job->getPublicId(), MediaTrack::Video, 3));
    }

    public function testOnlyACompleteFileIsServedAndTheOthersOfItsIndexStayPlayable(): void
    {
        $id = $this->job->getPublicId();
        $segment = $this->directory . '/track-0-seg-00001.m4s';
        $whole = (string) file_get_contents($segment);
        foreach ([$segment => fn(): ?string => $this->service->getSegmentPath($id, MediaTrack::Video, 0, 3),
            $this->directory . '/init-0.mp4' => fn(): ?string => $this->service->getInitSegmentPath($id, MediaTrack::Video, 3)] as $file => $resolve) {
            $bytes = (string) file_get_contents($file);
            self::assertSame($file, $resolve());
            foreach (['', substr($bytes, 0, -1)] as $partial) {
                file_put_contents($file, $partial);
                self::assertNull($resolve());
            }
            unlink($file);
            self::assertNull($resolve());
            self::assertSame($this->directory . '/track-0-seg-00002.m4s', $this->service->getSegmentPath($id, MediaTrack::Video, 1, 3));
            file_put_contents($file, $bytes);
        }
        file_put_contents($segment, '');
        file_put_contents($segment . '.tmp', $whole);
        self::assertNull($this->service->getSegmentPath($id, MediaTrack::Video, 0, 3));
        // A separate producer does not invalidate this process's stat cache.
        $process = proc_open([PHP_BINARY, '-r', 'exit(rename($argv[1], $argv[2]) ? 0 : 1);', $segment . '.tmp', $segment], [], $pipes);
        self::assertIsResource($process);
        self::assertSame(0, proc_close($process));
        self::assertSame($segment, $this->service->getSegmentPath($id, MediaTrack::Video, 0, 3));
    }

    public function testSegmentCannotResolveThroughALinkToAnotherGeneration(): void
    {
        $old = dirname($this->directory) . '/generation-2';
        mkdir($old);
        file_put_contents($old . '/old.m4s', 'old-generation');
        unlink($this->directory . '/track-0-seg-00001.m4s');
        symlink($old . '/old.m4s', $this->directory . '/track-0-seg-00001.m4s');
        self::assertNull($this->service->getSegmentPath($this->job->getPublicId(), MediaTrack::Video, 0, 3));
    }

    public function testSubtitleUrlsAreSignedForTheirGenerationAndRetirementDiscardsTheManifest(): void
    {
        $subtitles = $this->directory . '/subtitles/s2';
        mkdir($subtitles, 0700, true);
        file_put_contents($subtitles . '/full.vtt', 'WEBVTT');
        $manifest = $this->service->getSubtitleManifest($this->job->getPublicId(), 's2', 3, 2000000000);
        self::assertSame(1, substr_count($manifest, 'generation=3'));
        self::assertStringContainsString('#EXTINF:10.000000,', $manifest);
        self::assertStringContainsString('#EXT-X-TARGETDURATION:10', $manifest);
        self::assertSame(1, substr_count($manifest, '&sig='));
        $this->runtimeReads = 0;
        $this->retireAfterFirstRead = true;
        $manifest = $this->service->getSubtitleManifest($this->job->getPublicId(), 's2', 3, 2000000000);
        self::assertStringNotContainsString('#EXTINF:', $manifest);
    }

    public function testScopedSubtitleGroupsBindRevisionAndOnlyTheSelectedFetchPrepares(): void
    {
        $expiresAt = time() + 600;
        $video = Video::create('/movie.mkv', 'source-hash');
        $source = new VideoSourceMetadata(
            $this->job->getVideoId(),
            (string) $video->getPublicId(),
            '/movie.mkv',
            'movie.mkv',
            10,
            'video/matroska',
            'source-hash',
            'matroska',
            'h264',
            0,
            [],
            16,
            16,
            24.0,
            10.0,
        );
        $asset = new VideoSubtitleAsset($source, 's2', 'subrip', 'embedded', 'revision', 2);
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('findByUuid')->willReturn($video);
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('tracks')->willReturn([['key' => 's2', 'index' => 2, 'codec' => 'subrip', 'language' => 'eng', 'listingRevision' => 'revision']]);
        $inventory->method('resolve')->willReturn($asset);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(LibraryReadScope::unrestricted());
        $prepared = $this->root . '/source.vtt';
        file_put_contents($prepared, "WEBVTT\n\n00:00:06.000 --> 00:00:08.000\nCue\n");
        $preparation = $this->createMock(SubtitleAssetPreparationPort::class);
        $ready = false;
        $preparationCalls = 0;
        $preparation->expects(self::atLeastOnce())->method('prepare')->with($asset, 'vtt')
            ->willReturnCallback(static function () use (&$ready, &$preparationCalls, $prepared): ?string {
                ++$preparationCalls;
                return self::availableSubtitlePath($ready, $prepared);
            });
        $auth = new HmacStreamAuthAdapter('generation-secret');
        $service = new TranscodeStreamingService(
            $this->jobs,
            new TranscodeFileStorage(new SegmentFileResolver($this->root)),
            new ManifestGenerator(),
            new DashManifestGenerator(),
            new QualityLadderRenderer(),
            $auth,
            $this->ownership,
            new PublishedPresentationReader(),
            $videos,
            $inventory,
            $scopes,
            $preparation,
        );
        $master = $service->getMasterManifest($this->job->getVideoId(), [['jobId' => (string) $this->job->getPublicId(), 'generation' => 3]], $expiresAt);
        self::assertStringContainsString('revision=revision', $master);
        $child = $service->getSubtitleManifest($this->job->getPublicId(), 's2', 3, $expiresAt, 'revision');
        self::assertStringContainsString('revision=revision', $child);
        self::assertStringContainsString('exp=' . $expiresAt, $child);
        self::assertNull($service->getSubtitleSegmentPath($this->job->getPublicId(), 's2', 'full', 3, 'stale'));
        self::assertNull($service->getSubtitleSegmentPath($this->job->getPublicId(), 's2', 'full', 3));
        self::assertSame(0, $preparationCalls, 'Playlist reads and rejected grants must not prepare an asset.');
        $controller = new StreamSegmentController(
            $service,
            new SignedStreamRequest($auth),
            $this->createStub(LiveDeliveryAccessPort::class),
            $this->createStub(PooledDatabaseInterface::class),
        );
        $urls = explode("\n", $child) |> (static fn(array $lines): array => array_filter($lines, static fn(string $line): bool => str_starts_with($line, '/api/'))) |> array_values(...);
        $request = $urls[0] |> trim(...) |> Request::create(...);
        $pending = $controller->subtitleSegment((string) $this->job->getPublicId(), 's2', 'full', $request);
        self::assertSame(503, $pending->getStatusCode());
        self::assertSame('1', $pending->headers->get('Retry-After'));
        $pendingBody = json_decode($pending->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('subtitle_preparation_pending', $pendingBody['error']['details']['reason']);
        self::assertSame(1, $preparationCalls);
        $ready = true;
        $response = $controller->subtitleSegment((string) $this->job->getPublicId(), 's2', 'full', $request);
        self::assertSame(200, $response->getStatusCode());
        $path = $service->getSubtitleSegmentPath($this->job->getPublicId(), 's2', 'full', 3, 'revision');
        self::assertNotNull($path);
        self::assertStringContainsString('Cue', file_get_contents($path));
        $missingGrant = $auth->signUrlUntil('/api/transcode/' . $this->job->getPublicId() . '/subtitles/s2/full.vtt?generation=3&revision=revoked', $expiresAt);
        $missing = $controller->subtitleSegment((string) $this->job->getPublicId(), 's2', 'full', Request::create($missingGrant['url']));
        self::assertSame(404, $missing->getStatusCode());
    }

    public function testRealSidecarInventoryGrantsSelectedContentAndRejectsReplacement(): void
    {
        $sourcePath = $this->root . '/Movie.mkv';
        $sidecarPath = $this->root . '/Movie.en.vtt';
        file_put_contents($sourcePath, 'video');
        $contents = "WEBVTT\n\n00:01.000 --> 00:03.000\nFirst\n";
        file_put_contents($sidecarPath, $contents);
        $video = Video::create($sourcePath, 'source-hash');
        $library = new Uuid();
        $source = new VideoSourceMetadata(
            $this->job->getVideoId(),
            (string) $video->getPublicId(),
            $sourcePath,
            'Movie.mkv',
            5,
            'video/matroska',
            'source-hash',
            'matroska',
            'h264',
            0,
            [],
            16,
            16,
            24.0,
            10.0,
            libraryId: $library,
            indexedPath: $sourcePath,
        );
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('findByUuid')->willReturn($video);
        $videos->method('findByPublicId')->willReturn($video);
        $videos->method('getSourceMetadata')->willReturn($source);
        $sidecars = $this->createStub(VideoSidecarIndexInterface::class);
        $sidecars->method('subtitlesForVideo')->willReturn([[
            'path' => $sidecarPath, 'relativePath' => 'Movie.en.vtt', 'hash' => hash('xxh3', $contents),
        ]]);
        $resolver = $this->createStub(LibraryMediaFileResolverInterface::class);
        $resolver->method('resolve')->willReturn($sidecarPath);
        $inventory = new VideoSubtitleInventory($videos, $sidecars, $resolver, new SidecarName());
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(LibraryReadScope::unrestricted());
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturnCallback(static fn(): string => file_get_contents($sidecarPath));
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->root . '/subtitle-cache');
        $auth = new HmacStreamAuthAdapter('sidecar-secret');
        $service = new TranscodeStreamingService(
            $this->jobs,
            new TranscodeFileStorage(new SegmentFileResolver($this->root)),
            new ManifestGenerator(),
            new DashManifestGenerator(),
            new QualityLadderRenderer(),
            $auth,
            $this->ownership,
            new PublishedPresentationReader(),
            $videos,
            $inventory,
            $scopes,
            $preparation,
        );
        $expiresAt = time() + 600;
        $master = $service->getMasterManifest($this->job->getVideoId(), [['jobId' => (string) $this->job->getPublicId(), 'generation' => 3]], $expiresAt);
        self::assertNull($command, 'Listing must not prepare any sidecars.');
        preg_match('~URI="([^"\n]+/subtitles/[^"\n]+)"~', $master, $matches);
        self::assertArrayHasKey(1, $matches);
        $playlistRequest = Request::create($matches[1]);
        self::assertTrue(new SignedStreamRequest($auth)->isValid($playlistRequest));
        $tracks = $inventory->tracks($video->getPublicId(), LibraryReadScope::unrestricted());
        $key = $tracks[0]['key'];
        self::assertMatchesRegularExpression('/^x[0-9a-f]{32}$/D', $key);
        $listedRevision = $playlistRequest->query->getString('revision');
        $asset = $inventory->resolve($video->getPublicId(), LibraryReadScope::unrestricted(), $key);
        self::assertSame($asset->listingRevision, $listedRevision);
        self::assertNotSame($asset->revision, $listedRevision);
        $playlist = $service->getSubtitleManifest($this->job->getPublicId(), $key, 3, $expiresAt, $listedRevision);
        self::assertSame([], glob($this->root . '/subtitle-cache/*/*.pending'), 'The selected playlist must not prepare content.');
        $urls = explode("\n", $playlist) |> (static fn(array $lines): array => array_filter($lines, static fn(string $line): bool => str_starts_with($line, '/api/'))) |> array_values(...);
        $request = $urls[0] |> trim(...) |> Request::create(...);
        self::assertSame($asset->revision, $request->query->getString('revision'));
        $controller = new StreamSegmentController(
            $service,
            new SignedStreamRequest($auth),
            $this->createStub(LiveDeliveryAccessPort::class),
            $this->createStub(PooledDatabaseInterface::class),
        );
        self::assertSame(503, $controller->subtitleSegment((string) $this->job->getPublicId(), $key, 'full', $request)->getStatusCode());
        self::assertInstanceOf(PrepareSubtitleAsset::class, $command);
        new SubtitleAssetWorker()->handle($command->payload);
        self::assertSame(200, $controller->subtitleSegment((string) $this->job->getPublicId(), $key, 'full', $request)->getStatusCode());
        $segment = $service->getSubtitleSegmentPath($this->job->getPublicId(), $key, 'full', 3, $asset->revision);
        self::assertMatchesRegularExpression('~/subtitles/' . $key . '/full-[0-9a-f]{32}\.vtt$~D', (string) $segment);
        $mtime = filemtime($sidecarPath);
        file_put_contents($sidecarPath, str_replace('First', 'Later', $contents));
        touch($sidecarPath, $mtime);
        self::assertSame(404, $controller->subtitleSegment((string) $this->job->getPublicId(), $key, 'full', $request)->getStatusCode());
    }

    public function testSeekManifestStartsAtThePublishedGenerationRange(): void
    {
        $metadataPath = $this->directory . '/generation.json';
        $metadata = json_decode(file_get_contents($metadataPath), true, flags: JSON_THROW_ON_ERROR);
        $metadata['duration'] = 600.0;
        $metadata['startTime'] = 162.0;
        file_put_contents($metadataPath, json_encode($metadata, JSON_THROW_ON_ERROR));
        $manifest = $this->service->getMediaManifest($this->job->getPublicId(), MediaTrack::Video, 3, 2000000000);
        self::assertStringContainsString('#EXT-X-MEDIA-SEQUENCE:0', $manifest);
        self::assertStringContainsString('/tracks/video/segment.m4s?index=0&', $manifest);
        self::assertStringNotContainsString('index=27&', $manifest);
        self::assertNotNull($this->service->getSegmentPath($this->job->getPublicId(), MediaTrack::Video, 0, 3));
        $this->runtime = $this->snapshot(position: 162.0);
        $state = $this->service->getPlaybackState($this->job->getVideoId(), [$this->job->getPublicId()->toString()]);
        self::assertSame(162.0, $state['startTime']);
        self::assertSame(600.0, $state['duration']);
    }

    public function testTextTracksAreAdvertisedBeforePreparationWithDistinctIdentity(): void
    {
        $this->job->updateProbeData(['subtitleStreams' => [
            ['index' => 2, 'language' => 'eng', 'codec' => 'subrip', 'title' => 'Dialogue', 'isDefault' => true],
            ['index' => 3, 'language' => 'eng', 'codec' => 'ass', 'title' => 'Commentary', 'isForced' => true],
            ['index' => 4, 'language' => 'und', 'codec' => 'hdmv_pgs_subtitle', 'title' => 'Bitmap'],
            ['index' => 5, 'language' => 'und', 'codec' => 'subrip', 'title' => 'Not ready'],
        ]]);
        foreach (['s2', 's3', 's4'] as $key) {
            mkdir($this->directory . '/subtitles/' . $key, 0700, true);
            file_put_contents($this->directory . '/subtitles/' . $key . '/full.vtt', 'WEBVTT');
        }
        $master = $this->service->getMasterManifest($this->job->getVideoId(), [['jobId' => $this->job->getPublicId()->toString(), 'generation' => 3]], 2000000000);
        self::assertSame(3, substr_count($master, 'TYPE=SUBTITLES'));
        self::assertStringContainsString('/subtitles/s5/media.m3u8', $master);
        self::assertStringContainsString('NAME="Dialogue (s2)",DEFAULT=YES', $master);
        self::assertStringContainsString('NAME="Commentary (s3)",DEFAULT=NO,AUTOSELECT=YES,FORCED=YES', $master);
        self::assertStringContainsString('/subtitles/s2/media.m3u8', $master);
        self::assertStringContainsString('/subtitles/s3/media.m3u8', $master);
    }

    public function testVideoOnlyMetadataOmitsAudioCodecAndUsesWholeRenditionBandwidth(): void
    {
        $path = $this->directory . '/generation.json';
        $metadata = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $metadata['audioCodec'] = null;
        PublishedPresentationFixture::write($this->directory, 2, audio: false);
        file_put_contents($path, json_encode($metadata, JSON_THROW_ON_ERROR));
        $set = [['jobId' => $this->job->getPublicId()->toString(), 'generation' => 3]];
        $master = $this->service->getMasterManifest($this->job->getVideoId(), $set, 2000000000);
        self::assertStringNotContainsString('mp4a.', $master);
        self::assertStringContainsString('BANDWIDTH=' . (int) ceil(QualityTier::p720()->maxBitrate * 1.05), $master);
        $dash = $this->service->getDashManifest($this->job->getVideoId(), $set, 2000000000);
        self::assertStringNotContainsString('mp4a.', $dash);
        self::assertStringContainsString('urn:mpeg:dash:profile:full:2011', $dash);
    }

    public function testManifestsAndTheQualityListNameTheBitrateTheEncoderWasGiven(): void
    {
        PublishedPresentationFixture::write($this->directory, 2, audio: true, videoBandwidth: 3_360_000);
        $set = [['jobId' => $this->job->getPublicId()->toString(), 'generation' => 3]];

        $master = $this->service->getMasterManifest($this->job->getVideoId(), $set, 2000000000);
        $audioBitrate = AudioProfile::streamingStereo()->bitrate;
        self::assertStringContainsString('BANDWIDTH=' . (int) ceil((5_040_000 + $audioBitrate) * 1.05) . ',', $master, 'the peak is 1.5 times the average');
        $dash = $this->service->getDashManifest($this->job->getVideoId(), $set, 2000000000);
        self::assertStringContainsString('bandwidth="5292000"', $dash);
        $list = $this->service->getQualityLadderForVideo($this->job->getVideoId(), [$this->job->getPublicId()->toString()]);
        self::assertSame([3_360_000], array_column($list, 'bitrate'));
    }

    public function testAPresentationWithoutABitrateIsAnnouncedAtTheTiers(): void
    {
        $set = [['jobId' => $this->job->getPublicId()->toString(), 'generation' => 3]];

        self::assertStringContainsString('bandwidth="4410000"', $this->service->getDashManifest($this->job->getVideoId(), $set, 2000000000));
        $list = $this->service->getQualityLadderForVideo($this->job->getVideoId(), [$this->job->getPublicId()->toString()]);
        self::assertSame([QualityTier::p720()->videoBitrate], array_column($list, 'bitrate'));
    }

    public function testTrackResourcesUseNativeFilesAndSignedGenerationLocalOrdinals(): void
    {
        PublishedPresentationFixture::write($this->directory, 2, audio: true, startNumber: 27);
        foreach ([MediaTrack::Video, MediaTrack::Audio] as $id => $track) {
            self::assertSame($this->directory . '/init-' . $id . '.mp4', $this->service->getInitSegmentPath($this->job->getPublicId(), $track, 3));
            self::assertSame($this->directory . '/track-' . $id . '-seg-00027.m4s', $this->service->getSegmentPath($this->job->getPublicId(), $track, 0, 3));
            self::assertNull($this->service->getSegmentPath($this->job->getPublicId(), $track, 27, 3));
            $manifest = $this->service->getMediaManifest($this->job->getPublicId(), $track, 3, 2000000000);
            self::assertStringContainsString('/tracks/' . $track->value . '/segment.m4s?index=0&generation=3', $manifest);
        }
    }

    public function testGrowingCoverageAndCompletedSourceEndControlReadiness(): void
    {
        PublishedPresentationFixture::write($this->directory, 1, audio: true, complete: false);
        $path = $this->directory . '/generation.json';
        $metadata = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $metadata['duration'] = 12.0;
        file_put_contents($path, json_encode($metadata, JSON_THROW_ON_ERROR));
        $this->runtime = $this->snapshot(position: 12.0);
        $ids = [$this->job->getPublicId()->toString()];
        self::assertFalse($this->service->getPlaybackState($this->job->getVideoId(), $ids)['ready']);
        PublishedPresentationFixture::write($this->directory, 2, audio: true, complete: true);
        $index = $this->directory . '/manifest.mpd';
        $native = new \DOMDocument();
        $native->load($index);
        $native->getElementsByTagName('S')->item(1)->setAttribute('d', '5990');
        $native->save($index);
        self::assertStringContainsString('#EXTINF:5.990000,', $this->service->getMediaManifest($this->job->getPublicId(), MediaTrack::Audio, 3, 2000000000));
        self::assertTrue($this->service->getPlaybackState($this->job->getVideoId(), $ids)['ready']);
    }

    public function testSelectedVideoEndpointReachesPlaybackStateWithoutExtendingPublishedMedia(): void
    {
        $probe = VideoProbeResult::fromProbeOutput([
            'format' => ['format_name' => 'mov,mp4', 'start_time' => '0', 'duration' => '18'],
            'streams' => [
                ['codec_type' => 'video', 'start_time' => '0', 'duration' => '12'],
                ['codec_type' => 'audio', 'duration' => '18'],
            ],
        ]);
        $this->job->updateProbeData($probe->jsonSerialize());
        $path = $this->directory . '/generation.json';
        $metadata = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $metadata['duration'] = $probe->duration;
        file_put_contents($path, json_encode($metadata, JSON_THROW_ON_ERROR));
        $this->runtime = $this->snapshot(position: 12.0);
        $ids = [$this->job->getPublicId()->toString()];

        $state = $this->service->getPlaybackState($this->job->getVideoId(), $ids);
        self::assertSame(12.0, $state['duration']);
        self::assertSame(12.0, $state['position']);
        self::assertTrue($state['ready']);
        $manifest = $this->service->getMediaManifest($this->job->getPublicId(), MediaTrack::Video, 3, 2000000000);
        self::assertSame(2, substr_count($manifest, '#EXTINF:6.000000,'));
        $this->runtime = $this->snapshot(position: 18.0);
        self::assertFalse($this->service->getPlaybackState($this->job->getVideoId(), $ids)['ready']);
    }

    public function testPlaybackStateUsesTheValidatedCanonicalRevisionAndCursor(): void
    {
        $runtime = $this->runtime;
        $this->advancedRuntime = new TranscodeRuntimeSnapshot(
            $runtime->jobId,
            $runtime->sessionId,
            $runtime->requestId,
            new DesiredTranscodeState(AudioProfile::streamingStereo(), status: 'paused', position: 3.0),
            2,
            2,
            $runtime->generation,
            $runtime->outcome,
            $runtime->outputDirectory,
            null,
            true,
        );
        $state = $this->service->getPlaybackState($this->job->getVideoId(), [$this->job->getPublicId()->toString()]);
        self::assertNotNull($state);
        self::assertTrue($state['ready']);
        self::assertSame(2, $state['revision']);
        self::assertSame('paused', $state['status']);
        self::assertSame(3.0, $state['position']);
        self::assertNotEmpty($state['renditionSet']);
    }

    private function snapshot(bool $live = true, string $outcome = 'ready', ?string $directory = null, float $position = 0.0): TranscodeRuntimeSnapshot
    {
        return new TranscodeRuntimeSnapshot($this->job->getId(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo(), position: $position), 1, 1, 3, $outcome, $directory ?? $this->directory, null, $live);
    }
}

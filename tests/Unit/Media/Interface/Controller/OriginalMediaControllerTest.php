<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media\Interface\Controller;

use App\Auth\Infrastructure\Security\ApiRateLimitListener;
use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Media\Application\DTO\SpokenFile;
use App\Media\Application\DTO\SpokenSource;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\SpokenSourcePortInterface;
use App\Media\Application\Port\StreamPortInterface;
use App\Media\Application\Service\SpokenConversion;
use App\Media\Interface\Controller\OriginalMediaController;
use App\Media\Domain\Model\TrackStreamMetadata;
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Port\AudioRendition;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Exception\ConflictException;
use Baander\RedisRateLimiter\Exception\RateLimiterUnavailableException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Shared\Domain\ValueObject\MediaReadScope;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Infrastructure\Auth\HmacStreamAuthAdapter;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\SwooleBinaryFileResponse;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

final class OriginalMediaControllerTest extends TestCase
{
    private string $file;
    private Uuid $owner;
    private PublicId $video;
    private HmacStreamAuthAdapter $signatures;
    private ?string $directory = null;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'baander-original-');
        file_put_contents($this->file, '0123456789');
        $this->owner = new Uuid();
        $this->video = new PublicId();
        $this->signatures = new HmacStreamAuthAdapter('original-test-secret');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        if ($this->directory !== null) {
            rmdir($this->directory);
        }
    }

    public function testSignedVideoDeliversOnlyRequestedBytes(): void
    {
        $request = Request::create($this->url());
        $request->headers->set('Range', 'bytes=2-5');
        $request->headers->set('If-Range', gmdate('D, d M Y H:i:s', filemtime($this->file)) . ' GMT');
        $response = $this->controller()->video($request);
        $response->prepare($request);
        ob_start();
        $response->sendContent();
        $body = ob_get_clean();
        self::assertSame(206, $response->getStatusCode());
        self::assertSame('2345', $body);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    /** @return iterable<string, array{string, string, array<string, string>, int}> */
    public static function originalResponses(): iterable
    {
        foreach (['video', 'track', 'spoken'] as $resource) {
            yield $resource . ' GET' => [$resource, 'GET', [], 200];
            yield $resource . ' HEAD' => [$resource, 'HEAD', [], 200];
            yield $resource . ' range' => [$resource, 'GET', ['Range' => 'bytes=2-5'], 206];
        }
    }

    /** @param array<string, string> $headers */
    #[DataProvider('originalResponses')]
    public function testEveryOriginalIsASandboxedDownload(string $resource, string $method, array $headers, int $status): void
    {
        $request = Request::create($this->originalUrl($resource), $method);
        $request->headers->add($headers);
        $response = $this->controller()->{$resource}($request);
        $response->prepare($request);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame('attachment', $response->headers->get('Content-Disposition'));
        self::assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function libraryFileNames(): iterable
    {
        yield 'non-ASCII video' => ['video', 'Amélie (2001).mkv'];
        yield 'percent track' => ['track', '100% Pure.mp3'];
    }

    #[DataProvider('libraryFileNames')]
    public function testAnyLibraryFileNameIsServedAsADownload(string $resource, string $name): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-original-' . (random_bytes(8) |> bin2hex(...));
        self::assertTrue(mkdir($this->directory, 0700));
        self::assertTrue(rename($this->file, $this->directory . '/' . $name));
        $this->file = $this->directory . '/' . $name;

        $request = Request::create($this->originalUrl($resource));
        $response = $this->controller()->{$resource}($request);
        $response->prepare($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('attachment', $response->headers->get('Content-Disposition'));
    }

    public function testSignedVideoRechecksRevokedMembership(): void
    {
        $access = $this->createMock(PlaybackMediaAccessInterface::class);
        $access->expects(self::once())->method('assertVideoAccess')->with($this->owner, $this->video)->willThrowException(new ConflictException('revoked'));
        self::assertSame(403, $this->controller($access)->video(Request::create($this->url()))->getStatusCode());
    }

    /** A disc image is an ordinary file on disk, so the refusal rests on the disc title, not on the path. */
    public function testADiscTitleIsNeverServedAsTheOriginalEvenWhenItsImageIsAFile(): void
    {
        foreach (['GET', 'HEAD'] as $method) {
            $response = $this->controller(discTitle: new DiscTitle(DiscFormat::Dvd, 1))->video(Request::create($this->url(), $method));

            self::assertSame(404, $response->getStatusCode());
            self::assertStringNotContainsString('0123456789', (string) $response->getContent());
        }
        self::assertSame(200, $this->controller()->video(Request::create($this->url()))->getStatusCode());
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function signedOriginalRequests(): iterable
    {
        foreach (['video', 'track', 'spoken'] as $resource) {
            foreach (['GET', 'HEAD'] as $method) {
                foreach ([false, true] as $unavailable) {
                    yield $resource . ' ' . $method . ($unavailable ? ' unavailable' : ' exhausted') => [$resource, $method, $unavailable];
                }
            }
        }
    }

    #[DataProvider('signedOriginalRequests')]
    public function testSignedOriginalMediaSurvivesGenericBudgetFailure(string $resource, string $method, bool $unavailable): void
    {
        $factory = $this->createMock(RateLimiterFactoryInterface::class);
        if ($unavailable) {
            $factory->method('create')->willThrowException(new RateLimiterUnavailableException());
        } else {
            $limiter = $this->createStub(LimiterInterface::class);
            $limiter->method('consume')->willReturn(new RateLimit(0, new \DateTimeImmutable('+30 seconds'), false, 1));
            $factory->method('create')->willReturn($limiter);
        }
        $factory->expects(self::never())->method('create');
        $events = new EventDispatcher();
        $listener = new ApiRateLimitListener($factory, $factory, new TokenStorage(), new NullLogger(), 'prod');
        $events->addListener(KernelEvents::REQUEST, $listener->onKernelRequest(...), 7);
        $url = $this->originalUrl($resource);
        $request = Request::create($url, $method);
        $request->attributes->set('_route', 'stream_original_' . $resource);
        $request->attributes->set('_controller', $this->controller()->{$resource}(...));
        if ($method === 'GET') {
            $request->headers->set('Range', 'bytes=2-5');
        }
        $kernel = new HttpKernel($events, new ControllerResolver(), new RequestStack(), new ArgumentResolver());
        $response = $kernel->handle($request);
        $response->prepare($request);

        self::assertSame($method === 'GET' ? 206 : 200, $response->getStatusCode());
        self::assertSame($method === 'GET' ? '4' : '10', $response->headers->get('Content-Length'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));

        $invalid = Request::create($url . 'x', $method);
        $invalid->attributes->set('_route', 'stream_original_' . $resource);
        $invalid->attributes->set('_controller', $this->controller()->{$resource}(...));
        self::assertSame(403, $kernel->handle($invalid)->getStatusCode());
    }

    public function testMissingOrTamperedSignaturesCannotReadVideo(): void
    {
        $controller = $this->controller();
        self::assertSame(403, $controller->video(Request::create('/api/stream/video?id=' . $this->video))->getStatusCode());
        self::assertSame(403, $controller->video(Request::create($this->url() . 'x'))->getStatusCode());
        $url = str_replace($this->owner->toString(), new Uuid()->toString(), $this->url());
        self::assertSame(403, $controller->video(Request::create($url))->getStatusCode());
    }

    #[DataProvider('copyStates')]
    public function testSignedCopyRechecksAccessAndServesCompletedMp4Ranges(bool $cached): void
    {
        $access = $this->createMock(PlaybackMediaAccessInterface::class);
        $access->expects(self::once())->method('assertTrackAccess')->with($this->owner, $this->video);
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $artifact = AudioRendition::complete(AudioRenditionFormat::Aac, $this->file, 'audio/mp4');
        $audio->expects(self::once())->method('findCompleteCopy')->with($this->video->toString(), $this->file, '0123456789abcdef', 3)->willReturn($cached ? $artifact : null);
        $audio->expects($cached ? self::never() : self::once())->method('openCopy')->with($this->video->toString(), $this->file, '0123456789abcdef', 3)->willReturn($artifact);
        $request = Request::create($this->copyUrl());
        $request->headers->set('Range', 'bytes=2-5');
        $response = $this->controller($access, $audio)->track($request);
        $response->prepare($request);
        self::assertSame(206, $response->getStatusCode());
        self::assertSame('audio/mp4', $response->headers->get('Content-Type'));
        self::assertSame('bytes 2-5/10', $response->headers->get('Content-Range'));
    }

    /** @return iterable<string, array{bool}> */
    public static function copyStates(): iterable
    {
        yield 'fresh' => [false];
        yield 'complete cache' => [true];
    }

    public function testCopyWaitingOnBusyAudioSlotsAnswers503WithRetryAfter(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->method('findCompleteCopy')->willReturn(null);
        $audio->expects(self::once())->method('openCopy')
            ->willThrowException(new AudioRenditionBusyException('Every audio slot stayed busy for the whole start wait.'));
        $response = $this->controller(audio: $audio)->track(Request::create($this->copyUrl()));
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('5', $response->headers->get('Retry-After'));
        $error = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($error);
        self::assertSame('Every audio slot is busy. Try again shortly.', $error['error']['message'] ?? null);
        self::assertSame(['reason' => 'audio_slots_busy'], $error['error']['details'] ?? null);
    }

    public function testTamperedCopySelectionCannotAdmitWork(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::never())->method('openCopy');
        $request = Request::create(str_replace('index=3', 'index=4', $this->copyUrl()));
        self::assertSame(403, $this->controller(audio: $audio)->track($request)->getStatusCode());
    }

    public function testValidSignatureCannotCopyAnUnselectedAudioStream(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::never())->method('openCopy');
        $request = Request::create($this->copyUrl(4));
        self::assertSame(409, $this->controller(audio: $audio)->track($request)->getStatusCode());
    }

    public function testACopyOfASpokenFileIsServedWithRanges(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::once())->method('openPreparedCopy')
            ->with($this->video->toString(), $this->file, '0123456789abcdef', 0, AudioRenditionFormat::Mp3)
            ->willReturn(AudioRendition::complete(AudioRenditionFormat::Mp3, $this->file, 'audio/mp4'));
        $request = Request::create($this->spokenUrl(['mode' => 'copy']));
        $request->headers->set('Range', 'bytes=2-5');

        $response = $this->controller(audio: $audio)->spoken($request);
        $response->prepare($request);

        self::assertSame([206, 'audio/mp4', 'bytes 2-5/10'], [$response->getStatusCode(), $response->headers->get('Content-Type'), $response->headers->get('Content-Range')]);
    }

    public function testACopyOfALongSpokenFileThatStillRunsAsksToComeBack(): void
    {
        $audio = $this->createStub(AudioRenditionPortInterface::class);
        $audio->method('openPreparedCopy')->willThrowException(new AudioRenditionBusyException('The stream copy still runs after the whole start wait.'));

        $response = $this->controller(audio: $audio)->spoken(Request::create($this->spokenUrl(['mode' => 'copy'])));

        self::assertSame([503, '5'], [$response->getStatusCode(), $response->headers->get('Retry-After')]);
    }

    public function testAConversionOfASpokenFileIsSentFromItsBeginningWhileItRunsAndWithRangesAfterwards(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::exactly(3))->method('openPrepared')->with($this->video->toString(), $this->file, AudioRenditionFormat::Opus, 128_000)->willReturn(
            AudioRendition::progressive(AudioRenditionFormat::Opus, ['part ', 'one']),
            AudioRendition::progressive(AudioRenditionFormat::Opus, ['unread']),
            AudioRendition::complete(AudioRenditionFormat::Opus, $this->file),
        );
        $controller = $this->controller(audio: $audio);
        $url = $this->spokenUrl(['format' => 'opus']);

        $running = $controller->spoken(Request::create($url));
        $headers = $controller->spoken(Request::create($url, 'HEAD'));
        $complete = $controller->spoken(Request::create($url));

        ob_start();
        $running->sendContent();
        self::assertSame('part one', ob_get_clean());
        ob_start();
        $headers->sendContent();
        self::assertSame('', ob_get_clean());
        foreach ([$running, $headers] as $response) {
            self::assertSame(['audio/ogg', 'none'], [$response->headers->get('Content-Type'), $response->headers->get('Accept-Ranges')]);
        }
        self::assertInstanceOf(SwooleBinaryFileResponse::class, $complete);
    }

    /** @param array<string, int|string> $rendition */
    #[TestWith([['format' => 'opus', 'bitrate' => 512_000]])]
    #[TestWith([['mode' => 'copy']])]
    public function testARenditionOfASpokenFileThatNobodyNegotiatedIsNeverBegun(array $rendition): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        foreach (['open', 'openCopy', 'prepare', 'prepareCopy'] as $work) {
            $audio->expects(self::never())->method($work);
        }
        $controller = $this->controller(audio: $audio, isSignedIn: true);

        foreach ([$this->spokenUrl($rendition), '/api/stream/original/spoken?' . http_build_query(['id' => $this->video->toString()] + $rendition)] as $url) {
            $response = $controller->spoken(Request::create($url));
            self::assertSame(409, $response->getStatusCode());
            self::assertSame(['reason' => 'artifact_unavailable'], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['error']['details']);
        }
    }

    public function testAConversionOfASpokenFileFollowsTheServersSetting(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::never())->method('openPrepared');

        $response = $this->controller(audio: $audio, isConversionOn: false)->spoken(Request::create($this->spokenUrl(['format' => 'opus'])));

        self::assertSame(403, $response->getStatusCode());
    }

    /** @param array<string, int|string> $rendition */
    private function spokenUrl(array $rendition): string
    {
        return $this->signatures->signUrl('/api/stream/original/spoken?' . http_build_query(['id' => $this->video->toString(), 'owner' => $this->owner->toString()] + $rendition))['url'];
    }

    private function copyUrl(int $index = 3): string
    {
        return $this->signatures->signUrl('/api/stream/original/track?' . http_build_query([
            'id' => $this->video->toString(), 'owner' => $this->owner->toString(), 'format' => 'aac', 'mode' => 'copy', 'container' => 'mp4', 'index' => $index,
        ]))['url'];
    }

    private function originalUrl(string $resource): string
    {
        return match ($resource) {
            'video' => $this->url(),
            'track' => $this->trackUrl(),
            default => $this->spokenUrl([]),
        };
    }

    private function trackUrl(): string
    {
        return $this->signatures->signUrl('/api/stream/original/track?' . http_build_query(['id' => $this->video->toString(), 'owner' => $this->owner->toString()]))['url'];
    }

    private function url(): string
    {
        return $this->signatures->signUrl('/api/stream/video?' . http_build_query(['id' => $this->video->toString(), 'owner' => $this->owner->toString()]))['url'];
    }

    private function controller(
        ?PlaybackMediaAccessInterface $access = null,
        ?AudioRenditionPortInterface $audio = null,
        ?DiscTitle $discTitle = null,
        bool $isConversionOn = true,
        bool $isSignedIn = false,
    ): OriginalMediaController {
        $scopes = $this->createStub(MediaReadScopeProviderInterface::class);
        $member = MediaReadScope::authenticated($this->owner, LibraryReadScope::unrestricted());
        $scopes->method('current')->willReturn($isSignedIn ? $member : MediaReadScope::none());
        $scopes->method('forUser')->willReturn($member);
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(new Uuid(), $this->video->toString(), $this->file, 'video.mp4', 10, 'video/mp4', 'hash', 'mov,mp4', 'h264', 0, [], 1920, 1080, 24.0, 10.0, discTitle: $discTitle));
        $tracks = $this->createStub(StreamPortInterface::class);
        $tracks->method('getTrackMetadata')->willReturn(new TrackStreamMetadata(
            $this->video->toString(),
            'audio.aac',
            $this->file,
            'audio/aac',
            10,
            'aac',
            128000,
            48000,
            2,
            10.0,
            'aac',
            3,
            '0123456789abcdef',
        ));
        $tracks->method('resolveTrackPath')->willReturn($this->file);
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturnCallback(static fn (string $key): bool|int => $key === TranscodeSettingDefinitions::ENABLED ? $isConversionOn : 320);
        $audio ??= $this->createStub(AudioRenditionPortInterface::class);
        $spoken = $this->createStub(SpokenSourcePortInterface::class);
        $spoken->method('source')->willReturn(new SpokenSource(
            new SpokenFile($this->video, new PublicId(), new Uuid(), $this->file, 3_600_000, 'mp3', 0, 1, sourceHash: '0123456789abcdef'),
            $this->file,
            MediaContainer::Mp3,
        ));
        return new OriginalMediaController(new MediaExecutionPolicy(new DeploymentProfile()), $settings, $scopes, $access ?? $this->createStub(PlaybackMediaAccessInterface::class), $videos, $tracks, $audio, $this->signatures, $spoken, new SpokenConversion($audio, $settings));
    }
}

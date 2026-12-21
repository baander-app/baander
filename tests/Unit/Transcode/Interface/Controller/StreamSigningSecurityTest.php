<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Interface\Controller;

use App\Catalog\Domain\Model\Video;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Infrastructure\EventListener\ExceptionSubscriber;
use App\Transcode\Application\DTO\PlaybackEndReason;
use App\Transcode\Application\Exception\RequestedQualityUnavailableException;
use App\Transcode\Application\Port\TranscodePublicViewInterface;
use App\Transcode\Application\Port\PlaybackPortInterface;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use App\Transcode\Application\Port\TranscodeStreamingPortInterface;
use App\Transcode\Interface\Controller\StreamSigningController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Translation\IdentityTranslator;

final class StreamSigningSecurityTest extends TestCase
{
    private const string REQUEST_ID = '019a4321-7321-7000-8000-000000000001';

    #[DataProvider('invalidRequests')]
    public function testInvalidSigningRequestsNeverStartPlayback(string $body): void
    {
        $auth = $this->createMock(StreamAuthPortInterface::class);
        $auth->expects($this->never())->method('signUrl');
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects($this->never())->method('start');
        $controller = new StreamSigningController(
            $auth,
            $playback,
            $this->videos(null),
            $this->createStub(TranscodeStreamingPortInterface::class),
        );
        self::assertSame(400, $controller->sign(Request::create('/', 'POST', content: $body))->getStatusCode());
    }

    /** @return iterable<array{string}> */
    public static function invalidRequests(): iterable
    {
        yield ['{'];
        yield ['null'];
        yield ['{"path":"/api/admin"}'];
        yield ['{"path":"https://evil.baander.app/path"}'];
        yield ['{"path":[]}'];
        yield ['{"path":"/api/transcode/00000000-0000-4000-8000-000000000001/master.m3u8"}'];
        $path = '/api/transcode/0123456789abABCD_-xyz/master.m3u8';
        yield [json_encode(['path' => $path], JSON_THROW_ON_ERROR)];
        yield [json_encode(['path' => $path, 'refresh' => true], JSON_THROW_ON_ERROR)];
        foreach (['', 'another-client', null, [], 42] as $requestId) {
            yield [json_encode(['path' => $path, 'requestId' => $requestId], JSON_THROW_ON_ERROR)];
        }
        foreach ([[], null, 'job', ['bad-id'], [42], array_fill(0, 4, '0123456789abABCD_-xyz')] as $jobs) {
            yield [json_encode(
                ['path' => $path, 'requestId' => self::REQUEST_ID, 'refresh' => true, 'jobIds' => $jobs],
                JSON_THROW_ON_ERROR,
            )];
        }
        foreach ([0, -1, 86401, '60', 1.5, null, []] as $duration) {
            yield [json_encode(
                ['requestId' => self::REQUEST_ID, 'path' => $path, 'expiresInSeconds' => $duration],
                JSON_THROW_ON_ERROR,
            )];
        }
        foreach ([-10001, 10001, 0.5, '750', null, []] as $offset) {
            yield [json_encode([
                'requestId' => self::REQUEST_ID,
                'path' => $path,
                'audioOffsetMs' => $offset,
            ], JSON_THROW_ON_ERROR)];
        }
        foreach ([-1, 0.5, '2', []] as $index) {
            yield [json_encode([
                'requestId' => self::REQUEST_ID,
                'path' => $path,
                'audioStreamIndex' => $index,
            ], JSON_THROW_ON_ERROR)];
        }
        foreach ([-1, -0.5, '0', null, [], true] as $position) {
            yield [json_encode([
                'requestId' => self::REQUEST_ID,
                'path' => $path,
                'position' => $position,
            ], JSON_THROW_ON_ERROR)];
        }
        foreach (['playing', 'stopped', 'RUNNING', '', null, [], 0] as $status) {
            yield [json_encode([
                'requestId' => self::REQUEST_ID,
                'path' => $path,
                'status' => $status,
            ], JSON_THROW_ON_ERROR)];
        }
        yield [json_encode(['requestId' => self::REQUEST_ID, 'path' => $path . '?unexpected=1'], JSON_THROW_ON_ERROR)];
        // An attached rendition set belongs to a refresh and must be a canonical set.
        yield [json_encode(
            [
                'requestId' => self::REQUEST_ID,
                'path' => $path,
                'attachedSet' => '0123456789abABCD_-xyz.3',
            ],
            JSON_THROW_ON_ERROR,
        )];
        foreach ([
            '',
            'job',
            '0123456789abABCD_-xyz',
            '0123456789abABCD_-xyz.0',
            '0123456789abABCD_-xyz.3,0123456789abABCD_-xyz.3',
            'zzzzzzzzzzzzzzzzzzzzz.1,0123456789abABCD_-xyz.3',
            3,
            ['0123456789abABCD_-xyz.3'],
        ] as $attached) {
            yield [json_encode(
                [
                    'requestId' => self::REQUEST_ID,
                    'path' => $path,
                    'refresh' => true,
                    'jobIds' => ['0123456789abABCD_-xyz'],
                    'attachedSet' => $attached,
                ],
                JSON_THROW_ON_ERROR,
            )];
        }
    }

    public function testSigningCannotBypassLibraryAccess(): void
    {
        $video = Video::create('/video.mp4', 'hash');
        $id = $video->getId();
        $auth = $this->createMock(StreamAuthPortInterface::class);
        $auth->expects($this->never())->method('signUrl');
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects($this->once())->method('start')->with($this->equalTo($id))
            ->willThrowException(new AccessDeniedException());
        $controller = new StreamSigningController($auth, $playback, $this->videos($video), $this->streaming());
        $this->expectException(AccessDeniedException::class);
        Request::create(
            '/',
            'POST',
            content: json_encode(
                [
                    'requestId' => self::REQUEST_ID,
                    'path' => '/api/transcode/' . $video->getPublicId() . '/master.m3u8',
                ],
                JSON_THROW_ON_ERROR,
            ),
        ) |> $controller->sign(...);
    }

    public function testSigningDefaultsTo24Hours(): void
    {
        $video = Video::create('/video.mp4', 'hash');
        $id = $video->getId();
        $path = '/api/transcode/' . $video->getPublicId() . '/master.m3u8';
        $playback = $this->createMock(PlaybackPortInterface::class);
        $session = new PublicId();
        $playback->expects($this->once())->method('start')->with($this->equalTo($id), self::REQUEST_ID)
            ->willReturn(['0123456789abABCD_-xyz' => $session]);
        $playback->expects(self::never())->method('findSessions');
        $playback->expects(self::once())->method('touchSessions')->with([$session]);
        $auth = $this->createMock(StreamAuthPortInterface::class);
        $auth->expects($this->once())->method('signUrl')->with($path . '?set=0123456789abABCD_-xyz.3', 86400)
            ->willReturn(['url' => $path . '?sig=s&exp=1', 'sig' => 's', 'exp' => 1]);
        $controller = new StreamSigningController($auth, $playback, $this->videos($video), $this->streaming());
        $body = json_encode(
            [
                'requestId' => self::REQUEST_ID,
                'path' => $path,
            ],
            JSON_THROW_ON_ERROR,
        );
        self::assertSame(
            200,
            $controller->sign(Request::create(
                '/',
                'POST',
                content: $body,
            ))->getStatusCode(),
        );
    }
    public function testSigningAdmitsTheRequestedSourceAudioAndCorrection(): void
    {
        $video = Video::create('/video.mp4', 'hash');
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects(self::once())->method('start')
            ->with($video->getId(), self::REQUEST_ID, 7, -750, '4K')
            ->willReturn(['0123456789abABCD_-xyz' => new PublicId()]);
        $auth = $this->createStub(StreamAuthPortInterface::class);
        $auth->method('signUrl')->willReturn([
            'url' => '/signed',
            'sig' => 'signature',
            'exp' => 1,
        ]);
        $controller = new StreamSigningController(
            $auth,
            $playback,
            $this->videos($video),
            $this->streaming(),
        );
        $response = Request::create('/', 'POST', content: json_encode([
            'path' => '/api/transcode/' . $video->getPublicId() . '/master.m3u8',
            'requestId' => self::REQUEST_ID,
            'audioStreamIndex' => 7,
            'audioOffsetMs' => -750,
            'qualityTier' => '2160p',
        ], JSON_THROW_ON_ERROR)) |> $controller->sign(...);
        self::assertSame(200, $response->getStatusCode());
    }

    public function testSigningAdmitsTheRequestedStartingCursorAndState(): void
    {
        $video = Video::create('/video.mp4', 'hash');
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects($this->once())->method('start')
            ->with($video->getId(), self::REQUEST_ID, null, 0, null, null, 0, null, null, 137.74, 'paused')
            ->willReturn(['0123456789abABCD_-xyz' => new PublicId()]);
        $auth = $this->createStub(StreamAuthPortInterface::class);
        $auth->method('signUrl')->willReturn(['url' => '/signed', 'sig' => 'signature', 'exp' => 1]);
        $controller = new StreamSigningController($auth, $playback, $this->videos($video), $this->streaming());

        $response = Request::create('/', 'POST', content: json_encode([
            'path' => '/api/transcode/' . $video->getPublicId() . '/master.m3u8',
            'requestId' => self::REQUEST_ID,
            'position' => 137.74,
            'status' => 'paused',
        ], JSON_THROW_ON_ERROR)) |> $controller->sign(...);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testSigningAdmitsTheSourceQualityUnderItsCanonicalName(): void
    {
        $video = Video::create('/video.mp4', 'hash');
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects(self::once())->method('start')
            ->with($video->getId(), self::REQUEST_ID, null, 0, 'source')
            ->willReturn(['0123456789abABCD_-xyz' => new PublicId()]);
        $auth = $this->createStub(StreamAuthPortInterface::class);
        $auth->method('signUrl')->willReturn(['url' => '/signed', 'sig' => 'signature', 'exp' => 1]);
        $controller = new StreamSigningController($auth, $playback, $this->videos($video), $this->streaming());

        $response = Request::create('/', 'POST', content: json_encode([
            'path' => '/api/transcode/' . $video->getPublicId() . '/master.m3u8',
            'requestId' => self::REQUEST_ID,
            'qualityTier' => 'Source',
        ], JSON_THROW_ON_ERROR)) |> $controller->sign(...);

        self::assertSame(200, $response->getStatusCode());
    }

    #[DataProvider('qualitiesTheVideoCannotGet')]
    public function testAQualityTheVideoCannotGetIsAClientErrorRatherThanARetry(string $requested, string $quality): void
    {
        $video = Video::create('/video.mkv', 'hash');
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects(self::once())->method('start')
            ->with($video->getId(), self::REQUEST_ID, null, 0, $quality)
            ->willThrowException(RequestedQualityUnavailableException::for($quality));
        $streaming = $this->createMock(TranscodeStreamingPortInterface::class);
        $streaming->expects(self::never())->method('getPlaybackState');
        $controller = new StreamSigningController($this->createStub(StreamAuthPortInterface::class), $playback, $this->videos($video), $streaming);
        $request = Request::create('https://baander.app/api/stream/sign', 'POST', content: json_encode([
            'path' => '/api/transcode/' . $video->getPublicId() . '/master.m3u8',
            'requestId' => self::REQUEST_ID,
            'qualityTier' => $requested,
        ], JSON_THROW_ON_ERROR));

        try {
            $controller->sign($request);
            self::fail('The refusal must reach the exception subscriber.');
        } catch (RequestedQualityUnavailableException $refusal) {
            $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $refusal);
            (new ExceptionSubscriber($this->createStub(LoggerInterface::class), new IdentityTranslator()))($event);
        }

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(422, $response->getStatusCode());
        self::assertFalse($response->headers->has('Retry-After'));
        $body = json_decode($response->getContent() ?: '', true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(['reason' => 'requested_quality_unavailable', 'qualityTier' => $quality], $body['error']['details'] ?? null);
    }

    /** @return iterable<string, array{string, string}> the quality a client names and its canonical name */
    public static function qualitiesTheVideoCannotGet(): iterable
    {
        yield 'a source quality the encoder cannot take' => ['source', 'source'];
        yield 'a tier the source does not fit, by an alias' => ['2160p', '4K'];
        yield 'a tier the policy does not qualify' => ['1080p', '1080p'];
    }

    public function testSigningRejectsAnUnknownQualityBeforeAdmittingPlayback(): void
    {
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects(self::never())->method('start');
        $controller = new StreamSigningController(
            $this->createStub(StreamAuthPortInterface::class),
            $playback,
            $this->createStub(TranscodePublicViewInterface::class),
            $this->createStub(TranscodeStreamingPortInterface::class),
        );
        $response = Request::create('/', 'POST', content: json_encode([
            'path' => '/api/transcode/0123456789abABCD_-xyz/master.m3u8',
            'requestId' => self::REQUEST_ID,
            'qualityTier' => '800p',
        ], JSON_THROW_ON_ERROR)) |> $controller->sign(...);

        self::assertSame(400, $response->getStatusCode());
    }

    public function testRefreshChecksAccessWithoutAdmittingAgain(): void
    {
        $video = Video::create('/video.mp4', 'hash');
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects($this->never())->method('start');
        $playback->expects($this->once())->method('assertAccess')->with($video->getId());
        $playback->expects(self::once())->method('findSessions')->with(
            self::anything(),
            self::REQUEST_ID,
            [PublicId::fromString('0123456789abABCD_-xyz')],
        )->willReturn(['0123456789abABCD_-xyz' => $session = new PublicId()]);
        // A paused player sends no playback reports; its refreshing signing is the session's sign of life.
        $playback->expects(self::once())->method('touchSessions')
            ->with([$session], PlaybackPortInterface::REFRESH_SIGN_OF_LIFE_SECONDS);
        $auth = $this->createStub(StreamAuthPortInterface::class);
        $auth->method('signUrl')->willReturn(['url' => '/signed', 'sig' => 's', 'exp' => 1]);
        $controller = new StreamSigningController($auth, $playback, $this->videos($video), $this->streaming());
        $response = Request::create(
            '/',
            'POST',
            content: json_encode(
                [
                    'requestId' => self::REQUEST_ID,
                    'path' => '/api/transcode/' . $video->getPublicId() . '/master.m3u8',
                    'refresh' => true,
                    'jobIds' => ['0123456789abABCD_-xyz'],
                ],
                JSON_THROW_ON_ERROR,
            ),
        ) |> $controller->sign(...);
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(self::REQUEST_ID, $body['requestId']);
        self::assertSame(['0123456789abABCD_-xyz'], $body['jobIds']);
        self::assertSame(3, $body['generation']);
        self::assertTrue($body['ready']);
        self::assertSame('paused', $body['status']);
    }

    public function testAttachedSetCountsOnlyForJobsTheSessionsHold(): void
    {
        $video = Video::create('/video.mp4', 'hash');
        $owned = '0123456789abABCD_-xyz';
        $foreign = 'ABCDEFGHIJKLMNOPQRSTU';
        $playback = $this->createStub(PlaybackPortInterface::class);
        $playback->method('findSessions')->willReturn([$owned => new PublicId()]);
        $streaming = $this->createMock(TranscodeStreamingPortInterface::class);
        $streaming->expects(self::once())->method('getPlaybackState')
            ->with($video->getId(), [$owned], [['jobId' => $owned, 'generation' => 3]])
            ->willReturn([
                'generation' => 3,
                'jobId' => $owned,
                'revision' => 5,
                'ready' => false,
                'status' => 'running',
                'position' => 0.0,
                'startTime' => null,
                'duration' => null,
                'renditionSet' => '',
            ]);
        $controller = new StreamSigningController(
            $this->createStub(StreamAuthPortInterface::class),
            $playback,
            $this->videos($video),
            $streaming,
        );
        $response = Request::create('/', 'POST', content: json_encode(['requestId' => self::REQUEST_ID, 'path' => '/api/transcode/' . $video->getPublicId() . '/master.m3u8',
            'refresh' => true, 'jobIds' => [$owned], 'attachedSet' => $owned . '.3,' . $foreign . '.9'], JSON_THROW_ON_ERROR)) |> $controller->sign(...);
        self::assertSame(200, $response->getStatusCode());
    }

    /** @return iterable<string, array{PlaybackEndReason}> */
    public static function endReasons(): iterable
    {
        foreach (PlaybackEndReason::cases() as $reason) {
            yield $reason->value => [$reason];
        }
    }

    #[DataProvider('endReasons')]
    public function testRefreshNamingOnlyEndedSessionsIsGoneWithItsReasonAndReadsNoRuntimeState(PlaybackEndReason $reason): void
    {
        $video = Video::create('/video.mp4', 'hash');
        $streaming = $this->createMock(TranscodeStreamingPortInterface::class);
        $streaming->expects(self::never())->method('getPlaybackState');
        $jobs = [PublicId::fromString('0123456789abABCD_-xyz')];
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects(self::once())->method('findSessions')->with($video->getId(), self::REQUEST_ID, $jobs)->willReturn([]);
        $playback->expects(self::once())->method('endReason')->with($video->getId(), self::REQUEST_ID, $jobs)->willReturn($reason);
        $playback->expects(self::never())->method('touchSessions');
        $playback->expects(self::never())->method('start');
        $controller = new StreamSigningController(
            $this->createStub(StreamAuthPortInterface::class),
            $playback,
            $this->videos($video),
            $streaming,
        );
        $response = Request::create(
            '/',
            'POST',
            content: json_encode(
                [
                    'requestId' => self::REQUEST_ID,
                    'path' => '/api/transcode/' . $video->getPublicId() . '/master.m3u8',
                    'refresh' => true,
                    'jobIds' => ['0123456789abABCD_-xyz'],
                ],
                JSON_THROW_ON_ERROR,
            ),
        ) |> $controller->sign(...);
        // A definite answer: nothing invites the client to retry the same sessions.
        self::assertSame(410, $response->getStatusCode());
        self::assertFalse($response->headers->has('Retry-After'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($reason->value, $body['reason']);
        foreach (['position', 'status', 'sessionId', 'jobId'] as $field) {
            self::assertArrayNotHasKey($field, $body);
        }
    }

    public function testStartWithoutCapacityStaysRetryable(): void
    {
        $video = Video::create('/video.mp4', 'hash');
        $streaming = $this->createMock(TranscodeStreamingPortInterface::class);
        $streaming->expects(self::never())->method('getPlaybackState');
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects(self::once())->method('start')->willReturn([]);
        $playback->expects(self::never())->method('endReason');
        $controller = new StreamSigningController(
            $this->createStub(StreamAuthPortInterface::class),
            $playback,
            $this->videos($video),
            $streaming,
        );
        $response = Request::create(
            '/',
            'POST',
            content: json_encode(
                [
                    'requestId' => self::REQUEST_ID,
                    'path' => '/api/transcode/' . $video->getPublicId() . '/master.m3u8',
                ],
                JSON_THROW_ON_ERROR,
            ),
        ) |> $controller->sign(...);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('2', $response->headers->get('Retry-After'));
    }

    private function streaming(): TranscodeStreamingPortInterface
    {
        $streaming = $this->createStub(TranscodeStreamingPortInterface::class);
        $streaming->method('getPlaybackState')->willReturn([
            'generation' => 3,
            'jobId' => '0123456789abABCD_-xyz',
            'sessionId' => 'session',
            'revision' => 5,
            'ready' => true,
            'status' => 'paused',
            'position' => 24.0,
            'startTime' => 0.0,
            'duration' => 100.0,
            'renditionSet' => '0123456789abABCD_-xyz.3',
        ]);
        return $streaming;
    }

    private function videos(?Video $video): TranscodePublicViewInterface
    {
        $videos = $this->createStub(TranscodePublicViewInterface::class);
        if ($video !== null) {
            $videos->method('videoId')->willReturn($video->getId());
        }

        return $videos;
    }

}

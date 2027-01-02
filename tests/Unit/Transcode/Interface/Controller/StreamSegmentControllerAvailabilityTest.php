<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Interface\Controller;

use App\Shared\Application\Port\PooledDatabaseInterface;
use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\Port\LiveDeliveryAccessPort;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use App\Transcode\Application\Port\TranscodeStreamingPortInterface;
use App\Transcode\Infrastructure\Auth\HmacStreamAuthAdapter;
use App\Transcode\Interface\Controller\StreamSegmentController;
use App\Transcode\Interface\Security\SignedStreamRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StreamSegmentControllerAvailabilityTest extends TestCase
{
    private string $path;
    private PublicId $job;
    private int $releases = 0;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'baander-segment-');
        file_put_contents($this->path, '0123456789');
        $this->job = new PublicId();
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    /** @return iterable<string, array{bool, MediaTrack, string}> */
    public static function publishedFiles(): iterable
    {
        yield 'a video segment' => [false, MediaTrack::Video, 'video/mp4'];
        yield 'an audio segment' => [false, MediaTrack::Audio, 'audio/mp4'];
        yield 'the video initialization' => [true, MediaTrack::Video, 'video/mp4'];
        yield 'the audio initialization' => [true, MediaTrack::Audio, 'audio/mp4'];
    }

    #[DataProvider('publishedFiles')]
    public function testAPublishedFileIsStreamedOnceTheOwnersAccessIsChecked(bool $initialization, MediaTrack $track, string $contentType): void
    {
        $streaming = $this->createMock(TranscodeStreamingPortInterface::class);
        $streaming->expects(self::atLeast(2))->method($initialization ? 'getInitSegmentPath' : 'getSegmentPath')
            ->with($this->job, $track, ...($initialization ? [3] : [7, 3]))
            ->willReturn($this->path);
        $ownerAccess = $this->createMock(LiveDeliveryAccessPort::class);
        $ownerAccess->expects(self::once())->method('assertOwnerMayStream')->with($this->job);

        $response = $this->request($streaming, $track, $initialization, $ownerAccess);

        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertSame([200, $contentType, '10'], [$response->getStatusCode(), $response->headers->get('Content-Type'), $response->headers->get('Content-Length')]);
        self::assertSame('0123456789', self::content($response));
        self::assertSame(1, $this->releases, 'A slow client takes long for the file and holds no database connection.');
    }

    #[DataProvider('publishedFiles')]
    public function testAFileThatWentAfterItWasPublishedIsUnavailable(bool $initialization, MediaTrack $track, string $contentType): void
    {
        $streaming = $this->createStub(TranscodeStreamingPortInterface::class);
        $streaming->method($initialization ? 'getInitSegmentPath' : 'getSegmentPath')->willReturn($this->path);
        self::assertSame(10, filesize($this->path), 'The stat cache holds the file.');
        self::inAnotherProcess('unlink($argv[1]);', $this->path);

        $response = $this->request($streaming, $track, $initialization);

        self::assertSame([503, $contentType, '2'], [$response->getStatusCode(), $response->headers->get('Content-Type'), $response->headers->get('Retry-After')]);
        self::assertSame('', self::content($response));
    }

    public function testTheLengthIsReadFreshAfterAnotherProcessReplacedTheFile(): void
    {
        $streaming = $this->createStub(TranscodeStreamingPortInterface::class);
        $streaming->method('getSegmentPath')->willReturn($this->path);
        self::assertSame(10, filesize($this->path), 'The stat cache holds the former length.');
        self::inAnotherProcess('file_put_contents($argv[1], "abcdefghij", FILE_APPEND);', $this->path);

        self::assertSame('20', $this->request($streaming, MediaTrack::Video)->headers->get('Content-Length'));
    }

    public function testAGenerationRetiredBeforeTheResponseStartsIsNotStreamed(): void
    {
        $streaming = $this->createStub(TranscodeStreamingPortInterface::class);
        $streaming->method('getSegmentPath')->willReturnOnConsecutiveCalls($this->path, null);

        self::assertSame(503, $this->request($streaming, MediaTrack::Video)->getStatusCode());
    }

    public function testAGenerationRetiredBeforeTheBodyIsSentSendsNoBytes(): void
    {
        $streaming = $this->createStub(TranscodeStreamingPortInterface::class);
        $streaming->method('getSegmentPath')->willReturnOnConsecutiveCalls($this->path, $this->path, null);

        self::assertSame('', self::content($this->request($streaming, MediaTrack::Video)));
    }

    public function testChangingTheSignedTrackCannotResolveMedia(): void
    {
        $signer = new HmacStreamAuthAdapter('test-secret');
        $signed = $signer->signUrl('/api/transcode/' . $this->job . '/tracks/video/segment.m4s?index=7&generation=3')['url'];
        $streaming = $this->createMock(TranscodeStreamingPortInterface::class);
        $streaming->expects(self::never())->method('getSegmentPath');
        $ownerAccess = $this->createMock(LiveDeliveryAccessPort::class);
        $ownerAccess->expects(self::never())->method('assertOwnerMayStream');
        $controller = new StreamSegmentController($streaming, new SignedStreamRequest($signer), $ownerAccess, $this->database());

        $response = $controller->segment($this->job->toString(), MediaTrack::Audio, Request::create(str_replace('/tracks/video/', '/tracks/audio/', $signed)));

        self::assertSame(403, $response->getStatusCode());
    }

    private function request(TranscodeStreamingPortInterface $streaming, MediaTrack $track, bool $initialization = false, ?LiveDeliveryAccessPort $ownerAccess = null): Response
    {
        $auth = $this->createStub(StreamAuthPortInterface::class);
        $auth->method('validateUrl')->willReturn(true);
        $controller = new StreamSegmentController($streaming, new SignedStreamRequest($auth), $ownerAccess ?? $this->createStub(LiveDeliveryAccessPort::class), $this->database());
        $request = Request::create('https://baander.app/api/transcode/' . $this->job . '/tracks/' . $track->value . '/' . ($initialization ? 'init.mp4?' : 'segment.m4s?index=7&') . 'generation=3&sig=valid&exp=2000000000');

        return $initialization
            ? $controller->initSegment($this->job->toString(), $track, $request)
            : $controller->segment($this->job->toString(), $track, $request);
    }

    private function database(): PooledDatabaseInterface
    {
        $database = $this->createStub(PooledDatabaseInterface::class);
        $database->method('release')->willReturnCallback(function (): void {
            ++$this->releases;
        });

        return $database;
    }

    private static function content(Response $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    /** Changes the file behind this process's stat cache. */
    private static function inAnotherProcess(string $code, string $path): void
    {
        $process = proc_open([PHP_BINARY, '-r', $code, $path], [], $pipes);
        self::assertIsResource($process);
        self::assertSame(0, proc_close($process));
    }
}

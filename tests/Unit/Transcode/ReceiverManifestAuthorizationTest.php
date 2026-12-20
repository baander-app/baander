<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode;

use App\Session\Application\Port\ReceiverPlaybackGrantInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\Port\TranscodePublicViewInterface;
use App\Transcode\Application\Port\TranscodeStreamingPortInterface;
use App\Transcode\Interface\Controller\ReceiverStreamController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ReceiverManifestAuthorizationTest extends TestCase
{
    private const string TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testMasterManifestRequiresMatchingVideoAndHlsGrant(): void
    {
        $videoId = new PublicId();
        $jobId = new PublicId();
        $grant = self::grant($videoId, [[$jobId->toString(), 3]]);
        $videoUuid = new Uuid();
        $grants = $this->createMock(ReceiverPlaybackGrantInterface::class);
        $grants->method('resolve')->willReturn($grant);
        $publicView = $this->createMock(TranscodePublicViewInterface::class);
        $publicView->expects($this->once())->method('videoId')->willReturn($videoUuid);
        $streaming = $this->createMock(TranscodeStreamingPortInterface::class);
        $streaming->expects($this->once())->method('getMasterManifest')
            ->with($videoUuid, [['jobId' => $jobId->toString(), 'generation' => 3]], $this->greaterThan(0), ['base' => '/api/receiver', 'token' => self::TOKEN])
            ->willReturn("#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1\n/api/receiver/transcode/{$jobId->toString()}/tracks/video/media.m3u8?generation=3&token=" . self::TOKEN . "\n");
        $controller = new ReceiverStreamController($grants, $streaming, $publicView);

        $response = $controller->masterManifest($videoId->toString(), Request::create('/api/receiver/transcode/' . $videoId . '/master.m3u8?token=' . self::TOKEN));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('token=' . self::TOKEN, $this->content($response));
    }

    public function testManifestRoutesRejectAnotherGrantMediaOrExpiredToken(): void
    {
        $videoId = new PublicId();
        $otherVideo = new PublicId();
        $jobId = new PublicId();
        $grant = self::grant($videoId, [[$jobId->toString(), 3]]);
        $grants = $this->createMock(ReceiverPlaybackGrantInterface::class);
        $grants->method('resolve')->willReturnCallback(static fn(string $token): ?array => $token === self::TOKEN ? $grant : null);
        $publicView = $this->createMock(TranscodePublicViewInterface::class);
        $publicView->expects($this->never())->method('videoId');
        $streaming = $this->createMock(TranscodeStreamingPortInterface::class);
        $streaming->expects($this->never())->method($this->anything());
        $controller = new ReceiverStreamController($grants, $streaming, $publicView);

        self::assertSame(Response::HTTP_NOT_FOUND, $controller->masterManifest($otherVideo->toString(), Request::create('/x?token=' . self::TOKEN))->getStatusCode());
        self::assertSame(Response::HTTP_NOT_FOUND, $controller->masterManifest($videoId->toString(), Request::create('/x?token=' . str_repeat('b', 64)))->getStatusCode());
    }

    public function testMediaAndSegmentRoutesBindTheGrantJobAndGeneration(): void
    {
        $videoId = new PublicId();
        $jobId = new PublicId();
        $grant = self::grant($videoId, [[$jobId->toString(), 3]]);
        $grants = $this->createMock(ReceiverPlaybackGrantInterface::class);
        $grants->method('resolve')->willReturn($grant);
        $publicView = $this->createMock(TranscodePublicViewInterface::class);
        $streaming = $this->createMock(TranscodeStreamingPortInterface::class);
        $streaming->expects($this->once())->method('getMediaManifest')
            ->with(new PublicId($jobId->toString()), MediaTrack::Video, 3, $this->greaterThan(0), ['base' => '/api/receiver', 'token' => self::TOKEN])
            ->willReturn('#EXTM3U\n#EXTINF:1,\nsegment');
        $controller = new ReceiverStreamController($grants, $streaming, $publicView);

        $ok = $controller->mediaManifest($jobId->toString(), MediaTrack::Video, Request::create('/x?generation=3&token=' . self::TOKEN));
        self::assertSame(Response::HTTP_OK, $ok->getStatusCode());
        self::assertSame(Response::HTTP_NOT_FOUND, $controller->mediaManifest($jobId->toString(), MediaTrack::Video, Request::create('/x?generation=4&token=' . self::TOKEN))->getStatusCode());
        self::assertSame(Response::HTTP_NOT_FOUND, $controller->mediaManifest((new PublicId())->toString(), MediaTrack::Video, Request::create('/x?generation=3&token=' . self::TOKEN))->getStatusCode());
    }

    /**
     * @param list<array{0: string, 1: int}> $jobs
     * @return array<string, mixed>
     */
    private static function grant(PublicId $videoId, array $jobs): array
    {
        $normalized = [];
        $entries = [];
        foreach ($jobs as [$jobId, $generation]) {
            $normalized[] = ['jobId' => $jobId, 'generation' => $generation];
            $entries[] = $jobId . '.' . $generation;
        }

        return [
            'id' => (new Uuid())->toString(),
            'user_id' => (new Uuid())->toString(),
            'session_id' => (new Uuid())->toString(),
            'destination_id' => (new Uuid())->toString(),
            'media_kind' => 'video',
            'media_public_id' => $videoId->toString(),
            'delivery' => ['kind' => 'hls', 'renditionSet' => implode(',', $entries), 'jobs' => $normalized],
            'token_hash' => hash('sha256', self::TOKEN),
            'created_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'expires_at' => (new \DateTimeImmutable('+5 minutes'))->format(\DateTimeInterface::ATOM),
            'revoked_at' => null,
        ];
    }

    private function content(Response $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }
}

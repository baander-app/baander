<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Subtitle;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use App\Transcode\Application\Port\SubtitleAssetPreparationPort;
use App\Transcode\Infrastructure\Subtitle\SubtitleAssetDelivery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class SubtitleAssetDeliveryTest extends TestCase
{
    public function testSigningAuthorizesButDoesNotExtractAndBindsEveryAssetDimension(): void
    {
        $video = new PublicId();
        $principal = new Uuid();
        $scope = LibraryReadScope::restricted([new Uuid()]);
        $scopes = $this->createMock(LibraryReadScopeProviderInterface::class);
        $scopes->expects(self::once())->method('forUser')->with($principal)->willReturn($scope);
        $inventory = $this->createMock(VideoSubtitleInventoryPort::class);
        $inventory->expects(self::once())->method('resolve')->with($video, $scope, 's2')->willReturn($this->asset());
        $preparation = $this->createMock(SubtitleAssetPreparationPort::class);
        $preparation->expects(self::never())->method('prepare');
        $signer = $this->createMock(StreamAuthPortInterface::class);
        $signer->expects(self::once())->method('signUrl')->with(self::callback(static function (string $url) use ($video, $principal): bool {
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            return str_starts_with($url, '/api/videos/' . $video . '/subtitle-assets/s2?')
                && $query === ['principal' => $principal->toString(), 'revision' => 'revision', 'format' => 'vtt'];
        }), 3600)->willReturn(['url' => 'signed', 'sig' => 'signature', 'exp' => 100]);
        $grant = new SubtitleAssetDelivery($inventory, $scopes, $signer, $preparation)->sign($video, $principal, 's2');
        self::assertSame('vtt', $grant['format']);
        self::assertSame('revision', $grant['revision']);
    }

    /** @return iterable<string, array{?string, string, string}> */
    public static function rejectedAssets(): iterable
    {
        yield 'revoked placement' => [null, 'revision', 'vtt'];
        yield 'stale revision' => ['asset', 'old', 'vtt'];
        yield 'wrong rendition' => ['asset', 'revision', 'ass'];
    }

    #[DataProvider('rejectedAssets')]
    public function testRevokedOrChangedGrantNeverPreparesAnAsset(?string $available, string $revision, string $format): void
    {
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(LibraryReadScope::none());
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('resolve')->willReturn($available === null ? null : $this->asset());
        $preparation = $this->createMock(SubtitleAssetPreparationPort::class);
        $preparation->expects(self::never())->method('prepare');
        $delivery = new SubtitleAssetDelivery($inventory, $scopes, $this->createStub(StreamAuthPortInterface::class), $preparation);
        $this->expectException(NotFoundHttpException::class);
        $delivery->file(new PublicId(), new Uuid(), 's2', $revision, $format);
    }

    public function testAccessIsCheckedAgainAfterPreparation(): void
    {
        $scopes = $this->createMock(LibraryReadScopeProviderInterface::class);
        $scopes->expects(self::exactly(2))->method('forUser')->willReturn(LibraryReadScope::none());
        $inventory = $this->createMock(VideoSubtitleInventoryPort::class);
        $inventory->expects(self::exactly(2))->method('resolve')->willReturn($this->asset(), null);
        $preparation = $this->createStub(SubtitleAssetPreparationPort::class);
        $preparation->method('prepare')->willReturn('/cache/asset.vtt');
        $delivery = new SubtitleAssetDelivery($inventory, $scopes, $this->createStub(StreamAuthPortInterface::class), $preparation);
        $this->expectException(NotFoundHttpException::class);
        $delivery->file(new PublicId(), new Uuid(), 's2', 'revision', 'vtt');
    }

    public function testSidecarAndFontGrantsKeepIndependentAssetRevisionsAndTheSameSourceRevision(): void
    {
        $base = $this->asset();
        $subtitle = new VideoSubtitleAsset(
            $base->source,
            'x' . str_repeat('a', 64),
            'ass',
            'sidecar',
            'sidecar-content',
            sourceRevision: 'video-source',
        );
        $font = new VideoSubtitleAsset(
            $base->source,
            'f8',
            'ttf',
            'font',
            'video-source',
            8,
            sourceRevision: 'video-source',
        );
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('resolve')->willReturnCallback(static fn(PublicId $video, LibraryReadScope $scope, string $key): VideoSubtitleAsset => $key === 'f8' ? $font : $subtitle);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(LibraryReadScope::unrestricted());
        $signer = $this->createStub(StreamAuthPortInterface::class);
        $signer->method('signUrl')->willReturn(['url' => 'signed', 'sig' => 'signature', 'exp' => 100]);
        $preparation = $this->createMock(SubtitleAssetPreparationPort::class);
        $preparation->expects(self::never())->method('prepare');
        $delivery = new SubtitleAssetDelivery($inventory, $scopes, $signer, $preparation);
        $video = new PublicId();
        $principal = new Uuid();
        $subtitleGrant = $delivery->sign($video, $principal, $subtitle->key);
        $fontGrant = $delivery->sign($video, $principal, 'f8');
        self::assertSame('sidecar-content', $subtitleGrant['revision']);
        self::assertSame('video-source', $fontGrant['revision']);
        self::assertSame($subtitleGrant['sourceRevision'], $fontGrant['sourceRevision']);
        self::assertNotSame($subtitleGrant['revision'], $subtitleGrant['sourceRevision']);
    }

    private function asset(): VideoSubtitleAsset
    {
        $source = new VideoSourceMetadata(
            new Uuid(),
            (string) new PublicId(),
            '/library/movie.mkv',
            'movie.mkv',
            6,
            'video/matroska',
            'hash',
            'matroska',
            'h264',
            0,
            [],
            16,
            16,
            24.0,
            10.0,
        );
        return new VideoSubtitleAsset($source, 's2', 'subrip', 'embedded', 'revision', 2);
    }
}

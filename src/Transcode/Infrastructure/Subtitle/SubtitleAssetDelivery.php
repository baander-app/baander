<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Subtitle;

use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use App\Transcode\Application\Port\SubtitleAssetDeliveryPort;
use App\Transcode\Application\Port\SubtitleAssetPreparationPort;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final readonly class SubtitleAssetDelivery implements SubtitleAssetDeliveryPort
{
    public function __construct(
        private VideoSubtitleInventoryPort $inventory,
        private LibraryReadScopeProviderInterface $scopes,
        private StreamAuthPortInterface $signer,
        private SubtitleAssetPreparationPort $preparation,
        private ?PlaybackMediaAccessInterface $access = null,
    ) {}

    public function sign(PublicId $video, Uuid $principal, string $key, ?PublicId $party = null): array
    {
        $asset = $this->resolve($video, $principal, $key, $party);
        $format = self::format($asset);
        $path = '/api/videos/' . $video . '/subtitle-assets/' . $key . '?' . http_build_query([
            'principal' => $principal->toString(),
            'revision' => $asset->revision,
            'format' => $format,
            'party' => $party?->toString(),
        ]);
        return $this->signer->signUrl($path, 3600) + [
            'revision' => $asset->revision,
            'sourceRevision' => $asset->sourceRevision ?? $asset->revision,
            'format' => $format,
            'mimeType' => self::mimeType($asset),
        ];
    }

    public function file(PublicId $video, Uuid $principal, string $key, string $revision, string $format, ?PublicId $party = null): ?array
    {
        $asset = $this->resolve($video, $principal, $key, $party);
        if (!hash_equals($asset->revision, $revision) || $format !== self::format($asset)) {
            throw new NotFoundHttpException('Subtitle asset has changed.');
        }
        try {
            $path = $this->preparation->prepare($asset);
        } catch (\RuntimeException $error) {
            throw new ServiceUnavailableHttpException(5, 'Subtitle preparation is temporarily unavailable.', $error);
        }
        // Preparation may span a rescan or a placement access change.
        $current = $this->resolve($video, $principal, $key, $party);
        if (!hash_equals($revision, $current->revision)) {
            throw new NotFoundHttpException('Subtitle asset has changed.');
        }
        return $path === null ? null : ['path' => $path, 'mimeType' => self::mimeType($asset)];
    }

    private function resolve(PublicId $video, Uuid $principal, string $key, ?PublicId $party): VideoSubtitleAsset
    {
        return $this->inventory->resolve($video, $this->scopes->forUser($principal), $key)
            ?? ($party === null ? null : $this->inventory->resolve($video, $this->partyScope($video, $principal, $party), $key))
            ?? throw new NotFoundHttpException('Subtitle asset is unavailable.');
    }

    /** The libraries the named party's grant opens for the video, once the principal's own showed no asset. */
    private function partyScope(PublicId $video, Uuid $principal, PublicId $party): LibraryReadScope
    {
        try {
            return $this->access?->videoScope($principal, $video, $party) ?? LibraryReadScope::none();
        } catch (PlaybackMediaUnavailable) {
            return LibraryReadScope::none();
        }
    }

    private static function format(VideoSubtitleAsset $asset): string
    {
        if ($asset->sourceKind === 'font') {
            return 'font';
        }
        if (!in_array($asset->codec, ['srt', 'subrip', 'webvtt', 'mov_text', 'text', 'ass', 'ssa'], true)) {
            throw new NotFoundHttpException('This subtitle needs video rendering.');
        }
        return in_array($asset->codec, ['ass', 'ssa'], true) ? 'ass' : 'vtt';
    }

    private static function mimeType(VideoSubtitleAsset $asset): string
    {
        return match (self::format($asset)) {
            'ass' => 'text/x-ssa; charset=utf-8',
            'vtt' => 'text/vtt; charset=utf-8',
            default => $asset->mimeType ?? 'application/octet-stream',
        };
    }
}

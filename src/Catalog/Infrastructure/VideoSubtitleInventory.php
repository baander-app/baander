<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Catalog\Domain\Service\VideoName\SidecarName;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Library\Application\Port\VideoSidecarIndexInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\SubtitleLanguage;
use App\Transcode\Domain\ValueObject\SubtitleTrackInfo;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use InvalidArgumentException;

final readonly class VideoSubtitleInventory implements VideoSubtitleInventoryPort
{
    public function __construct(
        private VideoPortInterface $videos,
        private VideoSidecarIndexInterface $sidecars,
        private LibraryMediaFileResolverInterface $files,
        private SidecarName $names,
    ) {}

    public function tracks(PublicId $id, LibraryReadScope $scope): ?array
    {
        $inventory = $this->inventory($id, $scope);

        return $inventory === null ? null : array_column($inventory, 'track');
    }

    public function resolve(PublicId $id, LibraryReadScope $scope, string $key): ?VideoSubtitleAsset
    {
        $source = $this->videos->getSourceMetadata($id, $scope);
        if ($source === null) {
            return null;
        }
        if (preg_match('/^f(0|[1-9][0-9]*)$/D', $key, $match) === 1) {
            $probe = VideoProbeResult::fromSerialized($this->videos->findByPublicId($id)?->getProbe() ?? []);
            foreach ($probe->fontAttachments as $font) {
                if ($font['index'] === (int) $match[1]) {
                    return new VideoSubtitleAsset(
                        $source, $key, $font['codec'], 'font', $source->hash,
                        streamIndex: $font['index'], mimeType: $font['mimeType'],
                    );
                }
            }

            return null;
        }

        return $this->inventory($id, $scope, $source)[$key]['asset'] ?? null;
    }

    /** @return array<string, array{track: array<string, mixed>, asset: VideoSubtitleAsset}>|null */
    private function inventory(PublicId $id, LibraryReadScope $scope, ?VideoSourceMetadata $source = null): ?array
    {
        $source ??= $this->videos->getSourceMetadata($id, $scope);
        if ($source === null) {
            return null;
        }
        $inventory = [];
        $probe = $this->videos->findByPublicId($id)?->getProbe() ?? [];
        $fonts = VideoProbeResult::fromSerialized($probe)->fontAttachments;
        $fontKeys = array_map(static fn (array $font): string => 'f' . $font['index'], $fonts);
        foreach ($probe['subtitleStreams'] ?? [] as $row) {
            $stream = SubtitleTrackInfo::fromSerialized($row);
            $key = $stream->trackKey();
            $inventory[$key] = [
                'track' => [
                    ...$stream->jsonSerialize(),
                    'language' => SubtitleLanguage::normalize($stream->language),
                    'key' => $key,
                    'sourceKind' => 'embedded',
                    'isText' => $stream->isText(),
                    'fontKeys' => in_array($stream->codec, ['ass', 'ssa'], true) ? $fontKeys : [],
                ],
                'asset' => new VideoSubtitleAsset(
                    $source, $key, $stream->codec, 'embedded', $source->hash, $stream->index,
                    fontKeys: in_array($stream->codec, ['ass', 'ssa'], true) ? $fontKeys : [],
                ),
            ];
        }
        if ($source->libraryId === null || $source->indexedPath === null) {
            return $inventory;
        }
        foreach ($this->sidecars->subtitlesForVideo($source->libraryId, $source->indexedPath) as $row) {
            $parsed = $this->names->subtitleFor($source->indexedPath, $row['path']);
            if ($parsed === null) {
                continue;
            }
            try {
                $this->files->resolve($source->libraryId, $row['path']);
            } catch (InvalidArgumentException) {
                continue;
            }
            $key = 'x' . hash('sha256', $source->libraryId->toString() . '/' . $row['relativePath']);
            $inventory[$key] = [
                'track' => [
                    'key' => $key,
                    'index' => null,
                    'language' => $parsed->language,
                    'title' => '',
                    'codec' => $parsed->codec,
                    'isDefault' => false,
                    'isForced' => $parsed->isForced,
                    'isSdh' => $parsed->isSdh,
                    'isText' => true,
                    'sourceKind' => 'sidecar',
                    'fontKeys' => $parsed->codec === 'ass' ? $fontKeys : [],
                ],
                'asset' => new VideoSubtitleAsset(
                    $source, $key, $parsed->codec, 'sidecar', $row['hash'],
                    libraryId: $source->libraryId, relativePath: $row['relativePath'],
                    fontKeys: $parsed->codec === 'ass' ? $fontKeys : [],
                ),
            ];
        }

        return $inventory;
    }
}

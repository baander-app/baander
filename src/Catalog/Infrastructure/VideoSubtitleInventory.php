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
use App\Transcode\Application\DTO\VideoSubtitleMetadata;
use InvalidArgumentException;

final readonly class VideoSubtitleInventory implements VideoSubtitleInventoryPort
{
    private const int MAX_SIDECAR_BYTES = 16 * 1024 * 1024;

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
        if ($source === null || $source->discTitle !== null) {
            return null;
        }
        if (preg_match('/^f(0|[1-9][0-9]*)$/D', $key, $match) === 1) {
            $sourceObservation = self::fileObservation($source->filePath, $source->hash);
            if ($sourceObservation === null) {
                return null;
            }
            $revision = $sourceObservation['revision'];
            $fonts = VideoSubtitleMetadata::fromSerialized($this->videos->findByPublicId($id)?->getProbe() ?? [])->fonts;
            foreach ($fonts as $font) {
                if ($font['index'] === (int) $match[1]) {
                    return new VideoSubtitleAsset(
                        $source, $key, $font['codec'], 'font', $revision,
                        streamIndex: $font['index'], mimeType: $font['mimeType'],
                        listingRevision: $revision,
                        sourceFingerprint: $sourceObservation['fingerprint'],
                        sourceRevision: $revision,
                    );
                }
            }

            return null;
        }

        return $this->inventory($id, $scope, $source, $key)[$key]['asset'] ?? null;
    }

    /** @return array<string, array{track: array<string, mixed>, asset: VideoSubtitleAsset}>|null */
    private function inventory(
        PublicId $id,
        LibraryReadScope $scope,
        ?VideoSourceMetadata $source = null,
        ?string $selectedKey = null,
    ): ?array
    {
        $source ??= $this->videos->getSourceMetadata($id, $scope);
        if ($source === null) {
            return null;
        }
        // Subtitle extraction and burn-in open the source as a file, so a disc title lists no tracks.
        if ($source->discTitle !== null) {
            return [];
        }
        $sourceObservation = self::fileObservation($source->filePath, $source->hash);
        if ($sourceObservation === null) {
            return null;
        }
        $sourceRevision = $sourceObservation['revision'];
        $inventory = [];
        $probe = $this->videos->findByPublicId($id)?->getProbe() ?? [];
        $metadata = VideoSubtitleMetadata::fromSerialized($probe);
        $fonts = $metadata->fonts;
        $fontKeys = array_map(static fn (array $font): string => 'f' . $font['index'], $fonts);
        foreach ($metadata->tracks as $stream) {
            $key = 's' . $stream['index'];
            $inventory[$key] = [
                'track' => [
                    ...$stream,
                    'language' => SubtitleLanguage::normalize($stream['language']),
                    'key' => $key,
                    'sourceKind' => 'embedded',
                    'listingRevision' => $sourceRevision,
                    'isText' => $stream['isText'],
                    'fontKeys' => in_array($stream['codec'], ['ass', 'ssa'], true) ? $fontKeys : [],
                ],
                'asset' => new VideoSubtitleAsset(
                    $source, $key, $stream['codec'], 'embedded', $sourceRevision, $stream['index'],
                    fontKeys: in_array($stream['codec'], ['ass', 'ssa'], true) ? $fontKeys : [],
                    listingRevision: $sourceRevision,
                    sourceFingerprint: $sourceObservation['fingerprint'],
                    sourceRevision: $sourceRevision,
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
            $key = 'x' . hash('sha256', $source->libraryId->toString() . '/' . $row['relativePath']);
            if ($selectedKey !== null && $selectedKey !== $key) {
                continue;
            }
            try {
                $path = $this->files->resolve($source->libraryId, $row['path']);
            } catch (InvalidArgumentException) {
                continue;
            }
            $sidecarObservation = self::fileObservation($path, $sourceRevision . ':' . $row['hash']);
            if ($sidecarObservation === null) {
                continue;
            }
            $listingRevision = $sidecarObservation['revision'];
            $revision = $listingRevision;
            $digest = null;
            if ($selectedKey !== null) {
                $digest = self::sidecarDigest($path);
                if ($digest === null) {
                    continue;
                }
                $revision = hash('sha256', $listingRevision . ':' . $digest);
            }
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
                    'listingRevision' => $listingRevision,
                    'fontKeys' => $parsed->codec === 'ass' ? $fontKeys : [],
                ],
                'asset' => new VideoSubtitleAsset(
                    $source, $key, $parsed->codec, 'sidecar', $revision,
                    libraryId: $source->libraryId, relativePath: $row['relativePath'],
                    fontKeys: $parsed->codec === 'ass' ? $fontKeys : [],
                    listingRevision: $listingRevision,
                    sourceFingerprint: $sourceObservation['fingerprint'],
                    sidecarContentDigest: $digest,
                    sourceRevision: $sourceRevision,
                    resolvedPath: $path,
                ),
            ];
        }

        return $inventory;
    }

    /** @return array{revision: string, fingerprint: string}|null */
    private static function fileObservation(string $path, string $baseRevision): ?array
    {
        clearstatcache(true, $path);
        $stat = @stat($path);
        if ($stat === false) {
            return null;
        }
        $identity = [
            $stat['dev'],
            $stat['ino'],
            $stat['size'],
            $stat['mtime'],
            $stat['ctime'],
        ];

        $fingerprint = implode(':', $identity);

        return [
            'revision' => hash('sha256', $baseRevision . ':' . $path . ':' . $fingerprint),
            'fingerprint' => $fingerprint,
        ];
    }

    private static function sidecarDigest(string $path): ?string
    {
        // Cap the actual read as well as the metadata check: the file can grow after stat.
        clearstatcache(true, $path);
        $size = @filesize($path);
        if ($size === false || $size > self::MAX_SIDECAR_BYTES) {
            return null;
        }
        $contents = @file_get_contents($path, length: self::MAX_SIDECAR_BYTES + 1);
        if ($contents === false || strlen($contents) > self::MAX_SIDECAR_BYTES) {
            return null;
        }

        return hash('sha256', $contents);
    }
}

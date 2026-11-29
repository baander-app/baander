<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Catalog\Application\Port\VideoPlaybackInformationPort;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Transcode\Application\Port\VideoTimelinePreviewPort;
use App\Media\Application\Port\VideoQualityChoicesPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class VideoPlaybackInformationService implements VideoPlaybackInformationPort
{
    public function __construct(
        private VideoPortInterface $videos,
        private VideoTimelinePreviewPort $previews,
        private VideoQualityChoicesPortInterface $qualityChoices,
        private VideoSubtitleInventoryPort $subtitles,
    ) {
    }

    public function information(PublicId $id, LibraryReadScope $scope): ?array
    {
        $source = $this->videos->getSourceMetadata($id, $scope);
        if ($source === null) {
            return null;
        }
        $probe = $this->videos->findByPublicId($id)?->getProbe() ?? [];
        $audio = [];
        foreach ($probe['audioStreams'] ?? [] as $stream) {
            $audio[] = [
                'index' => $stream['streamIndex'] ?? null,
                'language' => $stream['language'] ?? 'und',
                'title' => $stream['title'] ?? '',
                'codec' => $stream['codec'] ?? 'unknown',
                'channels' => $stream['channels'] ?? 0,
                'isDefault' => $stream['isDefault'] ?? false,
            ];
        }
        $subtitles = $this->subtitles->tracks($id, $scope) ?? [];

        return [
            'qualityChoices' => $this->qualityChoices->choices($source->width, $source->height),
            'audioTracks' => $audio,
            'subtitleTracks' => $subtitles,
            'chapters' => $probe['chapters'] ?? [],
            'preview' => $this->previews->describe($source),
        ];
    }

    public function image(PublicId $id, LibraryReadScope $scope): ?string
    {
        $source = $this->videos->getSourceMetadata($id, $scope);

        return $source === null ? null : $this->previews->image($source);
    }
}

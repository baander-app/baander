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
        foreach ($probe['audioStreams'] ?? [] as $ordinal => $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $index = is_int($stream['streamIndex'] ?? null) ? $stream['streamIndex'] : null;
            $title = is_string($stream['title'] ?? null) ? $stream['title'] : '';
            $audio[] = [
                'key' => 'a' . ($index ?? $ordinal),
                'index' => $index,
                'language' => $stream['language'] ?? 'und',
                'title' => $title,
                'codec' => $stream['codec'] ?? 'unknown',
                'channels' => $stream['channels'] ?? 0,
                'isDefault' => $stream['isDefault'] ?? false,
                'isCommentary' => self::commentary($stream, $title),
            ];
        }
        $subtitles = $this->subtitles->tracks($id, $scope) ?? [];

        return [
            'qualityChoices' => $this->qualityChoices->choices($source->width, $source->height, $source->sampleAspectRatio),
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

    /** @param array<string, mixed> $stream */
    private static function commentary(array $stream, string $title): bool
    {
        if (array_key_exists('isCommentary', $stream)) {
            return (bool) $stream['isCommentary'];
        }
        if (array_key_exists('commentary', $stream)) {
            return (bool) $stream['commentary'];
        }
        if (is_array($stream['disposition'] ?? null) && array_key_exists('comment', $stream['disposition'])) {
            return (bool) $stream['disposition']['comment'];
        }
        if (array_key_exists('comment', $stream)) {
            return (bool) $stream['comment'];
        }
        return str_contains(strtolower($title), 'commentary');
    }
}

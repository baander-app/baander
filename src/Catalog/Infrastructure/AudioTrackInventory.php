<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Catalog\Application\Port\AudioTrackInventoryPort;
use App\Catalog\Application\Port\VideoPlaybackInformationPort;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final readonly class AudioTrackInventory implements AudioTrackInventoryPort
{
    public function __construct(private VideoPlaybackInformationPort $information)
    {
    }

    public function tracks(PublicId $id, LibraryReadScope $scope): ?array
    {
        $information = $this->information->information($id, $scope);
        if ($information === null) {
            return null;
        }
        $tracks = [];
        foreach ($information['audioTracks'] ?? [] as $ordinal => $track) {
            if (!is_array($track)) {
                continue;
            }
            $index = is_int($track['index'] ?? null) ? $track['index'] : null;
            $title = is_string($track['title'] ?? null) ? $track['title'] : '';
            $tracks[] = [
                'key' => is_string($track['key'] ?? null) ? $track['key'] : 'a' . ($index ?? $ordinal),
                'index' => $index,
                'language' => is_string($track['language'] ?? null) ? $track['language'] : 'und',
                'title' => $title,
                'codec' => is_string($track['codec'] ?? null) ? $track['codec'] : 'unknown',
                'channels' => (int) ($track['channels'] ?? 0),
                'isDefault' => (bool) ($track['isDefault'] ?? false),
                'isCommentary' => self::commentary($track, $title),
            ];
        }
        return $tracks;
    }

    /** @param array<string, mixed> $track */
    private static function commentary(array $track, string $title): bool
    {
        if (array_key_exists('isCommentary', $track)) {
            return (bool) $track['isCommentary'];
        }
        if (array_key_exists('commentary', $track)) {
            return (bool) $track['commentary'];
        }
        if (is_array($track['disposition'] ?? null) && array_key_exists('comment', $track['disposition'])) {
            return (bool) $track['disposition']['comment'];
        }
        if (array_key_exists('comment', $track)) {
            return (bool) $track['comment'];
        }
        return str_contains(strtolower($title), 'commentary');
    }
}

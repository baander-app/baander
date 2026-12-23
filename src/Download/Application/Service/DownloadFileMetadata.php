<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Catalog\Application\Port\VideoTitleReadInterface;
use App\Media\Application\Port\ImagePortInterface;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\StoragePortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\OfflineFileMetadata;

/**
 * What a member's converted file says about its title, as the member's libraries name it now. The
 * cover is the movie's or the series' poster where this server stores it in a format MP4 or its cover
 * conversion takes; a poster only a provider serves gives none.
 */
final readonly class DownloadFileMetadata
{
    private const string STORED_IMAGE = '~^/api/images/(' . PublicId::PATTERN . ')/file$~D';

    private const array COVER_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private VideoTitleReadInterface $titles,
        private MediaReadScopeProviderInterface $scopes,
        private ImagePortInterface $images,
        private StoragePortInterface $storage,
    ) {
    }

    public function of(Uuid $member, Uuid $video): OfflineFileMetadata
    {
        $title = $this->titles->titleOf($video, $this->scopes->forUser($member)->getLibraries());

        return $title === null ? new OfflineFileMetadata() : new OfflineFileMetadata(
            $title->title,
            $title->date,
            $title->series,
            $title->seasonNumber,
            $title->episodeNumber,
            $title->posterUrl === null ? null : $this->storedImage($title->posterUrl),
        );
    }

    private function storedImage(string $url): ?string
    {
        $image = preg_match(self::STORED_IMAGE, $url, $match) === 1 ? $this->images->findByPublicId(PublicId::fromString($match[1])) : null;
        if ($image === null || !in_array($image->getMimeType(), self::COVER_TYPES, true)) {
            return null;
        }
        $path = $this->storage->resolve($image->getPath());

        return is_file($path) ? $path : null;
    }
}

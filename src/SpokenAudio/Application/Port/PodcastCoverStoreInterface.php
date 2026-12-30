<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** Which images the episodes and shows of a library share. */
interface PodcastCoverStoreInterface
{
    /**
     * The pictures of a show's episodes that no image shows yet.
     *
     * @return array<string, string> the path of an episode that is there, by the digest of its picture
     */
    public function findPicturesWithoutImage(Uuid $showId): array;

    /** The image of a picture that the show or one of its episodes shows. */
    public function findImage(Uuid $showId, string $hash): ?Uuid;

    /** @return int how many episodes with this picture and without an image show this one now */
    public function showInEpisodes(Uuid $showId, string $hash, Uuid $imageId): int;

    /**
     * @param list<Uuid> $imageIds
     *
     * @return list<Uuid> those that no episode and no show shows
     */
    public function findUnused(array $imageIds): array;
}

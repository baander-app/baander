<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\BesideEpisode;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;

/** Reads the files that download and media center programs write beside the episodes of a podcast. */
interface PodcastSidecarsInterface
{
    /** What `podcast.nfo`, `tvshow.nfo` or `album.nfo` says of the show in the folder. */
    public function describeShow(Uuid $libraryId, string $folder): ShowFacts;

    /** The bytes of `folder`, `cover` or `poster`, a JPEG, PNG or WebP picture. */
    public function showPicture(Uuid $libraryId, string $folder): ?string;

    /**
     * What the `.info.json`, the `.nfo` and the picture with the name of each audio file say, in this order.
     *
     * @param list<string> $audioPaths
     *
     * @return array<string, BesideEpisode> by path, of every given one
     */
    public function besideEpisodes(Uuid $libraryId, array $audioPaths): array;

    /** The bytes of the picture that has the name of the audio file. */
    public function episodePicture(Uuid $libraryId, string $audioPath): ?string;
}

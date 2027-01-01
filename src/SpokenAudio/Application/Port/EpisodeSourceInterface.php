<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\SpokenAudio\Application\DTO\EpisodeToFetch;
use App\SpokenAudio\Application\DTO\FetchedPart;
use App\SpokenAudio\Application\Exception\FileRefusedException;

/** The publishers' servers, from which the files of episodes come. */
interface EpisodeSourceInterface
{
    /**
     * Fetches a file, or goes on with one of which a part is there.
     *
     * @param string              $path       where the part lies
     * @param \Closure(int): void $onProgress gets the bytes that are there, about once a second
     *
     * @throws FileRefusedException
     */
    public function fetch(EpisodeToFetch $turn, string $path, int $maxBytes, float $seconds, \Closure $onProgress): FetchedPart;
}

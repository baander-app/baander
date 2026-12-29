<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

final readonly class GroupedEpisode
{
    /** @param EpisodeName $name with the season of the folder when the file's name states none */
    public function __construct(
        public SpokenAudioFile $file,
        public EpisodeName $name,
    ) {}
}

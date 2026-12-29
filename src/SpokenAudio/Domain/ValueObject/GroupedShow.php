<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

final readonly class GroupedShow
{
    /**
     * @param string                         $folder   the folder of the show, above those of its seasons
     * @param ?string                        $title    the folder's name; null in the library's own folder
     * @param non-empty-list<GroupedEpisode> $episodes oldest first
     */
    public function __construct(
        public string $folder,
        public ?string $title,
        public array $episodes,
    ) {}
}

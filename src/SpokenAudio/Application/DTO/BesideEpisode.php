<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;

/** What the files say that lie beside an episode and have its name. */
final readonly class BesideEpisode
{
    /** @param ?string $coverHash digest of the picture, when it can be a cover */
    public function __construct(
        public EpisodeFacts $facts = new EpisodeFacts(),
        public ?string $coverHash = null,
    ) {}
}

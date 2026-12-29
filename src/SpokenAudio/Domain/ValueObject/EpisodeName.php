<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

use DateTimeImmutable;

/** What the name of an episode's file says of it. */
final readonly class EpisodeName
{
    /** @param ?DateTimeImmutable $date midnight UTC of the day that the name states */
    public function __construct(
        public string $title,
        public ?DateTimeImmutable $date = null,
        public ?int $season = null,
        public ?int $number = null,
    ) {}

    public function inSeason(?int $season): self
    {
        return clone($this, ['season' => $this->season ?? $season]);
    }
}

<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** What a show had before its new episodes are filed. */
final readonly class ShowBeforeFiling
{
    /** @param DateTimeImmutable $newest when its newest episode came out */
    public function __construct(
        public Uuid $show,
        public DateTimeImmutable $newest,
        public DateTimeImmutable $begun,
    ) {}

    /** Whether the entry is an episode that the show did not have, and no old one. */
    public function isNews(FiledEntry $entry): bool
    {
        $date = $entry->entry->facts->date;

        return $entry->episode === null && ($date === null || $date->at >= $this->newest);
    }
}

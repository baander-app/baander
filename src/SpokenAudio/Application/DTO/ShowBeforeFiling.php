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
}

<?php

declare(strict_types=1);

namespace App\Reading\Application\DTO;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** A title whose language is to be found in the words of its pages. */
final readonly class TitleToRead
{
    /** @param DateTimeImmutable $changedAt the last change of its issues and files with words when it was chosen */
    public function __construct(
        public Uuid $id,
        public DateTimeImmutable $changedAt,
    ) {
    }
}

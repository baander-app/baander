<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\ListeningPlace;
use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;
use DateTimeImmutable;

/** Where a member stands in a book. Without a place the book opens at its beginning. */
final readonly class ListeningState
{
    /**
     * @param ?ListeningPlace    $place     among the files that play now, with the public ID of the file
     * @param ?ListeningSpeed    $speed     null while the member's default speed holds
     * @param ?DateTimeImmutable $updatedAt the time of the newest report
     */
    public function __construct(
        public ?ListeningPlace $place = null,
        public ?DateTimeImmutable $finishedAt = null,
        public ?ListeningSpeed $speed = null,
        public ?DateTimeImmutable $updatedAt = null,
    ) {}
}

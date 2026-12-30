<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;

final readonly class ReportEpisodePositionCommand
{
    /**
     * @param PublicId $file   the ID of the episode, as a player names its file
     * @param int      $offset in milliseconds from its beginning
     */
    public function __construct(
        public Uuid $member,
        public PublicId $episode,
        public LibraryReadScope $scope,
        public PublicId $file,
        public int $offset,
        public DateTimeImmutable $observedAt,
    ) {}
}

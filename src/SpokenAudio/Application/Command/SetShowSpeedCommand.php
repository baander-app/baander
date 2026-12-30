<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** Sets how fast the episodes of a show play for a member. */
final readonly class SetShowSpeedCommand
{
    /** @param ?float $speed null follows the member's default again */
    public function __construct(
        public Uuid $member,
        public PublicId $show,
        public LibraryReadScope $scope,
        public ?float $speed,
    ) {}
}

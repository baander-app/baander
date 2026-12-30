<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** Lists the episodes of a show the oldest or the newest first for a member. */
final readonly class SetShowOrderCommand
{
    public function __construct(
        public Uuid $member,
        public PublicId $show,
        public LibraryReadScope $scope,
        public bool $oldestFirst,
    ) {}
}

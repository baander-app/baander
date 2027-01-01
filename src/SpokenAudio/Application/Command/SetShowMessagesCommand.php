<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** Turns the messages about new episodes of a show on or off for a member. */
final readonly class SetShowMessagesCommand
{
    public function __construct(
        public Uuid $member,
        public PublicId $show,
        public LibraryReadScope $scope,
        public bool $notify,
    ) {}
}

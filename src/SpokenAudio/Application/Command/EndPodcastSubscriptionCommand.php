<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** Removes a show that came from a feed, with its episodes, their files and everybody's places in them. */
final readonly class EndPodcastSubscriptionCommand
{
    public function __construct(
        public Uuid $member,
        public LibraryReadScope $scope,
        public PublicId $show,
        public bool $isAdministrator,
    ) {}
}

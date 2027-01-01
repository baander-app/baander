<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\DTO\PodcastLibrary;
use App\SpokenAudio\Application\Query\Subscription;
use App\SpokenAudio\Application\Query\Subscriptions;

interface SubscriptionsInterface
{
    /** @return ?PodcastLibrary null for one that the member cannot open, and for one of something else */
    public function findLibrary(PublicId $library, LibraryReadScope $scope): ?PodcastLibrary;

    public function of(Uuid $member, LibraryReadScope $scope): Subscriptions;

    /** For administrators. @return ?Subscription null for a show from a folder */
    public function ofShow(PublicId $show): ?Subscription;
}

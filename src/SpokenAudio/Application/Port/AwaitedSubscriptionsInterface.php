<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\AwaitedSubscription;
use App\SpokenAudio\Application\DTO\BroughtPodcast;
use App\SpokenAudio\Domain\ValueObject\AwaitedState;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use DateTimeImmutable;

/** The podcasts of lists that the server subscribes to, one after the other. Everything but due() and isDue() runs behind the locks on the member and their subscriptions. */
interface AwaitedSubscriptionsInterface
{
    /** Tries after which an address that nothing answers at, or that ends the work, is refused. */
    public const int MOST_TRIES = 3;

    /**
     * @param list<string> $digests
     *
     * @return list<string> those of them that the library has a podcast of
     */
    public function known(Uuid $library, array $digests): array;

    /**
     * How many the member awaits or was refused.
     *
     * @param list<string> $digests are not counted for this library
     */
    public function countBeside(Uuid $member, Uuid $library, array $digests): int;

    /**
     * Adds those of a list. One that was refused before gets new tries, and one that waits already stays as it is.
     *
     * @param list<BroughtPodcast> $podcasts each address once
     */
    public function add(Uuid $member, Uuid $library, array $podcasts, DateTimeImmutable $now): void;

    /** @param list<string> $digests */
    public function drop(Uuid $member, Uuid $library, array $digests): void;

    /** Counts a try of the next one, which comes again in a while unless the caller ends it. Null when none is due. */
    public function take(Uuid $member, DateTimeImmutable $now): ?AwaitedSubscription;

    public function isDue(Uuid $member, DateTimeImmutable $now): bool;

    public function end(AwaitedSubscription $awaited): void;

    public function refuse(AwaitedSubscription $awaited, FeedRefusal|SubscriptionRefusal $reason): void;

    /** @param ?Uuid $library null for all that the member awaits */
    public function refuseWaiting(Uuid $member, ?Uuid $library, SubscriptionRefusal $reason): void;

    public function remove(Uuid $member, AwaitedState $state): void;

    /** @return list<Uuid> the members who have one that is due */
    public function due(DateTimeImmutable $now): array;
}

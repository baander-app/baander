<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

/** What a member who wants to subscribe needs to know. */
final readonly class Subscriptions
{
    /**
     * @param array<string, string> $libraries     the names of the libraries that take podcasts from feeds and that the member can open, by public ID
     * @param list<Subscription>    $subscriptions the member's own, by title
     * @param int                   $waiting       the podcasts of the member's lists that the server has still to ask for
     * @param list<RefusedPodcast>  $refused       those that could not be added, in the order of the lists
     */
    public function __construct(
        public bool $maySubscribe,
        public array $libraries,
        public array $subscriptions,
        public int $waiting,
        public array $refused,
    ) {}
}

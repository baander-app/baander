<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

/** What a member who wants to subscribe needs to know. */
final readonly class Subscriptions
{
    /**
     * @param array<string, string> $libraries     the names of the libraries that take podcasts from feeds and that the member can open, by public ID
     * @param list<Subscription>    $subscriptions the member's own, by title
     */
    public function __construct(
        public bool $maySubscribe,
        public array $libraries,
        public array $subscriptions,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\SpokenAudio\Application\DTO\ListedPodcast;
use App\SpokenAudio\Application\Exception\SubscriptionRefusedException;

/** The file in which podcast programs hand their subscriptions to each other. */
interface PodcastListFormatInterface
{
    /**
     * @return non-empty-list<ListedPodcast> in the order of the list, without its groups
     *
     * @throws SubscriptionRefusedException for anything but a list with an address in it, and for a list that is too long
     */
    public function read(#[\SensitiveParameter] string $file): array;

    /** @param list<ListedPodcast> $podcasts */
    public function write(array $podcasts): string;
}

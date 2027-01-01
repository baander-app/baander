<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\NewestEpisode;
use App\SpokenAudio\Application\DTO\ShowBeforeFiling;
use DateTimeImmutable;

/** Counts the episodes that members can play. The others have the day of their file, which says nothing of the episode. */
interface EpisodeNewsStoreInterface
{
    /**
     * A day that is still to come is a mistake in a file, and would stand before all episodes until then.
     *
     * @return ?DateTimeImmutable when the newest episode came out, null for a show without one
     */
    public function newest(Uuid $show, DateTimeImmutable $now): ?DateTimeImmutable;

    /** The episodes that were filed since and did not come out before the newest one of then. Many have a day and no time. */
    public function since(ShowBeforeFiling $before): ?NewestEpisode;

    /** @return list<Uuid> the members who want to be told about the show, whether they can open it or not */
    public function listeners(Uuid $show): array;
}

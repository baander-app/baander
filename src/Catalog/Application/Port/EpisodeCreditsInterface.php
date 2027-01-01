<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Domain\Model\TvSeries;
use DateTimeImmutable;

/** Writes the credits of a matched series' episodes after the match itself, which a long series would hold up for a minute. */
interface EpisodeCreditsInterface
{
    /**
     * Notes inside the transaction of a match that the credits are missing. When nobody writes them, the recovery of
     * the match queue refreshes the series.
     *
     * @param list<PersonCreditTargetInput> $episodes
     *
     * @return ?DateTimeImmutable when the recovery takes them over; write() needs it
     */
    public function announce(TvSeries $series, array $episodes): ?DateTimeImmutable;

    /**
     * Writes them in transactions of their own, as long as nobody has announced others or taken these over. What fails is
     * left to the recovery.
     *
     * @param list<PersonCreditTargetInput> $episodes
     * @param ?DateTimeImmutable            $announced the answer of announce()
     *
     * @return bool whether credits changed, for which the profiles of people are due
     */
    public function write(TvSeries $series, array $episodes, ?DateTimeImmutable $announced): bool;
}

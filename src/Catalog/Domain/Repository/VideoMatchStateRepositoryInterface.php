<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Repository;

use App\Catalog\Domain\Model\VideoMatchState;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

interface VideoMatchStateRepositoryInterface
{
    public function findBySeries(Uuid $seriesId): ?VideoMatchState;

    public function findByMovie(Uuid $movieId): ?VideoMatchState;

    public function requestSeries(Uuid $seriesId, string $source, DateTimeImmutable $dueAt): bool;

    public function requestMovie(Uuid $movieId, string $source, DateTimeImmutable $dueAt): bool;

    public function markAwaitingSeries(Uuid $seriesId, string $source, DateTimeImmutable $dueAt): bool;

    public function markAwaitingMovie(Uuid $movieId, string $source, DateTimeImmutable $dueAt): bool;

    public function recordAdminSeriesMatched(Uuid $seriesId, DateTimeImmutable $checkedAt): void;

    public function recordAdminMovieMatched(Uuid $movieId, DateTimeImmutable $checkedAt): void;

    public function cancelSeriesRematch(Uuid $seriesId, DateTimeImmutable $checkedAt, bool $matched = true): ?VideoMatchState;

    public function cancelMovieRematch(Uuid $movieId, DateTimeImmutable $checkedAt, bool $matched = true): ?VideoMatchState;

    /** @param int<1, max> $leaseSeconds */
    public function claimOldestDueRequest(DateTimeImmutable $now, Uuid $claimId, int $leaseSeconds): ?VideoMatchState;

    /** Locks the live claim inside the transaction that applies its provider answer. */
    public function lockClaimForApply(Uuid $stateId, Uuid $claimId): ?VideoMatchState;

    public function completeClaim(Uuid $stateId, Uuid $claimId, DateTimeImmutable $checkedAt): ?VideoMatchState;

    public function markClaimedForReview(Uuid $stateId, Uuid $claimId, string $reason, ?int $bestScore, DateTimeImmutable $checkedAt): ?VideoMatchState;

    public function markClaimedAwaitingProvider(Uuid $stateId, Uuid $claimId, DateTimeImmutable $checkedAt): ?VideoMatchState;

    public function postponeClaimedRequest(Uuid $stateId, Uuid $claimId, DateTimeImmutable $dueAt, ?string $reason = null): ?VideoMatchState;

    public function releaseClaim(Uuid $stateId, Uuid $claimId): ?VideoMatchState;

    public function nextRequestDueAt(): ?DateTimeImmutable;

    /** Notes from when on the credits of the series' episodes count as left behind, or that none are missing. */
    public function awaitEpisodeCredits(Uuid $seriesId, ?DateTimeImmutable $dueAt): void;

    /** Whether that is still the note about the credits of the series' episodes. */
    public function isAwaitingEpisodeCredits(Uuid $seriesId, DateTimeImmutable $dueAt): bool;

    /** Takes the note back, because the provider has no entry for the credits. The note of another match stays. */
    public function giveUpEpisodeCredits(Uuid $seriesId, string $provider, string $entryId): void;

    /**
     * The matched series whose episodes' credits were left behind, each of them to one caller. One that does not get them
     * either comes again after an hour, and then after as long as the match is old, at most a week.
     *
     * @return list<Uuid>
     */
    public function claimSeriesWithoutEpisodeCredits(DateTimeImmutable $now): array;

    /** @param int<1, max> $limit
     * @return list<VideoMatchState>
     */
    public function awaitingProviders(int $limit, ?Uuid $afterId = null): array;
}

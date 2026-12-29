<?php

declare(strict_types=1);

namespace App\Recommendation\Domain\Repository;

use App\Recommendation\Domain\Model\Recommendation;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;

interface RecommendationRepositoryInterface
{
    public function save(Recommendation $recommendation): void;

    /**
     * @param Recommendation[] $recommendations
     */
    public function saveMany(array $recommendations): void;

    /**
     * Stores the recommendation unless a stored row has its source, target, name and user,
     * whoever wrote that row; the stored row stays as it is. A row under the same key that
     * another transaction is still writing counts as stored once that transaction commits.
     *
     * @return bool whether the recommendation was stored
     */
    public function insertUnlessStored(Recommendation $recommendation): bool;

    /**
     * Makes the user's member-written recommendations take turns until the caller's transaction
     * ends, and makes a deletion of the user wait before it locks anything. Requires an open transaction.
     */
    public function lockMemberRecommendations(Uuid $userId): void;

    /**
     * Keeps the recommendation's source and target from being deleted or merged until the caller's
     * transaction ends. A merge that comes later finds the recommendation once it is stored and
     * moves it. Call it before the insert, which holds the recommendation's key.
     *
     * @return bool false when one of the two no longer exists
     *
     * @throws \LogicException outside a transaction
     */
    public function holdItems(Recommendation $recommendation): bool;

    /** The number of rows the user wrote as a member, as committed when the statement runs. */
    public function countWrittenByMember(Uuid $userId): int;

    /**
     * Deletes the rows the user wrote as a member whose source or target no longer exists. No
     * listing shows them, so the user cannot delete them.
     *
     * @return int the rows deleted
     */
    public function deleteMemberRowsOfMissingItems(Uuid $userId): int;

    public function findByUuid(Uuid $uuid): ?Recommendation;

    public function findByPublicId(PublicId $publicId): ?Recommendation;

    /**
     * Get recommendations for a given source entity, best score first: the viewer's rows and the
     * rows that belong to no user, or every user's rows when the viewer is null.
     *
     * @return Recommendation[]
     */
    public function findBySource(string $sourceType, string $sourceId, ?Uuid $viewerId, string $name = 'default', int $limit = 100): array;

    /**
     * Get recommendations targeting a specific entity (e.g., songs recommended for a song), best
     * score first: the viewer's rows and the rows that belong to no user, or every user's rows
     * when the viewer is null.
     *
     * @return Recommendation[]
     */
    public function findTargeting(string $targetType, string $targetId, ?Uuid $viewerId, int $limit = 100): array;

    /**
     * The best rows of each reason, source by source: the sources of the rows the member wrote and the
     * song played last from each album take turns, and songs of the albums added last fill the rest.
     * A source shows the first row of each reason, then the second of each.
     *
     * Rows whose source or target no longer exists take no place.
     *
     * @param bool $administrator whether songs of every library count, not only of those the member may open
     *
     * @return list<Recommendation>
     */
    public function findForUser(Uuid $userId, int $limit = 50, bool $administrator = false): array;

    /**
     * Deletes the source's rows the actor wrote as a member, or every row of the source when no
     * actor is given.
     */
    public function deleteBySource(string $sourceType, string $sourceId, ?Uuid $actorId = null): void;

    /**
     * Deletes the source's generator rows that a run writes anew: those of the user, and those of
     * no user under the shared names. Member rows stay.
     *
     * @param list<string> $sharedNames
     */
    public function deleteGeneratedBySource(string $sourceType, string $sourceId, ?Uuid $userId, array $sharedNames): void;

    /**
     * Deletes the generator's rows from or to the songs, whoever they are for.
     *
     * @param list<string> $songs
     */
    public function deleteGeneratedOfSongs(array $songs): void;

    public function delete(Recommendation $recommendation): void;
}

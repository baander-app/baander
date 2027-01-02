<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Activity\Application\Port\ArtistActivityMergePortInterface;
use App\Catalog\Application\Port\ArtistMergePortInterface;
use App\Catalog\Application\Port\ArtistRemoval;
use App\Catalog\Domain\ValueObject\ArtistRole;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistAlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistSongEntity;
use App\Catalog\Infrastructure\Doctrine\ImportIdentity\PersonWriteLock;
use App\Catalog\Infrastructure\Doctrine\ManagedHolders;
use App\Catalog\Infrastructure\Doctrine\Repository\PersonArtistLinkRepository;
use App\Recommendation\Application\Port\ArtistRecommendationMergePortInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Merges and removes artists through DQL statements on the caller's connection and transaction,
 * and keeps the unit of work in step with what they changed: the database deletes a removed
 * artist's credits with it and clears its reference from images and play history, so the entities
 * this manager holds for those rows are released or read again before anything flushes.
 */
final readonly class ArtistMergeService implements ArtistMergePortInterface
{
    /** Each credit entity, by the association naming the song or album it credits. */
    private const array CREDITS = [ArtistSongEntity::class => 'song', ArtistAlbumEntity::class => 'album'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ArtistActivityMergePortInterface $activities,
        private ArtistRecommendationMergePortInterface $recommendations,
        private ?PersonArtistLinkRepository $personLinks = null,
    ) {
    }

    #[\Override]
    public function lockInIdOrder(array $artistIds): void
    {
        $this->assertTransaction();
        $this->lockRows($artistIds, 'FOR NO KEY UPDATE');
    }

    #[\Override]
    public function lockUncredited(array $artistIds): array
    {
        $this->assertTransaction();
        $locked = $this->lockRows($this->withoutCredit($artistIds), 'FOR UPDATE')
            |> array_keys(...)
            |> (static fn (array $ids): array => array_map(Uuid::fromString(...), $ids));

        // Under READ COMMITTED, statements of their own after the lock see the credits committed while it waited.
        return $this->withoutCredit($locked);
    }

    #[\Override]
    public function lockMemberRows(array $artistIds): void
    {
        $this->assertTransaction();
        $this->activities->lock($artistIds);
        $this->recommendations->lock($artistIds);
    }

    #[\Override]
    #[\NoDiscard]
    public function merge(Uuid $sourceId, Uuid $targetId): ArtistRemoval
    {
        $this->assertTransaction();
        if ($sourceId->equals($targetId)) {
            throw new \LogicException('An artist cannot be merged into itself.');
        }
        // The statements below act on the database, so the unit of work's pending changes go first.
        $this->entityManager->flush();
        $covers = $this->lockRows([$sourceId, $targetId], 'FOR NO KEY UPDATE');
        foreach ([$sourceId, $targetId] as $artistId) {
            if (!array_key_exists($artistId->toString(), $covers)) {
                throw self::notFound($artistId);
            }
        }
        $sourceCover = $covers[$sourceId->toString()];
        $this->lockRows([$sourceId], 'FOR UPDATE');
        // First the member's rows, which an account deletion locks in this order.
        $this->activities->merge($sourceId, $targetId);
        $this->recommendations->merge($sourceId, $targetId);
        $this->personLinks?->beforeArtistMerge($sourceId, $targetId);
        // A match merges artists that it left without one.
        if ($this->withoutCredit([$sourceId]) === []) {
            foreach (self::CREDITS as $link => $item) {
                $this->moveCredits($link, $item, $sourceId, $targetId);
            }
        }
        $coverTaken = $sourceCover !== null && $covers[$targetId->toString()] === null && $this->giveCover($targetId, $sourceCover);

        $this->deleteArtist($sourceId, $targetId);
        if ($coverTaken) {
            $this->reread($targetId);
        }

        return new ArtistRemoval($sourceCover === null || $coverTaken ? [] : [$sourceCover]);
    }

    #[\Override]
    #[\NoDiscard]
    public function remove(Uuid $artistId): ArtistRemoval
    {
        $this->assertTransaction();
        $this->entityManager->flush();
        $covers = $this->lockRows([$artistId], 'FOR UPDATE');
        if ($covers === []) {
            throw self::notFound($artistId);
        }

        $this->lockMemberRows([$artistId]);
        $this->recommendations->remove($artistId);
        $this->deleteArtist($artistId, null);

        return new ArtistRemoval(array_filter($covers) |> array_values(...));
    }

    private function assertTransaction(): void
    {
        // Outside a transaction each statement would commit on its own, and the row locks would end with it.
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Merge, remove or lock artists inside the transaction that holds their locks.');
        }
    }

    /**
     * Locks the rows in ID order and reads their covers. SQL because DQL has no FOR NO KEY UPDATE.
     *
     * @param list<Uuid>                       $artistIds
     * @param 'FOR NO KEY UPDATE'|'FOR UPDATE' $strength
     *
     * @return array<string, ?Uuid> the cover of each artist that exists, by ID
     */
    private function lockRows(array $artistIds, string $strength): array
    {
        if ($artistIds === []) {
            return [];
        }
        $connection = $this->entityManager->getConnection();
        // A merge changes the persons that the artists are, and would otherwise wait for an administrator's change of
        // persons while it holds the artists.
        PersonWriteLock::shared($connection);

        /** @var array<string, ?string> $covers */
        $covers = $connection->fetchAllKeyValue(
            'SELECT id, cover_image_id FROM artists WHERE id IN (:ids) ORDER BY id ' . $strength,
            ['ids' => array_map(static fn (Uuid $id): string => $id->toString(), $artistIds)],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_map(static fn (?string $cover): ?Uuid => $cover === null ? null : Uuid::fromString($cover), $covers);
    }

    /**
     * @param list<Uuid> $artistIds
     *
     * @return list<Uuid> the artists among them that no song and no album credits
     */
    private function withoutCredit(array $artistIds): array
    {
        foreach (array_keys(self::CREDITS) as $link) {
            if ($artistIds === []) {
                return [];
            }
            $credited = $this->entityManager
                ->createQuery('SELECT DISTINCT IDENTITY(credit.artist) FROM ' . $link . ' credit WHERE credit.artist IN (:ids)')
                ->setParameter('ids', array_map(static fn (Uuid $id): string => $id->toString(), $artistIds))
                ->getSingleColumnResult()
                |> (static fn (array $ids): array => array_map(strval(...), $ids));
            $artistIds = array_filter($artistIds, static fn (Uuid $id): bool => !in_array($id->toString(), $credited, true)) |> array_values(...);
        }

        return $artistIds;
    }

    /**
     * Moves the source's credits of one kind to the target. Credits the target already holds for
     * the same song or album and role are dropped. Where one artist is primary and the other
     * featured on a song or album, the featured credit is dropped, so the target ends primary
     * under the primary credit's name, the artist text the song or album shows.
     *
     * @param class-string<ArtistSongEntity|ArtistAlbumEntity> $link
     * @param 'song'|'album'                                   $item
     */
    private function moveCredits(string $link, string $item, Uuid $sourceId, Uuid $targetId): void
    {
        $this->execute(
            "DELETE {$link} credit WHERE credit.artist = :source AND EXISTS (SELECT kept.id FROM {$link} kept"
            . " WHERE kept.artist = :target AND kept.{$item} = credit.{$item}"
            . ' AND (kept.role = credit.role OR (kept.role IS NULL AND credit.role IS NULL)))',
            ['source' => $sourceId, 'target' => $targetId],
        );
        $this->execute(
            "DELETE {$link} credit WHERE credit.artist IN (:pair) AND credit.role = :featured AND EXISTS (SELECT kept.id FROM {$link} kept"
            . " WHERE kept.artist IN (:pair) AND kept.artist <> credit.artist AND kept.{$item} = credit.{$item} AND kept.role = :primary)",
            [
                'pair' => [$sourceId->toString(), $targetId->toString()],
                'featured' => ArtistRole::Featured->value,
                'primary' => ArtistRole::Primary->value,
            ],
        );
        $this->execute(
            "UPDATE {$link} credit SET credit.artist = :target WHERE credit.artist = :source",
            ['source' => $sourceId, 'target' => $targetId],
        );
    }

    /** Gives the target the cover unless it took one since the read; the target's row is locked, so it has not. */
    private function giveCover(Uuid $targetId, Uuid $coverId): bool
    {
        return $this->execute(
            'UPDATE ' . ArtistEntity::class . ' artist SET artist.coverImage = :cover, artist.updatedAt = CURRENT_TIMESTAMP()'
            . ' WHERE artist.id = :target AND artist.coverImage IS NULL',
            ['cover' => $coverId, 'target' => $targetId],
        ) === 1;
    }

    /**
     * Deletes the artist's row, last. The credits this manager holds for it or for the surviving
     * artist no longer match their rows, and the database deletes the artist's credits with it, so
     * they leave the unit of work; nothing refers to a credit entity. Another entity holding the
     * artist is released when the database deletes it too, and otherwise read again after the
     * delete, which cleared or moved its reference. The artist leaves the unit of work only once
     * nothing managed holds it, or the next flush that writes anything would refuse it as new.
     */
    private function deleteArtist(Uuid $artistId, ?Uuid $survivorId): void
    {
        [$artistId, $survivorId] |> array_filter(...) |> $this->detachCredits(...);
        $artist = $this->managedArtist($artistId);
        $stale = $artist === null ? [] : ManagedHolders::release($this->entityManager, $artist);

        $deleted = $this->execute('DELETE ' . ArtistEntity::class . ' artist WHERE artist.id = :id', ['id' => $artistId]);
        if ($deleted !== 1) {
            throw new \LogicException('Artist "' . $artistId->toString() . '" was deleted while its row was locked.');
        }

        foreach ($stale as $holder) {
            $this->entityManager->refresh($holder);
        }
    }

    /** @param list<Uuid> $artistIds */
    private function detachCredits(array $artistIds): void
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        foreach (self::CREDITS as $link => $item) {
            foreach ($unitOfWork->getIdentityMap()[$link] ?? [] as $credit) {
                if ($credit instanceof $link && !$unitOfWork->isUninitializedObject($credit) && self::creditsAny($credit, $artistIds)) {
                    $this->entityManager->detach($credit);
                }
            }
        }
    }

    /** @param list<Uuid> $artistIds */
    private static function creditsAny(ArtistSongEntity|ArtistAlbumEntity $credit, array $artistIds): bool
    {
        // Reading the ID does not load a lazy artist.
        return array_any($artistIds, $credit->getArtist()->getId()->equals(...));
    }

    private function managedArtist(Uuid $artistId): ?ArtistEntity
    {
        $artist = array_find(
            $this->entityManager->getUnitOfWork()->getIdentityMap()[ArtistEntity::class] ?? [],
            static fn (object $entity): bool => $entity instanceof ArtistEntity && $entity->getId()->equals($artistId),
        );

        return $artist instanceof ArtistEntity ? $artist : null;
    }

    /** Reads the artist again when this manager holds it loaded, after a statement changed its row. */
    private function reread(Uuid $artistId): void
    {
        $artist = $this->managedArtist($artistId);
        if ($artist !== null && !$this->entityManager->getUnitOfWork()->isUninitializedObject($artist)) {
            $this->entityManager->refresh($artist);
        }
    }

    /** @param array<string, mixed> $parameters */
    private function execute(string $dql, array $parameters): int
    {
        $query = $this->entityManager->createQuery($dql);
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }

        return (int) $query->execute();
    }

    private static function notFound(Uuid $artistId): NotFoundException
    {
        return new NotFoundException('Artist "' . $artistId->toString() . '" not found.');
    }
}

<?php

declare(strict_types=1);

namespace App\Favorites\Infrastructure\Doctrine;

use App\Favorites\Application\Port\ArtistFavoriteMergePortInterface;
use App\Favorites\Domain\ValueObject\FavoriteType;
use App\Favorites\Infrastructure\Doctrine\Entity\UserFavoriteEntity;
use App\Shared\Domain\Model\PublicId;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ArtistFavoriteMerge implements ArtistFavoriteMergePortInterface
{
    /** The unique key that allows a user one favorite of an artist. */
    private const string ONE_FAVORITE_KEY = 'uniq_user_favorites_user_id_entity_type_entity_public_id';

    /** Each attempt after the first needs another favorite of the target committed while the update waited. */
    private const int MOVE_ATTEMPTS = 3;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function merge(PublicId $source, PublicId $target): void
    {
        $this->move(['source' => $source->toString(), 'target' => $target->toString()]);
        $this->release($source);
    }

    #[\Override]
    public function remove(PublicId $artist): void
    {
        $this->execute(
            'DELETE ' . UserFavoriteEntity::class . ' favorite WHERE favorite.entityType = :artist AND favorite.entityPublicId = :favorited',
            ['favorited' => $artist->toString()],
        );
        $this->release($artist);
    }

    /**
     * A user holds one favorite per artist, so a user who favorited both keeps the target's. The
     * delete and the update run in a nested DBAL transaction, a savepoint inside the caller's
     * transaction. Under READ COMMITTED the delete's snapshot misses a favorite of the target that
     * another session has stored and not committed; the update waits for that session on the
     * unique key and fails once it commits. Rolled back to the savepoint, the move runs again, and
     * the delete now sees the committed favorite and drops the source's.
     *
     * @param array{source: string, target: string} $ids
     */
    private function move(array $ids): void
    {
        $connection = $this->entityManager->getConnection();
        for ($attempt = 1; ; ++$attempt) {
            try {
                $connection->transactional(function () use ($ids): void {
                    $this->execute(
                        'DELETE ' . UserFavoriteEntity::class . ' favorite WHERE favorite.entityType = :artist AND favorite.entityPublicId = :source'
                        . ' AND EXISTS (SELECT kept.id FROM ' . UserFavoriteEntity::class . ' kept'
                        . ' WHERE kept.userId = favorite.userId AND kept.entityType = :artist AND kept.entityPublicId = :target)',
                        $ids,
                    );
                    $this->execute(
                        'UPDATE ' . UserFavoriteEntity::class . ' favorite SET favorite.entityPublicId = :target'
                        . ' WHERE favorite.entityType = :artist AND favorite.entityPublicId = :source',
                        $ids,
                    );
                });

                return;
            } catch (UniqueConstraintViolationException $violation) {
                if ($attempt === self::MOVE_ATTEMPTS || !self::violatesOneFavorite($violation)) {
                    throw $violation;
                }
            }
        }
    }

    /** pdo_pgsql names the constraint only on the message's first line; the DETAIL line after it holds the row's values. */
    private static function violatesOneFavorite(UniqueConstraintViolationException $violation): bool
    {
        preg_match_all('/\w+/', explode("\n", $violation->getMessage(), 2)[0], $words);

        return in_array(self::ONE_FAVORITE_KEY, $words[0], true);
    }

    /** @param array<string, string> $parameters */
    private function execute(string $dql, array $parameters): void
    {
        $query = $this->entityManager->createQuery($dql)->setParameter('artist', FavoriteType::Artist->value);
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }
        $query->execute();
    }

    /** The favorites this manager holds of the artist no longer match their rows; nothing refers to them. */
    private function release(PublicId $artist): void
    {
        foreach ($this->entityManager->getUnitOfWork()->getIdentityMap()[UserFavoriteEntity::class] ?? [] as $favorite) {
            if ($favorite instanceof UserFavoriteEntity
                && $favorite->getEntityType() === FavoriteType::Artist->value
                && $favorite->getEntityPublicId() === $artist->toString()) {
                $this->entityManager->detach($favorite);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Favorites\Infrastructure;

use App\Favorites\Application\Port\FavoritesPortInterface;
use App\Favorites\Domain\Model\UserFavorite;
use App\Favorites\Domain\Repository\UserFavoriteRepositoryInterface;
use App\Favorites\Domain\ValueObject\FavoriteType;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

final readonly class FavoritesService implements FavoritesPortInterface
{
    public function __construct(
        private UserFavoriteRepositoryInterface $favoriteRepository,
    ) {
    }

    public function addFavorite(Uuid $userId, FavoriteType $entityType, string $entityPublicId): UserFavorite
    {
        $favorite = UserFavorite::create($userId, $entityType, $entityPublicId);
        if ($this->favoriteRepository->insertUnlessStored($favorite)) {
            return $favorite;
        }

        // The insert met the user's favorite of the item, which another transaction committed,
        // after waiting for it if need be. Under READ COMMITTED a statement of its own sees it.
        return $this->favoriteRepository->findByUserAndEntity($userId, $entityType, $entityPublicId)
            ?? throw new ConflictException('The favorite was removed while it was being added. Try again.');
    }

    public function removeFavorite(UserFavorite $favorite): void
    {
        $this->favoriteRepository->delete($favorite);
    }

    public function findByPublicId(PublicId $publicId): ?UserFavorite
    {
        return $this->favoriteRepository->findByPublicId($publicId);
    }

    public function findByUserAndEntity(Uuid $userId, FavoriteType $entityType, string $entityPublicId): ?UserFavorite
    {
        return $this->favoriteRepository->findByUserAndEntity($userId, $entityType, $entityPublicId);
    }

    public function findByUser(Uuid $userId, ?FavoriteType $entityType = null, int $limit = 50, int $offset = 0): array
    {
        return $this->favoriteRepository->findByUser($userId, $entityType, $limit, $offset);
    }

    public function countByUser(Uuid $userId, ?FavoriteType $entityType = null): int
    {
        return $this->favoriteRepository->countByUser($userId, $entityType);
    }
}

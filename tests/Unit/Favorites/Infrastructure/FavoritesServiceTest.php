<?php

declare(strict_types=1);

namespace App\Tests\Unit\Favorites\Infrastructure;

use App\Favorites\Domain\Model\UserFavorite;
use App\Favorites\Domain\Repository\UserFavoriteRepositoryInterface;
use App\Favorites\Domain\ValueObject\FavoriteType;
use App\Favorites\Infrastructure\FavoritesService;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;

final class FavoritesServiceTest extends TestCase
{
    public function testAnAddThatStoresTheFavoriteReturnsIt(): void
    {
        $userId = new Uuid();
        $item = (new PublicId())->toString();
        $inserted = null;
        $repository = $this->createMock(UserFavoriteRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('insertUnlessStored')
            ->willReturnCallback(static function (UserFavorite $favorite) use (&$inserted): bool {
                $inserted = $favorite;

                return true;
            });
        $repository->expects(self::never())->method('findByUserAndEntity');

        $added = new FavoritesService($repository)->addFavorite($userId, FavoriteType::Album, $item);

        self::assertSame($inserted, $added);
        self::assertTrue($userId->equals($added->getUserId()));
        self::assertSame([FavoriteType::Album, $item], [$added->getEntityType(), $added->getEntityPublicId()]);
    }

    public function testAnAddWhoseInsertMetTheUsersFavoriteOfTheItemReturnsThatFavorite(): void
    {
        $userId = new Uuid();
        $item = (new PublicId())->toString();
        $stored = UserFavorite::create($userId, FavoriteType::Song, $item);
        $repository = $this->createMock(UserFavoriteRepositoryInterface::class);
        $repository->expects(self::once())->method('insertUnlessStored')->willReturn(false);
        $repository->expects(self::once())
            ->method('findByUserAndEntity')
            ->with($userId, FavoriteType::Song, $item)
            ->willReturn($stored);

        self::assertSame($stored, new FavoritesService($repository)->addFavorite($userId, FavoriteType::Song, $item));
    }

    public function testAnAddWhoseInsertMetAFavoriteRemovedBeforeItWasReadIsAConflict(): void
    {
        $repository = $this->createStub(UserFavoriteRepositoryInterface::class);
        $repository->method('insertUnlessStored')->willReturn(false);
        $repository->method('findByUserAndEntity')->willReturn(null);

        $this->expectException(ConflictException::class);

        new FavoritesService($repository)->addFavorite(new Uuid(), FavoriteType::Artist, (new PublicId())->toString());
    }
}

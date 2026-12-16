<?php

declare(strict_types=1);

/*
 * Child process of FavoriteAddRaceTest: a second PostgreSQL session that adds a favorite through
 * the production handler and port, so its insert can wait on a favorite the test process holds
 * under the same key and has not committed.
 *
 * Arguments: schema, application name, user ID, favorite type and the item's public ID. Every item
 * counts as visible to the user. Prints the public ID of the favorite the add answered with as
 * {"publicId": "..."}, the message of a refusal the API answers with 409 as {"conflict": "..."},
 * or the SQLSTATE of a failed statement as {"sqlstate": "..."}.
 */

use App\Favorites\Application\Command\AddFavoriteCommand;
use App\Favorites\Application\CommandHandler\AddFavoriteHandler;
use App\Favorites\Application\Port\FavoriteTargetAccessInterface;
use App\Favorites\Domain\ValueObject\FavoriteType;
use App\Favorites\Infrastructure\Doctrine\Repository\UserFavoriteRepository;
use App\Favorites\Infrastructure\FavoritesService;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Exception\DriverException;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
if (count($arguments) !== 6) {
    throw new InvalidArgumentException('Expected five arguments.');
}
[, $schema, $application, $userId, $type, $item] = array_map(strval(...), $arguments);

$connection = ArtistImportIdentityRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");

$manager = ArtistImportIdentityRace::entityManager($connection);
$favorites = new FavoritesService(new UserFavoriteRepository($manager));
$everyItemVisible = new class () implements FavoriteTargetAccessInterface {
    public function assertVisible(Uuid $actorId, FavoriteType $type, PublicId $publicId): void
    {
    }
};
$add = new AddFavoriteHandler($favorites, $everyItemVisible);

try {
    $favorite = $add(new AddFavoriteCommand(Uuid::fromString($userId), $type, $item));
    echo json_encode(['publicId' => $favorite->getPublicId()->toString()], JSON_THROW_ON_ERROR);
} catch (ConflictException $conflict) {
    echo json_encode(['conflict' => $conflict->getMessage()], JSON_THROW_ON_ERROR);
} catch (DriverException $exception) {
    echo json_encode(['sqlstate' => $exception->getSQLState()], JSON_THROW_ON_ERROR);
}

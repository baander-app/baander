<?php

declare(strict_types=1);

/*
 * Child process of LoveSetRaceTest: a second PostgreSQL session that sets a member's love of a
 * song or album through the member love service, as a PUT does, or their rating of one through the
 * member rating service, so its row lock and its insert can wait on what another session holds and
 * has not committed.
 *
 * Arguments: schema, application name, member ID, kind ("song" or "album"), the item's public ID
 * and the mark ("love" or "rating"). Prints {"set": true}, {"notFound": true} when the service answers not found, {"memberGone":
 * true} when it reports the member's account gone, or the SQLSTATE of a failed statement as
 * {"sqlstate": "..."}.
 */

use App\Activity\Application\Exception\MemberGoneException;
use App\Activity\Application\Port\LoveKind;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\MemberLoveRace;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\Clock\NativeClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
if (count($arguments) !== 7) {
    throw new InvalidArgumentException('Expected six arguments.');
}
[, $schema, $application, $member, $kind, $item, $mark] = array_map(strval(...), $arguments);

$connection = ArtistImportIdentityRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$manager = ArtistImportIdentityRace::entityManager($connection);
$kind = match ($kind) {
    'song' => LoveKind::Song,
    'album' => LoveKind::Album,
    'artist' => LoveKind::Artist,
    default => throw new InvalidArgumentException('Expected the kind song, album or artist.'),
};

try {
    match ($mark) {
        'love' => MemberLoveRace::service($manager, new NativeClock())
            ->set(Uuid::fromString($member), $kind, LibraryReadScope::unrestricted(), PublicId::fromString($item), true),
        'rating' => MemberLoveRace::ratings($manager, new NativeClock())
            ->rate(Uuid::fromString($member), LibraryReadScope::unrestricted(), PublicId::fromString($item), 5),
        default => throw new InvalidArgumentException('Expected the mark love or rating.'),
    };
    echo json_encode(['set' => true], JSON_THROW_ON_ERROR);
} catch (NotFoundException) {
    echo json_encode(['notFound' => true], JSON_THROW_ON_ERROR);
} catch (MemberGoneException) {
    echo json_encode(['memberGone' => true], JSON_THROW_ON_ERROR);
} catch (TransactionDeadlockException $deadlock) {
    $previous = $deadlock->getPrevious();
    echo json_encode(['sqlstate' => $previous instanceof DriverException ? $previous->getSQLState() : null], JSON_THROW_ON_ERROR);
} catch (DriverException $exception) {
    echo json_encode(['sqlstate' => $exception->getSQLState()], JSON_THROW_ON_ERROR);
}

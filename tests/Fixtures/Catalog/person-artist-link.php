<?php

declare(strict_types=1);

/*
 * Child process of PersonArtistLinkRaceTest: links an artist to a person in a session of its own.
 *
 * Arguments: directory of the kernel, application name, and one of
 * - `sync`, the ID of the artist, its MusicBrainz ID, and the TMDB ID of the person, as a sync of the artist links them;
 * - `link`, the public IDs of the person and of the artist, as an administrator links them.
 * Prints {"done": true}, or {"failed": the error}.
 */

use App\Catalog\Application\Command\Person\ManagePersonCommand;
use App\Catalog\Application\Port\PersonAdministrationPortInterface;
use App\Catalog\Application\Port\PersonArtistLinkPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Shared\JobKernel;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

$arguments = array_map(strval(...), $_SERVER['argv'] ?? []);
[, $directory, $application, $operation] = $arguments;
$kernel = JobKernel::start($directory, [PersonAdministrationPortInterface::class, PersonArtistLinkPortInterface::class, TransactionPortInterface::class]);
$connection = $kernel->connection();
$connection->executeQuery("SELECT set_config('application_name', ?, false)", [$application])->free();
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");

try {
    match ($operation) {
        'sync' => $kernel->service(TransactionPortInterface::class)->run(
            static fn () => $kernel->service(PersonArtistLinkPortInterface::class)->reconcile(Uuid::fromString($arguments[4]), $arguments[5], ['tmdb_person' => $arguments[6]], ['name' => 'Liva Weel']),
        ),
        'link' => $kernel->service(PersonAdministrationPortInterface::class)->execute(new ManagePersonCommand('link-artist', $arguments[4], $arguments[5], null, [])),
        default => throw new InvalidArgumentException("No operation {$operation}."),
    };
    $outcome = ['done' => true];
} catch (RuntimeException $failure) {
    $outcome = ['failed' => $failure::class . ': ' . $failure->getMessage()];
}

echo json_encode($outcome, JSON_THROW_ON_ERROR);

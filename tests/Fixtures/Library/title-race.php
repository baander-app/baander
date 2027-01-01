<?php

declare(strict_types=1);

/*
 * Child process of the tests using RacesTitleDeletion: dispatches one message to its production handler over its own
 * PostgreSQL session, so that it can wait for a row that another session of the test holds.
 *
 * Arguments: the shared directory of the test's kernel, the application name to report in pg_stat_activity and the
 * serialized message in Base64. A DiscMenuSessionClaim stands for the end of that menu, which a media worker stores,
 * and AlbumsToMerge for a merge; production starts neither with a message. Prints {"done": true}, or the failure.
 */

use App\Catalog\Application\Port\AlbumMergePortInterface;
use App\Tests\Fixtures\Library\AlbumsToMerge;
use App\Tests\Fixtures\Library\TitleRaceKernel;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Infrastructure\Doctrine\DiscMenuSessionStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Messenger\MessageBusInterface;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// The test process gets its environment from tests/bootstrap.php; a child process has only the real environment.
$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

[, $directory, $application, $message] = array_map(strval(...), $_SERVER['argv']);
$kernel = new TitleRaceKernel($directory, (string) getenv('OUTBOX_TEST_DATABASE_URL'));
$kernel->boot();
$manager = $kernel->getContainer()->get('oauth.acceptance.entity_manager');
$bus = $kernel->getContainer()->get('oauth.acceptance.bus');
$merges = $kernel->getContainer()->get('oauth.acceptance.album_merges');
assert($manager instanceof EntityManagerInterface && $bus instanceof MessageBusInterface && $merges instanceof AlbumMergePortInterface);
$connection = $manager->getConnection();
$connection->executeQuery("SELECT set_config('application_name', :name, false)", ['name' => $application])->free();
// Bounds a wait that the test does not end; the test fails on the resulting answer.
$connection->executeStatement("SET lock_timeout = '20s'");

try {
    $message = unserialize(base64_decode($message, true));
    match (true) {
        $message instanceof DiscMenuSessionClaim => new DiscMenuSessionStore($manager)->finish($message, DiscMenuStatus::Closed, new DiscMenuState()),
        $message instanceof AlbumsToMerge => $merges->mergeAlbums($message->target, $message->source),
        default => $bus->dispatch($message),
    };
    echo json_encode(['done' => true], JSON_THROW_ON_ERROR);
} catch (Throwable $failure) {
    echo json_encode(['failed' => get_debug_type($failure) . ': ' . $failure->getMessage()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
}

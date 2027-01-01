<?php

declare(strict_types=1);

/*
 * Child process of PagePictureWaitTest: more requests for pages that nobody drew yet than the web worker's
 * database pools hold instances, each in a coroutine of its own, as in a web worker. While they wait,
 * another request reads the member's profile. Then the pictures appear, and one batch fails. Another session
 * holds the rows of the other batches from the time when the readers wait until all have their answers.
 *
 * Arguments: the directory of the kernel, the path of the member's DPoP private key (PEM), the access
 * token, the issue's public ID, and the key of its pictures. Prints the status, the content type, the
 * seconds and the reason of each answer as JSON, by path.
 */

use App\Tests\Fixtures\Transcode\CoroutineRequests;
use App\Tests\Fixtures\Transcode\PageReadersKernel;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Swoole\Coroutine;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

const PAGES = 40;
const DRAWN_PAGES = [1, 9, 17, 25];
const FAILED_PAGE = 33;

[, $directory, $keyPath, $token, $issue, $key] = array_map(strval(...), $_SERVER['argv']);
$kernel = new PageReadersKernel($directory, (string) getenv('OUTBOX_TEST_DATABASE_URL'));
$kernel->boot();
$container = $kernel->getContainer();
$requests = new CoroutineRequests($container, $keyPath, $token);
$files = $container->get('test.' . PagePictureFiles::class);
$batches = $container->get('worker.media.page_batches');
if (!$files instanceof PagePictureFiles || !$batches instanceof PagePictureBatchesInterface) {
    throw new LogicException('The kernel does not expose the services of the test.');
}
$batch = static fn (int $page): PagePictureBatch => PagePictureBatch::around(new DocumentSource('/media/sample.pdf', $key, 1, 1), PAGES, $page, 1600);

$params = new DsnParser(['postgresql' => 'pdo_pgsql'])->parse((string) getenv('OUTBOX_TEST_DATABASE_URL'));
$session = DriverManager::getConnection($params);

Coroutine\run(static function () use ($requests, $files, $batches, $batch, $issue, $session): void {
    $requests->warmUp('/api/auth/me', '/api/reading/issues/' . $issue . '/pages/' . (PAGES + 1));
    foreach ([...DRAWN_PAGES, FAILED_PAGE] as $page) {
        $requests->run(static fn () => $requests->get('/api/reading/issues/' . $issue . '/pages/' . $page));
    }
    // The readers pass the firewall and begin to wait.
    Coroutine::sleep(1.0);
    $session->beginTransaction();
    $session->executeQuery(
        'SELECT 1 FROM page_picture_batches WHERE batch_key IN (?) FOR UPDATE',
        [array_map(static fn (int $page): string => $batch($page)->key(), DRAWN_PAGES)],
        [ArrayParameterType::STRING],
    );
    // Every reader looks at the queue once more, and none waits for the other session.
    Coroutine::sleep(1.5);
    $requests->run(static function () use ($requests, $files, $batches, $batch): void {
        $requests->get('/api/auth/me');
        $scratch = $files->scratch('test');
        foreach (DRAWN_PAGES as $page) {
            file_put_contents($scratch . '/' . $page, 'picture');
            $files->publish($batch($page), $page, $scratch . '/' . $page);
        }
        $claim = $batches->claim($batch(FAILED_PAGE)->key(), new MediaWorkerIdentity('baander.app:workers', str_repeat('a', 32), 'media', 1));
        // Null when the reader of the last page did not get as far as the queue.
        if ($claim !== null) {
            $batches->fail($claim, DocumentOutcome::LimitReached);
        }
    });
});

$session->rollBack();

echo json_encode($requests->answers, JSON_THROW_ON_ERROR);

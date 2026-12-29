<?php

declare(strict_types=1);

/*
 * Child process of PagePictureWaitTest: more requests for pages that nobody drew yet than the web worker's
 * database pools hold instances, each in a coroutine of its own, as in a web worker. While they wait,
 * another request reads the member's profile. Then the pictures appear, and one batch fails.
 *
 * Arguments: the directory of the kernel, the path of the member's DPoP private key (PEM), the access
 * token, the issue's public ID, and the key of its pictures. Prints the status, the content type, the
 * seconds and the reason of each answer as JSON, by path.
 */

use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\Transcode\PageReadersKernel;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Application\Port\Pdf\PagePictureSource;
use App\Transcode\Application\Port\Pdf\PdfOutcome;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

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
$coroutines = $container->get('test.' . CoWrapper::class);
$files = $container->get('test.' . PagePictureFiles::class);
$batches = $container->get('worker.media.page_batches');
if (!$coroutines instanceof CoWrapper || !$files instanceof PagePictureFiles || !$batches instanceof PagePictureBatchesInterface) {
    throw new LogicException('The kernel does not expose the services of the test.');
}

$answers = [];
$get = static function (string $path) use ($container, $keyPath, $token, &$answers): void {
    $uri = 'https://baander.app' . $path;
    $request = Request::create($uri, server: ['HTTP_ACCEPT' => 'application/json']);
    $request->headers->set('Authorization', 'DPoP ' . $token);
    $request->headers->set('DPoP', new SignedDpopProof((string) file_get_contents($keyPath))->create('GET', $uri, $token));
    $kernel = $container->get('kernel');
    if (!$kernel instanceof KernelInterface || !$kernel instanceof TerminableInterface) {
        throw new LogicException('The container has no terminable kernel.');
    }
    $startedAt = microtime(true);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $answers[$path] = [
        'status' => $response->getStatusCode(),
        'type' => $response->headers->get('Content-Type'),
        'seconds' => microtime(true) - $startedAt,
        'reason' => json_decode((string) $response->getContent(), true)['error']['details']['reason'] ?? null,
    ];
};
$batch = static fn (int $page): PagePictureBatch => PagePictureBatch::around(new PagePictureSource('/media/sample.pdf', $key, 1, 1), PAGES, $page, 1600);

Coroutine\run(static function () use ($coroutines, $files, $batches, $get, $batch, $issue): void {
    // The first request of each route compiles the container and the classes, which takes seconds on a busy host.
    $ready = new Channel(1);
    $coroutines->go(static function () use ($get, $issue, $ready): void {
        $get('/api/auth/me');
        $get('/api/reading/issues/' . $issue . '/pages/' . (PAGES + 1));
        $ready->push(true);
    });
    $ready->pop();
    foreach ([...DRAWN_PAGES, FAILED_PAGE] as $page) {
        $coroutines->go(static fn () => $get('/api/reading/issues/' . $issue . '/pages/' . $page));
    }
    // The readers pass the firewall and begin to wait.
    Coroutine::sleep(1.0);
    $coroutines->go(static function () use ($files, $batches, $get, $batch): void {
        $get('/api/auth/me');
        $scratch = $files->scratch('test');
        foreach (DRAWN_PAGES as $page) {
            file_put_contents($scratch . '/' . $page, 'picture');
            $files->publish($batch($page), $page, $scratch . '/' . $page);
        }
        $claim = $batches->claim($batch(FAILED_PAGE)->key(), new MediaWorkerIdentity('baander.app:workers', str_repeat('a', 32), 'media', 1));
        // Null when the reader of the last page did not get as far as the queue.
        if ($claim !== null) {
            $batches->fail($claim, PdfOutcome::LimitReached);
        }
    });
});

echo json_encode($answers, JSON_THROW_ON_ERROR);

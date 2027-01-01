<?php

declare(strict_types=1);

/*
 * A process-mode Swoole HTTP server whose requests wait for pages through BatchWait, for WaitingClientTest.
 * Usage: waiting-client-probe.php <directory>; it writes its port to <directory>/port.
 *
 *   /pages/<page>  waits until <directory>/<page> exists, and answers it
 *   /waiting       the pages that requests wait for, as the queue knows them
 */

require dirname(__DIR__, 5) . '/vendor/autoload.php';

use App\Shared\Infrastructure\Swoole\ConnectionOfRequest;
use App\Tests\Unit\Transcode\Infrastructure\PagePicture\InMemoryPagePictureBatches;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Application\Port\Document\PagePictureBusyException;
use App\Transcode\Infrastructure\Doctrine\PooledDatabase;
use App\Transcode\Infrastructure\PagePicture\BatchWait;
use App\Transcode\Infrastructure\PagePicture\WaitingClient;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\WebSocket\Server;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole as BundleSwoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\DefaultResponseProcessorInjector;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\EndResponseProcessor;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\Config\Sockets;
use SwooleBundle\SwooleBundle\Server\DefaultHttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

$directory = (string) ($_SERVER['argv'][1] ?? '');
$server = new Server('127.0.0.1', 0, SWOOLE_PROCESS);
// As config/packages/swoole.yaml sets them, where the end of a connection depends on them.
$server->set([
    'worker_num' => 1,
    'reactor_num' => 2,
    'dispatch_mode' => 2,
    'enable_coroutine' => true,
    'hook_flags' => SWOOLE_HOOK_ALL,
    'heartbeat_check_interval' => 1,
    'heartbeat_idle_time' => 300,
    'log_file' => $directory . '/swoole.log',
    'max_wait_time' => 1,
]);
$swoole = new BundleSwoole();
$httpServer = new HttpServer(new DefaultHttpServerConfiguration($swoole, new Sockets(new Socket('127.0.0.1', $server->port))));
$httpServer->attach($server);

$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
$configuration = ORMSetup::createAttributeMetadataConfig([], true);
$configuration->enableNativeLazyObjects(true);
$database = new PooledDatabase(new EntityManager($connection, $configuration), $connection, new EventManager(), $swoole);
$batches = new InMemoryPagePictureBatches();
$connections = new ConnectionOfRequest(new DefaultResponseProcessorInjector(new EndResponseProcessor()));
$source = new DocumentSource('/media/a.pdf', '0123456789abcdef', 1000, 1_798_500_000);
$batch = PagePictureBatch::around($source, 20, 9, 1600);

$server->on('message', static function (): void {
});
$server->on('request', static function (SwooleRequest $swooleRequest, SwooleResponse $swooleResponse) use ($httpServer, $database, $batches, $connections, $batch, $directory): void {
    $path = $swooleRequest->server['request_uri'];
    if ($path === '/waiting') {
        $pages = array_values($batches->waiting[$batch->key()] ?? []);
        $swooleResponse->end(json_encode($pages, JSON_THROW_ON_ERROR));

        return;
    }
    $request = Request::create($path);
    $connections->injectProcessor($request, $swooleResponse);
    $requests = new RequestStack();
    $requests->push($request);
    $page = (int) basename($path);
    $find = static fn (): ?string => is_file($directory . '/' . $page) ? $directory . '/' . $page : null;
    try {
        $swooleResponse->end(new BatchWait($batches, $database, new WaitingClient($requests, $httpServer))->for($batch, $page, $find));
    } catch (PagePictureBusyException) {
        $swooleResponse->end();
    }
});
// The test waits for the file, which must not be there before its content.
file_put_contents($directory . '/port.new', (string) $server->port);
rename($directory . '/port.new', $directory . '/port');
$server->start();

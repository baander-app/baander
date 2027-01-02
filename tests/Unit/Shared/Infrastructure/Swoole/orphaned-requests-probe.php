<?php

declare(strict_types=1);

/*
 * A process-mode Swoole HTTP server with two workers and the handling of a worker's death, for
 * OrphanedRequestsTest. Usage: orphaned-requests-probe.php <directory>; it writes its port to
 * <directory>/port and serves <directory>/file.
 *
 *   /worker  the number and the process of the worker that answers
 *   /wait    an answer after four seconds, and nothing before it
 *   /soon    an answer after a second, and nothing before it
 *   /begin   the first part of an answer, and the rest after four seconds
 *   /file    the file, which the master sends
 *   /block   no answer: the worker computes until it is killed
 *   /fatal   no answer: PHP's memory limit ends the worker
 *   /reload  replaces every worker; a worker has two seconds for the requests that it still has
 *
 * <directory>/control.sock speaks lines, as the server's control socket does: "worker" is answered like /worker, and
 * nothing else is answered.
 */

use App\Shared\Infrastructure\Swoole\OrphanedRequests;
use Swoole\Coroutine;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\Config\Sockets;
use SwooleBundle\SwooleBundle\Server\DefaultHttpServerConfiguration;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

$directory = (string) ($_SERVER['argv'][1] ?? '');
$orphans = new OrphanedRequests(new DefaultHttpServerConfiguration(new Swoole(), new Sockets(new Socket('127.0.0.1')), settings: ['worker_count' => 2]));
$orphans->boot();

$server = new Server('127.0.0.1', 0, SWOOLE_PROCESS);
$server->set([
    'worker_num' => 2,
    'reactor_num' => 1,
    'enable_coroutine' => true,
    'dispatch_mode' => 2,
    'reload_async' => true,
    'max_wait_time' => 2,
    'log_file' => $directory . '/swoole.log',
]);
$control = $server->listen($directory . '/control.sock', 0, SWOOLE_SOCK_UNIX_STREAM);
$control->set(['open_http_protocol' => false, 'open_eof_split' => true, 'package_eof' => "\n"]);
$control->on('receive', static fn (Server $server, int $connection, int $reactor, string $line) => $line === "worker\n" && $server->send($connection, $server->worker_id . ' ' . getmypid() . "\n"));
$server->on('start', static fn () => file_put_contents($directory . '/port', (string) $server->port));
$server->on('workerStart', static fn (Server $server, int $worker) => $orphans->onWorkerStarted(new WorkerStartedEvent($server, $worker)));
$server->on('request', static function (Request $request, Response $response) use ($server, $directory): void {
    match ($request->server['request_uri']) {
        '/worker' => $response->end($server->worker_id . ' ' . getmypid()),
        '/wait' => Coroutine::sleep(4) && $response->end('late'),
        '/soon' => Coroutine::sleep(1) && $response->end('soon'),
        '/begin' => $response->write('begun') && Coroutine::sleep(4) && $response->end(),
        '/file' => $response->sendfile($directory . '/file'),
        '/block' => (static function (): never {
            while (true) {
            }
        })(),
        // PHP refuses a limit below what it has reserved.
        '/fatal' => ini_set('memory_limit', (string) memory_get_usage(true)) . str_repeat('x', 16 * 1024 * 1024),
        '/reload' => $server->reload() && $response->end('reloads'),
        default => $response->status(404) && $response->end(),
    };
});
$server->start();

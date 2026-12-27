<?php

declare(strict_types=1);

/*
 * A process-mode Swoole HTTP server that answers with library files through EndResponseProcessor and
 * OpenFileTransfer, for OpenFileTransferTest. Usage: open-file-transfer-probe.php <directory>; it
 * writes its port to <directory>/port, and PHP's error log goes to <directory>/errors.
 *
 *   /library/<name>  the file <directory>/library/<name>, resolved and opened as the controllers do
 *   /swapped/<name>  the same, but the name leads to <directory>/secret once the answer is made
 *   /cut/<name>      the same, but the file loses its second half once the answer is made
 *   /abort           cuts every transfer in flight, as a stopping server does
 *   /reload          replaces the worker, as an administrator or a series of errors does
 *   /stats           the requests and transfers in flight, not counting this one, the worker's peak memory and its process
 */

require dirname(__DIR__, 5) . '/vendor/autoload.php';

use App\Shared\Application\Port\ServerDrainStateInterface;
use App\Shared\Infrastructure\Swoole\Drain\DrainBudget;
use App\Shared\Infrastructure\Swoole\Drain\InFlightStreamAborter;
use App\Shared\Infrastructure\Swoole\Drain\ReloadStreamCutSubscriber;
use App\Shared\Interface\Http\LibraryFileResponse;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\WebSocket\Server;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole as BundleSwoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\DefaultRequestFactory;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\EndResponseProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\InFlightStreams;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\OpenFileTransfer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\ResponseHeadersAndStatusProcessor;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestsInTurn;
use Symfony\Component\HttpFoundation\Cookie;

$directory = (string) realpath((string) ($_SERVER['argv'][1] ?? ''));
ini_set('error_log', $directory . '/errors');

$budget = new DrainBudget(DrainBudget::MINIMUM_DEADLINE_SECONDS);
$server = new Server('127.0.0.1', 0, SWOOLE_PROCESS);
$server->set([
    'worker_num' => 1,
    'reactor_num' => 1,
    'enable_coroutine' => true,
    'hook_flags' => SWOOLE_HOOK_PROC | SWOOLE_HOOK_SLEEP,
    'dispatch_mode' => 2,
    'http_compression' => true,
    'log_file' => $directory . '/swoole.log',
    'max_wait_time' => $budget->maxWaitSeconds,
    'reload_async' => true,
]);
$streams = new InFlightStreams(static fn(int $fd): bool => $server->exist($fd) && $server->close($fd, true));
$processor = new ResponseHeadersAndStatusProcessor(new EndResponseProcessor(new OpenFileTransfer(
    new CoWrapper(new ServicePoolContainer([]), new BundleSwoole()),
    $streams,
    static fn(): Server => $server,
)));

$answer = static function (SwooleRequest $request, SwooleResponse $transport) use ($server, $streams, $processor, $directory): void {
    [, $action, $name] = [...explode('/', $request->server['request_uri'], 3), ''];
    if ($action === 'stats') {
        $transport->end(json_encode([
            'requests' => (int) $server->stats()['worker_concurrency'] - 1,
            'transfers' => $streams->count(),
            'peak' => memory_get_peak_usage(true),
            'process' => getmypid(),
        ], JSON_THROW_ON_ERROR));

        return;
    }
    if ($action === 'abort') {
        $transport->end((string) $streams->abortAll());

        return;
    }
    if ($action === 'reload') {
        $transport->end((string) $server->reload());

        return;
    }
    $path = $directory . '/library/' . $name;
    $response = LibraryFileResponse::open($path);
    if ($response === null) {
        $transport->status(404);
        $transport->end('missing');

        return;
    }
    if ($action === 'swapped') {
        unlink($path);
        symlink('../secret', $path);
    }
    $response->headers->set('Content-Type', 'audio/mpeg');
    $response->headers->set('x-odd', "a\r\nInjected: b");
    $response->headers->setCookie(Cookie::create('seen', 'a b'));
    $response->setEtag('fixture');
    $foundation = (new DefaultRequestFactory())->make($request);
    $response->prepare($foundation);
    $response->isNotModified($foundation);
    if ($action === 'cut') {
        $file = fopen($path, 'r+b');
        ftruncate($file, intdiv((int) filesize($path), 2));
    }
    $processor->process($response, $transport);
};
$server->on('request', new RequestsInTurn(new readonly class($answer) implements RequestHandler {
    /** @param Closure(SwooleRequest, SwooleResponse): void $answer */
    public function __construct(private Closure $answer)
    {
    }

    public function handle(SwooleRequest $request, SwooleResponse $response): void
    {
        ($this->answer)($request, $response);
    }
}, $streams)->handle(...));
$neverDraining = new class implements ServerDrainStateInterface {
    public function isDraining(): bool
    {
        return false;
    }
};
$server->on('workerExit', new ReloadStreamCutSubscriber($neverDraining, new InFlightStreamAborter($streams), $budget)->onWorkerExited(...));
// The application's server speaks WebSocket as well.
$server->on('message', static function (): void {});
$server->on('start', static function () use ($server, $directory): void {
    file_put_contents($directory . '/master', (string) $server->master_pid);
    // The test waits for the file, which must not be there before its content.
    file_put_contents($directory . '/port.new', (string) $server->port);
    rename($directory . '/port.new', $directory . '/port');
});
$server->start();

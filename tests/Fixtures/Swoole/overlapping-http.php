<?php

declare(strict_types=1);

/*
 * Child process of OverlappingMembersTest: several coroutines at once use each HTTP transport of a web worker, and the
 * server answers after a while. Two requests on one curl handle would end the process.
 *
 * Argument: the directory of the kernel. Prints as JSON the answers of each transport and the seconds for all of them.
 */

use App\Shared\Infrastructure\Swoole\HookFlags;
use App\Tests\Fixtures\Swoole\OverlappingRequestsKernel;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\Server;
use Swoole\Coroutine\WaitGroup;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Runtime;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Contracts\HttpClient\HttpClientInterface;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

const ANSWER_SECONDS = 0.5;

$kernel = new OverlappingRequestsKernel((string) $_SERVER['argv'][1], (string) getenv('OUTBOX_TEST_DATABASE_URL'));
$kernel->boot();
$container = $kernel->getContainer();

Coroutine\run(static function () use ($container): void {
    Runtime::setHookFlags(HookFlags::webServer());
    $server = new Server('127.0.0.1', 0);
    $server->handle('/', static function (Request $request, Response $response): void {
        Coroutine::sleep(ANSWER_SECONDS);
        $response->end($request->get['n']);
    });
    Coroutine::create(static fn () => $server->start());
    $coroutines = $container->get('test.' . CoWrapper::class);
    $result = [];
    foreach (['baander.provider_http_transport', 'http_client'] as $name) {
        $client = $container->get('test.' . $name);
        if (!$coroutines instanceof CoWrapper || !$client instanceof HttpClientInterface) {
            throw new LogicException('The kernel does not expose its HTTP transports.');
        }
        $answers = [];
        $group = new WaitGroup(3);
        $startedAt = microtime(true);
        for ($i = 1; $i <= 3; ++$i) {
            $coroutines->go(static function () use ($client, $server, $i, $group, &$answers): void {
                Coroutine::defer(static fn () => $group->done());
                $answers[$i] = $client->request('GET', sprintf('http://127.0.0.1:%d/?n=%d', $server->port, $i))->getContent();
            });
        }
        $group->wait();
        ksort($answers);
        $result[$name] = ['answers' => array_values($answers), 'seconds' => microtime(true) - $startedAt];
    }
    $server->shutdown();
    echo json_encode($result, JSON_THROW_ON_ERROR);
});

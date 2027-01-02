<?php

declare(strict_types=1);

/*
 * Child process of PasswordResetTimingTest: on each of two connections a password reset is followed at once by a second
 * request, as a web worker handles them (RequestsInTurn). One reset is for a member, the other for an unknown address.
 *
 * Arguments: the directory of the kernel and the member's address. Prints as JSON for each of the two the seconds from
 * the reset to the second answer, and the mail processes that were started until all work after them had ended.
 */

use App\Shared\Infrastructure\Swoole\BackgroundWork;
use App\Shared\Infrastructure\Swoole\HookFlags;
use App\Tests\Fixtures\Swoole\OverlappingRequestsKernel;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Runtime;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\InFlightStreams;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestsInTurn;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Kernel;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__) . '/Mail/counted-processes.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

/** Handles a request with the kernel until its end, as the bundle does. */
final readonly class KernelRequests implements RequestHandler
{
    public function __construct(private Kernel $kernel)
    {
    }

    public function handle(SwooleRequest $request, SwooleResponse $response): void
    {
        $address = $request->post['email'] ?? null;
        $symfony = Request::create(
            'https://baander.app' . $request->server['request_uri'],
            $address === null ? 'GET' : 'POST',
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'https://baander.app'],
            content: $address === null ? null : json_encode(['email' => $address], JSON_THROW_ON_ERROR),
        );
        $answer = $this->kernel->handle($symfony);
        if ($answer->getStatusCode() !== 200) {
            throw new RuntimeException($request->server['request_uri'] . ' was answered with ' . $answer->getStatusCode() . ': ' . $answer->getContent());
        }
        $this->kernel->terminate($symfony, $answer);
    }
}

[, $directory, $address] = array_map(strval(...), $_SERVER['argv']);
$kernel = new OverlappingRequestsKernel($directory, (string) getenv('OUTBOX_TEST_DATABASE_URL'));
$kernel->boot();
$coroutines = $kernel->getContainer()->get('test.' . CoWrapper::class);
$background = $kernel->getContainer()->get('test.' . BackgroundWork::class);
if (!$coroutines instanceof CoWrapper || !$background instanceof BackgroundWork) {
    throw new LogicException('The kernel does not expose the coroutines.');
}

Coroutine\run(static function () use ($kernel, $coroutines, $background, $address): void {
    Runtime::setHookFlags(HookFlags::webServer());
    $requests = new RequestsInTurn(new KernelRequests($kernel), new InFlightStreams(static fn (int $fd): bool => true));
    $reset = static function (int $connection, string $address) use ($requests, $coroutines, $background): array {
        $processes = $GLOBALS['mailProcesses'];
        $group = new WaitGroup(2);
        $startedAt = microtime(true);
        foreach ([['/api/auth/password/reset-request', ['email' => $address]], ['/live', null]] as [$uri, $post]) {
            $request = new SwooleRequest();
            $request->server = ['request_uri' => $uri];
            $request->post = $post;
            $response = new SwooleResponse();
            $response->fd = $connection;
            $coroutines->go(static function () use ($requests, $request, $response, $group): void {
                Coroutine::defer(static fn () => $group->done());
                $requests->handle($request, $response);
            });
        }
        $group->wait();
        $seconds = microtime(true) - $startedAt;
        while (!$background->isIdle()) {
            Coroutine::sleep(0.05);
        }

        return ['seconds' => $seconds, 'processes' => $GLOBALS['mailProcesses'] - $processes];
    };
    // The first request loads the classes.
    $reset(1, 'first@baander.app');
    echo json_encode(['unknown' => $reset(2, 'nobody@baander.app'), 'member' => $reset(3, $address)], JSON_THROW_ON_ERROR);
});

<?php

declare(strict_types=1);

/*
 * Child process of SubsonicRepeatTest: sends one GET request in a coroutine of its own, as a web worker does, whose
 * context keeps whether the request has committed a change, and with the web server's limits on queries.
 *
 * Arguments: the directory of the kernel, and the path with its query. Prints the answer's status, its Retry-After and
 * its reason as JSON.
 */

use App\Shared\Infrastructure\Doctrine\Platform\QueryLimits;
use App\Tests\Fixtures\Swoole\OverlappingRequestsKernel;
use Swoole\Coroutine;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

[, $directory, $path] = array_map(strval(...), $_SERVER['argv']);
QueryLimits::enable();
$kernel = new OverlappingRequestsKernel($directory, (string) getenv('OUTBOX_TEST_DATABASE_URL'));
$kernel->boot();
$container = $kernel->getContainer();

Coroutine\run(static function () use ($container, $path): void {
    $coroutines = $container->get('test.' . CoWrapper::class);
    if (!$coroutines instanceof CoWrapper) {
        throw new LogicException('The kernel does not expose the coroutines.');
    }
    $coroutines->go(static function () use ($container, $path): void {
        $handler = $container->get('kernel');
        if (!$handler instanceof KernelInterface) {
            throw new LogicException('The container has no kernel.');
        }
        $response = $handler->handle(Request::create('https://baander.app' . $path));
        $body = json_decode((string) $response->getContent(), true);
        echo json_encode([
            'status' => $response->getStatusCode(),
            'retryAfter' => $response->headers->get('Retry-After'),
            'reason' => $body['error']['details']['reason'] ?? null,
        ], JSON_THROW_ON_ERROR);
    });
});

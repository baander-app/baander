<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\Swoole\YieldingQueries;
use Closure;
use LogicException;
use Swoole\Coroutine\Channel;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

/** A member's requests, each in a coroutine of its own, as in a web worker. */
final class CoroutineRequests
{
    /** @var array<string, array{status: int, type: ?string, seconds: float, reason: ?string, bytes: int}> by path */
    public array $answers = [];

    private readonly CoWrapper $coroutines;

    public function __construct(private readonly ContainerInterface $container, private readonly string $keyPath, private readonly string $token)
    {
        $coroutines = $container->get('test.' . CoWrapper::class);
        $this->coroutines = $coroutines instanceof CoWrapper ? $coroutines : throw new LogicException('The kernel does not expose the coroutines.');
    }

    /** The first request of each route compiles the container and the classes, which takes seconds on a busy host. */
    public function warmUp(string ...$paths): void
    {
        YieldingQueries::startIfDemanded();
        $ready = new Channel(1);
        $this->run(function () use ($paths, $ready): void {
            array_walk($paths, fn (string $path) => $this->get($path));
            $ready->push(true);
        });
        $ready->pop();
    }

    /** @param Closure(): mixed $task */
    public function run(Closure $task): void
    {
        $this->coroutines->go($task);
    }

    /** Reads the whole answer, also one that is sent while it is written. */
    public function get(string $path): void
    {
        $this->send('GET', $path);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<array-key, mixed>} the answer with its JSON decoded
     */
    public function send(string $method, string $path, ?array $body = null): array
    {
        $uri = 'https://baander.app' . $path;
        $request = Request::create(
            $uri,
            $method,
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR),
        );
        if (!$request->query->has('sig')) {
            $request->headers->set('Authorization', 'DPoP ' . $this->token);
            $request->headers->set('DPoP', new SignedDpopProof((string) file_get_contents($this->keyPath))->create($method, strtok($uri, '?') ?: $uri, $this->token));
        }
        $kernel = $this->container->get('kernel');
        if (!$kernel instanceof KernelInterface || !$kernel instanceof TerminableInterface) {
            throw new LogicException('The container has no terminable kernel.');
        }
        $startedAt = microtime(true);
        $response = $kernel->handle($request);
        ob_start();
        $response->sendContent();
        $content = (string) ob_get_clean();
        $kernel->terminate($request, $response);
        $decoded = json_decode($content, true);
        $this->answers[$method === 'GET' ? $path : $method . ' ' . $path] = [
            'status' => $response->getStatusCode(),
            'type' => $response->headers->get('Content-Type'),
            'seconds' => microtime(true) - $startedAt,
            'reason' => $decoded['error']['details']['reason'] ?? null,
            'bytes' => strlen($content),
        ];

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Tests\Fixtures\Auth\SignedDpopProof;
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
        $uri = 'https://baander.app' . $path;
        $request = Request::create($uri, server: ['HTTP_ACCEPT' => 'application/json']);
        if (!$request->query->has('sig')) {
            $request->headers->set('Authorization', 'DPoP ' . $this->token);
            $request->headers->set('DPoP', new SignedDpopProof((string) file_get_contents($this->keyPath))->create('GET', $uri, $this->token));
        }
        $kernel = $this->container->get('kernel');
        if (!$kernel instanceof KernelInterface || !$kernel instanceof TerminableInterface) {
            throw new LogicException('The container has no terminable kernel.');
        }
        $startedAt = microtime(true);
        $response = $kernel->handle($request);
        ob_start();
        $response->sendContent();
        $body = (string) ob_get_clean();
        $kernel->terminate($request, $response);
        $this->answers[$path] = [
            'status' => $response->getStatusCode(),
            'type' => $response->headers->get('Content-Type'),
            'seconds' => microtime(true) - $startedAt,
            'reason' => json_decode($body, true)['error']['details']['reason'] ?? null,
            'bytes' => strlen($body),
        ];
    }
}

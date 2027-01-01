<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole;

use Swoole\Http\Response as SwooleResponse;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\ResponseProcessorInjector;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\Request;

/**
 * Keeps the Swoole response with the Symfony request that it answers, where code that works for a request can
 * ask for the connection. The bundle gives it to the processor of streamed responses alone.
 */
#[AsDecorator(ResponseProcessorInjector::class)]
final readonly class ConnectionOfRequest implements ResponseProcessorInjector
{
    private const string RESPONSE = 'swoole_response';

    public function __construct(#[AutowireDecorated] private ResponseProcessorInjector $decorated)
    {
    }

    #[\Override]
    public function injectProcessor(Request $request, SwooleResponse $swooleResponse): void
    {
        $this->decorated->injectProcessor($request, $swooleResponse);
        $request->attributes->set(self::RESPONSE, $swooleResponse);
    }

    /** The number of the connection that a request came in on, or null for one that no web server took. */
    public static function numberOf(?Request $request): ?int
    {
        $response = $request?->attributes->get(self::RESPONSE);

        return $response instanceof SwooleResponse ? $response->fd : null;
    }
}

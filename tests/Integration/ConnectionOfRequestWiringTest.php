<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Infrastructure\Swoole\ConnectionOfRequest;
use Swoole\Http\Response as SwooleResponse;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\ResponseProcessorInjector;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel\HttpKernelRequestHandler;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/** What the web server does with a request before the kernel gets it, by the services of the application. */
final class ConnectionOfRequestWiringTest extends KernelTestCase
{
    public function testTheHandlerOfTheWebServerKeepsTheConnectionWithTheRequest(): void
    {
        $handler = self::getContainer()->get(HttpKernelRequestHandler::class);
        $injector = new \ReflectionProperty($handler, 'processorInjector')->getValue($handler);
        self::assertInstanceOf(ResponseProcessorInjector::class, $injector);
        $request = Request::create('/api/reading/issues/one/pages/7');
        $response = new SwooleResponse();
        $response->fd = 41;
        self::assertNull(ConnectionOfRequest::numberOf($request));

        $injector->injectProcessor($request, $response);

        self::assertSame(41, ConnectionOfRequest::numberOf($request));
        self::assertTrue($request->attributes->has(ResponseProcessorInjector::ATTR_KEY_RESPONSE_PROCESSOR), 'Streamed responses still need their processor.');
    }
}

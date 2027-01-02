<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Swoole;

use Closure;
use Swoole\Coroutine;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Other servers that answer every request after a while with nothing found. */
final class SlowProviders
{
    public const float SECONDS = 2.0;

    public static function transport(): HttpClientInterface
    {
        return new MockHttpClient(static function (): JsonMockResponse {
            Coroutine::sleep(self::SECONDS);

            return new JsonMockResponse([]);
        });
    }

    /** @return Closure(string, float): list<string> */
    public static function addresses(): Closure
    {
        return static fn (string $host, float $deadline): array => ['93.184.215.14'];
    }
}

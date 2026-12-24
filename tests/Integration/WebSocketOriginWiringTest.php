<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use ReflectionProperty;
use SwooleBundle\SwooleBundle\Server\Configurator\WithWebSocketHandler;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class WebSocketOriginWiringTest extends KernelTestCase
{
    /** @var array<string, string|null> */
    private array $environment = [];

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            if ($value === null) {
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                $_ENV[$name] = $_SERVER[$name] = $value;
            }
        }
        parent::tearDown();
    }

    public function testTheHandshakeAcceptsTheOriginsTheEnvironmentListsWhenTheServerStarts(): void
    {
        $this->environment(['APP_URL' => 'https://music.baander.app/', 'AUTH_EXTRA_ORIGINS' => 'http://192.168.1.10:9501,https://home.baander.app']);
        self::bootKernel();
        $handler = self::getContainer()->get(WithWebSocketHandler::class);
        $allowedOrigins = new ReflectionProperty($handler, 'allowedOrigins')->getValue($handler);
        self::assertInstanceOf(\Closure::class, $allowedOrigins);
        self::assertSame(['https://music.baander.app', 'http://192.168.1.10:9501', 'https://home.baander.app'], $allowedOrigins());
    }

    /** @param array<string, string> $values */
    private function environment(array $values): void
    {
        foreach ($values as $name => $value) {
            $this->environment[$name] = $_ENV[$name] ?? null;
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }
}

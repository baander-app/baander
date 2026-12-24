<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Interface\Controller;

use App\Shared\Infrastructure\Swoole\SwoolePoolStatsProvider;
use App\Shared\Infrastructure\Swoole\SwooleServerStatsProvider;
use App\Shared\Interface\Controller\PrometheusMetricsController;
use PHPUnit\Framework\TestCase;
use Swoole\WebSocket\Server;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;

final class PrometheusMetricsControllerTest extends TestCase
{
    public function testServesTheServersCounters(): void
    {
        $server = $this->createStub(Server::class);
        $server->port = 9501;
        $server->ports = [];
        $server->method('stats')->willReturn([
            'worker_num' => 4, 'request_count' => 27, 'connection_num' => 0, 'coroutine_num' => 12, 'idle_worker_num' => 3,
        ]);
        $httpServer = $this->httpServer();
        $httpServer->attach($server);

        $metrics = $this->metrics($httpServer);

        self::assertStringContainsString("# TYPE swoole_coroutine_num gauge\nswoole_coroutine_num 12\n", $metrics);
        self::assertStringContainsString("# TYPE swoole_request_count counter\nswoole_request_count 27\n", $metrics);
        self::assertStringContainsString("# TYPE swoole_connection_num gauge\nswoole_connection_num 0\n", $metrics);
        self::assertStringContainsString("# TYPE swoole_worker_num gauge\nswoole_worker_num 4\n", $metrics);
        self::assertStringNotContainsString('idle_worker_num', $metrics);
    }

    public function testLeavesTheCountersOutWithoutARunningServer(): void
    {
        $metrics = $this->metrics($this->httpServer());

        self::assertStringContainsString("swoole_up 1\n", $metrics);
        self::assertStringNotContainsString('swoole_request_count', $metrics);
    }

    private function metrics(HttpServer $httpServer): string
    {
        $controller = new PrometheusMetricsController(
            new SwoolePoolStatsProvider(new ServicePoolContainer([])),
            new SwooleServerStatsProvider($httpServer),
        );

        return (string) $controller()->getContent();
    }

    private function httpServer(): HttpServer
    {
        $configuration = $this->createStub(HttpServerConfiguration::class);
        $configuration->method('getServerSocket')->willReturn(new Socket('127.0.0.1', 9501));

        return new HttpServer($configuration);
    }
}

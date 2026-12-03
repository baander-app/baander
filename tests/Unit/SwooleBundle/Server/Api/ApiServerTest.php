<?php

declare(strict_types=1);

namespace App\Tests\Unit\SwooleBundle\Server\Api;

use PHPUnit\Framework\TestCase;
use Swoole\WebSocket\Server;
use SwooleBundle\SwooleBundle\Server\Api\ApiServer;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;

final class ApiServerTest extends TestCase
{
    /**
     * A worker that starts before the master has recorded its PID keeps master_pid 0 for its whole
     * life; swoole:server:stop reads the master PID from this status to decide how to wait.
     */
    public function testStatusReportsTheMasterAndManagerPidsOfTheRunningServer(): void
    {
        $configuration = $this->createStub(HttpServerConfiguration::class);
        $configuration->method('getServerSocket')->willReturn(new Socket('127.0.0.1', 9501));
        $configuration->method('getRunningMode')->willReturn('process');
        $swoole = $this->createStub(Server::class);
        $swoole->host = '127.0.0.1';
        $swoole->port = 9501;
        $swoole->ports = [];
        $swoole->master_pid = 0;
        $swoole->manager_pid = 0;
        $swoole->worker_id = 2;
        $swoole->worker_pid = 14;
        $swoole->method('getMasterPid')->willReturn(1);
        $swoole->method('getManagerPid')->willReturn(8);
        $server = new HttpServer($configuration);
        $server->attach($swoole);

        $status = new ApiServer($server, $configuration)->status();

        self::assertSame(
            ['manager' => ['pid' => 8], 'master' => ['pid' => 1], 'worker' => ['id' => 2, 'pid' => 14]],
            $status['server']['processes'],
        );
    }
}

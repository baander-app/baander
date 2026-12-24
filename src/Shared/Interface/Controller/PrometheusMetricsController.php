<?php

declare(strict_types=1);

namespace App\Shared\Interface\Controller;

use App\Shared\Infrastructure\Swoole\SwoolePoolStatsProvider;
use App\Shared\Infrastructure\Swoole\SwooleServerStatsProvider;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'System', description: 'System utilities and background job monitoring')]
final class PrometheusMetricsController
{
    /** Metric name, type and help text by the counter's key in Server::stats(). */
    private const array SERVER_METRICS = [
        'coroutine_num' => ['swoole_coroutine_num', 'gauge', 'Coroutines alive in the worker that answered'],
        'request_count' => ['swoole_request_count', 'counter', 'Requests the server has received since it started'],
        'connection_num' => ['swoole_connection_num', 'gauge', 'Connections open to the server'],
        'worker_num' => ['swoole_worker_num', 'gauge', 'HTTP worker processes of the server'],
    ];

    public function __construct(
        private readonly SwoolePoolStatsProvider $poolStatsProvider,
        private readonly SwooleServerStatsProvider $serverStatsProvider,
    ) {
    }

    #[OA\Operation\Get(
        path: '/metrics',
        summary: 'Prometheus metrics',
        description: 'Prometheus metrics endpoint. Returns Swoole and application metrics in Prometheus text exposition format.',
        responses: [
            new OA\Response(response: '200', description: 'Prometheus text format metrics'),
        ],
    )]
    #[Route('/metrics', name: 'prometheus_metrics', methods: ['GET'])]
    public function __invoke(): Response
    {
        $lines = ['# HELP swoole_up Whether the Swoole worker process is running'];
        $lines[] = '# TYPE swoole_up gauge';
        $lines[] = 'swoole_up 1';

        $this->appendServerMetrics($lines);
        $this->appendPoolMetrics($lines);

        $lines[] = '';

        return new Response(
            content: implode("\n", $lines),
            status: 200,
            headers: ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8'],
        );
    }

    /** @param string[] $lines */
    private function appendServerMetrics(array &$lines): void
    {
        $stats = $this->serverStatsProvider->getStats();

        foreach (self::SERVER_METRICS as $key => [$name, $type, $help]) {
            if (!isset($stats[$key])) {
                continue;
            }
            $lines[] = "# HELP $name $help";
            $lines[] = "# TYPE $name $type";
            $lines[] = "$name {$stats[$key]}";
        }
    }

    /**
     * @param string[] $lines
     */
    private function appendPoolMetrics(array &$lines): void
    {
        $poolStats = $this->poolStatsProvider->getStats();

        $lines[] = '# HELP swoole_pool_active Number of active (assigned) connections in the Swoole service pool';
        $lines[] = '# TYPE swoole_pool_active gauge';
        $lines[] = '# HELP swoole_pool_free Number of free (available) connections in the Swoole service pool';
        $lines[] = '# TYPE swoole_pool_free gauge';
        $lines[] = '# HELP swoole_pool_limit Maximum connection limit for the Swoole service pool';
        $lines[] = '# TYPE swoole_pool_limit gauge';

        foreach ($poolStats as $i => $stat) {
            $lines[] = sprintf('swoole_pool_active{connection="%d"} %d', $i, $stat['active']);
            $lines[] = sprintf('swoole_pool_free{connection="%d"} %d', $i, $stat['free']);
            $lines[] = sprintf('swoole_pool_limit{connection="%d"} %d', $i, $stat['limit']);
        }
    }
}

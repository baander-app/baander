<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole;

use App\Shared\Application\Port\WorkerTimerInterface;
use Swoole\Process;
use Swoole\Server;
use Swoole\Table;
use Swoole\Timer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\Runtime\Bootable;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Answers 503 for the requests that a worker had taken and not begun to answer when it died.
 *
 * In SWOOLE_PROCESS mode the master owns every connection and gives those of a dead worker to its replacement,
 * which knows nothing of the requests. Without this, each client waits for its own time limit, or until the
 * heartbeat closes the connection after heartbeat_idle_time.
 *
 * boot() creates a table in shared memory before the server forks, with the process of each HTTP worker, its start
 * and the process before it. A worker that starts finds its predecessor there. After a crash that one is dead. A
 * reload lets it finish its requests first and ends it at max_wait_time, without a WorkerError, so the replacement
 * looks until it is gone. A request that is older than the predecessor's start may be with the process before that
 * one, and waits for both.
 *
 * The answer is a 503 without Retry-After, because nobody knows what the request has committed. A reset or silence
 * would make a proxy send a GET again, which can end the next worker too. A connection that got anything since its
 * last request stays as it is: the master goes on sending a file after the worker's death, and nothing shows where
 * an answer ends.
 *
 * Swoole sets last_send_time also when the master empties its buffer into a worker's pipe. An upload that did not fit
 * into the pipe therefore looks as if its answer had begun, and its client still gets no answer.
 */
final class OrphanedRequests implements Bootable, EventSubscriberInterface, WorkerTimerInterface
{
    private const int LOOK_MILLISECONDS = 200;
    private const int MIN_ROWS = 8;

    private const string BODY = '{"error":{"message":"The server ended before it answered. Check what the request has changed before you repeat it.","code":503}}';

    private ?Table $workers = null;

    /** @var array<int, float> the dispatch of each request that the predecessor still owes an answer, by connection */
    private array $requests = [];

    private ?int $timer = null;

    public function __construct(private readonly HttpServerConfiguration $configuration)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Before the other subscribers, whose queries would delay the answers.
        return [WorkerStartedEvent::NAME => ['onWorkerStarted', 1000]];
    }

    public function boot(array $runtimeConfiguration = []): void
    {
        if ($this->workers !== null) {
            return;
        }
        // Twice the worker count, and an overflow pool as large as the table, give every worker a row.
        $workers = new Table(max(self::MIN_ROWS, 2 * $this->configuration->getWorkerCount()), 1.0);
        $workers->column('process', Table::TYPE_INT);
        $workers->column('before', Table::TYPE_INT);
        $workers->column('started_at', Table::TYPE_FLOAT);
        $workers->create();
        $this->workers = $workers;
    }

    public function onWorkerStarted(WorkerStartedEvent $event): void
    {
        $server = $event->getServer();
        if ($this->workers === null || $server->taskworker) {
            return;
        }
        $row = (string) $event->getWorkerId();
        $predecessor = $this->workers->get($row);
        $this->workers->set($row, [
            'process' => $server->worker_pid,
            'before' => is_array($predecessor) ? $predecessor['process'] : 0,
            'started_at' => microtime(true),
        ]);
        if (!is_array($predecessor)) {
            return;
        }
        foreach ($server->connections as $connection) {
            $dispatch = self::unansweredSince($server, $connection);
            if ($dispatch !== null) {
                $this->requests[$connection] = $dispatch;
            }
        }
        $look = fn () => $this->look($server, (int) $predecessor['process'], (int) $predecessor['before'], (float) $predecessor['started_at']);
        $look();
        if ($this->requests !== []) {
            $this->timer = Timer::tick(self::LOOK_MILLISECONDS, $look);
        }
    }

    #[\Override]
    public function stop(): void
    {
        if ($this->timer !== null) {
            Timer::clear($this->timer);
            $this->timer = null;
        }
    }

    private static function lives(int $process): bool
    {
        return $process > 0 && Process::kill($process, 0);
    }

    /** Answers each request whose process is gone. */
    private function look(Server $server, int $predecessor, int $before, float $startedAt): void
    {
        $predecessorLives = self::lives($predecessor);
        $beforeLives = self::lives($before);
        foreach ($this->requests as $connection => $dispatch) {
            if ($predecessorLives || ($beforeLives && $dispatch < $startedAt)) {
                continue;
            }
            unset($this->requests[$connection]);
            if (self::unansweredSince($server, $connection) === $dispatch) {
                $server->send($connection, implode("\r\n", [
                    'HTTP/1.1 503 Service Unavailable',
                    'Content-Type: application/json',
                    'Content-Length: ' . strlen(self::BODY),
                    'Cache-Control: no-store',
                    'Connection: close',
                    '',
                    self::BODY,
                ]));
                $server->close($connection);
            }
        }
        if ($this->requests === []) {
            $this->stop();
        }
    }

    /**
     * When the last request on the connection came, or null for a connection of another worker or of another listener,
     * such as the control socket, without an unanswered request, with one that no worker has read yet, or with an open
     * WebSocket.
     */
    private static function unansweredSince(Server $server, int $connection): ?float
    {
        $info = $server->getClientInfo($connection);
        if (!is_array($info)
            || ($info['server_port'] ?? 0) !== $server->port
            // dispatch_mode 2 gives a connection to the worker with the number of its descriptor.
            || $info['socket_fd'] % $server->setting['worker_num'] !== $server->worker_id
            || $info['last_dispatch_time'] <= 0.0
            || $info['last_recv_time'] > $info['last_dispatch_time']
            || $info['last_send_time'] >= $info['last_dispatch_time']
            || $info['send_queued_bytes'] > 0
            || ($info['websocket_status'] ?? 0) === SWOOLE_WEBSOCKET_STATUS_ACTIVE
        ) {
            return null;
        }

        return $info['last_dispatch_time'];
    }
}

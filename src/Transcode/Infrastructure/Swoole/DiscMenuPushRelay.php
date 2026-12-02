<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Swoole;

use App\Shared\Application\Port\DiscMenuPushInterface;
use App\Shared\Application\Port\ServerDrainStateInterface;
use App\Shared\Application\Port\WorkerTimerInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\WebSocketPusher;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Swoole\Coroutine;
use Swoole\Timer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStoppedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

/**
 * Pushes disc menu sessions to the WebSocket connections of this worker that watch them. One
 * tick reads the revisions of every watched session in one query and pushes each session whose
 * revision passed the one its connection last received, so a connection receives a session's
 * states in revision order. The query also records the reads that keep a watched session
 * alive. Nothing runs while no connection watches a session; a player whose socket is down
 * reads the session over HTTP instead. While the read fails, the relay backs off exponentially
 * in whole ticks and logs the first failure of each run.
 */
final class DiscMenuPushRelay implements DiscMenuPushInterface, EventSubscriberInterface, WorkerTimerInterface
{
    public const int TICK_MILLISECONDS = 50;

    /** A player watches its one session; a few more cover a socket shared while a tab reopens a menu. */
    private const int WATCHES_PER_CONNECTION = 4;

    /** The longest backoff after failed reads, in ticks: five seconds. */
    private const int MAX_BACKOFF_TICKS = 100;

    /** @var array<int, array<string, array{owner: Uuid, client: Uuid, revision: int}>> by connection, then session ID */
    private array $watches = [];
    private ?int $timerId = null;
    private bool $ticking = false;
    /** Ticks the last failed read put off the next one, doubling with each failure in a row; zero while reads succeed. */
    private int $backoffTicks = 0;
    private int $ticksToSkip = 0;
    private int $failedReads = 0;

    public function __construct(
        private readonly DiscMenuSessionStoreInterface $sessions,
        private readonly WebSocketPusher $pusher,
        private readonly CoWrapper $coWrapper,
        private readonly ServerDrainStateInterface $drain,
        private readonly ServicePoolContainer $servicePools,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerStartedEvent::NAME => 'onWorkerStarted', WorkerStoppedEvent::NAME => 'onWorkerStopped'];
    }

    public function onWorkerStarted(WorkerStartedEvent $event): void
    {
        if ($event->getServer()->taskworker || $this->timerId !== null) {
            return;
        }
        $timer = Timer::tick(self::TICK_MILLISECONDS, $this->tick(...));
        if ($timer < 1) {
            $this->logger->error('Disc menu push could not start its timer; players keep reading their sessions over HTTP.');

            return;
        }
        $this->timerId = $timer;
    }

    public function onWorkerStopped(WorkerStoppedEvent $event): void
    {
        $this->stop();
    }

    public function stop(): void
    {
        if ($this->timerId !== null) {
            Timer::clear($this->timerId);
        }
        $this->timerId = null;
        $this->watches = [];
    }

    public function watch(int $connectionId, Uuid $ownerId, string $sessionId, string $clientId): bool
    {
        try {
            $view = $this->released(fn (): ?DiscMenuSessionView => $this->sessions->read(Uuid::fromString($sessionId), $ownerId, Uuid::fromString($clientId)));
        } catch (InvalidArgumentException) {
            return false;
        }
        if ($view === null || !$this->pusher->pushToConnection($connectionId, self::frame($view))) {
            return false;
        }
        $watches = $this->watches[$connectionId] ?? [];
        unset($watches[$view->id->toString()]);
        $watches[$view->id->toString()] = ['owner' => $view->ownerId, 'client' => $view->clientId, 'revision' => $view->revision];
        $this->watches[$connectionId] = array_slice($watches, -self::WATCHES_PER_CONNECTION, preserve_keys: true);

        return true;
    }

    public function unwatch(int $connectionId, ?string $sessionId = null): void
    {
        if ($sessionId === null) {
            unset($this->watches[$connectionId]);

            return;
        }
        unset($this->watches[$connectionId][$sessionId]);
        if (($this->watches[$connectionId] ?? null) === []) {
            unset($this->watches[$connectionId]);
        }
    }

    public function tick(): void
    {
        $this->coWrapper->defer();
        if ($this->ticking || $this->watches === [] || $this->drain->isDraining()) {
            return;
        }
        if ($this->ticksToSkip > 0) {
            --$this->ticksToSkip;

            return;
        }
        $this->ticking = true;
        try {
            $changed = $this->released(fn (): array => $this->sessions->changedSince($this->oldestWatches()));
            $this->recovered();
            array_map($this->deliver(...), $changed);
        } catch (Throwable $error) {
            $this->failed($error);
        } finally {
            $this->ticking = false;
        }
    }

    private function failed(Throwable $error): void
    {
        if ($this->failedReads === 0) {
            $this->logger->error('Disc menu push could not read the watched sessions; players keep reading them over HTTP.', ['exception' => $error]);
        }
        ++$this->failedReads;
        $this->backoffTicks = min(max(1, 2 * $this->backoffTicks), self::MAX_BACKOFF_TICKS);
        $this->ticksToSkip = $this->backoffTicks;
    }

    private function recovered(): void
    {
        if ($this->failedReads > 0) {
            $this->logger->info('Disc menu push reads the watched sessions again after {failures} failed reads.', ['failures' => $this->failedReads]);
        }
        $this->failedReads = 0;
        $this->backoffTicks = 0;
    }

    /**
     * The lowest revision any connection received of each watched session, so one read finds
     * every connection that is behind.
     *
     * @return array<string, array{owner: Uuid, client: Uuid, revision: int}>
     */
    private function oldestWatches(): array
    {
        $oldest = [];
        foreach ($this->watches as $watches) {
            foreach ($watches as $sessionId => $watch) {
                if (!isset($oldest[$sessionId]) || $watch['revision'] < $oldest[$sessionId]['revision']) {
                    $oldest[$sessionId] = $watch;
                }
            }
        }

        return $oldest;
    }

    /** Pushes a changed session to each connection behind it; a final session is pushed once and no longer watched. */
    private function deliver(DiscMenuSessionView $view): void
    {
        $sessionId = $view->id->toString();
        $frame = self::frame($view);
        foreach (array_keys($this->watches) as $connectionId) {
            // A watch or unwatch can run while the read above waited for the database.
            $watch = $this->watches[$connectionId][$sessionId] ?? null;
            if ($watch === null || $watch['revision'] >= $view->revision) {
                continue;
            }
            if (!$this->pusher->pushToConnection($connectionId, $frame)) {
                unset($this->watches[$connectionId]);

                continue;
            }
            if ($view->status->isOpen()) {
                $this->watches[$connectionId][$sessionId]['revision'] = $view->revision;
            } else {
                $this->unwatch($connectionId, $sessionId);
            }
        }
    }

    /** @return array{type: string, data: array<string, mixed>} */
    private static function frame(DiscMenuSessionView $view): array
    {
        return ['type' => 'disc_menu.state', 'data' => $view->toArray()];
    }

    /**
     * Runs one store call and returns the pooled services it borrowed in this coroutine.
     *
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return T
     */
    private function released(\Closure $read): mixed
    {
        try {
            return $read();
        } finally {
            $this->servicePools->releaseFromCoroutine(Coroutine::getCid());
        }
    }
}

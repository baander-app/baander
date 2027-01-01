<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Component\Locking\Channel;

use Swoole\Coroutine\Channel;
use SwooleBundle\SwooleBundle\Component\Locking\Mutex;
use RuntimeException;

final class ChannelMutex implements Mutex
{
    private bool $isAcquired = false;

    /**
     * The waiters in the order they came, each with a channel of its own. release() takes a waiter out
     * before it wakes it; one that gives up takes itself out.
     *
     * @var list<Channel>
     */
    private array $waiting = [];

    /**
     * @param float $acquireTimeout Seconds to wait for pool availability before failing.
     *   0 = wait forever (legacy behavior). Set to >0 to prevent hard deadlocks.
     */
    public function __construct(
        private readonly ?ChannelPool $channelPool = null,
        private readonly float $acquireTimeout = 0,
    ) {}

    /** @throws RuntimeException when the wait ended without the lock */
    public function acquire(): void
    {
        if (!$this->isAcquired) {
            $this->isAcquired = true;

            return;
        }

        $channel = $this->channelPool?->provideChannel() ?? new Channel(1);
        $this->waiting[] = $channel;
        $isWoken = $channel->pop($this->acquireTimeout > 0 ? $this->acquireTimeout : -1) === true;
        $isCanceled = $channel->errCode === SWOOLE_CHANNEL_CANCELED;

        if (!$isWoken && !$this->leave($channel)) {
            // The lock was handed over as the wait ended, and nobody else will release it.
            $channel->pop();
            $isWoken = true;
        }
        $this->channelPool?->returnChannel($channel);

        if (!$isWoken) {
            throw new RuntimeException($isCanceled
                ? 'The wait for the service pool mutex was canceled.'
                : sprintf(
                    'Service pool mutex acquire timed out after %.1fs — pool is exhausted. '
                    . 'Consider increasing max_service_instances or reducing long-lived connections.',
                    $this->acquireTimeout,
                ));
        }
    }

    public function release(): void
    {
        $next = array_shift($this->waiting);
        if ($next === null) {
            $this->isAcquired = false;

            return;
        }

        $next->push(true);
    }

    public function isAcquired(): bool
    {
        return $this->isAcquired;
    }

    /** False when release() has taken the waiter out already. */
    private function leave(Channel $channel): bool
    {
        $position = array_search($channel, $this->waiting, true);
        if ($position === false) {
            return false;
        }
        array_splice($this->waiting, $position, 1);

        return true;
    }
}

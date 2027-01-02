<?php

declare(strict_types=1);

/*
 * Child process of ServicePoolLifecycleTest: coroutines that want more instances of a pool than it may hold.
 * The argument names the scenario. Prints as JSON what became of each coroutine, in the order they ended, the
 * most instances that were out at once, and how many count as assigned after the last coroutine has ended.
 */

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Initializer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\BaseServicePool;
use SwooleBundle\SwooleBundle\Component\Locking\Channel\ChannelMutex;
use SwooleBundle\SwooleBundle\Component\Locking\Channel\ChannelPool;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** Cannot make the instance of the named coroutines ready. */
final class PoolWaitersInitializer implements Initializer
{
    /** @var array<int, true> by coroutine ID */
    public array $failing = [];

    public function initialize(object $service): void
    {
        if (isset($this->failing[Coroutine::getCid()])) {
            throw new RuntimeException('not ready');
        }
    }
}

/** @extends BaseServicePool<stdClass> */
final class PoolWaitersPool extends BaseServicePool
{
    protected function newServiceInstance(): stdClass
    {
        return new stdClass();
    }
}

/** A wait that reports its end without a wake-up although the lock was handed over meanwhile. */
final class PoolWaitersLateChannel extends Channel
{
    public ?Closure $meanwhile = null;

    public function pop(mixed $timeout = -1): mixed
    {
        if ($this->meanwhile !== null) {
            $meanwhile = $this->meanwhile;
            $this->meanwhile = null;
            $meanwhile();

            return false;
        }

        return parent::pop($timeout);
    }
}

const WAIT_SECONDS = 0.2;

$scenario = (string) ($_SERVER['argv'][1] ?? '');
$channels = new ChannelPool();
$mutex = new ChannelMutex($channels, WAIT_SECONDS);
$initializer = new PoolWaitersInitializer();
$pool = new PoolWaitersPool(new Swoole(), $mutex, $scenario === 'limit' ? 2 : 1, initializer: $initializer);
$ended = [];
$out = 0;
$peak = 0;

/** Takes an instance after $delay seconds and keeps it for $seconds. */
$use = static function (string $name, float $delay, float $seconds, bool $isReady = true) use ($pool, $initializer, &$ended, &$out, &$peak): int {
    return (int) Coroutine::create(static function () use ($name, $delay, $seconds, $isReady, $pool, $initializer, &$ended, &$out, &$peak): void {
        Coroutine::defer(static fn () => $pool->releaseFromCoroutine(Coroutine::getCid()));
        if (!$isReady) {
            $initializer->failing[Coroutine::getCid()] = true;
        }
        if ($delay > 0) {
            Coroutine::sleep($delay);
        }
        try {
            $pool->get();
            $peak = max($peak, ++$out);
            Coroutine::sleep($seconds);
            --$out;
            $ended[] = $name . ' served';
        } catch (RuntimeException $error) {
            $ended[] = $name . match (true) {
                str_contains($error->getMessage(), 'timed out') => ' gave up',
                str_contains($error->getMessage(), 'canceled') => ' canceled',
                default => ' ' . $error->getMessage(),
            };
        }
    });
};

/** Takes an instance of one pool, lets the others run, and then wants one of the other pool. */
$useBoth = static function (string $name, PoolWaitersPool $first, PoolWaitersPool $second) use (&$ended): void {
    Coroutine::create(static function () use ($name, $first, $second, &$ended): void {
        Coroutine::defer(static function () use ($first, $second): void {
            $first->releaseFromCoroutine(Coroutine::getCid());
            $second->releaseFromCoroutine(Coroutine::getCid());
        });
        try {
            $first->get();
            Coroutine::sleep(0.01);
            $second->get();
            $ended[] = $name . ' served';
        } catch (RuntimeException) {
            $ended[] = $name . ' gave up';
        }
    });
};

Coroutine\run(static function () use ($scenario, $channels, $mutex, $use, $useBoth): void {
    switch ($scenario) {
        case 'limit':
            foreach (['first' => 0.05, 'second' => 0.1, 'third' => 0.1, 'fourth' => 0.1] as $name => $seconds) {
                $use($name, 0, $seconds);
            }
            break;
        case 'giving up':
            $use('holder', 0, WAIT_SECONDS * 1.5);
            $use('impatient', 0, 0.01);
            $use('next', WAIT_SECONDS, 0.01);
            break;
        case 'canceled':
            $use('holder', 0, WAIT_SECONDS / 2);
            $waiter = $use('canceled one', 0, 0.01);
            $use('next', 0, 0.01);
            Coroutine::cancel($waiter);
            break;
        case 'not ready':
            $use('holder', 0, WAIT_SECONDS / 2);
            $use('unlucky', 0, 0.01, isReady: false);
            $use('next', 0, 0.01);
            break;
        case 'two pools':
            $connections = new PoolWaitersPool(new Swoole(), new ChannelMutex(acquireTimeout: WAIT_SECONDS), 3);
            $managers = new PoolWaitersPool(new Swoole(), new ChannelMutex(acquireTimeout: WAIT_SECONDS), 3, prerequisite: $connections);
            foreach (range(1, 3) as $number) {
                $useBoth('connection first ' . $number, $connections, $managers);
                $useBoth('manager first ' . $number, $managers, $connections);
            }
            break;
        case 'handed over at the deadline':
            $late = new PoolWaitersLateChannel(1);
            $late->meanwhile = $mutex->release(...);
            $channels->returnChannel($late);
            $mutex->acquire();
            $mutex->acquire();
            $mutex->release();
            $use('next', 0, 0.01);
            break;
        default:
            throw new InvalidArgumentException('Unknown scenario.');
    }
});

if ($scenario === 'two pools') {
    sort($ended);
}
echo json_encode(['ended' => $ended, 'peak' => $peak, 'assigned' => $pool->getAssignedCount()], JSON_THROW_ON_ERROR);

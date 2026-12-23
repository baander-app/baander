<?php

declare(strict_types=1);

/*
 * Child process of RevokedSocketReconcilerProbeTest: runs the reconciler's real Swoole timer for
 * two ticks over one connection whose token's chain is dead. Exits 0 when each tick released the
 * pooled services of its own coroutine and closed that token's connections.
 */

use App\Auth\Domain\Model\OAuth\AccessToken;
use App\Auth\Domain\Model\OAuth\SignedInDevice;
use App\Auth\Domain\Model\OAuth\TokenId;
use App\Auth\Domain\Model\OAuth\TokenIssuance;
use App\Auth\Domain\Model\OAuth\ValueObject\ChainId;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Infrastructure\Swoole\RevokedSocketReconciler;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use Psr\Log\NullLogger;
use Swoole\Coroutine;
use Swoole\Event;
use Swoole\Server;
use Swoole\Timer;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePool;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStoppedEvent;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$pool = new class implements ServicePool {
    /** @var list<int> */
    public array $released = [];

    public function get(): object
    {
        return new stdClass();
    }

    public function releaseFromCoroutine(int $cId): void
    {
        $this->released[] = $cId;
    }

    public function getAssignedCount(): int
    {
        return 0;
    }

    public function getFreeCount(): int
    {
        return 0;
    }

    public function getInstancesLimit(): int
    {
        return 1;
    }
};

// Each run asks the database once, from the tick's coroutine.
$repository = new class implements AccessTokenRepositoryInterface {
    /** @var list<int> */
    public array $ticks = [];

    /** @var (Closure(int): void)|null */
    public ?Closure $afterQuery = null;

    public function findTokenIdsOfLiveChains(array $tokenIds): array
    {
        $this->ticks[] = Coroutine::getCid();
        ($this->afterQuery)?->__invoke(count($this->ticks));

        return [];
    }

    public function save(AccessToken $accessToken, bool $flush = true): void {}

    public function findByTokenId(TokenId $tokenId): ?AccessToken
    {
        return null;
    }

    public function isLive(TokenId $tokenId, DateTimeImmutable $at): bool
    {
        return false;
    }

    public function findTokenIdsByChainId(ChainId $chainId): array
    {
        return [];
    }

    public function revokeByChainId(ChainId $chainId): void {}

    public function revokeByIds(array $ids): int
    {
        return 0;
    }

    public function revokeForUser(Uuid $userId, ?AccessToken $keep = null): array
    {
        return [];
    }

    public function isSessionCurrent(AccessToken $token, int $credentialEpoch): bool
    {
        return false;
    }

    public function currentIssuance(TokenId $tokenId): ?TokenIssuance
    {
        return null;
    }

    public function restampCredentialEpoch(AccessToken $keep, int $credentialEpoch): void {}

    public function revokeByClientId(Uuid $clientId): void {}

    public function findLiveSignedInDevices(Uuid $userId): array
    {
        return [];
    }

    public function findLiveSignedInDevice(Uuid $userId, ChainId $chainId): ?SignedInDevice
    {
        return null;
    }
};

$connections = new class implements LiveConnectionsPortInterface {
    /** @var list<list<string>> */
    public array $closed = [];

    public function closeForUser(Uuid $userId): int
    {
        return 0;
    }

    public function closeForAccessTokens(array $accessTokenIds): int
    {
        $this->closed[] = $accessTokenIds;

        return 1;
    }
};

$registry = WebSocketConnectionRegistry::create(maxConnections: 8, maxRoomMembers: 8);
$registry->addConnection(1, 'user-1', 0, 'token-dead');
$reconciler = new RevokedSocketReconciler(
    $registry,
    $repository,
    $connections,
    new NullLogger(),
    1,
    new CoWrapper(new ServicePoolContainer([0 => [$pool]]), new Swoole()),
);

// A constructed Swoole\Server keeps Event::wait() from running the reactor; the
// events only need an HTTP worker's server object.
$server = new ReflectionClass(Server::class)->newInstanceWithoutConstructor();
$watchdog = Timer::after(4000, static function (): void {
    fwrite(STDERR, "Timer did not terminate.\n");
    exit(1);
});
$repository->afterQuery = static function (int $ticks) use ($reconciler, $server, $watchdog): void {
    if ($ticks === 2) {
        $reconciler->onWorkerStopped(new WorkerStoppedEvent($server, 0));
        Timer::clear($watchdog);
    }
};
$reconciler->onWorkerStarted(new WorkerStartedEvent($server, 0));
Event::wait();

$ticks = $repository->ticks;
if (count($ticks) !== 2 || min($ticks) < 1 || array_unique($ticks) !== $ticks || $pool->released !== $ticks) {
    $ran = json_encode($ticks);
    $released = json_encode($pool->released);
    fwrite(STDERR, sprintf("Ticks ran in coroutines %s; released %s.\n", $ran, $released));
    exit(2);
}
if ($connections->closed !== [['token-dead'], ['token-dead']]) {
    $closed = json_encode($connections->closed);
    fwrite(STDERR, sprintf("Unexpected closes %s.\n", $closed));
    exit(3);
}
echo "two ticks, each released its coroutine, each closed the dead token\n";

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Swoole\Drain;

use App\Auth\Application\Port\SelfRegistrationInterface;
use App\QoL\Application\Port\EncoderProfileFingerprintPortInterface;
use App\QoL\Domain\Port\QualityLadderPortInterface;
use App\QoL\Domain\Service\LearningModel;
use App\QoL\Domain\Service\StreamGovernor;
use App\QoL\Infrastructure\Swoole\LearningDataPersister;
use App\QoL\Infrastructure\Swoole\MidStreamMonitor;
use App\QoL\Infrastructure\Swoole\QoLWorkerStartupSubscriber;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Infrastructure\Swoole\RevokedSocketReconciler;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Application\Port\AdminAlertPortInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Infrastructure\Health\HealthAlertService;
use App\Shared\Infrastructure\Health\HealthAlertTable;
use App\Shared\Infrastructure\Health\HealthCheckService;
use App\Shared\Infrastructure\Health\HealthMonitorSubscriber;
use App\Shared\Infrastructure\Health\MessengerWorkerHealth;
use App\Shared\Infrastructure\Health\WorkerProfileHealth;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Shared\Infrastructure\Swoole\Drain\DrainBudget;
use App\Shared\Infrastructure\Swoole\Drain\DrainStateTable;
use App\Shared\Infrastructure\Swoole\Drain\DrainWorkerExitSubscriber;
use App\Shared\Infrastructure\Swoole\Drain\WorkerDrain;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use App\Shared\Infrastructure\Swoole\WorkerMemoryReporter;
use App\Shared\Infrastructure\Swoole\WorkerMemoryTable;
use App\Tests\Fixtures\QoL\InMemoryAlgorithmProfileStore;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Swoole\Server;
use Swoole\Timer;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerExitedEvent;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Coroutine\Watchdog\CoroutineWatchdog;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\CoroutineWatchdogWorkerStartHandler;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * Starts every PHP timer an HTTP worker 0 runs, as the web server starts them, then exits the
 * worker: a draining worker must leave no timer behind, since any timer holds a stopping worker
 * until Swoole kills it at max_wait_time. A reloading worker keeps them until shortly before.
 * (The transcode loop lock renewal timers are covered by TranscodeWorkerExitSubscriberTest.)
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DrainWorkerExitSubscriberTest extends TestCase
{
    /**
     * The drain tick, the health monitor, the memory report, the coroutine watchdog, the
     * mid-stream monitor and the socket reconciliation (a tagged timer port).
     */
    private const int WORKER_ZERO_TIMERS = 6;

    private string $directory;
    private DrainStateTable $state;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-drain-exit-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory));
        $this->state = new DrainStateTable();
        $this->state->boot();
    }

    protected function tearDown(): void
    {
        Timer::clearAll();
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    /**
     * @return array<int, int>
     * @phpstan-impure
     */
    private function timerIds(): array
    {
        return iterator_to_array(Timer::list());
    }

    public function testADrainingWorkerLeavesNoTimerWhenItExits(): void
    {
        [$server, $dispatcher] = $this->startWorkerZero();
        self::assertSame(self::WORKER_ZERO_TIMERS, Timer::stats()['num']);

        $this->state->begin(hrtime(true));
        $dispatcher->dispatch(new WorkerExitedEvent($server, 0), WorkerExitedEvent::NAME);

        self::assertSame([], $this->timerIds());
        // Swoole runs WorkerExit again until the event loop is empty.
        $dispatcher->dispatch(new WorkerExitedEvent($server, 0), WorkerExitedEvent::NAME);
        self::assertSame([], $this->timerIds());
    }

    public function testAReloadingWorkerClearsItsTimersShortlyBeforeSwooleEndsIt(): void
    {
        [$server, $dispatcher] = $this->startWorkerZero();
        $running = $this->timerIds();

        $dispatcher->dispatch(new WorkerExitedEvent($server, 0), WorkerExitedEvent::NAME);
        $dispatcher->dispatch(new WorkerExitedEvent($server, 0), WorkerExitedEvent::NAME);

        self::assertCount(self::WORKER_ZERO_TIMERS, array_intersect($running, $this->timerIds()));
        $added = array_values(array_diff($this->timerIds(), $running));
        self::assertCount(1, $added);
        self::assertEqualsWithDelta(4500, Timer::info($added[0])['exec_msec'] ?? null, 100, 'Swoole ends the worker after five to six seconds.');
    }

    public function testAReloadingWorkerWithoutTimeToWaitClearsItsTimersAtOnce(): void
    {
        [$server, $dispatcher] = $this->startWorkerZero(DrainBudget::MINIMUM_DEADLINE_SECONDS);

        $dispatcher->dispatch(new WorkerExitedEvent($server, 0), WorkerExitedEvent::NAME);

        self::assertCount(1, $this->timerIds(), 'Only the mid-stream monitor is left, which no web worker runs.');
    }

    /** @return array{Server, EventDispatcher} */
    private function startWorkerZero(int $deadlineSeconds = 30): array
    {
        $budget = new DrainBudget($deadlineSeconds);
        $workerDrain = new WorkerDrain($this->state, $budget, new EventDispatcher(), new NullLogger());
        $healthMonitor = $this->healthMonitor();
        $memoryTable = new WorkerMemoryTable();
        $memoryTable->boot();
        $memoryReporter = new WorkerMemoryReporter($memoryTable);
        $watchdog = new CoroutineWatchdogWorkerStartHandler(new CoroutineWatchdog(), new Swoole());

        $dispatcher = new EventDispatcher();
        $reconciler = $this->reconciler();
        foreach ([$workerDrain, $healthMonitor, $memoryReporter, $this->qol(), $reconciler] as $subscriber) {
            $dispatcher->addSubscriber($subscriber);
        }
        $dispatcher->addSubscriber(new DrainWorkerExitSubscriber($this->state, $workerDrain, $healthMonitor, $memoryReporter, [$reconciler], $budget, $watchdog));

        // A constructed server also keeps the timers' event loop from running when the test ends.
        $server = new Server('127.0.0.1', 0);
        $server->worker_id = 0;
        $dispatcher->dispatch(new WorkerStartedEvent($server, 0), WorkerStartedEvent::NAME);
        $watchdog->handle($server, 0);

        return [$server, $dispatcher];
    }

    private function qol(): QoLWorkerStartupSubscriber
    {
        $fingerprint = $this->createStub(EncoderProfileFingerprintPortInterface::class);
        $fingerprint->method('getName')->willReturn('software');
        $governor = new StreamGovernor(new LearningModel(), $this->createStub(QualityLadderPortInterface::class), new InMemoryAlgorithmProfileStore());
        $monitor = new MidStreamMonitor($governor, new NullLogger());
        $persister = new LearningDataPersister($governor, $fingerprint, new NullLogger(), $this->directory, new JsonEncoder());

        return new QoLWorkerStartupSubscriber(new ServiceLocator([
            MidStreamMonitor::class => static fn(): MidStreamMonitor => $monitor,
            LearningDataPersister::class => static fn(): LearningDataPersister => $persister,
            StreamGovernor::class => static fn(): StreamGovernor => $governor,
            EncoderProfileFingerprintPortInterface::class => static fn(): EncoderProfileFingerprintPortInterface => $fingerprint,
        ]), new NullLogger(), $this->state);
    }

    /** Reaches the subscriber only through the timer port, as the Auth context's timer does in the container. */
    private function reconciler(): RevokedSocketReconciler
    {
        return new RevokedSocketReconciler(
            WebSocketConnectionRegistry::create(maxConnections: 8, maxRoomMembers: 8),
            $this->createStub(AccessTokenRepositoryInterface::class),
            $this->createStub(LiveConnectionsPortInterface::class),
            new NullLogger(),
            60,
            drain: $this->state,
        );
    }

    private function healthMonitor(): HealthMonitorSubscriber
    {
        $redis = $this->createStub(RedisClientFactory::class);
        $checks = new HealthCheckService(
            connection: $this->createStub(Connection::class),
            redisClientFactory: $redis,
            appEnv: 'prod',
            appSecret: str_repeat('secure-', 6),
            appUrl: 'https://baander.app',
            oauthPrivateKeyPath: '',
            oauthPublicKeyPath: '',
            accessTokenSigning: 'hmac',
            accessTokenSecretPath: '/missing-baander-oauth/access-token.secret',
            vapidPublicKey: '',
            vapidPrivateKey: '',
            mailerDsn: 'smtp://mail.baander.app:587',
            selfRegistration: $this->createStub(SelfRegistrationInterface::class),
            messengerWorkerHealth: new MessengerWorkerHealth($redis, new MockClock(), new HealthAlertTable()),
            workerProfileHealth: new WorkerProfileHealth($this->createStub(Connection::class), new DeploymentProfile()),
        );
        $alerts = new HealthAlertService(
            $checks,
            $this->createStub(AdminAlertPortInterface::class),
            $this->createStub(SystemSettingsPortInterface::class),
            new HealthAlertTable(),
            new MockClock(),
            new NullLogger(),
        );

        return new HealthMonitorSubscriber($alerts, new NullLogger(), 60, drain: $this->state);
    }
}

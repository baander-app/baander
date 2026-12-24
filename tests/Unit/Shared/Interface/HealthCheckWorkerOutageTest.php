<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Interface;

use App\Auth\Application\Port\SelfRegistrationInterface;
use App\Shared\Application\Port\ServerDrainStateInterface;
use App\Shared\Infrastructure\Health\HealthCheckService;
use App\Shared\Infrastructure\Health\HealthAlertTable;
use App\Shared\Infrastructure\Health\MessengerWorkerHealth;
use App\Shared\Infrastructure\Health\WorkerProfileHealth;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Shared\Interface\Console\HealthCheckCommand;
use App\Shared\Interface\Controller\HealthCheckController;
use App\Shared\Interface\Controller\HealthReportController;
use App\Tests\Fixtures\Redis\ArrayRedis;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** A worker outage shows in the health probes but never makes the web container unready or unhealthy. */
final class HealthCheckWorkerOutageTest extends TestCase
{
    private ArrayRedis $redis;
    private MockClock $clock;
    private bool $databaseUp = true;
    private bool $redisUp = true;
    private int $databaseQueries = 0;

    protected function setUp(): void
    {
        $this->redis = new ArrayRedis();
        $this->clock = new MockClock('2026-10-02T10:00:00Z');
    }

    public function testReadyAnswers200WhenOnlyTheWorkerIsUnhealthy(): void
    {
        $controller = new HealthCheckController($this->service($this->staleWorker()), $this->drain(false));

        $ready = $controller->ready();
        $readyBody = json_decode((string) $ready->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(200, $ready->getStatusCode());
        self::assertSame('ready', $readyBody['status']);
        self::assertNotContains('messenger', array_column($readyBody['checks'], 'component'));

        $healthResponse = $controller->health();
        self::assertSame(200, $healthResponse->getStatusCode());
        $health = json_decode((string) $healthResponse->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('healthy', $health['status']);
        $messenger = array_values(array_filter($health['checks'], static fn (array $check): bool => $check['component'] === 'messenger'));
        self::assertCount(1, $messenger);
        self::assertSame('unhealthy', $messenger[0]['status']);
    }

    public function testReadyStillFailsWhenADependencyIsDown(): void
    {
        $this->databaseUp = false;
        $controller = new HealthCheckController($this->service($this->staleWorker()), $this->drain(false));

        self::assertSame(503, $controller->ready()->getStatusCode());
    }

    public function testPublicProbesShowNoDependencyErrorAndLogIt(): void
    {
        $this->databaseUp = false;
        $log = new TestHandler();
        $controller = new HealthCheckController($this->service($this->staleWorker()), $this->drain(false), new Logger('health', [$log]));

        foreach (['ready' => $controller->ready(), 'health' => $controller->health()] as $probe => $response) {
            self::assertSame(503, $response->getStatusCode(), $probe);
            self::assertStringNotContainsString('Connection refused', (string) $response->getContent(), $probe);
            $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $postgres = array_values(array_filter($body['checks'], static fn (array $check): bool => $check['component'] === 'postgresql'));
            self::assertSame([['component' => 'postgresql', 'status' => 'unhealthy']], $postgres, $probe);
        }
        self::assertTrue($log->hasWarningThatContains('Health probe'));
        $errors = array_map(static fn (LogRecord $record): mixed => $record->context['error'] ?? null, $log->getRecords());
        self::assertContains('Connection refused', $errors);
    }

    public function testTheFullReportShowsTheDependencyError(): void
    {
        $this->databaseUp = false;

        $response = (new HealthReportController($this->service($this->staleWorker())))();

        self::assertSame(503, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('unhealthy', $body['status']);
        $postgres = array_values(array_filter($body['checks'], static fn (array $check): bool => $check['component'] === 'postgresql'));
        self::assertSame(['error' => 'Connection refused'], $postgres[0]['details']);
    }

    public function testReadyAnswers503WithoutCheckingDependenciesWhileTheServerDrains(): void
    {
        $controller = new HealthCheckController($this->service($this->staleWorker()), $this->drain(true));

        $ready = $controller->ready();

        self::assertSame(503, $ready->getStatusCode());
        $body = json_decode((string) $ready->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['status' => 'not_ready', 'draining' => true, 'checks' => [['component' => 'server', 'status' => 'unhealthy']]], $body);
        self::assertSame(0, $this->databaseQueries, 'A draining server checks no dependency.');
        // /health and /live keep answering as before.
        self::assertSame(200, $controller->health()->getStatusCode());
        self::assertSame(200, $controller->live()->getStatusCode());
    }

    public function testLiveAnswers200AndReportsWhetherTheServerDrains(): void
    {
        foreach ([false, true] as $draining) {
            $live = (new HealthCheckController($this->service($this->staleWorker()), $this->drain($draining)))->live();

            self::assertSame(200, $live->getStatusCode(), 'Orchestrators read liveness from the status code alone.');
            $body = json_decode((string) $live->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['status' => 'alive', 'draining' => $draining, 'checks' => [['component' => 'swoole', 'status' => 'healthy']]], $body);
        }
    }

    public function testTheConsoleCheckPassesWhenOnlyTheWorkerIsUnhealthy(): void
    {
        $tester = new CommandTester(new HealthCheckCommand($this->service($this->staleWorker())));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertMatchesRegularExpression('/messenger\s+FAIL/', $tester->getDisplay());
        self::assertMatchesRegularExpression('/consumer-0\s+FAIL\s+idle\s+\d+ s ago\s+none/', $tester->getDisplay());
    }

    public function testTheConsoleCheckFailsWhenADependencyIsDown(): void
    {
        $this->databaseUp = false;
        $tester = new CommandTester(new HealthCheckCommand($this->service($this->staleWorker())));

        self::assertSame(Command::FAILURE, $tester->execute([]));
    }

    /** @return iterable<string, array{bool, bool, string, int}> PostgreSQL up, Redis up, the consumer heartbeat, and /ready's status. */
    public static function dependencyStates(): iterable
    {
        yield 'every dependency up' => [true, true, 'fresh', 200];
        yield 'PostgreSQL down' => [false, true, 'fresh', 503];
        yield 'Redis down' => [true, false, 'missing', 503];
        yield 'no consumer heartbeat yet' => [true, true, 'missing', 200];
        yield 'a stale consumer heartbeat' => [true, true, 'stale', 200];
    }

    /** The image's health check reads /ready from the running server; the console check stays the diagnostic, so both decide alike. */
    #[DataProvider('dependencyStates')]
    public function testReadyAnswers200ExactlyWhenTheConsoleCheckPasses(bool $databaseUp, bool $redisUp, string $heartbeat, int $status): void
    {
        $this->redisUp = $redisUp;
        $worker = match ($heartbeat) {
            'fresh' => $this->freshWorker(),
            'stale' => $this->staleWorker(),
            default => new MessengerWorkerHealth($this->redisFactory(), $this->clock, new HealthAlertTable()),
        };
        $this->databaseUp = $databaseUp;
        $service = $this->service($worker);

        $ready = (new HealthCheckController($service, $this->drain(false)))->ready()->getStatusCode();
        $exit = (new CommandTester(new HealthCheckCommand($service)))->execute([]);

        self::assertSame($status, $ready);
        self::assertSame($ready === 200 ? Command::SUCCESS : Command::FAILURE, $exit);
    }

    private function freshWorker(): MessengerWorkerHealth
    {
        $health = new MessengerWorkerHealth($this->redisFactory(), $this->clock, new HealthAlertTable());
        $health->record('consumer-0', 'boot-1', 'idle');

        return $health;
    }

    private function staleWorker(): MessengerWorkerHealth
    {
        $health = new MessengerWorkerHealth($this->redisFactory(), $this->clock, new HealthAlertTable());
        $health->record('consumer-0', 'boot-1', 'idle');
        $this->clock->sleep(300);

        return $health;
    }

    private function redisFactory(): RedisClientFactory
    {
        return new RedisClientFactory('redis://127.0.0.1:6379', connectionFactory: fn (): Redis => $this->redisUp ? $this->redis : throw new RedisException('Connection refused'));
    }

    private function drain(bool $draining): ServerDrainStateInterface
    {
        $drain = $this->createStub(ServerDrainStateInterface::class);
        $drain->method('isDraining')->willReturn($draining);

        return $drain;
    }

    private function service(MessengerWorkerHealth $messenger): HealthCheckService
    {
        $connection = $this->createStub(Connection::class);
        $result = $this->createStub(Result::class);
        $result->method('fetchOne')->willReturn(1);
        $connection->method('executeQuery')->willReturnCallback(function () use ($result): Result {
            ++$this->databaseQueries;
            if (!$this->databaseUp) {
                throw new \RuntimeException('Connection refused');
            }

            return $result;
        });

        return new HealthCheckService(
            connection: $connection,
            redisClientFactory: $this->redisFactory(),
            appEnv: 'prod',
            appSecret: str_repeat('secure-', 6),
            appUrl: 'https://baander.app',
            oauthPrivateKeyPath: '/missing-baander-oauth/private.key',
            oauthPublicKeyPath: '/missing-baander-oauth/public.key',
            accessTokenSigning: 'hmac',
            accessTokenSecretPath: '/missing-baander-oauth/access-token.secret',
            vapidPublicKey: '',
            vapidPrivateKey: '',
            mailerDsn: 'smtp://mail.baander.app:587',
            selfRegistration: $this->createStub(SelfRegistrationInterface::class),
            messengerWorkerHealth: $messenger,
            workerProfileHealth: new WorkerProfileHealth($connection, new DeploymentProfile()),
        );
    }
}

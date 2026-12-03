<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\EventListener;

use App\Auth\Application\Port\SelfRegistrationInterface;
use App\Shared\Infrastructure\EventListener\ConfigBootCheckListener;
use App\Shared\Infrastructure\Health\HealthCheckService;
use App\Shared\Infrastructure\Health\MessengerWorkerHealth;
use App\Shared\Infrastructure\Health\WorkerProfileHealth;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Health\WorkerHeartbeatSightingInterface;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ConfigBootCheckListenerTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
    }

    public function testProductionWarningsIncludeDetailsAndRunOncePerWorker(): void
    {
        $keyPath = $this->file('key material of a test');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('[Config] {message}', [
            'component' => 'env',
            'message' => 'Required environment variable APP_SECRET is missing.',
            'suggestion' => 'Add APP_SECRET to your .env file.',
        ]);

        $this->handleTwoRequests($logger, 'rsa', $this->missing(), $keyPath, ['APP_SECRET' => null]);
    }

    /** Key files the default mode does not read fail nothing, so a worker logs nothing about them. */
    public function testInHmacModeKeyFilesThatExistAreNotLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $this->handleTwoRequests($logger, 'hmac', $this->file(bin2hex(random_bytes(32)) . "\n"), $this->file('key material of a test'));
    }

    public function testInHmacModeAMissingSecretIsLoggedByItsPath(): void
    {
        $missing = $this->missing();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('[Config] {message}', self::callback(
            static fn (array $context): bool => $context['component'] === 'oauth_keys' && str_contains($context['message'], $missing),
        ));

        $this->handleTwoRequests($logger, 'hmac', $missing, $this->missing());
    }

    /** @return iterable<string, array{bool}> */
    public static function incompleteKeyPairs(): iterable
    {
        yield 'neither file' => [false];
        yield 'one of the two files' => [true];
    }

    /** The rsa mode needs both key files; a missing one is logged as the web server would refuse it. */
    #[DataProvider('incompleteKeyPairs')]
    public function testInRsaModeAMissingKeyFileIsLogged(bool $oneFileExists): void
    {
        $missing = $this->missing();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('[Config] {message}', self::callback(
            static fn (array $context): bool => $context['component'] === 'oauth_keys' && str_contains($context['message'], $missing),
        ));

        $this->handleTwoRequests($logger, 'rsa', $this->missing(), $missing, privateKeyPath: $oneFileExists ? $this->file('key material of a test') : $this->missing());
    }

    /**
     * Builds the health check over the environment check's variables, all set unless the
     * override removes one, and lets one worker handle two main requests.
     *
     * @param array<string, ?string> $overrides
     */
    private function handleTwoRequests(LoggerInterface $logger, string $signing, string $secretPath, string $keyPath, array $overrides = [], ?string $privateKeyPath = null): void
    {
        $privateKeyPath ??= $keyPath;
        $environment = [
            'DATABASE_URL' => 'postgresql://baander:test-only@postgres.baander.app:5432/config_check',
            'REDIS_URL' => 'redis://redis.baander.app:6379',
            'APP_SECRET' => 'set-for-the-environment-check',
            'APP_URL' => 'https://baander.app',
            'APP_DOMAIN' => 'baander.app',
            'REDIS_PASSWORD' => 'test-only',
            'MAILER_DSN' => 'smtp://mail.baander.app',
            'OAUTH_PRIVATE_KEY_PATH' => $keyPath,
            'OAUTH_PUBLIC_KEY_PATH' => $keyPath,
            'MESSENGER_TRANSPORT_DSN' => 'in-memory://',
            ...$overrides,
        ];
        $previousEnvironment = [];
        foreach ($environment as $name => $value) {
            $previousEnvironment[$name] = getenv($name);
        }
        $checked = new \ReflectionProperty(ConfigBootCheckListener::class, 'checked');
        $previousChecked = $checked->getValue();
        try {
            foreach ($environment as $name => $value) {
                putenv($value === null ? $name : $name . '=' . $value);
            }
            $checked->setValue(null, false);
            $connection = $this->createMock(Connection::class);
            $connection->expects(self::never())->method('executeQuery');
            $redis = $this->createMock(RedisClientFactory::class);
            $redis->expects(self::never())->method('borrow');
            $health = new HealthCheckService(
                connection: $connection,
                redisClientFactory: $redis,
                appEnv: 'prod',
                appSecret: str_repeat('secure-', 6),
                appUrl: 'https://baander.app',
                oauthPrivateKeyPath: $privateKeyPath,
                oauthPublicKeyPath: $keyPath,
                accessTokenSigning: $signing,
                accessTokenSecretPath: $secretPath,
                vapidPublicKey: '',
                vapidPrivateKey: '',
                mailerDsn: 'smtp://mail.baander.app:587',
                selfRegistration: $this->createStub(SelfRegistrationInterface::class),
                messengerWorkerHealth: new MessengerWorkerHealth(
                    $redis,
                    new MockClock(),
                    $this->createStub(WorkerHeartbeatSightingInterface::class),
                ),
                workerProfileHealth: new WorkerProfileHealth($connection, new DeploymentProfile()),
            );
            $listener = new ConfigBootCheckListener($health, $logger, 'prod');
            $event = new RequestEvent(
                $this->createStub(HttpKernelInterface::class),
                Request::create('https://baander.app'),
                HttpKernelInterface::MAIN_REQUEST,
            );

            $listener->onKernelRequest($event);
            self::assertTrue($checked->getValue());
            $listener->onKernelRequest($event);
        } finally {
            foreach ($previousEnvironment as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
            $checked->setValue(null, $previousChecked);
        }
    }

    private function file(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-config-check-');
        self::assertNotFalse($path);
        self::assertSame(strlen($contents), file_put_contents($path, $contents));
        $this->files[] = $path;

        return $path;
    }

    private function missing(): string
    {
        return sys_get_temp_dir() . '/baander-missing-' . bin2hex(random_bytes(8));
    }
}

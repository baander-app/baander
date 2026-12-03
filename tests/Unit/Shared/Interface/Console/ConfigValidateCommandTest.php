<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Interface\Console;

use App\Auth\Application\Port\SelfRegistrationInterface;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Health\HealthAlertTable;
use App\Shared\Infrastructure\Health\HealthCheckService;
use App\Shared\Infrastructure\Health\MessengerWorkerHealth;
use App\Shared\Infrastructure\Health\WorkerProfileHealth;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Shared\Interface\Console\ConfigValidateCommand;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** What app:config:validate reports about the access token signing key files. */
final class ConfigValidateCommandTest extends TestCase
{
    /** Every variable the environment check reads, set so that only the key files decide the outcome. */
    private const array ENVIRONMENT = [
        'DATABASE_URL' => 'postgresql://baander:test-only@postgres.baander.app:5432/config_validate',
        'REDIS_URL' => 'redis://redis.baander.app:6379',
        'APP_SECRET' => 'set-for-the-environment-check',
        'APP_URL' => 'https://baander.app',
        'APP_DOMAIN' => 'baander.app',
        'REDIS_PASSWORD' => 'set-for-the-environment-check',
        'MAILER_DSN' => 'smtp://mail.baander.app',
        'OAUTH_PRIVATE_KEY_PATH' => '/set/for/the/environment/check',
        'OAUTH_PUBLIC_KEY_PATH' => '/set/for/the/environment/check',
        'MESSENGER_TRANSPORT_DSN' => 'in-memory://',
    ];

    /** @var array<string, string|false> */
    private array $previousEnvironment = [];
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        foreach (self::ENVIRONMENT as $name => $value) {
            $this->previousEnvironment[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previousEnvironment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        array_map(unlink(...), $this->files);
    }

    public function testAnRsaKeyPairThatExistsPasses(): void
    {
        [$code, $row] = $this->validate('rsa', $this->missing(), $this->file(), $this->file());

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString(' OK ', $row);
    }

    public function testAMissingRsaKeyFileFailsInProduction(): void
    {
        $missing = $this->missing();

        [$code, $row, $display] = $this->validate('rsa', $this->missing(), $this->file(), $missing);

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('FAIL', $row);
        self::assertStringContainsString(basename($missing), $display);
    }

    public function testInRsaModeNeitherKeyFileFailsInProduction(): void
    {
        [$code, $row] = $this->validate('rsa', $this->file(bin2hex(random_bytes(32)) . "\n"), $this->missing(), $this->missing());

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('FAIL', $row);
    }

    public function testInHmacModeASecretWithoutKeyFilesPasses(): void
    {
        [$code, $row] = $this->validate('hmac', $this->file(bin2hex(random_bytes(32)) . "\n"), $this->missing(), $this->missing());

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString(' OK ', $row);
    }

    /** Key files the default mode does not read are named, and the command still succeeds. */
    public function testInHmacModeKeyFilesThatExistAreReportedWithoutFailing(): void
    {
        [$private, $public] = [$this->file(), $this->file()];

        [$code, , $display] = $this->validate('hmac', $this->file(bin2hex(random_bytes(32)) . "\n"), $private, $public);

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString(basename($private), $display);
        self::assertStringContainsString(basename($public), $display);
        self::assertStringContainsString('1 warning(s)', $display);
    }

    public function testInHmacModeAMissingSecretFailsInProductionAndIsNamed(): void
    {
        $missing = $this->missing();

        [$code, $row, $display] = $this->validate('hmac', $missing, $this->file(), $this->file());

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('FAIL', $row);
        self::assertStringContainsString(basename($missing), $display);
    }

    /**
     * Runs the environment category and returns the exit code and the table row of the
     * signing key check.
     *
     * @return array{int, string, string} The exit code, the row and the whole output
     */
    private function validate(string $signing, string $secretPath, string $privateKeyPath, string $publicKeyPath): array
    {
        $connection = $this->createStub(Connection::class);
        $redis = $this->createStub(RedisClientFactory::class);
        $health = new HealthCheckService(
            connection: $connection,
            redisClientFactory: $redis,
            appEnv: 'prod',
            appSecret: str_repeat('secure-', 6),
            appUrl: 'https://baander.app',
            oauthPrivateKeyPath: $privateKeyPath,
            oauthPublicKeyPath: $publicKeyPath,
            accessTokenSigning: $signing,
            accessTokenSecretPath: $secretPath,
            vapidPublicKey: '',
            vapidPrivateKey: '',
            mailerDsn: 'smtp://mail.baander.app:587',
            selfRegistration: $this->createStub(SelfRegistrationInterface::class),
            messengerWorkerHealth: new MessengerWorkerHealth($redis, new MockClock(), new HealthAlertTable()),
            workerProfileHealth: new WorkerProfileHealth($connection, new DeploymentProfile()),
        );
        $tester = new CommandTester(new ConfigValidateCommand($health));
        $code = $tester->execute(['--category' => 'env']);
        $rows = array_filter(
            explode("\n", $tester->getDisplay()),
            static fn (string $line): bool => str_contains($line, 'oauth_keys'),
        ) |> array_values(...);
        self::assertCount(1, $rows, $tester->getDisplay());

        return [$code, $rows[0], $tester->getDisplay()];
    }

    private function file(string $contents = 'key material of a test'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-config-validate-');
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

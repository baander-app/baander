<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Security;

use App\Kernel;
use App\Shared\Infrastructure\Security\ProductionSecrets;
use App\Shared\Infrastructure\Security\ProductionSecretsRefusedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

final class ProductionSecretsTest extends TestCase
{
    private const array PRIVATE = [
        'APP_SECRET' => 'f3b6c1e0a9d84b27a1c5e2f90d7b3a6481c0e5d2b9f7a3c64e8d1b0a7c5f2e93',
        'STREAM_URL_HMAC_SECRET' => '7c2e9a41d0b85f36e1a4c9d27b0f8e3a5d6c1b9e4f2a07d38b3e6f1c9a2d5074',
        'AUTH_TOTP_ENCRYPTION_KEY' => 'q83vEjRWeJASNFZ4kKu83RI0VniQq7zeEjRWeJCrvN4=',
        'REDIS_PASSWORD' => '5d1f0c7e9a2b4c68e3f1a0d9b7c2e4f6',
        'DATABASE_URL' => 'postgresql://baander:9e4c1a7f3b2d0e6c8a5b1d4f7e0c3a96@pooler:6432/baander?serverVersion=18&charset=utf8',
    ];

    /** The Web Push private key that `.env` committed until 2026-11-21. */
    private const string COMMITTED_VAPID_PRIVATE_KEY = 'XcgrUfkAEzytV6BH7A62gvcoNNBbBGpwK6PEcQe2wUw';

    public function testPrivateSecretsOf256BitsAndPasswordsOf32CharactersAreAccepted(): void
    {
        self::assertSame([], new ProductionSecrets()->problems($this->lookup([])));
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function refusedValues(): iterable
    {
        yield 'unset APP_SECRET' => ['APP_SECRET', null, 'APP_SECRET is not set'];
        yield 'empty APP_SECRET' => ['APP_SECRET', '', 'APP_SECRET is not set'];
        yield 'committed APP_SECRET' => ['APP_SECRET', 'change_me_in_production', 'APP_SECRET is a committed default'];
        yield 'committed development APP_SECRET' => ['APP_SECRET', 'aba6bf1488f290aaaf6f5a8371bd0f6c', 'APP_SECRET is a committed default'];
        yield 'committed stream secret' => ['STREAM_URL_HMAC_SECRET', 'dev-secret-change-me-in-production', 'STREAM_URL_HMAC_SECRET is a committed default'];
        yield 'example stream secret' => ['STREAM_URL_HMAC_SECRET', 'change-me-to-a-random-64-char-secret-in-production', 'STREAM_URL_HMAC_SECRET is a committed default'];
        yield 'committed TOTP key' => ['AUTH_TOTP_ENCRYPTION_KEY', 'vhDAUukeCl95XW2ZyaTcQbB67hk3cv0yLDiezobAarA=', 'AUTH_TOTP_ENCRYPTION_KEY is a committed default'];
        yield 'placeholder stream secret' => ['STREAM_URL_HMAC_SECRET', 'replace-with-a-separate-private-random-value', 'STREAM_URL_HMAC_SECRET is a placeholder'];
        // Git history keeps both, and each reads as base64url of more than 32 bytes.
        yield 'retired test APP_SECRET' => ['APP_SECRET', 'test-only-app-secret-never-use-in-production', 'APP_SECRET is a retired test value'];
        yield 'retired fixture stream secret' => ['STREAM_URL_HMAC_SECRET', 'fixture-test-only-stream-secret-not-for-production', 'STREAM_URL_HMAC_SECRET is a retired test value'];
        // The same 44 characters decode as base64 to 33 bytes; hexadecimal digits are measured as hexadecimal.
        yield '44-character hexadecimal APP_SECRET' => ['APP_SECRET', str_repeat('a1b2', 11), 'APP_SECRET holds less than 256 bits'];
        yield 'stream secret in no accepted encoding' => ['STREAM_URL_HMAC_SECRET', str_repeat('k9!x', 16), 'STREAM_URL_HMAC_SECRET is neither hexadecimal nor base64 or base64url'];
        yield 'short TOTP key' => ['AUTH_TOTP_ENCRYPTION_KEY', str_repeat("\x01", 31) |> base64_encode(...), 'AUTH_TOTP_ENCRYPTION_KEY is shorter than 32 bytes'];
        // The cipher takes a key of exactly 32 bytes and refuses any other length when it is built.
        yield 'long TOTP key' => ['AUTH_TOTP_ENCRYPTION_KEY', str_repeat("\x01", 33) |> base64_encode(...), 'AUTH_TOTP_ENCRYPTION_KEY is longer than 32 bytes'];
        yield 'TOTP key that is not base64' => ['AUTH_TOTP_ENCRYPTION_KEY', str_repeat('!', 44), 'AUTH_TOTP_ENCRYPTION_KEY is not base64'];
        yield 'unset Redis password' => ['REDIS_PASSWORD', null, 'REDIS_PASSWORD is not set'];
        yield 'committed Redis password' => ['REDIS_PASSWORD', 'baander', 'REDIS_PASSWORD is a committed default'];
        yield '31-character Redis password' => ['REDIS_PASSWORD', str_repeat('r', 31), 'REDIS_PASSWORD is shorter than 32 characters'];
        yield 'Redis URL with a 31-character password' => ['REDIS_URL', 'redis://baander:' . str_repeat('r', 31) . '@redis:6379', 'REDIS_URL\'s password is shorter than 32 characters'];
        yield 'Redis URL without a password' => ['REDIS_URL', 'redis://redis:6379', 'REDIS_URL has no password'];
        yield 'database URL with a 31-character password' => ['DATABASE_URL', 'postgresql://baander:' . str_repeat('d', 31) . '@pooler:6432/baander', 'DATABASE_URL\'s password is shorter than 32 characters'];
        yield 'control database URL with a 31-character encoded password' => ['DATABASE_CONTROL_URL', 'postgresql://baander_control:' . (str_repeat('@', 31) |> rawurlencode(...)) . '@pooler:6432/baander_control', 'DATABASE_CONTROL_URL\'s password is shorter than 32 characters'];
        yield 'unset database URL' => ['DATABASE_URL', null, 'DATABASE_URL is not set'];
        yield 'database URL without a password' => ['DATABASE_URL', 'postgresql://baander@pooler:6432/baander', 'DATABASE_URL has no password'];
        yield 'database URL with the committed password' => ['DATABASE_URL', 'postgresql://baander:baander@pooler:6432/baander?serverVersion=18', 'DATABASE_URL\'s password is a committed default'];
        yield 'control database URL with the committed password' => ['DATABASE_CONTROL_URL', 'postgresql://baander_control:baander@pooler:6432/baander_control', 'DATABASE_CONTROL_URL\'s password is a committed default'];
        yield 'database URL with a placeholder password' => ['DATABASE_URL', 'postgresql://baander:replace-with-a-private-database-password@pooler:6432/baander', 'DATABASE_URL\'s password is a placeholder'];
        yield 'committed Web Push private key' => ['VAPID_PRIVATE_KEY', self::COMMITTED_VAPID_PRIVATE_KEY, 'VAPID_PRIVATE_KEY is a committed key'];
    }

    public function testPasswordsOf32CharactersAreAccepted(): void
    {
        $lookup = $this->lookup([
            'REDIS_PASSWORD' => str_repeat('r', 32),
            'REDIS_URL' => 'redis://baander:' . (str_repeat('%', 32) |> rawurlencode(...)) . '@redis:6379',
            'DATABASE_URL' => 'postgresql://baander:' . str_repeat('d', 32) . '@pooler:6432/baander',
            'DATABASE_CONTROL_URL' => 'postgresql://baander_control:' . (str_repeat('@', 32) |> rawurlencode(...)) . '@pooler:6432/baander_control',
        ]);

        self::assertSame([], new ProductionSecrets()->problems($lookup));
    }

    public function testTheTotpKeyKeepsItsOwnRule(): void
    {
        // 43 hexadecimal digits are 32 bytes of base64; the 64-character hexadecimal floor is not applied to this key.
        $lookup = $this->lookup(['AUTH_TOTP_ENCRYPTION_KEY' => str_repeat('a', 43)]);

        self::assertSame([], new ProductionSecrets()->problems($lookup));
    }

    public function testTheTestEnvironmentValuesPassTheBootCheck(): void
    {
        // The tests boot production kernels on them; the preset refuses them.
        $values = new Dotenv()->parse((string) file_get_contents(dirname(__DIR__, 5) . '/.env.test'), '.env.test');
        $lookup = static fn (string $variable): ?string => $values[$variable] ?? null;

        self::assertSame([], new ProductionSecrets()->problems($lookup));
    }

    public function testAnUnknownEnvironmentIsRefusedBeforeTheKernelExists(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('APP_ENV must be dev, test or prod');

        new Kernel('staging', false);
    }

    public function testOptionalCredentialsMayBeUnsetOrPrivate(): void
    {
        $lookup = $this->lookup([
            'DATABASE_CONTROL_URL' => 'postgresql://baander_control:4b8e2d6f0a1c3e5d7f9a0b2c4d6e8f1a@pooler:6432/baander_control',
            'VAPID_PRIVATE_KEY' => 'k3Jt0vQx8bN2mZr5sWy7uA1cE4gH6iL9oP0qR2tU5vX',
        ]);

        self::assertSame([], new ProductionSecrets()->problems($lookup));
    }

    #[DataProvider('refusedValues')]
    public function testRefusedValueNamesTheVariableWithoutPrintingIt(string $variable, ?string $value, string $problem): void
    {
        $problems = new ProductionSecrets()->problems($this->lookup([$variable => $value]));

        self::assertCount(1, $problems);
        self::assertStringStartsWith($problem, $problems[0]);
        if ($value !== null && $value !== '') {
            self::assertStringNotContainsString($value, $problems[0]);
        }
    }

    public function testEveryValueCommittedInTheProjectEnvironmentFilesIsRefused(): void
    {
        $project = dirname(__DIR__, 5);
        $committed = [];
        foreach (['.env.dev', '.env.example'] as $file) {
            $values = self::parseWithoutProcessCredentials($project . '/' . $file);
            foreach ([...ProductionSecrets::VARIABLES, ...ProductionSecrets::CREDENTIAL_VARIABLES] as $variable) {
                if (($values[$variable] ?? '') !== '') {
                    $committed[] = [$variable, $values[$variable]];
                }
            }
        }

        self::assertNotEmpty($committed);
        foreach ($committed as [$variable, $value]) {
            $problems = new ProductionSecrets()->problems($this->lookup([$variable => $value]));
            self::assertCount(1, $problems, $variable . ' from a committed environment file is accepted');
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function valuesTheProductionKernelRefuses(): iterable
    {
        yield 'committed stream secret' => ['STREAM_URL_HMAC_SECRET', 'dev-secret-change-me-in-production', 'STREAM_URL_HMAC_SECRET is a committed default.'];
        // The same 44 characters decode as base64 to 33 bytes.
        yield '44-character hexadecimal APP_SECRET' => ['APP_SECRET', str_repeat('a1b2', 11), 'APP_SECRET holds less than 256 bits: a hexadecimal value needs 64 characters.'];
    }

    #[DataProvider('valuesTheProductionKernelRefuses')]
    public function testTheProductionKernelRefusesToBoot(string $variable, string $value, string $problem): void
    {
        $saved = [$_ENV[$variable] ?? null, $_SERVER[$variable] ?? null];
        $_ENV[$variable] = $_SERVER[$variable] = $value;
        $kernel = new Kernel('prod', false);
        try {
            $kernel->boot();
            self::fail('The production kernel booted with a refused ' . $variable . '.');
        } catch (ProductionSecretsRefusedException $refused) {
            self::assertContains($problem, $refused->problems);
        } finally {
            [$_ENV[$variable], $_SERVER[$variable]] = $saved;
            if ($saved[0] === null) {
                unset($_ENV[$variable]);
            }
            if ($saved[1] === null) {
                unset($_SERVER[$variable]);
            }
        }
    }

    /**
     * @param array<string, ?string> $overrides
     * @return \Closure(string): ?string
     */
    private function lookup(array $overrides): \Closure
    {
        $values = array_replace(self::PRIVATE, $overrides);

        return static fn (string $name): ?string => $values[$name] ?? null;
    }

    /**
     * Dotenv resolves ${NAME} from the process environment before the file's own values, so the
     * test environment's credentials would stand in for what the committed file says.
     *
     * @return array<string, string>
     */
    private static function parseWithoutProcessCredentials(string $path): array
    {
        $names = [...ProductionSecrets::VARIABLES, ...ProductionSecrets::CREDENTIAL_VARIABLES];
        $saved = [array_intersect_key($_ENV, array_flip($names)), array_intersect_key($_SERVER, array_flip($names))];
        foreach ($names as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
        try {
            return new Dotenv()->parse((string) file_get_contents($path), basename($path));
        } finally {
            [$environment, $server] = $saved;
            $_ENV += $environment;
            $_SERVER += $server;
        }
    }
}

<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use Baander\Core\Secrets;
use Baander\Deployment\Presets\GeneratedSecrets;
use Baander\Images\Inventory\Collector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GeneratedSecretsTest extends TestCase
{
    private const array ALL = ['APP_SECRET', 'STREAM_URL_HMAC_SECRET', 'AUTH_TOTP_ENCRYPTION_KEY', 'DB_PASSWORD', 'REDIS_PASSWORD'];
    private const string VOLUME = 'baander-preset-postgres';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander.app-generated-secrets-' . (random_bytes(8) |> bin2hex(...));
    }

    protected function tearDown(): void
    {
        Collector::remove($this->directory);
    }

    public function testANewInstallationGeneratesEveryOmittedSecretAtTheFloor(): void
    {
        $resolved = new GeneratedSecrets($this->directory)->resolve(self::ALL, self::VOLUME, self::volumeAbsent(...), []);

        self::assertSame(self::ALL, $resolved['generated']);
        $secrets = $resolved['secrets'];
        self::assertSame(self::ALL, array_keys($secrets));
        self::assertNull(Secrets::secretProblem('APP_SECRET', $secrets['APP_SECRET']));
        self::assertNull(Secrets::secretProblem('STREAM_URL_HMAC_SECRET', $secrets['STREAM_URL_HMAC_SECRET']));
        self::assertNull(Secrets::base64KeyProblem('AUTH_TOTP_ENCRYPTION_KEY', $secrets['AUTH_TOTP_ENCRYPTION_KEY']));
        // The TOTP cipher takes a key of exactly 32 bytes.
        self::assertSame(32, strlen((string) base64_decode($secrets['AUTH_TOTP_ENCRYPTION_KEY'], true)));
        foreach (['DB_PASSWORD', 'REDIS_PASSWORD'] as $variable) {
            self::assertNull(Secrets::passwordProblem($variable, $secrets[$variable]));
            // Letters, digits, "-", ".", "_" and "~" alone pass through percent-encoding unchanged.
            self::assertSame($secrets[$variable], rawurlencode($secrets[$variable]), $variable);
        }
        self::assertCount(5, array_unique($secrets));
        self::assertSame([], array_filter($secrets, Secrets::committed(...)));
    }

    public function testEachGeneratedSecretIsKeptInAFileOfItsOwnThatOnlyTheOwnerReads(): void
    {
        $secrets = new GeneratedSecrets($this->directory)->resolve(self::ALL, self::VOLUME, self::volumeAbsent(...), [])['secrets'];

        self::assertSame(0700, fileperms($this->directory) & 0777);
        foreach (self::ALL as $variable) {
            $path = $this->directory . '/' . $variable;
            self::assertSame(0600, fileperms($path) & 0777, $variable);
            self::assertSame($secrets[$variable], trim((string) file_get_contents($path)), $variable);
        }
    }

    public function testADeploymentWithDataRefusesTheSecretsItsDataDependsOnAndGeneratesNothing(): void
    {
        try {
            new GeneratedSecrets($this->directory)->resolve(self::ALL, self::VOLUME, self::volumePresent(...), []);
            self::fail('Generated a secret the stored data depends on.');
        } catch (\InvalidArgumentException $refused) {
            foreach (['APP_SECRET', 'AUTH_TOTP_ENCRYPTION_KEY', 'DB_PASSWORD'] as $variable) {
                self::assertStringContainsString($variable, $refused->getMessage());
            }
            self::assertStringNotContainsString('STREAM_URL_HMAC_SECRET', $refused->getMessage());
            self::assertStringNotContainsString('REDIS_PASSWORD', $refused->getMessage());
            self::assertStringContainsString(self::VOLUME, $refused->getMessage());
        }
        self::assertSame([], $this->keptFiles());
    }

    /** @return iterable<string, array{string}> */
    public static function secretsStoredDataDependsOn(): iterable
    {
        yield 'APP_SECRET' => ['APP_SECRET'];
        yield 'AUTH_TOTP_ENCRYPTION_KEY' => ['AUTH_TOTP_ENCRYPTION_KEY'];
        yield 'DB_PASSWORD' => ['DB_PASSWORD'];
    }

    #[DataProvider('secretsStoredDataDependsOn')]
    public function testADeploymentWithDataRefusesByName(string $variable): void
    {
        $others = array_diff(['APP_SECRET', 'AUTH_TOTP_ENCRYPTION_KEY', 'DB_PASSWORD'], [$variable]);
        try {
            new GeneratedSecrets($this->directory)->resolve([$variable, 'STREAM_URL_HMAC_SECRET'], self::VOLUME, self::volumePresent(...), []);
            self::fail('Generated ' . $variable . ' for a deployment that has data.');
        } catch (\InvalidArgumentException $refused) {
            self::assertStringContainsString($variable, $refused->getMessage());
            foreach ($others as $other) {
                self::assertStringNotContainsString($other, $refused->getMessage());
            }
        }
        self::assertSame([], $this->keptFiles());
    }

    /** @return iterable<string, array{string}> */
    public static function secretsNoStoredDataDependsOn(): iterable
    {
        yield 'STREAM_URL_HMAC_SECRET' => ['STREAM_URL_HMAC_SECRET'];
        yield 'REDIS_PASSWORD' => ['REDIS_PASSWORD'];
    }

    #[DataProvider('secretsNoStoredDataDependsOn')]
    public function testADeploymentWithDataGeneratesASecretNoStoredDataDependsOn(string $variable): void
    {
        $resolved = new GeneratedSecrets($this->directory)->resolve([$variable], self::VOLUME, self::volumePresent(...), []);

        self::assertSame([$variable], $resolved['generated']);
        self::assertSame([$variable], array_keys($resolved['secrets']));
        self::assertSame([$variable], $this->keptFiles());
    }

    public function testALaterStartReturnsTheKeptSecretsAndWritesNothing(): void
    {
        $secrets = new GeneratedSecrets($this->directory);
        $first = $secrets->resolve(self::ALL, self::VOLUME, self::volumeAbsent(...), []);
        $files = $this->fileIdentities();

        // The first start created the database volume and saved the configuration it ran on.
        $second = $secrets->resolve(self::ALL, self::VOLUME, self::volumePresent(...), $first['secrets']);

        self::assertSame($first['secrets'], $second['secrets']);
        self::assertSame([], $second['generated']);
        self::assertSame($files, $this->fileIdentities());
    }

    /** @return iterable<string, array{string}> */
    public static function everySecret(): iterable
    {
        foreach (self::ALL as $variable) {
            yield $variable => [$variable];
        }
    }

    #[DataProvider('everySecret')]
    public function testAKeptSecretTheDeploymentNoLongerRunsOnIsRefusedByName(string $variable): void
    {
        $secrets = new GeneratedSecrets($this->directory);
        $kept = $secrets->resolve(self::ALL, self::VOLUME, self::volumeAbsent(...), [])['secrets'];
        // The operator then supplied another value, a start used it, and the configuration leaves it out again.
        $supplied = self::anotherValue($variable);
        $files = $this->fileIdentities();

        $refused = null;
        try {
            $secrets->resolve(self::ALL, self::VOLUME, self::volumePresent(...), [$variable => $supplied] + $kept);
        } catch (\InvalidArgumentException $error) {
            $refused = $error;
        }

        self::assertNotNull($refused, 'Went back to a kept ' . $variable . ' the deployment no longer runs on.');
        self::assertStringContainsString($variable, $refused->getMessage());
        self::assertStringContainsString($this->directory, $refused->getMessage());
        foreach (array_diff(self::ALL, [$variable]) as $other) {
            self::assertStringNotContainsString($other, $refused->getMessage());
        }
        self::assertStringNotContainsString($supplied, $refused->getMessage());
        self::assertStringNotContainsString($kept[$variable], $refused->getMessage());
        self::assertSame($files, $this->fileIdentities());
    }

    public function testARefusedReturnToAKeptSecretGeneratesNoOtherSecret(): void
    {
        $secrets = new GeneratedSecrets($this->directory);
        $kept = $secrets->resolve(self::ALL, self::VOLUME, self::volumeAbsent(...), [])['secrets'];
        unlink($this->directory . '/REDIS_PASSWORD');

        $refused = null;
        try {
            $secrets->resolve(self::ALL, self::VOLUME, self::volumePresent(...), ['APP_SECRET' => self::anotherValue('APP_SECRET')] + $kept);
        } catch (\InvalidArgumentException $error) {
            $refused = $error;
        }

        self::assertNotNull($refused, 'Went back to a kept APP_SECRET the deployment no longer runs on.');
        self::assertFileDoesNotExist($this->directory . '/REDIS_PASSWORD');
    }

    public function testTheValueLastUsedWrittenToTheKeptFileIsReturned(): void
    {
        $secrets = new GeneratedSecrets($this->directory);
        $kept = $secrets->resolve(self::ALL, self::VOLUME, self::volumeAbsent(...), [])['secrets'];
        $supplied = self::anotherValue('APP_SECRET');
        file_put_contents($this->directory . '/APP_SECRET', $supplied . "\n");

        $resolved = $secrets->resolve(self::ALL, self::VOLUME, self::volumePresent(...), ['APP_SECRET' => $supplied] + $kept);

        self::assertSame($supplied, $resolved['secrets']['APP_SECRET']);
        self::assertSame([], $resolved['generated']);
    }

    #[DataProvider('secretsNoStoredDataDependsOn')]
    public function testADeletedKeptFileGivesAFreshSecretWhereNoStoredDataDependsOnIt(string $variable): void
    {
        $secrets = new GeneratedSecrets($this->directory);
        $kept = $secrets->resolve(self::ALL, self::VOLUME, self::volumeAbsent(...), [])['secrets'];
        $supplied = self::anotherValue($variable);
        unlink($this->directory . '/' . $variable);

        $resolved = $secrets->resolve([$variable], self::VOLUME, self::volumePresent(...), [$variable => $supplied] + $kept);

        self::assertSame([$variable], $resolved['generated']);
        self::assertNotContains($resolved['secrets'][$variable], [$supplied, $kept[$variable]]);
    }

    public function testOnlyTheOmittedSecretsAreGeneratedAndReturned(): void
    {
        $resolved = new GeneratedSecrets($this->directory)->resolve(['REDIS_PASSWORD', 'DB_PASSWORD'], self::VOLUME, self::volumeAbsent(...), []);

        self::assertSame(['REDIS_PASSWORD', 'DB_PASSWORD'], array_keys($resolved['secrets']));
        self::assertSame(['DB_PASSWORD', 'REDIS_PASSWORD'], $this->keptFiles());
    }

    public function testAKeptSecretBelowTheFloorIsRefusedAndNeverGeneratedAgain(): void
    {
        $secrets = new GeneratedSecrets($this->directory);
        $secrets->resolve(self::ALL, self::VOLUME, self::volumeAbsent(...), []);
        $path = $this->directory . '/APP_SECRET';
        file_put_contents($path, "a1b2c3\n");
        $files = $this->fileIdentities();

        foreach ([self::volumeAbsent(...), self::volumePresent(...)] as $volumeExists) {
            $refused = null;
            try {
                $secrets->resolve(self::ALL, self::VOLUME, $volumeExists, []);
            } catch (\RuntimeException $error) {
                $refused = $error;
            }
            self::assertNotNull($refused, 'Accepted or replaced a damaged kept secret.');
            self::assertStringContainsString('The kept secret ' . $path, $refused->getMessage());
            self::assertStringNotContainsString('a1b2c3', $refused->getMessage());
        }
        self::assertSame($files, $this->fileIdentities());
    }

    /** @return iterable<string, array{string, string}> */
    public static function keptFilesWithAControlCharacter(): iterable
    {
        // Each value meets its variable's rule once the control character is taken out.
        yield 'database password saved with CRLF' => ['DB_PASSWORD', str_repeat('c3', 32) . "\r\n"];
        yield 'TOTP key saved with CRLF' => ['AUTH_TOTP_ENCRYPTION_KEY', (str_repeat("\x07", 32) |> base64_encode(...)) . "\r\n"];
        yield 'Redis password with a tab inside' => ['REDIS_PASSWORD', str_repeat('c3', 16) . "\t" . str_repeat('c3', 16) . "\n"];
    }

    #[DataProvider('keptFilesWithAControlCharacter')]
    public function testAKeptValueWithAControlCharacterIsRefusedByItsFile(string $variable, string $content): void
    {
        $secrets = new GeneratedSecrets($this->directory);
        $secrets->resolve(self::ALL, self::VOLUME, self::volumeAbsent(...), []);
        $path = $this->directory . '/' . $variable;
        file_put_contents($path, $content);

        $refused = null;
        try {
            $secrets->resolve(self::ALL, self::VOLUME, self::volumePresent(...), []);
        } catch (\RuntimeException $error) {
            $refused = $error;
        }

        self::assertNotNull($refused, 'Accepted a kept ' . $variable . ' that holds a control character.');
        self::assertStringContainsString('The kept secret ' . $path, $refused->getMessage());
        self::assertStringNotContainsString(trim($content), $refused->getMessage());
    }

    public function testTheNoticeNamesEachGeneratedSecretAndItsDirectoryAndAsksForABackup(): void
    {
        $secrets = new GeneratedSecrets($this->directory);
        $resolved = $secrets->resolve(self::ALL, self::VOLUME, self::volumeAbsent(...), []);

        $notice = $secrets->notice($resolved['generated']);

        foreach (self::ALL as $variable) {
            self::assertStringContainsString($variable, $notice);
            self::assertStringNotContainsString($resolved['secrets'][$variable], $notice);
        }
        self::assertStringContainsString($this->directory, $notice);
        self::assertStringContainsString('Back up', $notice);
        self::assertStringContainsString('database', $notice);
    }

    /** A value an operator could supply for the variable: one that meets its rule and that no generation returned. */
    private static function anotherValue(string $variable): string
    {
        return $variable === 'AUTH_TOTP_ENCRYPTION_KEY' ? str_repeat("\x07", 32) |> base64_encode(...) : str_repeat('c3', 32);
    }

    private static function volumeAbsent(string $volume): bool
    {
        self::assertSame(self::VOLUME, $volume);

        return false;
    }

    private static function volumePresent(string $volume): bool
    {
        self::assertSame(self::VOLUME, $volume);

        return true;
    }

    /** @return list<string> The names of the files the directory holds. */
    private function keptFiles(): array
    {
        return is_dir($this->directory) ? array_diff(scandir($this->directory) ?: [], ['.', '..']) |> array_values(...) : [];
    }

    /**
     * Each kept file's content digest, inode and modification time: a rewrite with the same
     * content still changes the inode.
     *
     * @return array<string, array{string, int, int}>
     */
    private function fileIdentities(): array
    {
        clearstatcache();
        $identities = [];
        foreach ($this->keptFiles() as $name) {
            $path = $this->directory . '/' . $name;
            $identities[$name] = [(string) hash_file('sha256', $path), (int) fileinode($path), (int) filemtime($path)];
        }

        return $identities;
    }
}

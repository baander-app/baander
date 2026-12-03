<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command\OAuth;

use App\Auth\Application\DTO\AccessTokenClaims;
use App\Auth\Infrastructure\Security\OAuth\HmacAccessTokenSigningKey;
use App\Auth\Infrastructure\Security\OAuth\RsaAccessTokenSigningKey;
use App\Command\OAuth\GenerateKeysCommand;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

final class GenerateKeysCommandTest extends TestCase
{
    private string $keyDir;
    private string $privateKeyPath;
    private string $publicKeyPath;
    private string $secretPath;

    protected function setUp(): void
    {
        $this->keyDir = sys_get_temp_dir() . '/baander_oauth_' . bin2hex(random_bytes(6));
        $this->privateKeyPath = $this->keyDir . '/private.key';
        $this->publicKeyPath = $this->keyDir . '/public.key';
        $this->secretPath = $this->keyDir . '/access-token.secret';
        mkdir($this->keyDir, 0755, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->privateKeyPath);
        @unlink($this->publicKeyPath);
        @unlink($this->secretPath);
        @rmdir($this->keyDir);
    }

    public function testConfigureSetsNameAndDescription(): void
    {
        $command = $this->createCommand();

        $this->assertSame('app:oauth:generate-keys', $command->getName());
        $this->assertSame(
            'Create the access token signing key of the configured mode: an HMAC secret or an RSA key pair.',
            $command->getDescription(),
        );
    }

    public function testConfigureSetsHelpText(): void
    {
        $command = $this->createCommand();

        $this->assertStringContainsString('HMAC secret', $command->getHelp());
        $this->assertStringContainsString('RSA key pair', $command->getHelp());
    }

    /**
     * The default mode needs a secret of 256 bits and no key pair. Key files an instance kept
     * from the other mode are left as they are.
     */
    public function testInHmacModeItCreatesAPrivateSecretOf256BitsAndLeavesKeyFilesAlone(): void
    {
        file_put_contents($this->privateKeyPath, 'kept private');
        $tester = new CommandTester($this->createCommand('hmac'));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $secret = (string) file_get_contents($this->secretPath);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\n\z/', $secret);
        $this->assertSame(0600, fileperms($this->secretPath) & 0777);
        $this->assertStringNotContainsString(trim($secret), $tester->getDisplay());
        $this->assertStringContainsString($this->secretPath, $tester->getDisplay());
        $this->assertSame('kept private', file_get_contents($this->privateKeyPath));
        $this->assertFileDoesNotExist($this->publicKeyPath);
        $key = new HmacAccessTokenSigningKey($this->secretPath);
        $tokenId = bin2hex(random_bytes(20));
        $this->assertSame($tokenId, $key->tokenIdOf($key->sign($this->claims($tokenId))));
    }

    public function testInHmacModeItRefusesAnExistingSecretAndKeepsIt(): void
    {
        file_put_contents($this->secretPath, "existing secret\n");
        $tester = new CommandTester($this->createCommand('hmac'));

        $this->assertSame(Command::FAILURE, $tester->execute([], ['interactive' => false]));
        $this->assertSame("existing secret\n", file_get_contents($this->secretPath));
        $this->assertStringContainsString('app:auth:rotate-secrets', $tester->getDisplay());
    }

    public function testInRsaModeItCreatesNoSecret(): void
    {
        $this->assertSame(Command::SUCCESS, new CommandTester($this->createCommand('rsa'))->execute([]));

        $this->assertFileExists($this->privateKeyPath);
        $this->assertFileDoesNotExist($this->secretPath);
    }

    /** @return iterable<string, array{string}> */
    public static function settingsThatNameNoMode(): iterable
    {
        yield 'an empty value' => [''];
        yield 'an algorithm name' => ['RS256'];
        yield 'another case' => ['HMAC'];
    }

    #[DataProvider('settingsThatNameNoMode')]
    public function testASettingThatNamesNoModeCreatesNothing(string $signing): void
    {
        $tester = new CommandTester($this->createCommand($signing));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('OAUTH_ACCESS_TOKEN_SIGNING', $tester->getDisplay());
        $this->assertFileDoesNotExist($this->secretPath);
        $this->assertFileDoesNotExist($this->privateKeyPath);
        $this->assertFileDoesNotExist($this->publicKeyPath);
    }

    public function testExecuteCreatesPrivateKeyAndPublicKey(): void
    {
        $tester = new CommandTester($this->createCommand());
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertFileExists($this->privateKeyPath);
        $this->assertFileExists($this->publicKeyPath);

        $privatePem = (string) file_get_contents($this->privateKeyPath);
        $publicPem = (string) file_get_contents($this->publicKeyPath);

        $this->assertStringContainsString('PRIVATE KEY', $privatePem);
        $this->assertStringContainsString('PUBLIC KEY', $publicPem);
        $this->assertStringContainsString('Keys generated', $tester->getDisplay());
        $privateKey = openssl_pkey_get_private($privatePem);
        $this->assertNotFalse($privateKey);
        $details = openssl_pkey_get_details($privateKey);
        $this->assertNotFalse($details);
        $this->assertSame($details['key'], $publicPem);
        $this->assertSame(0600, fileperms($this->privateKeyPath) & 0777);
        $this->assertSame(0600, fileperms($this->publicKeyPath) & 0777);
    }

    /** A pair an instance created before keeps signing access tokens and recognizing its own. */
    public function testThePairItCreatesSignsAndVerifiesAccessTokens(): void
    {
        $this->assertSame(Command::SUCCESS, new CommandTester($this->createCommand())->execute([]));

        $key = new RsaAccessTokenSigningKey($this->privateKeyPath, $this->publicKeyPath);
        $tokenId = bin2hex(random_bytes(20));

        $this->assertSame($tokenId, $key->tokenIdOf($key->sign($this->claims($tokenId))));
    }

    public function testExecuteCreatesParentDirectoryWhenMissing(): void
    {
        $nestedDir = $this->keyDir . '/nested/deep';
        $command = $this->rsaCommand($nestedDir . '/oauth-private.key', $nestedDir . '/oauth-public.key');

        $tester = new CommandTester($command);
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertFileExists($nestedDir . '/oauth-private.key');

        // Cleanup the nested structure.
        @unlink($nestedDir . '/oauth-private.key');
        @unlink($nestedDir . '/oauth-public.key');
        @rmdir($nestedDir);
        @rmdir($this->keyDir . '/nested');
    }

    public function testExecuteRefusesAnExistingPrivateKeyWithoutPrompting(): void
    {
        file_put_contents($this->privateKeyPath, 'existing');
        $tester = new CommandTester($this->createCommand());
        $tester->setInputs(['yes']);
        $exitCode = $tester->execute([], ['interactive' => false]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertSame('existing', file_get_contents($this->privateKeyPath));
        $this->assertFileDoesNotExist($this->publicKeyPath);
        $this->assertStringContainsString('app:auth:rotate-secrets', $tester->getDisplay());
    }

    public function testExecuteRefusesAnExistingPublicKey(): void
    {
        file_put_contents($this->publicKeyPath, 'existing public');
        $tester = new CommandTester($this->createCommand());

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertSame('existing public', file_get_contents($this->publicKeyPath));
        $this->assertFileDoesNotExist($this->privateKeyPath);
    }

    public function testExecuteRefusesBothExistingKeysAndPreservesTheirBytes(): void
    {
        file_put_contents($this->privateKeyPath, 'existing private');
        file_put_contents($this->publicKeyPath, 'existing public');
        $tester = new CommandTester($this->createCommand());
        $tester->setInputs(['yes']);

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertSame('existing private', file_get_contents($this->privateKeyPath));
        $this->assertSame('existing public', file_get_contents($this->publicKeyPath));
    }

    public function testExecuteRefusesDanglingSymlinksAtEitherTarget(): void
    {
        foreach ([$this->privateKeyPath, $this->publicKeyPath] as $path) {
            symlink($this->keyDir . '/missing', $path);
            $tester = new CommandTester($this->createCommand());

            $this->assertSame(Command::FAILURE, $tester->execute([]));
            $this->assertTrue(is_link($path));
            $this->assertFileDoesNotExist($this->keyDir . '/missing');
            $otherPath = $path === $this->privateKeyPath ? $this->publicKeyPath : $this->privateKeyPath;
            $this->assertFileDoesNotExist($otherPath);
            unlink($path);
        }
    }

    public function testExecuteRefusesSymlinkToAnExistingKey(): void
    {
        $target = $this->keyDir . '/existing';
        file_put_contents($target, 'existing private');
        symlink($target, $this->privateKeyPath);
        try {
            $tester = new CommandTester($this->createCommand());
            $this->assertSame(Command::FAILURE, $tester->execute([]));
            $this->assertSame('existing private', file_get_contents($target));
            $this->assertTrue(is_link($this->privateKeyPath));
            $this->assertFileDoesNotExist($this->publicKeyPath);
        } finally {
            unlink($target);
        }
    }

    public function testExecuteRefusesIdenticalTargetsIncludingPathAliases(): void
    {
        foreach ([$this->privateKeyPath, $this->keyDir . '/./private.key'] as $publicPath) {
            $tester = new CommandTester($this->rsaCommand($this->privateKeyPath, $publicPath));
            $this->assertSame(Command::FAILURE, $tester->execute([]));
            $this->assertFileDoesNotExist($this->privateKeyPath);
        }
    }

    public function testExecuteRefusesSymlinkedParentDirectories(): void
    {
        $alias = $this->keyDir . '/alias';
        symlink($this->keyDir, $alias);
        try {
            $tester = new CommandTester($this->rsaCommand($alias . '/private.key', $alias . '/public.key'));
            $this->assertSame(Command::FAILURE, $tester->execute([]));
            $this->assertFileDoesNotExist($this->privateKeyPath);
            $this->assertFileDoesNotExist($this->publicKeyPath);
        } finally {
            unlink($alias);
        }
    }

    public function testSecondCreateFailurePreservesAFileCreatedByAnotherInvocation(): void
    {
        $process = $this->runWithWriteFailure('race');
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->privateKeyPath);
        $this->assertSame('other invocation', file_get_contents($this->publicKeyPath));
    }

    public function testSecondWriteFailureRemovesBothFilesCreatedByThisInvocation(): void
    {
        $process = $this->runWithWriteFailure('write');
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->privateKeyPath);
        $this->assertFileDoesNotExist($this->publicKeyPath);
    }

    public function testInsecureStreamModeRemovesBothFilesCreatedByThisInvocation(): void
    {
        $process = $this->runWithWriteFailure('permissions');
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->privateKeyPath);
        $this->assertFileDoesNotExist($this->publicKeyPath);
    }

    public function testInvalidExportedPemDoesNotCreateEitherOutput(): void
    {
        $process = $this->runWithWriteFailure('pem');
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->privateKeyPath);
        $this->assertFileDoesNotExist($this->publicKeyPath);
    }

    public function testFailureCleanupPreservesReplacementOfAnOwnedFile(): void
    {
        $process = $this->runWithWriteFailure('replacement');
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('replacement bytes', file_get_contents($this->privateKeyPath));
        $this->assertFileDoesNotExist($this->publicKeyPath);
    }

    public function testReplacementAfterSuccessfulWritesCannotReportSuccess(): void
    {
        $process = $this->runWithWriteFailure('replacement-success');
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('replacement bytes', file_get_contents($this->privateKeyPath));
        $this->assertFileDoesNotExist($this->publicKeyPath);
        $this->assertStringContainsString('replaced during initialization', $process->getOutput());
    }

    public function testSymlinkSwapAfterExclusiveOpenDoesNotModifyTheExternalTarget(): void
    {
        $externalPath = $this->keyDir . '/external.key';
        file_put_contents($externalPath, 'external bytes');
        chmod($externalPath, 0644);
        try {
            $process = $this->runWithWriteFailure('symlink-swap');
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $this->assertSame('external bytes', file_get_contents($externalPath));
            clearstatcache(true, $externalPath);
            $this->assertSame(0644, fileperms($externalPath) & 0777);
            $this->assertTrue(is_link($this->publicKeyPath));
            $this->assertFileDoesNotExist($this->privateKeyPath);
        } finally {
            unlink($externalPath);
        }
    }

    private function runWithWriteFailure(string $failure): Process
    {
        // Function overrides live only in the child process; all actual files are local.
        $script = <<<'PHP'
namespace App\Command\OAuth {
    function fopen(string $path, string $mode) {
        if ($path === $GLOBALS['publicPath'] && $GLOBALS['failure'] === 'race') {
            \file_put_contents($path, 'other invocation');
        }
        $stream = \fopen($path, $mode);
        if ($path === $GLOBALS['publicPath'] && $GLOBALS['failure'] === 'symlink-swap') {
            \unlink($path);
            \symlink(\dirname($path) . '/external.key', $path);
        }
        return $stream;
    }
    function fwrite($stream, string $contents) {
        if (\stream_get_meta_data($stream)['uri'] === $GLOBALS['publicPath'] && \in_array($GLOBALS['failure'], ['replacement', 'replacement-success'], true)) {
            \unlink($GLOBALS['privatePath']);
            \file_put_contents($GLOBALS['privatePath'], 'replacement bytes');
            if ($GLOBALS['failure'] === 'replacement') {
                return false;
            }
        }
        if (\stream_get_meta_data($stream)['uri'] === $GLOBALS['publicPath'] && $GLOBALS['failure'] === 'write') {
            \fwrite($stream, \substr($contents, 0, 12));
            return false;
        }
        return \fwrite($stream, $contents);
    }
    function fstat($stream) {
        $stat = \fstat($stream);
        if ($stat !== false && \stream_get_meta_data($stream)['uri'] === $GLOBALS['publicPath'] && $GLOBALS['failure'] === 'permissions') {
            $stat['mode'] = ($stat['mode'] & ~0777) | 0644;
        }
        return $stat;
    }
    function openssl_pkey_export($key, &$output): bool {
        if ($GLOBALS['failure'] === 'pem') {
            $output = 'invalid private PEM';
            return true;
        }
        return \openssl_pkey_export($key, $output);
    }
}
namespace {
    require $argv[1];
    $GLOBALS['privatePath'] = $argv[2];
    $GLOBALS['publicPath'] = $argv[3];
    $GLOBALS['failure'] = $argv[4];
    $tester = new \Symfony\Component\Console\Tester\CommandTester(new \App\Command\OAuth\GenerateKeysCommand('rsa', \dirname($argv[2]) . '/access-token.secret', $argv[2], $argv[3]));
    $code = $tester->execute([], ['interactive' => false]);
    echo $tester->getDisplay();
    exit($code === \Symfony\Component\Console\Command\Command::FAILURE ? 0 : 1);
}
PHP;
        $process = new Process([
            PHP_BINARY, '-r', $script, dirname(__DIR__, 4) . '/vendor/autoload.php',
            $this->privateKeyPath, $this->publicKeyPath, $failure,
        ]);
        $process->run();

        return $process;
    }

    private function createCommand(string $signing = 'rsa'): GenerateKeysCommand
    {
        return new GenerateKeysCommand($signing, $this->secretPath, $this->privateKeyPath, $this->publicKeyPath);
    }

    private function rsaCommand(string $privateKeyPath, string $publicKeyPath): GenerateKeysCommand
    {
        return new GenerateKeysCommand('rsa', $this->secretPath, $privateKeyPath, $publicKeyPath);
    }

    private function claims(string $tokenId): AccessTokenClaims
    {
        return new AccessTokenClaims(
            issuer: 'https://baander.app',
            tokenId: $tokenId,
            subject: 'listener-public-id',
            clientId: 'client-public-id',
            scopes: [],
            expiresAt: new DateTimeImmutable('+10 minutes'),
        );
    }
}

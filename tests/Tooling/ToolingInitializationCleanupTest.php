<?php

declare(strict_types=1);

namespace Baander\Tests\Tooling;

use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolingInitializationCleanupTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-init-cleanup-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        mkdir($this->directory . '/certificates', 0700);
        file_put_contents($this->directory . '/certificates/ca.pem', 'private connection material');
        mkdir($this->directory . '/certificates/cert.pem', 0700);
    }

    protected function tearDown(): void
    {
        Collector::remove($this->directory);
    }

    /** @return iterable<string,array{string}> */
    public static function entrypoints(): iterable
    {
        yield 'inventory' => ['inventory'];
        yield 'static check' => ['static'];
    }

    /**
     * Docker TLS settings whose certificate is a directory, so transport preparation fails
     * after it has copied the CA file.
     *
     * @param list<string> $arguments
     */
    private function runWithUnreadableCertificate(array $arguments): ProcessResult
    {
        $environment = array_replace(getenv(), [
            'TMPDIR' => $this->directory,
            'BAANDER_DOCKER_EXECUTABLE' => '/usr/bin/true',
            'DOCKER_HOST' => 'unix:///baander.app/docker.sock',
            'DOCKER_TLS' => '1',
            'DOCKER_CERT_PATH' => $this->directory . '/certificates',
        ]);
        unset($environment['DOCKER_CONTEXT'], $environment['BAANDER_TEST_DOCKER_CONTEXT'], $environment['DOCKER_TLS_VERIFY']);
        $executor = new EngineExecutor(ExecutionContext::bounded(20, $environment));
        try {
            return $executor->run(new ProcessSpec([PHP_BINARY, ...$arguments], environment: $environment), new CompletionPolicy(null));
        } finally {
            $executor->close();
        }
    }

    #[DataProvider('entrypoints')]
    public function testPartialTransportPreparationIsRemovedWhenPreflightFails(string $workflow): void
    {
        $scripts = dirname(__DIR__, 2) . '/scripts';
        $result = $this->runWithUnreadableCertificate($workflow === 'inventory'
            ? [$scripts . '/packaged_inventory.php', 'collect', '--image', 'baander.app/app:fixture', '--target', 'production', '--revision', 'abc', '--output', $this->directory . '/bundle', '--session', $this->directory . '/session']
            : [$scripts . '/check-backend-container.php', '--image', 'baander.app/app:fixture', '--', 'php', '-v']);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('Docker TLS connection material is unreadable: cert.pem', $result->stderr);
        self::assertSame('', $result->stdout);
        self::assertSame([], glob($this->directory . '/baander-check-*'));
        self::assertDirectoryDoesNotExist($this->directory . '/session');
        self::assertSame('private connection material', file_get_contents($this->directory . '/certificates/ca.pem'));
    }

    public function testKeptImageRemovalTakesThePartialTransportWhenPreflightFails(): void
    {
        $script = dirname(__DIR__, 2) . '/scripts/check-backend-container.php';
        $kept = $this->directory . '/kept';
        $result = $this->runWithUnreadableCertificate([$script, '--keep-image', $kept, '--command', 'php -v']);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('Docker TLS connection material is unreadable: cert.pem', $result->stderr);
        self::assertSame([], glob($this->directory . '/baander-check-*'));
        self::assertFileExists($kept . '/transport/ca.pem');
        $removal = $this->runWithUnreadableCertificate([$script, '--remove-image', $kept]);
        self::assertSame(0, $removal->exitCode, $removal->stderr);
        self::assertDirectoryDoesNotExist($kept);
        self::assertSame('private connection material', file_get_contents($this->directory . '/certificates/ca.pem'));
    }

    public function testExistingSessionDataIsPreservedWhenCollectionCannotOwnIt(): void
    {
        $session = $this->directory . '/session';
        mkdir($session, 0700);
        file_put_contents($session . '/saved-recovery-record', 'preserve this session');
        $environment = array_replace(getenv(), ['TMPDIR' => $this->directory]);
        $executor = new EngineExecutor(ExecutionContext::bounded(20, $environment));
        try {
            $result = $executor->run(new ProcessSpec([
                PHP_BINARY, dirname(__DIR__, 2) . '/scripts/packaged_inventory.php', 'collect',
                '--image', 'baander.app/app:fixture', '--target', 'production', '--revision', 'abc',
                '--output', $this->directory . '/bundle', '--session', $session,
            ], environment: $environment), new CompletionPolicy(null));
        } finally {
            $executor->close();
        }
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('Inventory session is not empty', $result->stderr);
        self::assertSame('preserve this session', file_get_contents($session . '/saved-recovery-record'));
        self::assertDirectoryDoesNotExist($session . '/transport');
    }
}

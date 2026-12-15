<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevQualification\Acceptance\Support;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\TestCase;

/** The acceptance entries that `scripts/test.php` composes, started as their callers start them. */
final class AcceptanceEntriesTest extends TestCase
{
    private string $directory;
    private EngineExecutor $executor;

    protected function setUp(): void
    {
        $this->directory = Support::temporary('baander-acceptance-entries-');
        mkdir($this->directory . '/bin');
        file_put_contents($this->directory . '/bin/docker', "#!/bin/sh\necho \"\$@\" >> " . escapeshellarg($this->directory . '/docker.log') . "\nexit 1\n");
        chmod($this->directory . '/bin/docker', 0755);
        $this->executor = new EngineExecutor(ExecutionContext::bounded(120, getenv()));
    }

    protected function tearDown(): void
    {
        $this->executor->close();
        Support::removeTree($this->directory);
    }

    /**
     * @param list<string> $command
     * @param array<string,string> $environment
     */
    private function start(array $command, array $environment = []): ProcessResult
    {
        return $this->executor->run(new ProcessSpec(
            $command,
            environment: [...ProcessEnvironment::clean(), 'PATH' => $this->directory . '/bin:' . getenv('PATH'), ...$environment],
            processGroup: true,
            replaceEnvironment: true,
        ), new CompletionPolicy(null));
    }

    /**
     * @param list<string> $arguments
     * @param array<string,string> $environment
     */
    private function test(array $arguments, array $environment = []): ProcessResult
    {
        return $this->start([PHP_BINARY, dirname(__DIR__, 3) . '/scripts/test.php', ...$arguments], $environment);
    }

    public function testAMissingHostPrerequisiteExitsSeventyEight(): void
    {
        // The process-group launcher needs setsid and bash; NetworkManager's nmcli stays out of reach.
        mkdir($this->directory . '/launcher');
        foreach (['setsid', 'bash'] as $tool) {
            symlink(ProcessEnvironment::executable($tool) ?? self::fail($tool . ' is not installed.'), $this->directory . '/launcher/' . $tool);
        }
        $result = $this->test(['run', 'dev-environment-host'], ['PATH' => $this->directory . '/launcher']);

        self::assertSame(78, $result->exitCode, $result->stderr);
        self::assertSame('', $result->stdout);
        self::assertMatchesRegularExpression('/^HOST PREREQUISITE BLOCKED: .+\nscripts\/test\.php run dev-environment-host: failed \(exit 78\) in [0-9.]+ s\n$/D', $result->stderr);
    }

    public function testTheBlurayCheckTakesThreePathsAndRefusesOptions(): void
    {
        foreach ([['--ffmpeg=/opt/ffmpeg', '--hdmv_folder=/fixtures/hdmv'], ['/opt/ffmpeg', '/fixtures/hdmv']] as $arguments) {
            $result = $this->test(['run', 'bluray-title-input', ...$arguments]);
            self::assertSame(2, $result->exitCode, $result->stderr);
            self::assertStringContainsString("\nUsage: php scripts/test.php run bluray-title-input FFMPEG HDMV_FOLDER HDMV_ISO\n", $result->stderr);
        }
        self::assertStringStartsWith('Expected ffmpeg hdmv_folder hdmv_iso.', $result->stderr);

        $result = $this->test(['run', 'bluray-title-input', $this->directory . '/missing-ffmpeg', $this->directory, $this->directory]);
        self::assertSame(1, $result->exitCode, $result->stderr);
        self::assertStringStartsWith('No such file or directory: ' . $this->directory . "/missing-ffmpeg\n", $result->stderr);
    }

    public function testTheDelegatingXdebugScriptStartsTheDrill(): void
    {
        $result = $this->start(['bash', dirname(__DIR__, 3) . '/scripts/test-dev-xdebug-container.sh'], ['DOCKER_HOST' => 'unix:///baander.app/docker.sock']);

        self::assertSame(1, $result->exitCode, $result->stderr);
        self::assertFileExists($this->directory . '/docker.log');
        self::assertMatchesRegularExpression('/\nscripts\/test\.php run dev-xdebug: failed \(exit 1\) in [0-9.]+ s\n$/D', "\n" . $result->stderr);
    }

    public function testTheCheckpointHookChecksItsArgumentsAndPrintsNoSummary(): void
    {
        $result = $this->test(['hook', 'two-command-browser', 'cleanup', $this->directory]);
        self::assertSame(1, $result->exitCode);
        self::assertSame("Usage: php scripts/test.php hook two-command-browser PHASE ARTIFACTS BASE_URL [NETWORK [UPSTREAM]]\n", $result->stderr);

        $result = $this->test(['hook', 'two-command-browser', 'cleanup', $this->directory, 'http://127.0.0.1', '../network']);
        self::assertSame(1, $result->exitCode);
        self::assertSame("Browser network must be \"host\" or a Docker network name.\n", $result->stderr);

        $result = $this->test(['hook', 'two-command-browser', 'cleanup', $this->directory, 'http://127.0.0.1']);
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame('', $result->stderr);
        self::assertFileDoesNotExist($this->directory . '/docker.log');

        self::assertSame(2, $this->test(['run', 'two-command-browser'])->exitCode);
    }
}

<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Backend;

use Baander\Configuration\ApplicationLayout;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StaticCheckStagingStatusTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-staging-status-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        foreach (['source/vendor/composer', 'source/scripts/vendor/composer', 'source/packages/baander-configuration/resources', 'bin'] as $path) {
            mkdir($this->directory . '/' . $path, 0700, true);
        }
        file_put_contents($this->directory . '/source/vendor/autoload.php', '<?php');
        file_put_contents($this->directory . '/source/scripts/vendor/autoload.php', '<?php');
        file_put_contents($this->directory . '/source/composer.lock', '{"packages":[],"packages-dev":[]}');
        file_put_contents($this->directory . '/source/vendor/composer/installed.json', '{"packages":[]}');
        file_put_contents($this->directory . '/source/scripts/composer.lock', '{"packages":[],"packages-dev":[]}');
        file_put_contents($this->directory . '/source/scripts/vendor/composer/installed.json', '{"packages":[]}');
        $layout = ApplicationLayout::load()->toArray();
        file_put_contents($this->directory . '/source/packages/baander-configuration/resources/application-layout.json', json_encode($layout));
        $executor = new EngineExecutor(ExecutionContext::bounded(30, getenv()));
        try {
            $executor->run(new ProcessSpec(['git', 'init', '-b', 'fixture'], cwd: $this->directory . '/source'));
        } finally {
            $executor->close();
        }
    }

    protected function tearDown(): void
    {
        Collector::remove($this->directory);
    }

    /**
     * Runs StaticCheck::main on the fixture checkout in a child process whose temporary
     * directory, PATH and Docker executable point into the fixture.
     *
     * @param list<string> $arguments
     */
    private function main(string $docker, array $arguments): ProcessResult
    {
        $directory = $this->directory;
        $environment = array_replace(getenv(), [
            'TMPDIR' => $directory,
            'PATH' => $directory . '/bin:' . getenv('PATH'),
            'BAANDER_DOCKER_EXECUTABLE' => dirname(__DIR__, 4) . '/packages/baander-dev-ci/tests/Backend/Fixtures/' . $docker,
            'DOCKER_HOST' => 'unix:///baander.app/docker.sock',
            'STAGING_STATUS_STATE' => $directory,
            'RESOURCE_TEST_STATE' => $directory,
            'STATIC_CHECK_ARGUMENTS' => json_encode($arguments, JSON_THROW_ON_ERROR),
        ]);
        unset($environment['DOCKER_CONTEXT'], $environment['BAANDER_TEST_DOCKER_CONTEXT'], $environment['DOCKER_TLS'], $environment['DOCKER_TLS_VERIFY']);
        $executor = new EngineExecutor(ExecutionContext::bounded(30, $environment));
        try {
            $loader = dirname(__DIR__, 4) . '/vendor/autoload.php';
            file_put_contents($directory . '/invoke.php', '<?php require ' . var_export($loader, true) . ';' . <<<'CHILD'
                try {
                    $arguments = json_decode(getenv('STATIC_CHECK_ARGUMENTS'), true, flags: JSON_THROW_ON_ERROR);
                    exit(\Baander\DevCi\Backend\StaticCheck::main($arguments, getenv('STAGING_STATUS_STATE') . '/source'));
                } catch (\RuntimeException $error) {
                    fwrite(STDERR, $error->getMessage());
                    exit($error->getCode() ?: 1);
                }
                CHILD);
            return $executor->run(new ProcessSpec([PHP_BINARY, $directory . '/invoke.php']), new CompletionPolicy(null));
        } finally {
            $executor->close();
        }
    }

    /** @return list<string> Tags the resource fake still holds. */
    private function images(): array
    {
        $images = is_file($this->directory . '/images.json') ? json_decode((string) file_get_contents($this->directory . '/images.json'), true, flags: JSON_THROW_ON_ERROR) : [];
        return array_keys($images);
    }

    private function builds(): int
    {
        $calls = file($this->directory . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
        return count(array_filter($calls, static fn(string $line): bool => str_starts_with($line, '["build"')));
    }

    public function testFailedStagingRemovalPreservesNonzeroCheckStatus(): void
    {
        file_put_contents($this->directory . '/bin/rm', "#!/bin/sh\necho 'Controlled staging removal failure' >&2\nexit 23\n");
        chmod($this->directory . '/bin/rm', 0755);
        $result = $this->main('staging-status-docker.php', ['--image', 'baander.app/app:fixture', '--', 'php', 'fixture.php']);
        self::assertSame(67, $result->exitCode, $result->stderr);
        self::assertStringContainsString('Static-check staging cleanup failed', $result->stderr);
        self::assertStringContainsString('rm exited with status 23', $result->stderr);
        self::assertFileDoesNotExist($this->directory . '/container.json');
        $workspaces = glob($this->directory . '/baander-check-*');
        self::assertCount(1, $workspaces);
        self::assertFileDoesNotExist($workspaces[0] . '/resources.json');
    }

    /** @return iterable<string,array{bool,int}> */
    public static function checkOutcomes(): iterable
    {
        yield 'passing check' => [true, 0];
        yield 'failing check' => [false, 7];
    }

    #[DataProvider('checkOutcomes')]
    public function testTheImageACallBuildsIsGoneAfterTheCall(bool $passes, int $status): void
    {
        if ($passes) {
            touch($this->directory . '/check-success');
        }
        $result = $this->main('static-check-resource-docker.php', ['--command', 'composer validate', '--command', 'composer check:imports']);
        self::assertSame($status, $result->exitCode, $result->stderr);
        self::assertSame(1, $this->builds());
        self::assertSame([], $this->images());
        self::assertSame([], glob($this->directory . '/baander-check-*'));
    }

    public function testAKeptImageServesLaterCallsUntilItIsRemoved(): void
    {
        touch($this->directory . '/check-success');
        $kept = $this->directory . '/kept';
        foreach ([1, 2] as $call) {
            $result = $this->main('static-check-resource-docker.php', ['--keep-image', $kept, '--command', 'composer validate']);
            self::assertSame(0, $result->exitCode, $result->stderr);
        }
        self::assertSame(1, $this->builds());
        $tags = $this->images();
        self::assertCount(1, $tags);
        self::assertStringStartsWith('baander-check:', $tags[0]);
        self::assertSame($tags[0], file_get_contents($kept . '/image'));
        $result = $this->main('static-check-resource-docker.php', ['--remove-image', $kept]);
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([], $this->images());
        self::assertDirectoryDoesNotExist($kept);
        self::assertSame([], glob($this->directory . '/baander-check-*'));
    }
}

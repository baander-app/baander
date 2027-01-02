<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\DevEnvironment\Controller\ControllerPayload;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\FileLock;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swoole\Process;

final class ControllerPayloadTest extends TestCase
{
    // The parent copies the controller's packages; child budgets measure the actual drain.
    private const float ORCHESTRATION_SECONDS = 30;
    private const array PACKAGES = ['configuration', 'containers', 'core', 'deployment', 'dev-environment', 'filesystem', 'images', 'process'];

    private string $root;
    private ControllerPayload $payload;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-controller-generation-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        foreach (self::PACKAGES as $name) {
            $this->copy(dirname(__DIR__, 3) . '/packages/baander-' . $name, $this->root . '/source/packages/baander-' . $name);
        }
        $this->copy(dirname(__DIR__, 3) . '/docker/dev/systemd', $this->root . '/source/docker/dev/systemd');
        mkdir($this->root . '/source/scripts');
        file_put_contents($this->root . '/source/packages/baander-dev-environment/src/RetainedGenerationProbe.php', '<?php namespace Baander\\DevEnvironment; final class RetainedGenerationProbe { public const VALUE = "old-generation"; }');
        file_put_contents($this->root . '/source/packages/baander-dev-environment/src/RetainedGenerationDestructorProbe.php', '<?php namespace Baander\DevEnvironment; final class RetainedGenerationDestructorProbe { public const VALUE = "old-destructor"; }');
        file_put_contents($this->root . '/source/scripts/dev-environment.php', <<<'CODE'
<?php
require dirname(__DIR__) . '/packages/baander-dev-environment/resources/controller-autoload.php';
use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\ToolingConfiguration;
use Baander\DevEnvironment\RetainedGenerationProbe;
if (($argv[1] ?? '') === 'crash') {
    missing_function();
}
Baander\DevEnvironment\Controller\ControllerPayload::report(accepted: ($argv[1] ?? '') === 'hand-over');
if (in_array($argv[1] ?? '', ['convert', 'convert-managed', 'drain'], true)) {
    $directory = $argv[4];
    // The test reads each file as soon as it exists, so each one appears whole.
    $publish = static function (string $path, string $content): void {
        file_put_contents($path . '.tmp', $content);
        rename($path . '.tmp', $path);
    };
    $publish($directory . '/ready', (string) getmypid());
    while (!is_file($directory . '/begin')) { usleep(1000); }
    $context = str_ends_with($argv[1], '-managed')
        ? new Baander\Process\Execution\ExecutionContext(getenv())
        : Baander\Process\Execution\ExecutionContext::bounded((float) $argv[5], getenv());
    $executor = new Baander\Process\Execution\EngineExecutor($context);
    $barrier = null;
    try {
        if (str_starts_with($argv[1], 'convert')) {
            new Baander\DevEnvironment\State\RetainedState(new Baander\DevEnvironment\State\InstanceStateStore($argv[2]), $executor, getenv(), (float) $argv[3])->convert('persistent');
        } else {
            $barrier = new Baander\DevEnvironment\Controller\ControllerPayload($argv[2])->drainReaders((float) $argv[3], $executor);
        }
        $report = ['status' => 0, 'message' => 'drained'];
    } catch (Throwable $error) {
        $report = ['status' => $error->getCode(), 'message' => $error->getMessage()];
    }
    $publish($directory . '/report.json', json_encode($report, JSON_THROW_ON_ERROR));
    while (!is_file($directory . '/finish')) { usleep(1000); }
    $barrier?->release();
    $executor->close();
} elseif (($argv[1] ?? '') === 'shutdown') {
    register_shutdown_function(static function (): void {
        echo "shutdown-ready\n";
        fflush(STDOUT);
        fgets(STDIN);
        echo RetainedGenerationProbe::VALUE . "\n";
    });
    $GLOBALS['controllerShutdownProbe'] = new class {
        public function __destruct()
        {
            echo "destructor-ready\n";
            fflush(STDOUT);
            fgets(STDIN);
            echo Baander\DevEnvironment\RetainedGenerationDestructorProbe::VALUE;
        }
    };
} elseif (($argv[1] ?? '') === 'wait') {

    echo "ready\n";
    fflush(STDOUT);
    fgets(STDIN);
    echo RetainedGenerationProbe::VALUE;
} else {
    $layout = ApplicationLayout::load();
    echo json_encode(['retained' => class_exists(RetainedGenerationProbe::class), 'layout' => $layout->version, 'defaults' => count(ToolingConfiguration::resolve()->images->toArray()) > 0], JSON_THROW_ON_ERROR);
}
CODE);
        $this->payload = new ControllerPayload($this->root . '/state');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testAGenerationHoldsTheControllersPackagesAndNothingElse(): void
    {
        $generation = $this->generation($this->payload->publish($this->root . '/source'));
        self::assertSame(['.', '..', ...array_map(static fn(string $name): string => 'baander-' . $name, self::PACKAGES)], scandir($generation . '/packages'));
        self::assertSame(['.', '..', 'dev-environment.php'], scandir($generation . '/scripts'));
    }

    public function testPublicationRejectsARequiredPackageWithTheWrongDeclaredName(): void
    {
        $manifest = $this->root . '/source/packages/baander-process/composer.json';
        $package = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
        $package['name'] = 'baander/other-process';
        file_put_contents($manifest, json_encode($package, JSON_THROW_ON_ERROR));
        $this->expectExceptionMessage('package name does not match');
        $this->payload->publish($this->root . '/source');
    }

    public function testAMissingPackageLeavesTheSelectedGenerationRunnable(): void
    {
        $selected = $this->payload->publish($this->root . '/source');
        $this->remove($this->root . '/source/packages/baander-configuration');
        try {
            $this->payload->publish($this->root . '/source');
            self::fail('A partial package closure was published.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('packages/baander-configuration/composer.json', $error->getMessage());
            self::assertSame($selected, $this->payload->selectedGeneration());
            $result = new EngineExecutor(ExecutionContext::bounded(30, ProcessEnvironment::clean()))->run(new ProcessSpec([PHP_BINARY, $this->payload->launcher()]));
            self::assertSame(0, $result->exitCode);
        }
    }

    public function testPublicationRetiresAPackageLinkFromAnOlderGeneration(): void
    {
        $old = $this->payload->publish($this->root . '/source');
        AtomicFile::write($this->generation($old) . '/packages/baander-tooling/src/Retired.php', '<?php');
        mkdir($this->generation($old) . '/scripts/vendor/baander', 0700, true);
        symlink('../../../packages/baander-tooling', $this->generation($old) . '/scripts/vendor/baander/tooling');

        $this->payload->publish($this->root . '/source');
        $current = $this->payload->publish($this->root . '/source');

        self::assertSame($current, $this->payload->selectedGeneration());
        self::assertDirectoryDoesNotExist($this->generation($old));
        self::assertFileExists($this->generation($current) . '/packages/baander-dev-environment/composer.json');
    }

    /** @return iterable<string,array{string,string}> */
    public static function invalidRetiredPackageLinks(): iterable
    {
        yield 'escaping target' => ['scripts/vendor/baander', '../../../../../../../outside'];
        yield 'nested package directory' => ['nested/scripts/vendor/baander', '../../../packages/baander-retired'];
    }

    #[DataProvider('invalidRetiredPackageLinks')]
    public function testRetirementRejectsEscapingAndMisplacedPackageLinks(string $directory, string $target): void
    {
        $this->payload->publish($this->root . '/source');
        $retired = random_bytes(16) |> bin2hex(...) |> $this->generation(...);
        mkdir($retired . '/' . $directory, 0700, true);
        $link = $retired . '/' . $directory . '/retired';
        symlink($target, $link);
        AtomicFile::write($this->root . '/outside/sentinel', 'preserved');

        try {
            $this->payload->retireUnused();
            self::fail('An unsafe retained package link was accepted.');
        } catch (WorkflowError $error) {
            self::assertSame('Refusing symlink controller payload.', $error->getMessage());
            self::assertTrue(is_link($link));
            self::assertSame('preserved', file_get_contents($this->root . '/outside/sentinel'));
        }
    }

    public function testOldInvocationLoadsRemovedClassAfterNewSelectionUntilItExits(): void
    {
        $old = $this->payload->publish($this->root . '/source');
        $child = proc_open([PHP_BINARY, $this->payload->launcher(), 'wait'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            self::assertSame("ready\n", fgets($pipes[1]));
            unlink($this->root . '/source/packages/baander-dev-environment/src/RetainedGenerationProbe.php');
            $new = $this->payload->publish($this->root . '/source');
            self::assertNotSame($old, $new);
            self::assertDirectoryExists($this->generation($old));
            rename($this->root . '/source', $this->root . '/source-offline');
            $result = new EngineExecutor(ExecutionContext::bounded(30, ProcessEnvironment::clean()))->run(new ProcessSpec([PHP_BINARY, $this->payload->launcher()]));
            self::assertSame(['retained' => false, 'layout' => 1, 'defaults' => true], json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR));
            fwrite($pipes[0], "finish\n");
            fclose($pipes[0]);
            self::assertSame('old-generation', stream_get_contents($pipes[1]));
            self::assertSame('', stream_get_contents($pipes[2]));
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            self::assertSame(0, proc_close($child));
        }
        $this->payload->retireUnused();
        self::assertDirectoryExists($this->generation($old), 'The former generation takes over when the new one does not work.');
        $this->payload->publish($this->root . '/source-offline');
        self::assertDirectoryDoesNotExist($this->generation($old));
        self::assertDirectoryExists($this->generation($new));
    }

    public function testLeaseSurvivesShutdownCallbacksAndDestructors(): void
    {
        $old = $this->payload->publish($this->root . '/source');
        $child = proc_open([PHP_BINARY, $this->payload->launcher(), 'shutdown'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            self::assertSame("shutdown-ready\n", fgets($pipes[1]));
            unlink($this->root . '/source/packages/baander-dev-environment/src/RetainedGenerationProbe.php');
            unlink($this->root . '/source/packages/baander-dev-environment/src/RetainedGenerationDestructorProbe.php');
            $this->payload->publish($this->root . '/source');
            self::assertDirectoryExists($this->generation($old));
            fwrite($pipes[0], "callback\n");
            self::assertSame("old-generation\n", fgets($pipes[1]));
            self::assertSame("destructor-ready\n", fgets($pipes[1]));
            $this->payload->publish($this->root . '/source');
            self::assertDirectoryExists($this->generation($old));
            fwrite($pipes[0], "destructor\n");
            fclose($pipes[0]);
            self::assertSame('old-destructor', stream_get_contents($pipes[1]));
            self::assertSame('', stream_get_contents($pipes[2]));
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            self::assertSame(0, proc_close($child));
        }
        $this->payload->retireUnused();
        self::assertDirectoryDoesNotExist($this->generation($old));
    }

    public function testUncertainSelectorPreservesRenamedCompleteGeneration(): void
    {
        $old = $this->payload->publish($this->root . '/source');
        unlink($this->root . '/state/controller/selected.json');
        mkdir($this->root . '/state/controller/selected.json');
        try {
            $this->payload->publish($this->root . '/source');
            self::fail('A directory selector was accepted.');
        } catch (\RuntimeException) {
            $generations = array_diff(scandir($this->root . '/state/controller/generations'), ['.', '..']) |> array_values(...);
            self::assertCount(2, $generations);
            foreach ($generations as $generation) {
                self::assertFileExists($this->generation($generation) . '/scripts/dev-environment.php');
            }
            rmdir($this->root . '/state/controller/selected.json');
            AtomicFile::writeJson($this->root . '/state/controller/selected.json', ['generation' => $old]);
            $this->payload->retireUnused();
            $remainingGenerations = array_diff(scandir($this->root . '/state/controller/generations'), ['.', '..']);
            self::assertSame([$old], array_values($remainingGenerations));
        }
    }

    public function testStagingFailurePreservesSelectedRunnablePayload(): void
    {
        $old = $this->payload->publish($this->root . '/source');
        unlink($this->root . '/source/packages/baander-dev-environment/resources/controller-contract.json');
        try {
            $this->payload->publish($this->root . '/source');
            self::fail('Incomplete generation accepted.');
        } catch (\RuntimeException) {
            self::assertSame($old, $this->payload->selectedGeneration());
            self::assertSame(0, new EngineExecutor(ExecutionContext::bounded(30, ProcessEnvironment::clean()))->run(new ProcessSpec([PHP_BINARY, $this->payload->launcher()]))->exitCode);
        }
    }

    public function testLauncherHoldsSharedLeaseBeforeLoadingGeneration(): void
    {
        $old = $this->payload->publish($this->root . '/source');
        $child = proc_open([PHP_BINARY, $this->payload->launcher(), 'wait'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            self::assertSame("ready\n", fgets($pipes[1]));
            $lease = FileLock::tryAcquire($this->root . '/state/controller/leases/' . $old . '.lock');
            self::assertNull($lease);
            fwrite($pipes[0], "finish\n");
            fclose($pipes[0]);
            self::assertSame('old-generation', stream_get_contents($pipes[1]));
            self::assertSame('', stream_get_contents($pipes[2]));
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            self::assertSame(0, proc_close($child));
        }
    }

    public function testPublicationLockCoversSelectionAndLeaseAcquisition(): void
    {
        $id = $this->payload->publish($this->root . '/source');
        $child = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/tests/Support/Tooling/Fixtures/controller-publication-gate.php', $this->payload->launcher()], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            self::assertSame("waiting\n", fgets($pipes[1]));
            $publication = FileLock::acquire($this->root . '/state/controller/publication.lock');
            try {
                fwrite($pipes[0], "select\n");
                $read = [$pipes[1]];
                $write = $except = [];
                self::assertSame(0, stream_select($read, $write, $except, 0, 50000));
                $unused = FileLock::tryAcquire($this->root . '/state/controller/leases/' . $id . '.lock');
                self::assertInstanceOf(FileLock::class, $unused);
                $unused->release();
            } finally {
                $publication->release();
            }
            self::assertSame("ready\n", fgets($pipes[1]));
            self::assertNull(FileLock::tryAcquire($this->root . '/state/controller/leases/' . $id . '.lock'));
            fwrite($pipes[0], "finish\n");
            fclose($pipes[0]);
            self::assertSame('old-generation', stream_get_contents($pipes[1]));
            self::assertSame('', stream_get_contents($pipes[2]));
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            self::assertSame(0, proc_close($child));
        }
    }

    public function testDrainWaitsForOldReadersAndPreventsIncompatiblePublication(): void
    {
        $this->payload->publish($this->root . '/source');
        $reader = proc_open([PHP_BINARY, $this->payload->launcher(), 'wait'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $readerPipes);
        self::assertIsResource($reader);
        self::assertSame("ready\n", fgets($readerPipes[1]));
        $selected = $this->payload->publish($this->root . '/source');
        $drainer = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/packages/baander-dev-environment/tests/Fixtures/controller-drain-readers.php', $this->root . '/state'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $drainPipes);
        self::assertIsResource($drainer);
        try {
            $read = [$drainPipes[1]];
            $write = $except = [];
            self::assertSame(0, stream_select($read, $write, $except, 0, 50000));
            fwrite($readerPipes[0], "finish\n");
            fclose($readerPipes[0]);
            self::assertSame('old-generation', stream_get_contents($readerPipes[1]));
            self::assertSame("drained\n", fgets($drainPipes[1]));
            try {
                $this->payload->publish($this->root . '/source');
                self::fail('Publication crossed the retained conversion barrier.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('draining controller readers', $error->getMessage());
                self::assertSame($selected, $this->payload->selectedGeneration());
            }
            fwrite($drainPipes[0], "finish\n");
            fclose($drainPipes[0]);
            self::assertSame('', stream_get_contents($drainPipes[1]));
            self::assertSame('', stream_get_contents($drainPipes[2]));
        } finally {
            foreach (array_merge($readerPipes, $drainPipes) as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            self::assertSame(0, proc_close($reader));
            self::assertSame(0, proc_close($drainer));
        }
        self::assertNotSame($selected, $this->payload->publish($this->root . '/source'));
    }

    public function testAbsentInstalledControllerHasNoReadersToDrain(): void
    {
        $barrier = $this->payload->drainReaders(5);
        try {
            self::assertNull($this->payload->selectedGeneration());
            self::assertNull(FileLock::tryAcquire($this->root . '/state/controller/compatibility.lock', shared: true));
        } finally {
            $barrier->release();
        }
    }

    public function testSupersededInvocationRefusesConversionWithoutWaitingForItsOwnLease(): void
    {
        $old = $this->payload->publish($this->root . '/source');
        $original = $this->retainedRecord();
        $executor = new EngineExecutor(ExecutionContext::bounded(self::ORCHESTRATION_SECONDS, ProcessEnvironment::clean()));
        try {
            [$child, $directory] = $this->conversionChild($executor, 'convert', 2);
            $selected = $this->payload->publish($this->root . '/source');
            touch($directory . '/begin');
            $this->awaitFile($executor, $directory . '/report.json');
            $report = AtomicFile::readJson($directory . '/report.json');
            self::assertStringContainsString('selected controller generation', $report['message']);
            self::assertSame($original, file_get_contents($this->root . '/state/persistent/state.json'));
            self::assertSame($selected, $this->payload->selectedGeneration());
            self::assertDirectoryExists($this->generation($old));
            self::assertNull(FileLock::tryAcquire($this->root . '/state/controller/leases/' . $old . '.lock'));
            $available = FileLock::acquire($this->root . '/state/controller/compatibility.lock');
            $available->release();
            touch($directory . '/finish');
            self::assertSame(0, $executor->wait($child)->exitCode);
        } finally {
            $executor->close();
        }
    }

    public function testConcurrentConverterRefusesTheBarrierWhileHoldingAnOldLease(): void
    {
        $old = $this->payload->publish($this->root . '/source');
        $original = $this->retainedRecord();
        $executor = new EngineExecutor(ExecutionContext::bounded(self::ORCHESTRATION_SECONDS, ProcessEnvironment::clean()));
        try {
            [$older, $olderDirectory] = $this->conversionChild($executor, 'convert', 2);
            $this->payload->publish($this->root . '/source');
            [$current, $currentDirectory] = $this->conversionChild($executor, 'drain', 2);
            touch($currentDirectory . '/begin');
            $this->awaitConversionBarrier($executor, $currentDirectory);
            touch($olderDirectory . '/begin');
            $this->awaitFile($executor, $olderDirectory . '/report.json');
            self::assertStringContainsString('conversion is already draining', AtomicFile::readJson($olderDirectory . '/report.json')['message']);
            self::assertSame($original, file_get_contents($this->root . '/state/persistent/state.json'));
            self::assertDirectoryExists($this->generation($old));
            touch($olderDirectory . '/finish');
            self::assertSame(0, $executor->wait($older)->exitCode);
            $this->awaitFile($executor, $currentDirectory . '/report.json');
            self::assertSame(0, AtomicFile::readJson($currentDirectory . '/report.json')['status']);
            touch($currentDirectory . '/finish');
            self::assertSame(0, $executor->wait($current)->exitCode);
        } finally {
            $executor->close();
        }
    }

    public function testReaderDrainHonorsTheInvokingDeadlineAndPreservesRetainedState(): void
    {
        $old = $this->payload->publish($this->root . '/source');
        $original = $this->retainedRecord();
        $executor = new EngineExecutor(ExecutionContext::bounded(self::ORCHESTRATION_SECONDS, ProcessEnvironment::clean()));
        try {
            [$reader, $readerDirectory] = $this->conversionChild($executor, 'drain', 2);
            $this->payload->publish($this->root . '/source');
            [$current, $currentDirectory] = $this->conversionChild($executor, 'convert', 2, .1);
            touch($currentDirectory . '/begin');
            $this->awaitFile($executor, $currentDirectory . '/report.json');
            self::assertSame(124, AtomicFile::readJson($currentDirectory . '/report.json')['status']);
            self::assertSame($original, file_get_contents($this->root . '/state/persistent/state.json'));
            self::assertDirectoryExists($this->generation($old));
            self::assertNull(FileLock::tryAcquire($this->root . '/state/controller/leases/' . $old . '.lock'));
            $available = FileLock::acquire($this->root . '/state/controller/compatibility.lock');
            $available->release();
            touch($currentDirectory . '/finish');
            self::assertSame(0, $executor->wait($current)->exitCode);
        } finally {
            $executor->close();
        }
    }

    public function testManagedInvocationStillHonorsTheExplicitFiniteDrainBudget(): void
    {
        $old = $this->payload->publish($this->root . '/source');
        $original = $this->retainedRecord();
        $executor = new EngineExecutor(ExecutionContext::bounded(self::ORCHESTRATION_SECONDS, ProcessEnvironment::clean()));
        try {
            $this->conversionChild($executor, 'drain', 2);
            $this->payload->publish($this->root . '/source');
            [$current, $directory] = $this->conversionChild($executor, 'convert-managed', .1);
            touch($directory . '/begin');
            $this->awaitFile($executor, $directory . '/report.json');
            self::assertSame(124, AtomicFile::readJson($directory . '/report.json')['status']);
            self::assertSame($original, file_get_contents($this->root . '/state/persistent/state.json'));
            self::assertDirectoryExists($this->generation($old));
            $available = FileLock::acquire($this->root . '/state/controller/compatibility.lock');
            $available->release();
            touch($directory . '/finish');
            self::assertSame(0, $executor->wait($current)->exitCode);
        } finally {
            $executor->close();
        }
    }

    public function testReaderDrainRespondsToInterruptionAndReleasesItsBarrier(): void
    {
        $this->payload->publish($this->root . '/source');
        $original = $this->retainedRecord();
        $executor = new EngineExecutor(ExecutionContext::bounded(self::ORCHESTRATION_SECONDS, ProcessEnvironment::clean()));
        try {
            $this->conversionChild($executor, 'drain', 2);
            $this->payload->publish($this->root . '/source');
            [$current, $directory] = $this->conversionChild($executor, 'convert', 2);
            touch($directory . '/begin');
            $this->awaitConversionBarrier($executor, $directory);
            self::assertTrue(Process::kill((int) file_get_contents($directory . '/ready'), SIGTERM));
            $this->awaitFile($executor, $directory . '/report.json');
            self::assertSame(143, AtomicFile::readJson($directory . '/report.json')['status']);
            self::assertSame($original, file_get_contents($this->root . '/state/persistent/state.json'));
            $available = FileLock::acquire($this->root . '/state/controller/compatibility.lock');
            $available->release();
            touch($directory . '/finish');
            self::assertSame(0, $executor->wait($current)->exitCode);
        } finally {
            $executor->close();
        }
    }

    private function retainedRecord(): string
    {
        $store = new InstanceStateStore($this->root . '/state');
        $record = ['id' => 'persistent', 'docker' => ['executable' => '/bin/true', 'context' => 'retained', 'daemon_id' => 'retained-daemon']];
        $store->save('persistent', $record);
        return file_get_contents($this->root . '/state/persistent/state.json');
    }

    /** @return array{RunningProcess,string} */
    private function conversionChild(EngineExecutor $executor, string $mode, float $seconds, ?float $owningSeconds = null): array
    {
        $directory = $this->root . '/conversion-' . bin2hex(random_bytes(4));
        mkdir($directory, 0700);
        $child = $executor->start(new ProcessSpec([PHP_BINARY, $this->payload->launcher(), $mode, $this->root . '/state', (string) $seconds, $directory, (string) ($owningSeconds ?? $seconds)], processGroup: true));
        $this->awaitFile($executor, $directory . '/ready');
        return [$child, $directory];
    }

    /** The child tries the lock once, so a probe that takes it could turn the child away; the kernel's list shows the holder. */
    private function awaitConversionBarrier(EngineExecutor $executor, string $directory): void
    {
        $holder = file_get_contents($directory . '/ready');
        $inode = fileinode($this->root . '/state/controller/compatibility.lock');
        $lock = sprintf('/FLOCK +ADVISORY +WRITE +%d +[0-9a-f]+:[0-9a-f]+:%d /', $holder, $inode);
        while (preg_match($lock, file_get_contents('/proc/locks')) !== 1) {
            $executor->checkpoint();
            $executor->pump();
            usleep(1000);
        }
    }

    private function awaitFile(EngineExecutor $executor, string $path): void
    {
        $deadline = microtime(true) + 1;
        while (!is_file($path) && microtime(true) < $deadline) {
            $executor->checkpoint();
            $executor->pump();
            usleep(1000);
        }
        self::assertFileExists($path, 'The controller did not complete its bounded protocol step.');
    }

    public function testThreeFaultsWithoutAnAcceptedHandoverBringTheFormerControllerBack(): void
    {
        $former = $this->payload->publish($this->root . '/source');
        $selected = $this->payload->publish($this->root . '/source');
        // Only a release that took a handover shows that this controller works. A run without news does not.
        foreach (['crash', 'crash', 'hand-over', 'crash', 'work', 'crash', 'work', 'crash'] as $run) {
            self::assertSame($run === 'crash' ? 255 : 0, $this->launch($run)->exitCode);
            self::assertSame($selected, $this->payload->selectedGeneration());
        }
        $result = $this->launch('work');
        self::assertSame(0, $result->exitCode);
        self::assertStringContainsString('controller ' . $selected . ' does not work. The one before it, ' . $former . ', takes its place', $result->stderr);
        self::assertSame($former, $this->payload->selectedGeneration());

        // Should that one fail as well, the other gets its turn again.
        array_map($this->launch(...), ['crash', 'crash', 'crash', 'work']);
        self::assertSame($selected, $this->payload->selectedGeneration());
    }

    /** A host that goes down three times, or a person, says nothing about the controller. */
    public function testARunThatWasStoppedDoesNotCountAgainstTheController(): void
    {
        $this->payload->publish($this->root . '/source');
        $selected = $this->payload->publish($this->root . '/source');
        $executor = new EngineExecutor(ExecutionContext::bounded(self::ORCHESTRATION_SECONDS, ProcessEnvironment::clean()));
        array_map($this->launch(...), ['crash', 'crash']);
        foreach ([SIGTERM, SIGINT, SIGKILL] as $signal) {
            // `drain` waits for a file that never comes, and has no handler of its own by then.
            $directory = $this->root . '/stopped-' . $signal;
            mkdir($directory);
            $child = $executor->start(new ProcessSpec([PHP_BINARY, $this->payload->launcher(), 'drain', $this->root . '/state', '5', $directory, '5']));
            $this->awaitFile($executor, $directory . '/ready');
            self::assertTrue(Process::kill((int) file_get_contents($directory . '/ready'), $signal));
            try {
                $executor->wait($child);
                self::fail('The signal did not end the run.');
            } catch (CommandFailure $error) {
                self::assertSame(128 + $signal, $error->getCode());
            }
        }
        $executor->close();
        array_map($this->launch(...), ['work', 'work']);
        self::assertSame($selected, $this->payload->selectedGeneration());
        // None of them ended its work either, so the two crashes before them still count.
        array_map($this->launch(...), ['crash', 'work']);
        self::assertNotSame($selected, $this->payload->selectedGeneration());
    }

    public function testAReadyReleaseReplacesTheControllerAndKeepsTheLauncher(): void
    {
        $this->payload->replace($this->root . '/source', 'first');
        self::assertNull($this->payload->selectedGeneration(), 'A release installed a controller where none was.');

        $installed = $this->payload->publish($this->root . '/source');
        file_put_contents($this->payload->launcher(), "\n// installed with a person watching\n", FILE_APPEND);
        $launcher = (string) file_get_contents($this->payload->launcher());
        $this->payload->replace($this->root . '/source', 'first');
        self::assertSame('first', $this->payload->selectedRevision());
        self::assertStringEqualsFile($this->payload->launcher(), $launcher);
        self::assertSame(0, $this->launch('work')->exitCode);
        self::assertDirectoryExists($this->generation($installed));
        $this->payload->replace($this->root . '/source', 'second');
        self::assertSame('second', $this->payload->selectedRevision());
        self::assertDirectoryDoesNotExist($this->generation($installed));
    }

    /** One that cannot hand a release over would start the next one with its own code. */
    public function testAControllerWithAnotherContractIsNotKeptToGoBackTo(): void
    {
        $old = $this->payload->publish($this->root . '/source');
        file_put_contents($this->generation($old) . '/packages/baander-dev-environment/resources/controller-contract.json', '{"version": 0}');
        $this->payload->publish($this->root . '/source');
        self::assertDirectoryDoesNotExist($this->generation($old));
        self::assertNull(AtomicFile::readJson($this->root . '/state/controller/selected.json')['former']);
    }

    private function launch(string $run): ProcessResult
    {
        $executor = new EngineExecutor(ExecutionContext::bounded(30, ProcessEnvironment::clean()));
        return $executor->run(new ProcessSpec([PHP_BINARY, $this->payload->launcher(), $run]), new CompletionPolicy(null));
    }

    public function testUnleasedLegacyPayloadBlocksConversionAndRemainsIntact(): void
    {
        $this->payload->publish($this->root . '/source');
        mkdir($this->root . '/state/controller/scripts');
        file_put_contents($this->root . '/state/controller/scripts/dev-environment.py', 'retained legacy code');
        try {
            $barrier = $this->payload->drainReaders(5);
            $barrier->release();
            self::fail('Unleased readers were treated as drained.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('unleased readers', $error->getMessage());
            self::assertSame('retained legacy code', file_get_contents($this->root . '/state/controller/scripts/dev-environment.py'));
        }
    }

    public function testHostileSelectorNeverLoadsCodeOutsideGenerations(): void
    {
        $this->payload->publish($this->root . '/source');
        AtomicFile::writeJson($this->root . '/state/controller/selected.json', ['generation' => '../../source']);
        // PHP's settings without an ini file, where an uncaught exception reaches stdout only: the
        // launcher must report the refusal on stderr itself, whatever the host's ini says.
        $result = new EngineExecutor(ExecutionContext::bounded(30, ProcessEnvironment::clean()))->run(
            new ProcessSpec([PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', $this->payload->launcher()]),
            new CompletionPolicy(null),
        );
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('Invalid controller generation selector', $result->stderr);
        self::assertSame('', $result->stdout);
    }

    private function generation(string $id): string
    {
        return $this->root . '/state/controller/generations/' . $id;
    }

    private function copy(string $source, string $destination): void
    {
        mkdir($destination, 0700, true);
        foreach (array_diff(scandir($source), ['.', '..']) as $name) {
            $from = $source . '/' . $name;
            $to = $destination . '/' . $name;
            if (is_dir($from)) {
                $this->copy($from, $to);
            } else {
                copy($from, $to);
            }
        }
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $name) {
                $this->remove($path . '/' . $name);
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    }
}

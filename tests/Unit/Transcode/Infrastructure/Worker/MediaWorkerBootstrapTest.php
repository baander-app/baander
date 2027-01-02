<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaWorkerBootstrapTest extends TestCase
{
    public function testHeapExhaustionReportsOnlyFatalLocationThroughPrivateDescriptor(): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-fatal-' . bin2hex(random_bytes(8));
        mkdir($directory . '/bin', 0700, true);
        mkdir($directory . '/vendor', 0700);
        copy(dirname(__DIR__, 5) . '/bin/worker-media-job.php', $directory . '/bin/worker-media-job.php');
        file_put_contents($directory . '/vendor/autoload.php', <<<'PHP'
<?php
namespace App\Shared\Application\DTO;
final class DeploymentProfile
{
    public static function fromEnvironment(): never
    {
        ini_set('memory_limit', '16M');
        $privateSecret = str_repeat('private-secret', 3 * 1024 * 1024);
        exit(0);
    }
}
PHP);
        try {
            $process = proc_open([PHP_BINARY, '-n', '-d', 'max_execution_time=5', $directory . '/bin/worker-media-job.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => ['pipe', 'w']], $pipes, env_vars: []);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            $diagnostic = stream_get_contents($pipes[3]);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            self::assertNotSame(0, proc_close($process));
            self::assertSame('', $output);
            self::assertSame('', $error);
            $report = json_decode($diagnostic, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['event', 'errorType', 'sourceFile', 'sourceLine', 'memoryExhausted'], array_keys($report));
            self::assertSame('worker_media_fatal', $report['event']);
            self::assertSame(E_ERROR, $report['errorType']);
            self::assertSame('autoload.php', $report['sourceFile']);
            self::assertGreaterThan(0, $report['sourceLine']);
            self::assertTrue($report['memoryExhausted']);
            self::assertStringNotContainsString('private-secret', $diagnostic);
            self::assertStringNotContainsString('Allowed memory size', $diagnostic);
        } finally {
            unlink($directory . '/vendor/autoload.php');
            unlink($directory . '/bin/worker-media-job.php');
            rmdir($directory . '/vendor');
            rmdir($directory . '/bin');
            rmdir($directory);
        }
    }

    /** @param list<string> $arguments */
    #[DataProvider('privateEntrypoints')]
    public function testInvalidInheritedKernelConfigurationFailsWithoutLoadingDotenvOrLeakingCredentials(string $script, array $arguments, bool $diagnosticChannel): void
    {
        $environment = [
            'BAANDER_WORKER_NAMESPACE' => 'test.baander.app',
            'BAANDER_WORKER_BOOT_ID' => str_repeat('a', 32),
            'BAANDER_WORKER_ID' => 'media',
            'BAANDER_WORKER_ROLES' => 'media',
            'BAANDER_WORKER_GENERATION' => '1',
            'BAANDER_WORKER_LEASE_EPOCH' => '1',
            'DATABASE_URL' => 'postgresql://credential:private-secret@baander.app/database',
            'DATABASE_CONTROL_URL' => 'postgresql://credential_control:private-secret@baander.app/database_control',
            // The repository Dotenv files must not fill this missing inherited setting.
            'APP_DEBUG' => '0',
        ];
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        if ($diagnosticChannel) {
            $descriptors[3] = ['pipe', 'w'];
        }
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 5) . '/bin/' . $script, ...$arguments], $descriptors, $pipes, env_vars: $environment);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        $diagnostic = $diagnosticChannel ? stream_get_contents($pipes[3]) : '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        if ($diagnosticChannel) {
            fclose($pipes[3]);
        }
        self::assertSame(1, proc_close($process));
        self::assertSame('', $output);
        self::assertStringContainsString('deployment reconciliation is required', $error);
        self::assertStringNotContainsString('private-secret', $error);
        self::assertStringNotContainsString('credential', $error);
        if ($script !== 'worker-media.php' && !$diagnosticChannel) {
            self::assertSame("Media execution failed; deployment reconciliation is required.\n", $error);
            return;
        }
        $report = json_decode($script === 'worker-media.php' ? substr($error, strpos($error, '{')) : $diagnostic, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['event', 'exceptionClass', 'sourceFile', 'sourceLine'], array_keys($report));
        self::assertSame('worker_media_failure', $report['event']);
        self::assertSame(\RuntimeException::class, $report['exceptionClass']);
        self::assertSame($script, $report['sourceFile']);
        self::assertGreaterThan(0, $report['sourceLine']);
        self::assertStringNotContainsString('private-secret', $diagnostic);
        self::assertStringNotContainsString('credential', $diagnostic);
    }

    /** @param array<string, string|null> $change */
    #[DataProvider('controlLoopsRefusals')]
    public function testControlLoopsRefuseWithoutTheirAdmissionOrConfigurationAndLeakNoCredentials(array $change, string $refusal): void
    {
        $environment = array_filter([
            'BAANDER_WORKER_NAMESPACE' => 'test.baander.app',
            'BAANDER_WORKER_BOOT_ID' => str_repeat('a', 32),
            'BAANDER_WORKER_ID' => 'control-loops',
            'BAANDER_WORKER_ROLES' => 'relay,scheduler,media',
            'BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES' => '0',
            'BAANDER_WORKER_GENERATION' => '1',
            'BAANDER_WORKER_LEASE_EPOCH' => '1',
            'DATABASE_URL' => 'postgresql://credential:private-secret@baander.app/database',
            'DATABASE_CONTROL_URL' => 'postgresql://credential_control:private-secret@baander.app/database_control',
            // The repository Dotenv files must not fill the missing inherited APP_ENV.
            'APP_DEBUG' => '0',
            ...$change,
        ], is_string(...));
        $script = dirname(__DIR__, 5) . '/bin/worker-control-loops.php';
        $process = proc_open([PHP_BINARY, $script], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, env_vars: $environment);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(1, proc_close($process));
        self::assertSame('', $output);
        self::assertIsString($error);
        self::assertStringStartsWith("Control loops failed; deployment reconciliation is required.\n", $error);
        self::assertStringNotContainsString('private-secret', $error);
        self::assertStringNotContainsString('credential', $error);
        $report = json_decode(substr($error, strpos($error, '{') ?: 0), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertSame(['event', 'exceptionClass', 'sourceFile', 'sourceLine'], array_keys($report));
        self::assertSame('worker_control_loops_failure', $report['event']);
        self::assertSame(\RuntimeException::class, $report['exceptionClass']);
        self::assertSame('worker-control-loops.php', $report['sourceFile']);
        $lines = file($script) ?: [];
        $refusalLine = array_key_first(array_filter($lines, static fn (string $line): bool => str_contains($line, $refusal)));
        self::assertIsInt($refusalLine);
        self::assertSame($refusalLine + 1, $report['sourceLine']);
    }

    /** @return iterable<string, array{array<string, string|null>, string}> */
    public static function controlLoopsRefusals(): iterable
    {
        $admission = 'Control loops require private supervisor admission.';
        yield 'the split media worker' => [['BAANDER_WORKER_ID' => 'media', 'BAANDER_WORKER_ROLES' => 'media'], $admission];
        yield 'without the outbox relay role' => [['BAANDER_WORKER_ROLES' => 'scheduler,media'], $admission];
        yield 'with an extra role' => [['BAANDER_WORKER_ROLES' => 'relay,scheduler,media,autoscaler'], $admission];
        yield 'without roles' => [['BAANDER_WORKER_ROLES' => null], $admission];
        yield 'with a scheduled console reservation' => [['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES' => '1048576'], $admission];
        yield 'without the scheduled console reservation' => [['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES' => null], $admission];
        yield 'without inherited kernel configuration' => [[], 'Control loops require inherited kernel configuration.'];
    }

    #[DataProvider('launchFenceClients')]
    public function testLaunchFenceAdmitsOnlyTheProfilesSlotClients(string $kind, string $clientId, bool $admitted): void
    {
        $key = match ($kind) {
            'audio' => str_repeat('a', 32),
            'page' => '0123456789abcdef-1600-9',
            default => '019a9e53-8192-72dd-a50a-9f15553cecaf',
        };
        $report = $this->runMediaJob($kind, $clientId, $key);
        // An admitted client passes the fence and fails only at the absent native socket.
        self::assertSame($admitted ? NativeExecutionException::class : \RuntimeException::class, $report['exceptionClass']);
    }

    public function testAnAudioKeyOfAnotherLengthIsRefusedBeforeAnyNativeCall(): void
    {
        $accepted = $this->runMediaJob('audio', 'media-audio-0', str_repeat('a', 32));
        self::assertSame(NativeExecutionException::class, $accepted['exceptionClass']);
        foreach ([str_repeat('a', 64), str_repeat('a', 16), str_repeat('A', 32)] as $key) {
            $refused = $this->runMediaJob('audio', 'media-audio-0', $key);
            self::assertSame(\RuntimeException::class, $refused['exceptionClass'], $key);
        }
    }

    public function testAPageKeyThatNamesNoBatchIsRefusedBeforeAnyNativeCall(): void
    {
        self::assertSame(NativeExecutionException::class, $this->runMediaJob('page', 'media-page-0', '0123456789abcdef-240-25')['exceptionClass']);
        self::assertSame(NativeExecutionException::class, $this->runMediaJob('page', 'media-page-0', '0123456789abcdef-words-51')['exceptionClass']);
        foreach (['0123456789abcdef', '../../../../etc/-1600-1', '0123456789abcdef-1600-0', '0123456789abcdef-241-1'] as $key) {
            self::assertSame(\RuntimeException::class, $this->runMediaJob('page', 'media-page-0', $key)['exceptionClass'], $key);
        }
    }

    /** @return array<string, mixed> */
    private function runMediaJob(string $kind, string $clientId, string $key): array
    {
        $profile = new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 1);
        $environment = [
            'BAANDER_DEPLOYMENT_PROFILE' => $profile->toJson(),
            'BAANDER_WORKER_NAMESPACE' => 'test.baander.app',
            'BAANDER_WORKER_BOOT_ID' => str_repeat('a', 32),
            'BAANDER_WORKER_ID' => 'media',
            'BAANDER_WORKER_ROLES' => 'media',
            'BAANDER_WORKER_GENERATION' => '1',
            'BAANDER_WORKER_LEASE_EPOCH' => '1',
            'BAANDER_NATIVE_SOCKET' => sys_get_temp_dir() . '/baander-absent-' . bin2hex(random_bytes(8)) . '.sock',
            'BAANDER_NATIVE_CLIENT_ID' => $clientId,
            'BAANDER_NATIVE_CLIENT_GENERATION' => '1',
            'APP_ENV' => 'test',
            'APP_DEBUG' => '0',
            'DATABASE_URL' => 'postgresql://baander@baander.app/database',
            'DATABASE_CONTROL_URL' => 'postgresql://baander_control@baander.app/database',
        ];
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 5) . '/bin/worker-media-job.php', $kind, $key],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => ['pipe', 'w']], $pipes, env_vars: $environment);
        self::assertIsResource($process);
        $diagnostic = stream_get_contents($pipes[3]);
        fclose($pipes[3]);
        $exit = proc_close($process);
        $report = json_decode($diagnostic, true, flags: JSON_THROW_ON_ERROR);
        // A daemon that does not answer has started nothing for the job, so the job can run again.
        self::assertSame($report['exceptionClass'] === NativeExecutionException::class ? MediaWorkerRunner::DEFERRED_EXIT : 1, $exit);

        return $report;
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function launchFenceClients(): iterable
    {
        yield 'last video slot' => ['video', 'media-video-7', true];
        yield 'video slot beyond the profile' => ['video', 'media-video-8', false];
        yield 'audio slot' => ['audio', 'media-audio-0', true];
        yield 'audio slot beyond the profile' => ['audio', 'media-audio-1', false];
        yield 'audio client for a video job' => ['video', 'media-audio-0', false];
        yield 'shared copy client in a transcode deployment' => ['video', 'media-copy-0', false];
        yield 'disc menu on the last video slot' => ['disc-menu', 'media-video-7', true];
        yield 'disc menu on an audio slot' => ['disc-menu', 'media-audio-0', false];
        yield 'page slot' => ['page', 'media-page-0', true];
        yield 'page on an audio slot' => ['page', 'media-audio-0', false];
        yield 'audio job on the page slot' => ['audio', 'media-page-0', false];
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function privateEntrypoints(): iterable
    {
        foreach ([true, false] as $diagnosticChannel) {
            $suffix = $diagnosticChannel ? ' with diagnostics' : ' without diagnostics';
            yield 'manager' . $suffix => ['worker-media.php', [], $diagnosticChannel];
            yield 'audio job' . $suffix => ['worker-media-job.php', ['audio', str_repeat('a', 32)], $diagnosticChannel];
            yield 'video job' . $suffix => ['worker-media-job.php', ['video', '019a9e53-8192-72dd-a50a-9f15553cecaf'], $diagnosticChannel];
            yield 'disc menu job' . $suffix => ['worker-media-job.php', ['disc-menu', '019a9e53-8192-72dd-a50a-9f15553cecaf'], $diagnosticChannel];
        }
    }
}

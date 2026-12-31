<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Shared\Infrastructure\Worker\OutputTail;
use App\Transcode\Infrastructure\FFmpeg\LocalProcessTimeoutException;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProcessExecutorTest extends TestCase
{
    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
    }

    public function testRemoteExecutionPreservesLiteralArgumentsAndOutput(): void
    {
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $handle = new NativeExecutionHandle(str_repeat('a', 64), 1);
        $argv = ['ffprobe', '/media/a $(touch marker); file'];
        $client->expects(self::once())->method('submit')->with($argv, 60)->willReturn($handle);
        $client->expects(self::once())->method('inspect')->with($handle)->willReturn(['state' => 'exited', 'exitCode' => 7, 'stdout' => 'output', 'stderr' => 'diagnostic']);
        $client->expects(self::once())->method('release')->with($handle)->willReturn(true);
        $client->expects(self::never())->method('signal');
        ProcessExecutor::configureNativeExecution($client);
        self::assertSame(['code' => 7, 'output' => 'output', 'error' => 'diagnostic'], ProcessExecutor::exec($argv, 60));
    }

    public function testARemoteFailureReasonFollowsTheErrorOutput(): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturn(new NativeExecutionHandle(str_repeat('a', 64), 1));
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 137, 'stdout' => '',
            'stderr' => "[matroska @ 0x1] warning\n", 'error' => 'Native output byte limit exceeded.']);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);

        self::assertSame(
            ['code' => 137, 'output' => '', 'error' => "[matroska @ 0x1] warning\nNative output byte limit exceeded."],
            ProcessExecutor::exec(['ffprobe', '/media/film.mkv'], 60),
        );
    }

    public function testStopConfirmsRemoteTerminationBeforeReleasing(): void
    {
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $handle = new NativeExecutionHandle(str_repeat('a', 64), 1);
        $client->method('submit')->willReturn($handle);
        $client->expects(self::once())->method('signal')->with($handle, 'stop')->willReturn(['state' => 'running']);
        $client->expects(self::once())->method('inspect')->willReturn(['state' => 'exited']);
        $client->expects(self::once())->method('release')->with($handle)->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
        self::assertSame(-1, ProcessExecutor::exec(['ffmpeg'], 60, static fn(): bool => false)['code']);
    }

    public function testUnknownRemoteStatePropagatesUncertainty(): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $handle = new NativeExecutionHandle(str_repeat('a', 64), 1);
        $client->method('submit')->willReturn($handle);
        $client->method('inspect')->willReturnOnConsecutiveCalls(['state' => 'unknown'], ['state' => 'exited']);
        $client->method('signal')->willReturn(['state' => 'running']);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
        $this->expectException(NativeExecutionException::class);
        ProcessExecutor::exec(['ffmpeg']);
    }

    public function testRemoteModeRejectsShellCommandsBeforeSubmission(): void
    {
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $client->expects(self::never())->method('submit');
        ProcessExecutor::configureNativeExecution($client);
        $this->expectException(\RuntimeException::class);
        ProcessExecutor::exec('ffmpeg -version');
    }

    public function testLocalContinuationCancellationTerminatesTheChild(): void
    {
        $pidFile = tempnam(sys_get_temp_dir(), 'baander-process-');
        self::assertNotFalse($pidFile);
        $polls = 0;
        try {
            $result = ProcessExecutor::exec(
                [PHP_BINARY, '-r', 'file_put_contents($argv[1], getmypid()); usleep(10_000_000);', $pidFile],
                30,
                static function () use (&$polls, $pidFile): bool {
                    ++$polls;
                    clearstatcache(true, $pidFile);
                    return filesize($pidFile) === 0 && $polls < 100;
                },
            );
            self::assertSame(-1, $result['code']);
            self::assertSame('', $result['output']);
            self::assertSame('Media execution stopped.', $result['error']);
            $pid = (int) file_get_contents($pidFile);
            self::assertGreaterThan(0, $pid);
            self::assertDirectoryDoesNotExist('/proc/' . $pid);
        } finally {
            unlink($pidFile);
        }
    }

    public function testLocalTimeoutHasADistinctException(): void
    {
        $this->expectException(LocalProcessTimeoutException::class);
        ProcessExecutor::exec([PHP_BINARY, '-r', 'sleep(10);'], 1);
    }

    public function testALocalDiscInputIsRefusedBeforeLaunchUnlessConfined(): void
    {
        $marker = sys_get_temp_dir() . '/baander-unconfined-disc-' . bin2hex(random_bytes(6));
        try {
            ProcessExecutor::exec([PHP_BINARY, '-r', 'touch($argv[1]);', $marker, '-f', 'dvdvideo', '-i', '/media/Heat/VIDEO_TS']);
            self::fail('An unconfined disc input was launched.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('disc runtime confinement', $error->getMessage());
        }
        self::assertFileDoesNotExist($marker);
    }

    /** @param non-empty-list<string> $command */
    #[DataProvider('refusedPdfCommands')]
    public function testALocalPdfProgramIsRefusedBeforeLaunchUnlessConfinedToOneDocument(array $command): void
    {
        $this->expectException(NativeExecutionException::class);
        $this->expectExceptionMessage('program for documents');
        ProcessExecutor::exec($command);
    }

    /** @return iterable<string, array{non-empty-list<string>}> */
    public static function refusedPdfCommands(): iterable
    {
        yield 'no launcher' => [['pdftoppm', '-jpeg', '/media/Sample Weekly 52.pdf', '/scratch/page']];
        yield 'a second document' => [[NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', '/media/Sample Weekly 52.pdf',
            '--read', '/media/Sample Weekly 51.pdf', '--write', '/scratch', '--', 'pdftotext', '/media/Sample Weekly 52.pdf', '/scratch/text']];
    }

    public function testLocalEnvironmentReplacesInheritedVariables(): void
    {
        $result = ProcessExecutor::exec(
            [PHP_BINARY, '-r', 'echo json_encode(getenv());'],
            localEnvironment: ['BAANDER_TEST_MARKER' => 'disc-probe'],
        );

        self::assertSame(['code' => 0, 'output' => '{"BAANDER_TEST_MARKER":"disc-probe"}', 'error' => ''], $result);
    }

    public function testLocalContinuationExceptionStillTerminatesTheChild(): void
    {
        $polls = 0;
        $started = hrtime(true);
        try {
            ProcessExecutor::exec(
                [PHP_BINARY, '-r', 'usleep(10_000_000);'],
                30,
                static function () use (&$polls): bool {
                    if (++$polls === 3) {
                        throw new \RuntimeException('Lease inspection failed.');
                    }
                    return true;
                },
            );
            self::fail('Continuation exception was swallowed.');
        } catch (\RuntimeException $error) {
            self::assertSame('Lease inspection failed.', $error->getMessage());
            self::assertLessThan(2_000_000_000, hrtime(true) - $started);
        }
    }

    public function testNativeProcessReportsSuccessfulOutput(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('fwrite(STDOUT, "encoded");');

        $result = ProcessExecutor::exec($command);

        self::assertSame(['code' => 0, 'output' => 'encoded', 'error' => ''], $result);
    }

    public function testNativeProcessRetainsFailureExitCodeAndBothOutputStreams(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('fwrite(STDOUT, "output"); fwrite(STDERR, "diagnostic"); exit(7);');

        $result = ProcessExecutor::exec($command);

        self::assertSame(['code' => 7, 'output' => 'output', 'error' => 'diagnostic'], $result);
    }

    public function testNativeProcessKeepsABoundedTailOfMegabytesOfErrors(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
            'for ($i = 0; $i < 9000; $i++) { fwrite(STDERR, str_repeat("e", 999) . "\n"); } fwrite(STDERR, "last line"); exit(3);',
        );

        $result = ProcessExecutor::exec($command);

        self::assertSame(3, $result['code']);
        self::assertSame('', $result['output']);
        self::assertStringStartsWith(OutputTail::TRUNCATION_MARKER, $result['error']);
        self::assertStringEndsWith('last line', $result['error']);
        self::assertLessThanOrEqual(
            ProcessExecutor::ERROR_TAIL_BYTES + strlen(OutputTail::TRUNCATION_MARKER),
            strlen($result['error']),
        );
    }

    public function testNativeProcessOutputPastTheBoundFailsWithoutPartialOutput(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
            'fwrite(STDERR, "probing"); for ($i = 0; $i < 3000; $i++) { fwrite(STDOUT, str_repeat("o", 1000)); } exit(0);',
        );

        $result = ProcessExecutor::exec($command);

        self::assertNotSame(0, $result['code']);
        self::assertSame('', $result['output']);
        self::assertStringStartsWith('probing', $result['error']);
        self::assertStringEndsWith(sprintf('output exceeded %d bytes.', ProcessExecutor::OUTPUT_BYTES), $result['error']);
    }
}

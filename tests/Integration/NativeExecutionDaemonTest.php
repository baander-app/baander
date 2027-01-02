<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Worker\NativeExecutionClient;
use App\Shared\Infrastructure\Worker\NativeExecutionDaemon;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Shared\Infrastructure\Worker\NativeExecutionProtocol;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Shared\Infrastructure\Worker\OutOfMemoryKillOrder;
use App\Shared\Infrastructure\Worker\OutputTail;
use App\Tests\Fixtures\Pdf\SamplePdf;
use App\Tests\Support\NativeExecutionFixture;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Pdf\PopplerDocument;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class NativeExecutionDaemonTest extends TestCase
{
    private string $directory;
    /** @var resource|null */
    private $daemon = null;
    private NativeExecutionClient $client;

    protected function setUp(): void
    {
        if (!extension_loaded('posix')) {
            self::markTestSkipped('Requires the native CI image with ext-posix.');
        }
        $this->directory = sys_get_temp_dir() . '/baander-native-' . (random_bytes(8) |> bin2hex(...));
        mkdir($this->directory, 0700);
        $environment = [...getenv(), 'BAANDER_NATIVE_SOCKET' => $this->directory . '/native.sock',
            'BAANDER_WORKER_NAMESPACE' => 'baander.app:workers', 'BAANDER_WORKER_BOOT_ID' => str_repeat('a', 32), 'BAANDER_WORKER_LEASE_EPOCH' => '1'];
        $daemon = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/worker-native.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->directory . '/log', 'a'], 2 => ['file', $this->directory . '/log', 'a']], $pipes, null, $environment);
        self::assertIsResource($daemon);
        $this->daemon = $daemon;
        $this->client = $this->newClient();
        $deadline = microtime(true) + 2;
        do {
            if (file_exists($this->directory . '/native.sock')) {
                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline && proc_get_status($this->daemon)['running']);
        self::fail('Native daemon did not become ready: ' . file_get_contents($this->directory . '/log'));
    }

    protected function tearDown(): void
    {
        if (is_resource($this->daemon)) {
            proc_terminate($this->daemon);
            $deadline = microtime(true) + 2;
            while (proc_get_status($this->daemon)['running'] && microtime(true) < $deadline) {
                usleep(10_000);
            }
            proc_terminate($this->daemon, SIGKILL);
            proc_close($this->daemon);
        }
        if (!isset($this->directory)) {
            return;
        }
        foreach (glob($this->directory . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    /** A peer has a second to send its request. The time in which the daemon itself stands still must not count. */
    public function testARequestThatCameWhileTheDaemonStoodStillIsAnswered(): void
    {
        $this->client->handshake();
        $peer = stream_socket_client('unix://' . $this->directory . '/native.sock');
        self::assertIsResource($peer);
        $frame = NativeExecutionProtocol::encode(['id' => str_repeat('b', 32), 'operation' => 'unheard-of'], NativeExecutionProtocol::REQUEST_BYTES);
        fwrite($peer, substr($frame, 0, 10));
        usleep(200_000);
        self::assertIsResource($this->daemon);
        proc_terminate($this->daemon, SIGSTOP);
        fwrite($peer, substr($frame, 10));
        usleep(1_300_000);
        proc_terminate($this->daemon, SIGCONT);
        stream_set_timeout($peer, 2);
        $reply = json_decode((string) fgets($peer), true);
        fclose($peer);
        self::assertSame([str_repeat('b', 32), false], [$reply['id'] ?? null, $reply['ok'] ?? null]);
    }

    /** As when the whole host stands still: neither side had the time that passed. */
    public function testAClientThatStoodStillItselfStillWaitsForTheAnswer(): void
    {
        $script = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            touch($argv[2] . '/asks');
            $client = new App\Shared\Infrastructure\Worker\NativeExecutionClient($argv[2] . '/native.sock', 'baander.app:workers', str_repeat('a', 32), 1, 'media-video-0', 1, new App\Shared\Application\DTO\DeploymentProfile(), answerSeconds: 1.0);
            echo json_encode($client->handshake()['ready']);
            PHP;
        self::assertIsResource($this->daemon);
        proc_terminate($this->daemon, SIGSTOP);
        $client = new Process([PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 2), $this->directory]);
        $client->start();
        $deadline = microtime(true) + 5;
        while (!is_file($this->directory . '/asks') && microtime(true) < $deadline) {
            usleep(1000);
        }
        usleep(300_000);
        $client->signal(SIGSTOP);
        usleep(1_500_000);
        $client->signal(SIGCONT);
        usleep(200_000);
        proc_terminate($this->daemon, SIGCONT);
        $client->wait();
        self::assertSame('true', $client->getOutput(), $client->getErrorOutput());
    }

    /** A process that the host lets run only now and then has to give up at some time. */
    public function testPausesAddOnlySoMuchToTheWaitForAnAnswer(): void
    {
        $script = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            touch($argv[2] . '/asks');
            $client = new App\Shared\Infrastructure\Worker\NativeExecutionClient($argv[2] . '/native.sock', 'baander.app:workers', str_repeat('a', 32), 1, 'media-video-0', 1, new App\Shared\Application\DTO\DeploymentProfile(), answerSeconds: 0.5, pausesSeconds: 1.0);
            try { $client->handshake(); } catch (App\Shared\Infrastructure\Worker\NativeExecutionException $error) { echo $error->getMessage(); }
            PHP;
        self::assertIsResource($this->daemon);
        proc_terminate($this->daemon, SIGSTOP);
        $client = new Process([PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 2), $this->directory]);
        $client->start();
        $deadline = microtime(true) + 5;
        while (!is_file($this->directory . '/asks') && microtime(true) < $deadline) {
            usleep(1000);
        }
        $pauses = 0;
        while ($client->isRunning() && $pauses < 10) {
            $client->signal(SIGSTOP);
            usleep(700_000);
            ++$pauses;
            $client->signal(SIGCONT);
            usleep(50_000);
        }
        $client->stop(0);
        proc_terminate($this->daemon, SIGCONT);
        self::assertSame('Native execution RPC deadline exceeded.', $client->getOutput(), $client->getErrorOutput());
        self::assertLessThan(6, $pauses);
    }

    public function testTheSocketTakesItsNameOnlyOnceItAcceptsConnections(): void
    {
        $socket = $this->directory . '/native.sock';

        // The kernel lists a socket under the name it was bound to, which is visible before listen().
        self::assertStringNotContainsString($socket, (string) file_get_contents('/proc/net/unix'));
        self::assertSame(0600, fileperms($socket) & 0777);
        self::assertTrue($this->client->handshake()['ready'] ?? null);
    }

    public function testSubmitReplayRetainsResultAndReleaseNeverRelaunches(): void
    {
        self::assertTrue($this->client->handshake()['ready']);
        $first = $this->client->submit(['ffmpeg', '-version'], 5, 1);
        $retry = $this->newClient()->submit(['ffmpeg', '-version'], 5, 1);
        self::assertSame($first->token, $retry->token);
        $result = $this->finish($first);
        self::assertSame(0, $result['exitCode']);
        self::assertStringContainsString('ffmpeg version', $result['stdout']);
        self::assertSame($result['stdout'], $this->client->inspect($first)['stdout']);
        self::assertTrue($this->client->release($first));
        self::assertSame('unknown', $this->client->inspect($first)['state']);
        $this->expectException(NativeExecutionException::class);
        $this->newClient()->submit(['ffmpeg', '-version'], 5, 1);
    }

    public function testSignalsFenceHandlesAndStopRequiresTerminalReceipt(): void
    {
        $handle = $this->client->submit(['ffmpeg', '-nostdin', '-re', '-f', 'lavfi', '-i', 'anullsrc', '-f', 'null', '-'], 10);
        self::assertSame('running', $this->client->signal($handle, 'pause')['state']);
        self::assertSame('running', $this->client->signal($handle, 'resume')['state']);
        self::assertSame('unknown', $this->client->signal(new NativeExecutionHandle(str_repeat('b', 64), $handle->attempt), 'stop')['state']);
        self::assertFalse($this->client->release($handle));
        $this->client->signal($handle, 'stop');
        self::assertSame('exited', $this->finish($handle)['state']);
        self::assertTrue($this->client->release($handle));
    }

    public function testSnapshotsReportTheCommandsCumulativeCpuTime(): void
    {
        // A real-time single-threaded encode that runs until stopped.
        $handle = $this->client->submit(['ffmpeg', '-nostdin', '-threads', '1', '-filter_threads', '1', '-re',
            '-f', 'lavfi', '-i', 'testsrc2=size=1280x720:rate=30', '-c:v', 'mpeg4', '-f', 'null', '-'], 10);
        $polled = 0.0;
        $deadline = microtime(true) + 5;
        do {
            usleep(100_000);
            $snapshot = $this->client->inspect($handle);
            self::assertSame('running', $snapshot['state']);
            self::assertIsFloat($snapshot['cpuSeconds']);
            self::assertGreaterThanOrEqual($polled, $snapshot['cpuSeconds']);
            $polled = $snapshot['cpuSeconds'];
        } while ($polled < 0.05 && microtime(true) < $deadline);
        self::assertGreaterThan(0.0, $polled);

        $this->client->signal($handle, 'stop');
        $result = $this->finish($handle);

        self::assertGreaterThanOrEqual($polled, $result['cpuSeconds']);
        // Wall time bounds the CPU time of a single-threaded encode.
        self::assertLessThan(10.0, $result['cpuSeconds']);
        self::assertTrue($this->client->release($handle));
    }

    public function testShortCommandReportsItsCpuTimeInTheTerminalReceipt(): void
    {
        $handle = $this->client->submit(['ffmpeg', '-nostdin', '-f', 'lavfi', '-i', 'testsrc2=size=1280x720:rate=30',
            '-frames:v', '120', '-c:v', 'mpeg4', '-f', 'null', '-'], 10);

        $result = $this->finish($handle);

        self::assertSame(0, $result['exitCode']);
        self::assertGreaterThan(0.0, $result['cpuSeconds']);
        self::assertTrue($this->client->release($handle));
    }

    public function testOnlyFixedNativeExecutablesAreAccepted(): void
    {
        try {
            $this->client->submit(['/bin/sh', '-c', 'exit 0']);
            self::fail('An arbitrary executable was admitted.');
        } catch (NativeExecutionException $error) {
            self::assertFalse($error->uncertain);
        }
        self::assertTrue($this->client->handshake()['ready']);
    }

    public function testADiscInputRunsOnlyThroughTheConfinementLauncher(): void
    {
        foreach ([
            ['ffprobe', '-format_whitelist', 'dvdvideo,mpeg', '-protocol_whitelist', 'file', '-f', 'dvdvideo', '-title', '1', '-i', '/media/Heat/VIDEO_TS'],
            ['ffprobe', '-format_whitelist', 'mpegts', '-protocol_whitelist', 'file,bluray', '-playlist', '800', '-i', 'bluray:/media/Heat'],
            [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'dvd', '/media', 'Heat/VIDEO_TS'],
            [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', '/media/Heat', '--', '/bin/sh', '-c', 'exit 0'],
        ] as $argv) {
            try {
                $this->client->submit($argv, 5);
                self::fail('The daemon admitted ' . implode(' ', $argv));
            } catch (NativeExecutionException $error) {
                self::assertFalse($error->uncertain);
            }
        }
        self::assertTrue($this->client->handshake()['ready']);
    }

    public function testAPdfProgramRunsOnlyThroughTheConfinementLauncher(): void
    {
        foreach ([
            ['pdftoppm', '-jpeg', '/media/Sample Weekly 52.pdf', '/scratch/page'],
            [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', '/media/Sample Weekly 52.pdf', '--read', '/media/Sample Weekly 51.pdf',
                '--write', '/scratch', '--', 'pdfinfo', '/media/Sample Weekly 51.pdf'],
        ] as $argv) {
            try {
                $this->client->submit($argv, 5);
                self::fail('The daemon admitted ' . implode(' ', $argv));
            } catch (NativeExecutionException $error) {
                self::assertFalse($error->uncertain);
                self::assertStringContainsString('program for documents', $error->getMessage());
            }
        }
        self::assertTrue($this->client->handshake()['ready']);
    }

    public function testAPdfIsReadThroughTheDaemon(): void
    {
        $path = $this->directory . '/sample.pdf';
        file_put_contents($path, SamplePdf::document(['alpha', 'bravo']));
        ProcessExecutor::configureNativeExecution($this->client);
        try {
            self::assertSame(['alpha', 'bravo'], new PopplerDocument()->text($path, 2)->pages);
            file_put_contents($path, SamplePdf::encrypted(['alpha'], 'winter'));
            self::assertSame(DocumentOutcome::Encrypted, new PopplerDocument()->pages($path)->outcome);
        } finally {
            ProcessExecutor::configureNativeExecution(null);
        }
    }

    /** The daemon starts a queued command long after the library resolved its input. */
    public function testALibraryFileSwappedBeforeItsCommandStartsIsNotOpened(): void
    {
        $library = $this->directory . '/library';
        mkdir($library);
        $song = realpath($library) . '/song.mp3';
        $probe = function () use ($song): array {
            $handle = $this->client->submit(FFprobeArguments::audio($song), 10);
            $deadline = microtime(true) + 5;
            while (($status = $this->client->inspect($handle))['state'] === 'running' && microtime(true) < $deadline) {
                usleep(10_000);
            }
            $this->client->release($handle);

            return $status;
        };
        try {
            foreach (['song.mp3' => 1, 'private.flac' => 3] as $name => $seconds) {
                new Process(['ffmpeg', '-nostdin', '-v', 'error', '-f', 'lavfi', '-i', 'sine=duration=' . $seconds, $library . '/' . $name])->mustRun();
            }
            $found = $probe();
            self::assertSame([0, ''], [$found['exitCode'], $found['stderr']]);
            self::assertStringContainsString('"format_name": "mp3"', $found['stdout']);

            unlink($song);
            symlink('private.flac', $song);
            $linked = $probe();
            unlink($song);
            posix_mkfifo($song, 0600);
            $blocked = $probe();

            foreach ([$linked, $blocked] as $refused) {
                self::assertSame(['exited', 1, ''], [$refused['state'], $refused['exitCode'], $refused['stdout']]);
                self::assertStringContainsString('no longer the file that was resolved: ' . $song, $refused['stderr']);
            }
        } finally {
            new Filesystem()->remove($library);
        }
    }

    public function testTermWithActiveFfmpegLeavesNoLiveOwnedProcessGroupAndRemovesSocket(): void
    {
        if (!is_readable('/proc/self/stat')) {
            self::markTestSkipped('Requires Linux process identity observations.');
        }
        $daemonPid = proc_get_status($this->daemon)['pid'];
        $handle = $this->client->submit(['ffmpeg', '-nostdin', '-threads', '1', '-filter_threads', '1',
            '-re', '-f', 'lavfi', '-i', 'anullsrc=r=8000:cl=mono', '-threads', '1', '-f', 'null', '-'], 20);
        $owned = null;
        try {
            $deadline = microtime(true) + 3;
            do {
                foreach (glob('/proc/[0-9]*/stat') ?: [] as $path) {
                    $pid = (int) (dirname($path) |> basename(...));
                    $process = $this->processObservation($pid);
                    if ($process !== null && $process['parent'] === $daemonPid && $process['group'] === $pid
                        && !in_array($process['state'], ['Z', 'X'], true) && @readlink('/proc/' . $pid . '/exe') === '/usr/bin/ffmpeg'
                    ) {
                        $owned = ['pid' => $pid, ...$process];
                        break;
                    }
                }
                if ($owned !== null) {
                    break;
                }
                usleep(10_000);
            } while (microtime(true) < $deadline);
            self::assertNotNull($owned, 'An independently observed FFmpeg child must own a live process group before TERM.');
            self::assertNotSame(posix_getpgrp(), $owned['group']);
            self::assertGreaterThan(0, (int) $owned['startTicks']);
            self::assertNotEmpty($this->liveProcessGroup($owned['group']));
            self::assertSame('running', $this->client->inspect($handle)['state']);
            self::assertTrue(proc_terminate($this->daemon, SIGTERM));

            $deadline = microtime(true) + 3;
            do {
                $status = proc_get_status($this->daemon);
                if (!$status['running']) {
                    break;
                }
                usleep(10_000);
            } while (microtime(true) < $deadline);
            self::assertFalse($status['running'], 'TERM must drain the active native daemon within the fixture deadline.');
            self::assertSame(0, $status['exitcode']);
            self::assertSame([], $this->liveProcessGroup($owned['group']), 'Daemon exit must leave no live member of the observed owned group.');
            $remaining = $this->processObservation($owned['pid']);
            self::assertFalse($remaining !== null && $remaining['startTicks'] === $owned['startTicks']
                && !in_array($remaining['state'], ['Z', 'X'], true), 'The captured FFmpeg process identity must no longer be live.');
            clearstatcache(true, $this->directory . '/native.sock');
            self::assertFileDoesNotExist($this->directory . '/native.sock');
        } finally {
            // Cleanup follows the containment assertions and targets only the captured identity.
            if ($owned !== null) {
                $remaining = $this->processObservation($owned['pid']);
                if ($remaining !== null && $remaining['startTicks'] === $owned['startTicks'] && $remaining['group'] === $owned['group']) {
                    @posix_kill(-$owned['group'], SIGKILL);
                }
            }
        }
    }

    public function testCommandsRunAtLowerPriorityAndAreKilledBeforeTheDaemon(): void
    {
        if (!is_readable('/proc/self/oom_score_adj')) {
            self::markTestSkipped('Requires Linux process priority observations.');
        }
        $daemonPid = proc_get_status($this->daemon)['pid'];
        $handle = $this->client->submit(['ffmpeg', '-nostdin', '-threads', '1', '-filter_threads', '1',
            '-re', '-f', 'lavfi', '-i', 'anullsrc=r=8000:cl=mono', '-threads', '1', '-f', 'null', '-'], 20);
        try {
            $command = null;
            $deadline = microtime(true) + 3;
            do {
                foreach (glob('/proc/[0-9]*/stat') ?: [] as $path) {
                    $pid = (int) (dirname($path) |> basename(...));
                    $process = $this->processObservation($pid);
                    if ($process !== null && $process['parent'] === $daemonPid && $process['group'] === $pid
                        && @readlink('/proc/' . $pid . '/exe') === '/usr/bin/ffmpeg') {
                        $command = $pid;
                        break 2;
                    }
                }
                usleep(10_000);
            } while (microtime(true) < $deadline);
            self::assertNotNull($command, 'The launched FFmpeg command keeps the launched PID and leads its process group.');
            self::assertSame(NativeExecutionDaemon::COMMAND_NICENESS, $this->niceness($command));
            self::assertSame(OutOfMemoryKillOrder::MEDIA_WORK, $this->oomScoreAdj($command));
            self::assertSame($this->niceness(getmypid()), $this->niceness($daemonPid), 'The daemon keeps its own priority.');
            self::assertSame($this->oomScoreAdj(getmypid()), $this->oomScoreAdj($daemonPid), 'The daemon keeps its own out-of-memory score.');
            self::assertGreaterThan($this->oomScoreAdj($daemonPid), $this->oomScoreAdj($command));
        } finally {
            $this->client->signal($handle, 'stop');
        }
    }

    public function testABackgroundCommandRunsAtTheLowestPriorityBesideALiveOne(): void
    {
        if (!is_readable('/proc/self/stat')) {
            self::markTestSkipped('Requires Linux process priority observations.');
        }
        $daemonPid = proc_get_status($this->daemon)['pid'];
        $background = new NativeExecutionClient($this->directory . '/native.sock', 'baander.app:workers', str_repeat('a', 32), 1, 'media-video-1', 1, new DeploymentProfile(), NativeMediaCommand::BACKGROUND_NICENESS);
        $command = static fn (int $rate): array => ['ffmpeg', '-nostdin', '-threads', '1', '-filter_threads', '1',
            '-re', '-f', 'lavfi', '-i', 'anullsrc=r=' . $rate . ':cl=mono', '-threads', '1', '-f', 'null', '-'];
        $backgroundHandle = $background->submit($command(8000), 20);
        $liveHandle = $this->client->submit($command(16000), 20);
        try {
            $niceness = [];
            $deadline = microtime(true) + 3;
            do {
                foreach (glob('/proc/[0-9]*/stat') ?: [] as $path) {
                    $pid = (int) (dirname($path) |> basename(...));
                    $process = $this->processObservation($pid);
                    $arguments = (string) @file_get_contents('/proc/' . $pid . '/cmdline');
                    // The launcher steps execute in place; the priority holds once the process is FFmpeg.
                    $program = trim((string) @file_get_contents('/proc/' . $pid . '/comm'));
                    if ($process !== null && $process['parent'] === $daemonPid && $program === 'ffmpeg' && preg_match('/anullsrc=r=(\d+)/', $arguments, $rate) === 1) {
                        $niceness[$rate[1]] = $this->niceness($pid);
                    }
                }
                usleep(10_000);
            } while (count($niceness) < 2 && microtime(true) < $deadline);
            ksort($niceness);
            self::assertSame([8000 => NativeMediaCommand::BACKGROUND_NICENESS, 16000 => NativeExecutionDaemon::COMMAND_NICENESS], $niceness, 'The background command runs at 19 and the live one keeps 10.');
        } finally {
            $background->signal($backgroundHandle, 'stop');
            $this->client->signal($liveHandle, 'stop');
        }
    }

    public function testNoPriorityOtherThanTheBackgroundOneIsAccepted(): void
    {
        $raised = new NativeExecutionClient($this->directory . '/native.sock', 'baander.app:workers', str_repeat('a', 32), 1, 'media-video-1', 1, new DeploymentProfile(), 0);

        try {
            $raised->submit(['ffmpeg', '-version'], 5);
            self::fail('A command at another priority was admitted.');
        } catch (NativeExecutionException $refusal) {
            self::assertSame('Unsupported native command priority.', $refusal->getMessage());
            self::assertFalse($refusal->uncertain);
        }
        self::assertTrue($this->client->handshake()['ready'], 'The refusal leaves the daemon serving.');
    }

    private function niceness(int $pid): int
    {
        $stat = (string) file_get_contents('/proc/' . $pid . '/stat');
        // Fields after the command name start at the state (field 3); nice is field 19.
        return (int) explode(' ', substr($stat, (int) strrpos($stat, ') ') + 2))[16];
    }

    private function oomScoreAdj(int $pid): int
    {
        return (int) trim((string) file_get_contents('/proc/' . $pid . '/oom_score_adj'));
    }

    /** @return array{parent:int, group:int, state:string, startTicks:string}|null */
    private function processObservation(int $pid): ?array
    {
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        if ($stat === false) {
            return null;
        }
        $end = strrpos($stat, ') ');
        if ($end === false) {
            return null;
        }
        $fields = explode(' ', substr($stat, $end + 2));

        return ['parent' => (int) $fields[1], 'group' => (int) $fields[2], 'state' => $fields[0], 'startTicks' => $fields[19]];
    }

    /** @return list<array{pid:int, startTicks:string}> */
    private function liveProcessGroup(int $group): array
    {
        $live = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $path) {
            $pid = (int) (dirname($path) |> basename(...));
            $process = $this->processObservation($pid);
            if ($process !== null && $process['group'] === $group && !in_array($process['state'], ['Z', 'X'], true)) {
                $live[] = ['pid' => $pid, 'startTicks' => $process['startTicks']];
            }
        }

        return $live;
    }

    public function testWrongBootCannotInspectOrSignalCurrentAttempt(): void
    {
        $wrong = new NativeExecutionClient($this->directory . '/native.sock', 'baander.app:workers', str_repeat('b', 32), 1, 'media-video-0', 1, new DeploymentProfile());
        $this->expectException(NativeExecutionException::class);
        $wrong->handshake();
    }

    public function testLostSubmissionReplyRecoversTheSameAttempt(): void
    {
        $socket = stream_socket_client('unix://' . $this->directory . '/native.sock', $errno, $error, 1);
        self::assertIsResource($socket);
        $request = ['id' => str_repeat('c', 32), 'namespace' => 'baander.app:workers', 'bootId' => str_repeat('a', 32),
            'epoch' => 1, 'clientId' => 'media-video-0', 'generation' => 1, 'operation' => 'submit', 'attempt' => 1,
            'deploymentProfile' => new DeploymentProfile()->toJson(),
            'limits' => NativeExecutionProtocol::limits(new DeploymentProfile()),
            'argv' => ['ffmpeg', '-version'], 'timeout' => 5];
        $frame = json_encode($request, JSON_THROW_ON_ERROR) . "\n";
        self::assertSame(strlen($frame), fwrite($socket, $frame));
        // The server must handle a committed launch whose client disappeared before reading.
        fclose($socket);
        usleep(30_000);
        $retry = $this->client->submit(['ffmpeg', '-version'], 5, 1);
        $secondRetry = $this->newClient()->submit(['ffmpeg', '-version'], 5, 1);
        self::assertSame($retry->token, $secondRetry->token);
        self::assertSame(0, $this->finish($retry)['exitCode']);
    }

    public function testReleasedAndRejectedAttemptsRemainFencedAcrossReconnect(): void
    {
        try {
            $this->client->submit(['/bin/sh'], 5, 10);
            self::fail('Disallowed executable must be rejected.');
        } catch (NativeExecutionException $error) {
            self::assertFalse($error->uncertain);
        }
        try {
            $this->newClient()->submit(['ffmpeg', '-version'], 5, 10);
            self::fail('A rejected attempt must never become a fresh command.');
        } catch (NativeExecutionException $error) {
            self::assertTrue($error->uncertain);
        }
        $newer = $this->client->submit(['ffmpeg', '-version'], 5, 11);
        self::assertSame(0, $this->finish($newer)['exitCode']);
    }

    public function testGenerationAdvanceFencesOldHandlesAndClientRequests(): void
    {
        $old = $this->client->submit(['ffmpeg', '-version'], 5);
        $this->finish($old);
        $replacement = new NativeExecutionClient($this->directory . '/native.sock', 'baander.app:workers', str_repeat('a', 32), 1, 'media-video-0', 2, new DeploymentProfile());
        self::assertTrue($replacement->handshake()['ready']);
        self::assertSame('unknown', $replacement->signal($old, 'stop')['state']);
        $this->expectException(NativeExecutionException::class);
        $this->client->inspect($old);
    }

    public function testExecutionTimeoutReturnsTerminalFailureWithoutBlockingControl(): void
    {
        $handle = $this->client->submit(['ffmpeg', '-nostdin', '-re', '-f', 'lavfi', '-i', 'anullsrc', '-f', 'null', '-'], 0.15);
        self::assertTrue($this->client->handshake()['ready']);
        $result = $this->finish($handle);
        self::assertSame('Native execution deadline exceeded.', $result['error']);
        self::assertNotSame(0, $result['exitCode']);
        self::assertTrue($this->client->release($handle));
    }

    public function testTheTimeACommandStaysStoppedDoesNotCountAgainstItsDeadline(): void
    {
        $handle = $this->client->submit(['ffmpeg', '-nostdin', '-re', '-f', 'lavfi', '-i', 'anullsrc', '-f', 'null', '-'], 0.5);
        self::assertSame('running', $this->client->signal($handle, 'pause')['state']);
        usleep(1_000_000);

        self::assertSame('running', $this->client->inspect($handle)['state'], 'A stopped command outlives its deadline while it is stopped.');
        $resumed = microtime(true);
        self::assertSame('running', $this->client->signal($handle, 'resume')['state']);
        $result = $this->finish($handle);
        self::assertSame('Native execution deadline exceeded.', $result['error'], 'The deadline still ends the command once it runs again.');
        self::assertLessThan(1.5, microtime(true) - $resumed);
        self::assertTrue($this->client->release($handle));
    }

    public function testOutputOverflowFailsOnlyItsOwnAttemptAndTheDaemonKeepsServing(): void
    {
        $earlier = $this->client->submit(['ffmpeg', '-nostdin', '-re', '-f', 'lavfi', '-i', 'anullsrc', '-f', 'null', '-'], 10);
        $overflow = $this->client->submit(['ffprobe', '-f', 'lavfi', '-i', 'anullsrc', '-show_packets', '-of', 'json'], 10);

        $result = $this->finish($overflow);

        self::assertSame('Native output byte limit exceeded.', $result['error']);
        self::assertNotSame(0, $result['exitCode']);
        self::assertSame('', $result['stdout'], 'Truncated probe JSON is never returned.');
        self::assertTrue($this->client->handshake()['ready']);
        self::assertSame('running', $this->client->inspect($earlier)['state']);
        self::assertTrue($this->client->release($overflow));
        $this->client->signal($earlier, 'stop');
        self::assertSame('exited', $this->finish($earlier)['state']);
        self::assertTrue(proc_get_status($this->daemon)['running']);
    }

    public function testALargeContainerTagNoLongerFillsTheProbeAndALargeTrackTitleFailsOnlyItsOwnProbe(): void
    {
        $comment = $this->filmWithLargeTag("comment=%s\n");
        $title = $this->filmWithLargeTag("[STREAM]\ntitle=%s\n");
        $running = $this->client->submit(['ffmpeg', '-nostdin', '-re', '-f', 'lavfi', '-i', 'anullsrc', '-f', 'null', '-'], 30);

        $clean = $this->client->submit(FFprobeArguments::video(VideoSourceInput::file($comment)), 60);
        $cleanResult = $this->finish($clean, timeout: 10);
        self::assertTrue($this->client->release($clean));
        $overflow = $this->client->submit(FFprobeArguments::video(VideoSourceInput::file($title)), 60);
        $overflowResult = $this->finish($overflow, timeout: 10);

        self::assertSame(0, $cleanResult['exitCode'], (string) $cleanResult['error']);
        $probe = VideoProbeResult::fromProbeOutput(json_decode($cleanResult['stdout'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame('h264', $probe->videoCodec);
        self::assertEqualsWithDelta(2.0, $probe->videoEnd, 0.01);
        self::assertSame('Native output byte limit exceeded.', $overflowResult['error']);
        self::assertNotSame(0, $overflowResult['exitCode']);
        self::assertSame('', $overflowResult['stdout']);
        self::assertSame('running', $this->client->inspect($running)['state'], 'The running transcode continues.');
        self::assertTrue($this->client->release($overflow));
        $next = $this->client->submit(['ffmpeg', '-version'], 5);
        self::assertSame(0, $this->finish($next)['exitCode'], 'A new command starts.');
        self::assertTrue($this->client->release($next));
        $this->client->signal($running, 'stop');
        self::assertSame('exited', $this->finish($running)['state']);
        self::assertTrue(proc_get_status($this->daemon)['running']);
    }

    public function testMegabytesOfErrorsKeepABoundedTailAndTheCommandsOwnExitCode(): void
    {
        $handle = $this->client->submit(['ffmpeg', '-nostdin', '-debug_ts', '-f', 'lavfi',
            '-i', 'anullsrc=sample_rate=8000:channel_layout=mono:nb_samples=64', '-t', '60', '-f', 'null', '-'], 30);

        $result = $this->finish($handle, timeout: 20);

        self::assertSame(0, $result['exitCode']);
        self::assertNull($result['error']);
        self::assertStringStartsWith(OutputTail::TRUNCATION_MARKER, $result['stderr']);
        self::assertStringContainsString('elapsed=', $result['stderr'], 'The tail keeps the newest lines.');
        self::assertLessThanOrEqual(
            NativeExecutionProtocol::ERROR_TAIL_BYTES + strlen(OutputTail::TRUNCATION_MARKER),
            strlen($result['stderr']),
        );
        self::assertTrue($this->client->handshake()['ready']);
    }

    public function testAReplyWithBothOutputsAtTheirBoundsFitsTheFrame(): void
    {
        // 524,288 mono 16-bit samples are exactly the standard output bound.
        $handle = $this->client->submit(['ffmpeg', '-nostdin', '-debug_ts', '-f', 'lavfi',
            '-i', 'anullsrc=sample_rate=8000:channel_layout=mono', '-af', 'atrim=end_sample=524288', '-f', 's16le', '-'], 30);

        $result = $this->finish($handle, timeout: 20);

        self::assertSame(0, $result['exitCode']);
        self::assertSame(NativeExecutionProtocol::OUTPUT_BYTES, strlen($result['stdout']));
        self::assertStringStartsWith(OutputTail::TRUNCATION_MARKER, $result['stderr']);
        self::assertTrue($this->client->release($handle));
    }

    public function testOnlyTheProfilesDerivedClientsAreAdmitted(): void
    {
        foreach (array_keys(new DeploymentProfile()->nativeClientCommandCaps()) as $id) {
            self::assertTrue($this->clientNamed($id)->handshake()['ready'], $id);
        }
        foreach (['media-video-8', 'media-audio-12', 'media-copy-0', 'media'] as $id) {
            try {
                $this->clientNamed($id)->handshake();
                self::fail('A client outside the configured slots was admitted: ' . $id);
            } catch (NativeExecutionException $error) {
                self::assertFalse($error->uncertain);
                self::assertStringContainsString('not admitted', $error->getMessage());
            }
        }
        self::assertTrue($this->clientNamed('media-video-0')->handshake()['ready']);
    }

    public function testEveryConfiguredSlotOfALargeProfileConnects(): void
    {
        $profile = new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 12);
        $fixture = new NativeExecutionFixture('baander.app:workers', str_repeat('d', 32), profile: $profile);
        try {
            foreach (array_keys($profile->nativeClientCommandCaps()) as $id) {
                $reply = new NativeExecutionClient($fixture->socketPath(), 'baander.app:workers', str_repeat('d', 32), 1, $id, 1, $profile)->handshake();
                self::assertTrue($reply['ready'], $id);
                self::assertSame(['commands' => 30, 'results' => 62, 'clients' => 23], $reply['limits']);
            }
        } finally {
            $fixture->close();
        }
    }

    public function testPeerCapHoldsAFurtherClientInTheBacklogUntilAPeerCloses(): void
    {
        $profile = new DeploymentProfile();
        $idle = [];
        try {
            for ($index = 0; $index < $profile->nativeClientLimit() + 4; ++$index) {
                $peer = stream_socket_client('unix://' . $this->directory . '/native.sock', $errno, $error, 1);
                self::assertIsResource($peer);
                $idle[] = $peer;
            }
            usleep(50_000);
            $waiting = stream_socket_client('unix://' . $this->directory . '/native.sock', $errno, $error, 1);
            self::assertIsResource($waiting);
            $frame = NativeExecutionProtocol::encode(['id' => str_repeat('e', 32), 'namespace' => 'baander.app:workers', 'bootId' => str_repeat('a', 32),
                'epoch' => 1, 'clientId' => 'media-audio-0', 'generation' => 1, 'operation' => 'handshake',
                'deploymentProfile' => $profile->toJson(), 'limits' => NativeExecutionProtocol::limits($profile)], NativeExecutionProtocol::REQUEST_BYTES);
            self::assertSame(strlen($frame), fwrite($waiting, $frame));
            stream_set_blocking($waiting, false);
            usleep(200_000);
            self::assertSame('', (string) fread($waiting, 65_536), 'A client beyond the peer cap must not be served yet.');
            self::assertFalse(feof($waiting), 'A client beyond the peer cap must wait instead of being closed.');

            array_shift($idle) |> fclose(...);
            $received = '';
            $deadline = microtime(true) + 1;
            while (!str_contains($received, "\n") && !feof($waiting) && microtime(true) < $deadline) {
                $received .= (string) fread($waiting, 65_536);
                usleep(1_000);
            }
            fclose($waiting);
            $reply = NativeExecutionProtocol::decode($received, NativeExecutionProtocol::RESPONSE_BYTES);
            self::assertTrue($reply['ok']);
            self::assertTrue($reply['ready']);
        } finally {
            foreach ($idle as $peer) {
                fclose($peer);
            }
        }
        self::assertTrue($this->client->handshake()['ready']);
    }

    public function testGenerationCannotReplaceAnUnreapedRunningCommand(): void
    {
        $this->client->submit(['ffmpeg', '-nostdin', '-re', '-f', 'lavfi', '-i', 'anullsrc', '-f', 'null', '-'], 10);
        $replacement = new NativeExecutionClient($this->directory . '/native.sock', 'baander.app:workers', str_repeat('a', 32), 1, 'media-video-0', 2, new DeploymentProfile());
        try {
            $replacement->handshake();
            self::fail('A replacement generation cannot supersede owned native work.');
        } catch (NativeExecutionException $error) {
            self::assertTrue($error->uncertain);
        }
        $deadline = microtime(true) + 2;
        do {
            $status = proc_get_status($this->daemon);
            if (!$status['running']) {
                self::assertSame(1, $status['exitcode']);

                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        self::fail('A lost client owner must drain its launcher.');
    }

    public function testStableClientCanRunMoreGenerationsThanTheClientLedgerLimit(): void
    {
        $first = null;
        for ($generation = 1; $generation <= 66; ++$generation) {
            $this->client = new NativeExecutionClient($this->directory . '/native.sock', 'baander.app:workers', str_repeat('a', 32), 1, 'media-video-0', $generation, new DeploymentProfile());
            $handle = $this->client->submit(['ffprobe', '-version'], 5);
            $first ??= $handle;
            self::assertSame(0, $this->finish($handle)['exitCode']);
            self::assertTrue($this->client->release($handle));
        }
        self::assertSame('unknown', $this->client->signal($first, 'stop')['state']);
        self::assertTrue($this->client->handshake()['ready']);
    }

    public function testClientAllowancesFillTheCommandLimitWithoutBreakingReplayOrReusingRejectedAttempt(): void
    {
        $argv = ['ffmpeg', '-nostdin', '-threads', '1', '-filter_threads', '1', '-filter_complex_threads', '1',
            '-re', '-f', 'lavfi', '-i', 'anullsrc=r=8000:cl=mono', '-threads', '1', '-f', 'null', '-'];
        $profile = new DeploymentProfile();
        $running = [];
        foreach ($profile->nativeClientCommandCaps() as $id => $allowance) {
            $client = $id === 'media-video-0' ? $this->client : $this->clientNamed($id);
            for ($sequence = 1; $sequence <= $allowance; ++$sequence) {
                $handle = $client->submit($argv, 20, $sequence);
                self::assertSame('running', $client->signal($handle, 'pause')['state']);
                $running[] = [$client, $handle];
            }
        }
        self::assertCount($profile->nativeCommandLimit(), $running);
        foreach ($running as [$client, $handle]) {
            self::assertSame('running', $client->inspect($handle)['state']);
        }
        self::assertSame($running[1][1]->token, $this->newClient()->submit($argv, 20, 1)->token);
        try {
            $this->newClient()->submit($argv, 21, 1);
            self::fail('An exact retry cannot change the original execution deadline.');
        } catch (NativeExecutionException $error) {
            self::assertTrue($error->uncertain);
            self::assertStringContainsString('different command', $error->getMessage());
        }
        try {
            $this->client->submit($argv, 20, 3);
            self::fail('A video client must not run a third command.');
        } catch (NativeExecutionException $error) {
            self::assertFalse($error->uncertain);
            self::assertStringContainsString('capacity', $error->getMessage());
        }
        self::assertTrue($this->client->handshake()['ready']);
        $first = $running[1][1];
        $this->client->signal($first, 'stop');
        self::assertSame('exited', $this->finish($first)['state']);
        self::assertTrue($this->client->release($first));
        array_splice($running, 1, 1);
        try {
            $this->newClient()->submit($argv, 20, 3);
            self::fail('Capacity recovery must not turn a rejected attempt into a fresh launch.');
        } catch (NativeExecutionException $error) {
            self::assertTrue($error->uncertain);
            self::assertStringContainsString('rejected', $error->getMessage());
        }
        $running[] = [$this->client, $this->client->submit($argv, 20, 4)];
        foreach ($running as [$client, $handle]) {
            $client->signal($handle, 'stop');
        }
        foreach ($running as [$client, $handle]) {
            self::assertSame('exited', $this->finish($handle, $client)['state']);
            self::assertTrue($client->release($handle));
        }
    }

    public function testTerminalResultsRemainReadableUntilReleaseReopensCapacity(): void
    {
        $limit = new DeploymentProfile()->nativeResultLimit();
        $handles = [];
        for ($sequence = 1; $sequence <= $limit; ++$sequence) {
            $handle = $this->client->submit(['ffmpeg', '-version'], 5, $sequence);
            self::assertSame(0, $this->finish($handle)['exitCode']);
            $handles[] = $handle;
        }
        foreach ($handles as $handle) {
            $snapshot = $this->client->inspect($handle);
            self::assertSame('exited', $snapshot['state']);
            self::assertStringContainsString('ffmpeg version', $snapshot['stdout']);
        }
        self::assertSame($handles[0]->token, $this->newClient()->submit(['ffmpeg', '-version'], 5, 1)->token);
        try {
            $this->client->submit(['ffmpeg', '-version'], 5, $limit + 1);
            self::fail('Unreleased terminal results must exhaust bounded retention.');
        } catch (NativeExecutionException $error) {
            self::assertFalse($error->uncertain);
            self::assertStringContainsString('capacity', $error->getMessage());
        }
        $released = $handles[0];
        self::assertTrue($this->client->release($released));
        self::assertSame('unknown', $this->client->inspect($released)['state']);
        foreach ([1, $limit + 1] as $burnedAttempt) {
            try {
                $this->newClient()->submit(['ffmpeg', '-version'], 5, $burnedAttempt);
                self::fail('Released and rejected attempt identities must remain fenced.');
            } catch (NativeExecutionException $error) {
                self::assertTrue($error->uncertain);
            }
        }
        $replacement = $this->client->submit(['ffmpeg', '-version'], 5, $limit + 2);
        self::assertSame(0, $this->finish($replacement)['exitCode']);
        self::assertStringContainsString('ffmpeg version', $this->client->inspect($handles[$limit - 1])['stdout']);
        self::assertTrue($this->client->release($replacement));
    }

    public function testDirectoryCreationLoserAcceptsPrivateDirectoryCreatedByPeer(): void
    {
        $code = <<<'PHP'
namespace App\Shared\Infrastructure\Worker;
function mkdir(string $path, int $mode, bool $recursive): bool
{
    // The peer wins after the launcher's initial is_dir check.
    if (!\mkdir($path, $mode, $recursive)) { throw new \RuntimeException('Peer failed to create directory.'); }
    return false;
}
require $argv[1] . '/vendor/autoload.php';
try {
    exit((new NativeExecutionDaemon('baander.app:workers', str_repeat('a', 32), 1, new \App\Shared\Application\DTO\DeploymentProfile()))->run($argv[2]));
} catch (\Throwable $error) {
    fwrite(STDERR, $error->getMessage());
    exit(1);
}
PHP;
        $directory = $this->directory . '/peer-boot';
        $socketPath = $directory . '/native.sock';
        $process = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 2), $socketPath],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->directory . '/peer-log', 'a'], 2 => ['file', $this->directory . '/peer-log', 'a']], $pipes);
        self::assertIsResource($process);
        try {
            $deadline = microtime(true) + 2;
            while (!file_exists($socketPath) && proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(10_000);
            }
            self::assertFileExists($socketPath, (string) file_get_contents($this->directory . '/peer-log'));
            $peer = new NativeExecutionClient($socketPath, 'baander.app:workers', str_repeat('a', 32), 1, 'media-control', 1, new DeploymentProfile());
            self::assertTrue($peer->handshake()['ready']);
        } finally {
            proc_terminate($process);
            $deadline = microtime(true) + 2;
            while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(10_000);
            }
            proc_terminate($process, SIGKILL);
            proc_close($process);
            if (file_exists($socketPath)) { unlink($socketPath); }
            if (is_dir($directory)) { rmdir($directory); }
        }
    }

    public function testDifferentDeploymentProfileCannotHandshake(): void
    {
        $wrong = new NativeExecutionClient($this->directory . '/native.sock', 'baander.app:workers', str_repeat('a', 32), 1,
            'media-copy-0', 1, new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2));
        $this->expectException(NativeExecutionException::class);
        $wrong->handshake();
    }

    public function testRemuxPreservesAuxiliaryCapacityForBothCopySlotsAndControl(): void
    {
        $profile = new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2);
        $fixture = new NativeExecutionFixture('baander.app:remux', str_repeat('c', 32), profile: $profile);
        $clients = [];
        $handles = [];
        try {
            foreach (['media-copy-0' => 2, 'media-copy-1' => 2, 'media-control' => 1] as $id => $capacity) {
                $client = new NativeExecutionClient($fixture->socketPath(), 'baander.app:remux', str_repeat('c', 32), 1, $id, 1, $profile);
                $clients[$id] = $client;
                for ($index = 0; $index < $capacity; ++$index) {
                    $handles[] = [$client, $client->submit(['ffmpeg', '-nostdin', '-re', '-f', 'lavfi', '-i', 'anullsrc', '-f', 'null', '-'], 10)];
                }
            }
            self::assertCount(5, $handles);
            try {
                $clients['media-copy-0']->submit(['ffmpeg', '-version'], 5);
                self::fail('A copy client must not consume a third command slot.');
            } catch (NativeExecutionException $error) {
                self::assertFalse($error->uncertain);
                self::assertStringContainsString('capacity', $error->getMessage());
            }
            foreach ($handles as [$client, $handle]) {
                self::assertSame('running', $client->inspect($handle)['state']);
            }
            $supervisor = new NativeExecutionClient($fixture->socketPath(), 'baander.app:remux', str_repeat('c', 32), 1, 'supervisor', 1, $profile);
            self::assertTrue($supervisor->handshake()['ready']);
        } finally {
            $fixture->close();
        }
    }

    /**
     * A two-second Matroska film carrying one 1.2 MB tag, written through an `ffmetadata` input
     * because one command-line argument holds at most 128 KiB.
     *
     * @param string $section the metadata lines, with %s where the tag's value goes
     */
    private function filmWithLargeTag(string $section): string
    {
        $name = $this->directory . '/' . (random_bytes(4) |> bin2hex(...));
        file_put_contents($name . '.txt', ";FFMETADATA1\n" . sprintf($section, str_repeat('c', 1_200_000)));
        $stream = str_starts_with($section, '[STREAM]');
        new Process(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc2=size=64x64:rate=10:duration=2', '-i', $name . '.txt', '-map', '0',
            ...($stream ? ['-map_metadata:s:v:0', '1:s:0'] : ['-map_metadata', '1']),
            '-c:v', 'libx264', '-pix_fmt', 'yuv420p', $name . '.mkv'])->mustRun();

        return $name . '.mkv';
    }

    private function newClient(): NativeExecutionClient
    {
        return $this->clientNamed('media-video-0');
    }

    private function clientNamed(string $id): NativeExecutionClient
    {
        return new NativeExecutionClient($this->directory . '/native.sock', 'baander.app:workers', str_repeat('a', 32), 1, $id, 1, new DeploymentProfile());
    }

    /** @return array<string, mixed> */
    private function finish(NativeExecutionHandle $handle, ?NativeExecutionClient $client = null, int $timeout = 3): array
    {
        $client ??= $this->client;
        $deadline = microtime(true) + $timeout;
        do {
            $result = $client->inspect($handle);
            if ($result['state'] === 'exited') {
                return $result;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        self::fail('Native attempt did not become terminal.');
    }
}

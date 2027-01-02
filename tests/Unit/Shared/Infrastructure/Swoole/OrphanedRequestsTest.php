<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Swoole;

use App\Shared\Infrastructure\Swoole\OrphanedRequests;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** Every wait is far below the ten seconds after which read() gives up, and the one of a request that nobody answers. */
#[CoversClass(OrphanedRequests::class)]
final class OrphanedRequestsTest extends TestCase
{
    /** More than the sockets between the server and a client that does not read can hold. */
    private const int FILE_BYTES = 32 * 1024 * 1024;

    private string $directory;
    private Process $server;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-orphaned-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $repetitions = intdiv(self::FILE_BYTES, 16);
        file_put_contents($this->directory . '/file', str_repeat('0123456789abcdef', $repetitions));
        $this->server = new Process([PHP_BINARY, __DIR__ . '/orphaned-requests-probe.php', $this->directory]);
        $this->server->setEnv(['XDEBUG_MODE' => 'off']);
        $this->server->setTimeout(120);
        $this->server->start();
        $deadline = microtime(true) + 60;
        while (!is_file($this->directory . '/port') && microtime(true) < $deadline && $this->server->isRunning()) {
            usleep(20_000);
        }
        self::assertFileExists($this->directory . '/port', $this->server->getErrorOutput());
    }

    protected function tearDown(): void
    {
        $this->server->stop(3, SIGKILL);
        new Filesystem()->remove($this->directory);
    }

    public function testTheRequestsOfAKilledWorkerAreAnsweredAndNothingElseIsTouched(): void
    {
        [$first, $second, $process] = $this->connections(4, 1);
        [$waiting, $idle, $file, $begun] = $first;
        [$elsewhere] = $second;
        $this->send($waiting, '/wait');
        $this->send($elsewhere, '/wait');
        $this->send($begun, '/begin');
        $this->readUntil($begun, "begun\r\n");
        $this->send($file, '/file');
        $start = $this->readUntil($file, "\r\n\r\n");
        usleep(200_000);

        self::assertTrue(posix_kill($process, SIGKILL));

        $this->assertUnavailable($waiting);
        self::assertNotSame($process, self::worker($this->ask($idle, '/worker'))[1], 'A connection without a request goes on with the next worker.');
        self::assertStringEndsWith('late', $this->read($elsewhere), 'The other worker goes on.');
        $content = explode("\r\n\r\n", $start, 2)[1];
        while (strlen($content) < self::FILE_BYTES && ($part = $this->read($file)) !== '') {
            $content .= $part;
        }
        self::assertTrue($content === file_get_contents($this->directory . '/file'), 'The master sends the file to its end.');
        stream_set_blocking($begun, false);
        self::assertSame('', (string) fread($begun, 4096), 'Nothing follows the part of an answer.');
        self::assertFalse(feof($begun));
    }

    public function testARequestThatEndsItsWorkerIsAnsweredLikeThoseBesideIt(): void
    {
        [[$waiting, $fatal]] = $this->connections(2, 0);
        $this->send($waiting, '/wait');
        usleep(200_000);
        $this->send($fatal, '/fatal');

        $this->assertUnavailable($fatal);
        $this->assertUnavailable($waiting);
    }

    public function testARequestThatNoWorkerHasReadGetsItsAnswerFromTheNextOne(): void
    {
        [[$blocked, $queued], , $process] = $this->connections(2, 0);
        $this->send($blocked, '/block');
        usleep(200_000);
        $this->send($queued, '/worker');
        usleep(200_000);

        self::assertTrue(posix_kill($process, SIGKILL));

        $this->assertUnavailable($blocked);
        self::assertNotSame($process, self::worker($this->read($queued))[1]);
    }

    public function testARequestThatAReloadCutsOffIsAnsweredOnceItsWorkerIsGone(): void
    {
        [[$waiting, $idle], [$reload], $process] = $this->connections(2, 1);
        $this->send($waiting, '/wait');
        usleep(200_000);

        self::assertStringEndsWith('reloads', $this->ask($reload, '/reload'));

        $this->assertUnavailable($waiting);
        self::assertFalse(posix_kill($process, 0), 'The worker had its time.');
        self::assertNotSame($process, self::worker($this->ask($idle, '/worker'))[1]);
    }

    /** The requests that a reload leaves with the old worker stay there when the new one dies meanwhile. */
    public function testARequestOlderThanTheDeadWorkerWaitsForTheProcessThatHasIt(): void
    {
        [[$waiting, $soon, $younger], [$reload], $process] = $this->connections(3, 1);
        $this->send($waiting, '/wait');
        $this->send($soon, '/soon');
        usleep(200_000);
        self::assertStringEndsWith('reloads', $this->ask($reload, '/reload'));
        do {
            [, $replacement] = self::worker($this->ask($younger, '/worker'));
        } while ($replacement === $process);
        $this->send($younger, '/wait');
        usleep(100_000);

        self::assertTrue(posix_kill($replacement, SIGKILL));

        $this->assertUnavailable($younger);
        self::assertTrue(posix_kill($process, 0), 'The first worker still has its requests.');
        self::assertStringEndsWith('soon', $this->read($soon));
        $this->assertUnavailable($waiting);
        self::assertFalse(posix_kill($process, 0), 'The first worker had its time.');
    }

    /** The control socket of the server speaks lines, and an HTTP answer there would be taken for one. */
    public function testAnotherListenerGetsNoHttpAnswer(): void
    {
        [[$waiting], , $process] = $this->connections(1, 0);
        do {
            $control = stream_socket_client('unix://' . $this->directory . '/control.sock', timeout: 10);
            self::assertIsResource($control);
            stream_set_timeout($control, 10);
            fwrite($control, "worker\n");
            $answer = $this->read($control);
        } while ($answer !== '0 ' . $process . "\n");
        $this->send($waiting, '/wait');
        fwrite($control, "unknown\n");
        usleep(200_000);

        self::assertTrue(posix_kill($process, SIGKILL));

        $this->assertUnavailable($waiting);
        stream_set_blocking($control, false);
        self::assertSame('', (string) fread($control, 4096));
        self::assertFalse(feof($control));
    }

    /** @param resource $connection */
    private function assertUnavailable($connection): void
    {
        $answer = $this->read($connection);
        self::assertStringStartsWith("HTTP/1.1 503 Service Unavailable\r\n", $answer);
        self::assertStringContainsString("\r\nConnection: close\r\n", $answer);
        self::assertStringNotContainsString('Retry-After', $answer);
        $body = json_decode(substr($answer, (int) strpos($answer, "\r\n\r\n") + 4), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(503, $body['error']['code'] ?? null);
        self::assertSame('', $this->read($connection));
        self::assertTrue(feof($connection));
    }

    /**
     * Connections of two workers, and the first one's process.
     *
     * @return array{list<resource>, list<resource>, int}
     */
    private function connections(int $first, int $second): array
    {
        $workers = [[], []];
        $processes = [];
        do {
            $connection = $this->connect();
            [$number, $process] = self::worker($this->ask($connection, '/worker'));
            $workers[$number][] = $connection;
            $processes[$number] = $process;
        } while (count($workers[0]) < max(1, $first) || count($workers[1]) < $second);

        return [$workers[0], $workers[1], $processes[0]];
    }

    /** @return array{int, int} the number and the process of the worker that answered */
    private static function worker(string $answer): array
    {
        self::assertMatchesRegularExpression('#^HTTP/1\.1 200 .*\r\n\r\n\d+ \d+$#s', $answer);
        [$number, $process] = array_map(intval(...), explode(' ', explode("\r\n\r\n", $answer, 2)[1]));

        return [$number, $process];
    }

    /** @return resource */
    private function connect()
    {
        $connection = stream_socket_client('tcp://127.0.0.1:' . file_get_contents($this->directory . '/port'), timeout: 10);
        self::assertIsResource($connection);
        stream_set_timeout($connection, 10);

        return $connection;
    }

    /** @param resource $connection */
    private function send($connection, string $path): void
    {
        fwrite($connection, "GET {$path} HTTP/1.1\r\nHost: baander.app\r\n\r\n");
    }

    /** @param resource $connection */
    private function ask($connection, string $path): string
    {
        $this->send($connection, $path);

        return $this->read($connection);
    }

    /** @param resource $connection */
    private function readUntil($connection, string $end): string
    {
        $answer = '';
        while (!str_contains($answer, $end) && ($part = $this->read($connection)) !== '') {
            $answer .= $part;
        }

        return $answer;
    }

    /**
     * @param resource $connection
     * @return string one answer or a part of it, or nothing when the connection has ended
     */
    private function read($connection): string
    {
        $answer = (string) fread($connection, 4096);
        self::assertFalse(stream_get_meta_data($connection)['timed_out'], 'The client still waits for its answer.');

        return $answer;
    }
}

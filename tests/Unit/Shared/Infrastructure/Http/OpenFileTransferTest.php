<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** The transfer of open library files on a real process-mode Swoole server (open-file-transfer-probe.php). */
final class OpenFileTransferTest extends TestCase
{
    private const int CURL_PARTIAL_FILE = 18;
    private const int CURL_RESET = 56;
    private const string SONG = '0123456789';

    private string $directory;
    private Process $server;
    private int $port;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-open-file-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/library', 0700, true);
        file_put_contents($this->directory . '/library/song.mp3', self::SONG);
        file_put_contents($this->directory . '/secret', 'the server\'s secret');

        $this->server = new Process([PHP_BINARY, __DIR__ . '/open-file-transfer-probe.php', $this->directory]);
        $this->server->setEnv(['XDEBUG_MODE' => 'off']);
        $this->server->setTimeout(90);
        $this->server->start();
        $deadline = microtime(true) + 10;
        while (!is_file($this->directory . '/port') && microtime(true) < $deadline && $this->server->isRunning()) {
            usleep(20_000);
        }
        $this->port = (int) @file_get_contents($this->directory . '/port');
        self::assertGreaterThan(0, $this->port, 'The probe server did not start: ' . $this->server->getErrorOutput());
        $this->awaitStats(static fn (array $stats): bool => true);
    }

    protected function tearDown(): void
    {
        $this->server->stop(2, SIGTERM);
        new Filesystem()->remove($this->directory);
    }

    /** @param list<string> $options */
    #[DataProvider('requests')]
    public function testAnswersAsSendfileDid(array $options, int $status, string $body, string $length, ?string $range): void
    {
        [$exit, $head, $received] = $this->curl('/library/song.mp3', $options);

        self::assertSame(0, $exit);
        self::assertStringStartsWith('HTTP/1.1 ' . $status . ' ', $head);
        self::assertSame($body, $received);
        self::assertSame($length, self::header($head, 'Content-Length'));
        self::assertSame($range, self::header($head, 'Content-Range'));
        self::assertNull(self::header($head, 'Transfer-Encoding'));
        if ($status < 300) {
            self::assertSame('audio/mpeg', self::header($head, 'Content-Type'));
            self::assertSame('bytes', self::header($head, 'Accept-Ranges'));
            self::assertSame('"fixture"', self::header($head, 'Etag'));
            self::assertSame('swoole-http-server', self::header($head, 'Server'));
            self::assertNotNull(self::header($head, 'Date'));
            self::assertNotNull(self::header($head, 'Last-Modified'));
            self::assertMatchesRegularExpression('/^seen=a(?:\+|%20)b;/', (string) self::header($head, 'Set-Cookie'));
        }
        self::assertNull(self::header($head, 'Injected'));
        $this->awaitStats(static fn (array $stats): bool => $stats['requests'] === 0 && $stats['transfers'] === 0);
    }

    /** @return iterable<string, array{list<string>, int, string, string|null, string|null}> */
    public static function requests(): iterable
    {
        yield 'the whole file' => [[], 200, self::SONG, '10', null];
        yield 'a range' => [['-H', 'Range: bytes=2-4'], 206, '234', '3', 'bytes 2-4/10'];
        yield 'an open range' => [['-H', 'Range: bytes=7-'], 206, '789', '3', 'bytes 7-9/10'];
        yield 'a suffix' => [['-H', 'Range: bytes=-2'], 206, '89', '2', 'bytes 8-9/10'];
        yield 'a range past the end' => [['-H', 'Range: bytes=10-'], 416, '', '0', 'bytes */10'];
        yield 'a current If-Range' => [['-H', 'Range: bytes=2-4', '-H', 'If-Range: "fixture"'], 206, '234', '3', 'bytes 2-4/10'];
        yield 'a stale If-Range' => [['-H', 'Range: bytes=2-4', '-H', 'If-Range: "other"'], 200, self::SONG, '10', null];
        yield 'HEAD' => [['-I'], 200, '', '10', null];
    }

    public function testAnUnchangedFileIsNotSent(): void
    {
        [$exit, $head, $body] = $this->curl('/library/song.mp3', ['-H', 'If-None-Match: "fixture"']);

        self::assertSame([0, ''], [$exit, $body]);
        self::assertStringStartsWith('HTTP/1.1 304 ', $head);
    }

    public function testAnEmptyFileHasAnEmptyAnswer(): void
    {
        file_put_contents($this->directory . '/library/empty.mp3', '');
        [$exit, $head, $body] = $this->curl('/library/empty.mp3');

        self::assertSame([0, '', '0'], [$exit, $body, self::header($head, 'Content-Length')]);
    }

    public function testAFileSwappedForALinkAfterItsCheckIsStillTheFile(): void
    {
        [$exit, , $body] = $this->curl('/swapped/song.mp3');

        self::assertSame([0, self::SONG], [$exit, $body]);
        self::assertTrue(is_link($this->directory . '/library/song.mp3'));
        [, $head, $body] = $this->curl('/library/song.mp3');
        self::assertStringStartsWith('HTTP/1.1 404 ', $head);
        self::assertSame('missing', $body);
    }

    public function testAKeptConnectionServesFilesAndOtherAnswersInTurn(): void
    {
        $url = sprintf('http://127.0.0.1:%d', $this->port);
        $format = ['-w', '|%{http_code} %{num_connects}|'];
        $curl = new Process(['curl', '-sS', '--max-time', '10', ...$format, $url . '/library/song.mp3',
            '--next', '-sS', ...$format, '-r', '0-1', $url . '/library/song.mp3',
            '--next', '-sS', ...$format, $url . '/library/missing.mp3',
            '--next', '-sS', ...$format, $url . '/library/song.mp3']);
        $curl->mustRun();

        self::assertSame('0123456789|200 1|01|206 0|missing|404 0|0123456789|200 0|', $curl->getOutput());
    }

    #[DataProvider('clientsThatClose')]
    public function testTheServerClosesWhenTheClientSendsNoOtherRequest(string $version, string $headers): void
    {
        $socket = $this->request('/library/song.mp3', $version, $headers);
        [$head, $body] = [...explode("\r\n\r\n", (string) stream_get_contents($socket), 2), ''];

        self::assertFalse(stream_get_meta_data($socket)['timed_out'], 'The connection stayed open.');
        self::assertSame(self::SONG, $body);
        self::assertSame('close', self::header($head, 'Connection'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function clientsThatClose(): iterable
    {
        yield 'HTTP/1.0' => ['1.0', ''];
        yield 'Connection: close' => ['1.1', "Connection: close\r\n"];
    }

    public function testAFileThatShrinksCutsItsAnswer(): void
    {
        file_put_contents($this->directory . '/library/film.mkv', str_repeat('film', 1 << 20));
        [$exit, , $body] = $this->curl('/cut/film.mkv');

        self::assertContains($exit, [self::CURL_PARTIAL_FILE, self::CURL_RESET]);
        self::assertLessThan(4 << 20, strlen($body));
        self::assertStringContainsString('film.mkv ended ', (string) file_get_contents($this->directory . '/errors'));
        $this->awaitStats(static fn (array $stats): bool => $stats['requests'] === 0 && $stats['transfers'] === 0);
    }

    public function testAStoppingServerCutsATransfer(): void
    {
        $this->sparse('film.mkv', 1 << 30);
        $client = $this->startCurl('/library/film.mkv', ['--limit-rate', '1M']);
        $this->awaitStats(static fn (array $stats): bool => $stats['requests'] === 1 && $stats['transfers'] === 1);

        self::assertSame('1', $this->get('/abort'));
        $client->wait();

        self::assertContains($this->exitCode(), [self::CURL_PARTIAL_FILE, self::CURL_RESET]);
        $this->awaitStats(static fn (array $stats): bool => $stats['requests'] === 0 && $stats['transfers'] === 0);
        self::assertFileDoesNotExist($this->directory . '/errors', 'A cut transfer is not an error to report.');
    }

    public function testAClientThatLeavesEndsItsTransfer(): void
    {
        $this->sparse('film.mkv', 1 << 30);
        $socket = $this->request('/library/film.mkv');
        self::assertSame('HTTP/1.1', fread($socket, 8));
        $this->awaitStats(static fn (array $stats): bool => $stats['transfers'] === 1);
        fclose($socket);

        $this->awaitStats(static fn (array $stats): bool => $stats['requests'] === 0 && $stats['transfers'] === 0);
        self::assertFileDoesNotExist($this->directory . '/errors');
    }

    public function testTheEndOfAFilePastFourGibibytesIsSent(): void
    {
        $size = 5 << 30;
        $this->sparse('film.mkv', $size, 'the end');
        [$exit, $head, $body] = $this->curl('/library/film.mkv', ['-H', 'Range: bytes=-7']);

        self::assertSame([0, 'the end'], [$exit, $body]);
        self::assertSame(sprintf('bytes %d-%d/%d', $size - 7, $size - 1, $size), self::header($head, 'Content-Range'));
    }

    public function testAClientThatStopsReadingHoldsLittleMemory(): void
    {
        $this->sparse('film.mkv', 5 << 30);
        $master = (int) file_get_contents($this->directory . '/master');
        $before = self::privateMemory($master);
        $sockets = [];
        for ($client = 0; $client < 8; ++$client) {
            $sockets[] = $this->request('/library/film.mkv');
        }
        $this->awaitStats(static fn (array $stats): bool => $stats['transfers'] === 8);
        usleep(1_500_000);
        $stats = $this->stats();

        // Swoole would keep 8 MB for each of them.
        self::assertLessThan(8 * 4_000_000, self::privateMemory($master) - $before);
        self::assertLessThan(32_000_000, $stats['peak']);
        array_map(fclose(...), $sockets);
        $this->awaitStats(static fn (array $stats): bool => $stats['transfers'] === 0);
    }

    public function testFastClientsDoNotFillTheWorkerWhileTheMasterIsBusy(): void
    {
        $size = 1 << 30;
        $this->sparse('film.mkv', $size);
        $worker = $this->stats()['process'];
        $clients = [];
        for ($client = 0; $client < 4; ++$client) {
            $clients[] = $process = new Process(['curl', '-sS', '--max-time', '60', '-o', '/dev/null', '-w', '%{size_download}', sprintf('http://127.0.0.1:%d/library/film.mkv', $this->port)]);
            $process->setTimeout(60);
            $process->start();
        }
        $this->awaitStats(static fn (array $stats): bool => $stats['transfers'] === 4);
        $before = self::privateMemory($worker);
        $master = (int) file_get_contents($this->directory . '/master');
        // A thread of the master that opens a file on a sleeping disk stands still like this.
        posix_kill($master, SIGSTOP);
        try {
            usleep(1_000_000);
            $held = self::privateMemory($worker) - $before;
        } finally {
            posix_kill($master, SIGCONT);
        }

        self::assertLessThan(4 * 2_000_000, $held);
        foreach ($clients as $process) {
            $process->wait();
            self::assertSame([0, (string) $size], [$process->getExitCode(), $process->getOutput()]);
        }
    }

    public function testRequestsSentTogetherAreAnsweredInTurn(): void
    {
        $film = random_bytes(1 << 20) . str_repeat('film', 5 << 20);
        file_put_contents($this->directory . '/library/film.mkv', $film);
        $socket = $this->request('/library/film.mkv');
        fwrite($socket, "GET /library/film.mkv HTTP/1.1\r\nHost: baander.app\r\nRange: bytes=5-9\r\n\r\n"
            . "GET /library/missing.mkv HTTP/1.1\r\nHost: baander.app\r\n\r\n");
        // The kernel's buffers are full by then, and the answers to the other requests are due.
        usleep(500_000);

        self::assertSame(hash('xxh3', $film), hash('xxh3', self::answer($socket)));
        self::assertSame(substr($film, 5, 5), self::answer($socket));
        self::assertSame('missing', self::answer($socket));
        $this->awaitStats(static fn (array $stats): bool => $stats['requests'] === 0 && $stats['transfers'] === 0);
    }

    public function testAReloadClosesTheConnectionOfATransferSoTheClientCanAskForTheRest(): void
    {
        $this->sparse('film.mkv', 1 << 30, 'the end');
        $worker = $this->stats()['process'];
        $film = $this->startCurl('/library/film.mkv', ['--limit-rate', '1M']);
        $this->awaitStats(static fn (array $stats): bool => $stats['transfers'] === 1);

        $reloadedAt = microtime(true);
        self::assertSame('1', $this->get('/reload'));
        $film->wait();

        self::assertContains($this->exitCode(), [self::CURL_PARTIAL_FILE, self::CURL_RESET]);
        self::assertLessThan(3.0, microtime(true) - $reloadedAt);
        self::assertNotSame($worker, $this->stats()['process']);
        [$exit, , $rest] = $this->curl('/library/film.mkv', ['-H', 'Range: bytes=' . ((1 << 30) - 7) . '-']);
        self::assertSame([0, 'the end'], [$exit, $rest]);
        self::assertFileDoesNotExist($this->directory . '/errors', 'A cut transfer is not an error to report.');
    }

    /** @param resource $socket */
    private static function answer(mixed $socket): string
    {
        $length = 0;
        while (($line = (string) fgets($socket)) !== "\r\n" && $line !== '') {
            $length = preg_match('/^Content-Length: (\d+)/i', $line, $found) === 1 ? (int) $found[1] : $length;
        }

        return (string) stream_get_contents($socket, $length);
    }

    /** @return resource */
    private function request(string $path, string $version = '1.1', string $headers = ''): mixed
    {
        $socket = stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $error, 5);
        self::assertIsResource($socket, $error);
        stream_set_timeout($socket, 5);
        fwrite($socket, "GET {$path} HTTP/{$version}\r\nHost: baander.app\r\n{$headers}\r\n");

        return $socket;
    }

    private function sparse(string $name, int $size, string $end = ''): void
    {
        $file = fopen($this->directory . '/library/' . $name, 'wb');
        self::assertIsResource($file);
        self::assertTrue(ftruncate($file, $size));
        fseek($file, $size - strlen($end));
        fwrite($file, $end);
        fclose($file);
    }

    private static function privateMemory(int $process): int
    {
        return preg_match('/^RssAnon:\s+(\d+) kB$/m', (string) file_get_contents('/proc/' . $process . '/status'), $kilobytes) === 1
            ? 1024 * (int) $kilobytes[1]
            : self::fail('The server has no memory figure.');
    }

    private static function header(string $head, string $name): ?string
    {
        return preg_match('/^' . $name . ': (.*?)\r?$/mi', $head, $value) === 1 ? $value[1] : null;
    }

    /**
     * @param list<string> $options
     * @return array{int, string, string} curl's exit code, the head and the body
     */
    private function curl(string $path, array $options = []): array
    {
        $this->startCurl($path, $options)->wait();

        return [
            $this->exitCode(),
            (string) @file_get_contents($this->directory . '/head'),
            in_array('-I', $options, true) ? '' : (string) @file_get_contents($this->directory . '/body'),
        ];
    }

    /** @param list<string> $options */
    private function startCurl(string $path, array $options = []): Process
    {
        array_map(fn (string $name): bool => @unlink($this->directory . '/' . $name), ['exit', 'head', 'body']);
        $process = new Process([
            'sh', '-c', 'dir=$1 url=$2; shift 2; curl -sS --max-time 20 "$@" -D "$dir/head" -o "$dir/body" "$url"; echo $? > "$dir/exit"',
            'sh', $this->directory, 'http://127.0.0.1:' . $this->port . $path, ...$options,
        ]);
        $process->setTimeout(30);
        $process->start();

        return $process;
    }

    private function exitCode(): int
    {
        return (int) file_get_contents($this->directory . '/exit');
    }

    private function get(string $path): string
    {
        $curl = curl_init('http://127.0.0.1:' . $this->port . $path);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FAILONERROR => true, CURLOPT_TIMEOUT => 5]);

        return (string) curl_exec($curl);
    }

    /** @return array{requests: int, transfers: int, peak: int, process: int} */
    private function stats(): array
    {
        return json_decode($this->get('/stats'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param callable(array{requests: int, transfers: int, peak: int, process: int}): bool $until */
    private function awaitStats(callable $until): void
    {
        $deadline = microtime(true) + 8;
        do {
            $stats = json_decode($this->get('/stats'), true);
            if (is_array($stats) && $until($stats)) {
                return;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        self::fail('The probe server never reached the expected state; last: ' . json_encode($stats ?? null));
    }
}

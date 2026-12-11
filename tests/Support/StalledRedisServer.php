<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Process\Process;

/**
 * A loopback Redis endpoint that accepts connections and then answers slowly or never: each
 * command's reply waits the given delay, and a negative delay never replies. It serves one
 * connection at a time and answers PING, XINFO with no consumers and anything else with OK.
 */
final class StalledRedisServer
{
    private const string SERVER = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
if ($server === false) {
    exit(1);
}
fwrite(STDOUT, substr(strrchr(stream_socket_get_name($server, false), ':'), 1) . "\n");
$delay = (float) $argv[1];
$held = [];
while (($client = @stream_socket_accept($server, 30)) !== false) {
    if ($delay < 0) {
        $held[] = $client;
        continue;
    }
    while (($line = fgets($client)) !== false) {
        if (!str_starts_with($line, '*')) {
            continue;
        }
        $arguments = [];
        for ($index = (int) substr($line, 1); $index > 0; --$index) {
            fgets($client);
            $arguments[] = rtrim((string) fgets($client), "\r\n");
        }
        usleep((int) ($delay * 1e6));
        @fwrite($client, match (strtoupper($arguments[0] ?? '')) {
            'PING' => "+PONG\r\n",
            'XINFO' => "*0\r\n",
            default => "+OK\r\n",
        });
    }
    fclose($client);
}
PHP;

    private readonly Process $process;
    public readonly string $url;

    public function __construct(float $replyDelaySeconds)
    {
        $this->process = new Process([PHP_BINARY, '-r', self::SERVER, '--', (string) $replyDelaySeconds]);
        $this->process->start();
        $output = '';
        $deadline = hrtime(true) + 5_000_000_000;
        while (!str_contains($output, "\n") && $this->process->isRunning() && hrtime(true) < $deadline) {
            usleep(5_000);
            $output .= $this->process->getIncrementalOutput();
        }
        $port = trim($output);
        if (preg_match('/\A[0-9]+\z/D', $port) !== 1) {
            $this->process->stop(0);
            throw new \RuntimeException('The stalled Redis server did not start.');
        }
        $this->url = 'redis://127.0.0.1:' . $port;
    }

    public function __destruct()
    {
        $this->process->stop(0);
    }
}

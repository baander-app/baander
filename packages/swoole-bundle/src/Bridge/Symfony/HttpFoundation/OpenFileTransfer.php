<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation;

use Closure;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Server;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use Throwable;

/**
 * Sends the open file of a response from a coroutine of its own.
 *
 * sendfile() cannot do it in process mode: the worker only hands a path to a reactor thread of the
 * master, which opens it later. A file's name can lead elsewhere by then, and so can the path of a
 * descriptor, because Swoole does not say when the thread has opened it and the worker may close it.
 * Response::write() replaces Content-Length with a chunked body. So the worker sends the head and
 * the bytes itself, on the connection.
 *
 * Swoole buffers what a worker hands over without a limit and counts it nowhere until the master has
 * taken it, so a piece is only read once the master has the one before it. Clients faster than the
 * master would otherwise pull whole films into the worker.
 *
 * The request counts as running until the last byte is handed over, and a transfer that is cut,
 * fails or finds the file shorter than announced resets its connection, as a streamed response does.
 */
final readonly class OpenFileTransfer
{
    private const int PIECE_BYTES = 524_288;
    private const int SMALL_PIECE_BYTES = 16_384;

    /** The bytes that may wait in the master for a client that reads slower than the disk. */
    private const int QUEUED_BYTES = 1_048_576;

    private const float SHORTEST_PAUSE_SECONDS = 0.001;
    private const float LONGEST_PAUSE_SECONDS = 0.1;
    private const float SHORTEST_PATIENCE_SECONDS = 0.005;

    /** @param Closure(): Server $server */
    public function __construct(
        private CoWrapper $coWrapper,
        private InFlightStreams $streams,
        private Closure $server,
    ) {}

    public static function forServer(CoWrapper $coWrapper, InFlightStreams $streams, HttpServer $server): self
    {
        return new self($coWrapper, $streams, $server->getServer(...));
    }

    public function send(SwooleBinaryFileResponse $response, OpenFile $file, SwooleResponse $transport): void
    {
        $this->coWrapper->go(function () use ($response, $file, $transport): void {
            $this->streams->add($transport);
            $server = ($this->server)();
            $failure = null;
            $complete = false;
            try {
                $complete = $this->answer($server, $transport->fd, $response, $file);
            } catch (Throwable $error) {
                $failure = $error;
            }
            $aborted = $this->streams->remove();
            if ($failure !== null && !$aborted) {
                error_log(sprintf('[OpenFileTransfer] %s: %s; the connection was reset.', $failure::class, $failure->getMessage()));
            }
            // A client that is still there would wait for the rest of the announced length.
            if (!$complete && !$aborted) {
                $this->streams->reset($transport);
            }
            // Releases the request in Swoole, which knows of no answer and would write one of its own.
            $transport->detach();
            if ($complete && !$response->keepsConnection()) {
                $server->close($transport->fd);
            }
        });
    }

    /** @return bool whether every byte was handed over; false when the client left or the transfer was cut */
    private function answer(Server $server, int $connection, SwooleBinaryFileResponse $response, OpenFile $file): bool
    {
        if (fseek($file->stream, $response->getOffset()) !== 0) {
            throw new RuntimeException(sprintf('%s cannot be read from byte %d', $file->getPathname(), $response->getOffset()));
        }
        $head = self::head($response);
        $left = $response->getLength();
        $size = self::PIECE_BYTES;
        $patience = self::SHORTEST_PATIENCE_SECONDS;
        do {
            $piece = self::read($file, min($size, $left), $left);
            $left -= strlen($piece);
            $client = $this->awaitRoom($server, $connection);
            if ($client === null || !$server->send($connection, $head . $piece)) {
                return false;
            }
            $head = '';
            $taken = $this->awaitTaken($server, $connection, $client, $patience);
            // What the master has not visibly taken is followed by little, and ever later. If it has it after
            // all, the little goes out in one go, which shows.
            [$size, $patience] = $taken === null
                ? [self::SMALL_PIECE_BYTES, 2 * $patience]
                : [self::PIECE_BYTES, max(self::SHORTEST_PATIENCE_SECONDS, 2 * $taken)];
        } while ($left > 0);

        return !$this->streams->isAborted();
    }

    private static function read(OpenFile $file, int $size, int $left): string
    {
        $bytes = $size === 0 ? '' : stream_get_contents($file->stream, $size);
        if ($bytes === false || strlen($bytes) !== $size) {
            throw new RuntimeException(sprintf('%s ended %d bytes before the answer did', $file->getPathname(), $left));
        }

        return $bytes;
    }

    /**
     * Waits until the master holds few enough bytes for the client.
     *
     * @return array{last_send_time: float, send_queued_bytes: int}|null null when the client left or the transfer was cut
     */
    private function awaitRoom(Server $server, int $connection): ?array
    {
        $pause = self::SHORTEST_PAUSE_SECONDS;
        while (!$this->streams->isAborted() && is_array($client = $server->getClientInfo($connection))) {
            if ($client['send_queued_bytes'] <= self::QUEUED_BYTES) {
                return $client;
            }
            Coroutine::sleep($pause);
            $pause = min(self::LONGEST_PAUSE_SECONDS, 2 * $pause);
        }

        return null;
    }

    /**
     * Waits until the master has taken the piece handed over last: it sent all of it, which sets
     * last_send_time, or it queued a part, which is the only thing that lets the queue grow. A queue
     * that grew and shrank between two looks goes unseen, so the wait ends after $patience seconds.
     *
     * @param array{last_send_time: float, send_queued_bytes: int} $before
     *
     * @return float|null the seconds the master took, or null when nothing showed that it has the piece
     */
    private function awaitTaken(Server $server, int $connection, array $before, float $patience): ?float
    {
        $queued = $before['send_queued_bytes'];
        $handedOverAt = hrtime(true);
        do {
            Coroutine::sleep(self::SHORTEST_PAUSE_SECONDS);
            $waited = (hrtime(true) - $handedOverAt) / 1e9;
            $client = $server->getClientInfo($connection);
            if (!is_array($client) || $client['last_send_time'] !== $before['last_send_time'] || $client['send_queued_bytes'] > $queued) {
                return $waited;
            }
            $queued = $client['send_queued_bytes'];
        } while ($waited < $patience && !$this->streams->isAborted());

        return null;
    }

    /** The status line and headers as Swoole writes them for sendfile(). */
    private static function head(SwooleBinaryFileResponse $response): string
    {
        $headers = [
            'Server' => ['swoole-http-server'],
            'Connection' => [$response->keepsConnection() ? 'keep-alive' : 'close'],
        ];
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            $headers[ucwords(strtolower((string) $name), '-')] = [implode(', ', $values)];
        }
        unset($headers['Transfer-Encoding']);
        $headers['Content-Length'] = [(string) $response->getLength()];
        $headers['Set-Cookie'] = array_map(strval(...), $response->headers->getCookies());

        $head = sprintf("HTTP/1.1 %d %s\r\n", $response->getStatusCode(), SwooleBinaryFileResponse::$statusTexts[$response->getStatusCode()] ?? '');
        foreach ($headers as $name => $values) {
            foreach ($values as $value) {
                // Swoole drops a header whose value would begin another one.
                $head .= strpbrk($name . $value, "\r\n\0") === false ? sprintf("%s: %s\r\n", $name, $value) : '';
            }
        }

        return $head . "\r\n";
    }
}

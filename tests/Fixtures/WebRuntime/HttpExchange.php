<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\WebRuntime;

use CurlHandle;
use CurlMultiHandle;
use RuntimeException;

/**
 * One HTTP exchange driven step by step, so the web runtime fixture can write to a
 * rendition between the bytes the server sends.
 */
final class HttpExchange
{
    /** @var list<string> status line and header lines, in the order the server sent them */
    public array $headerLines = [];
    public string $body = '';
    public bool $done = false;
    /** curl's result code once the exchange has ended, such as CURLE_PARTIAL_FILE for a cut body */
    public int $result = CURLE_OK;
    private bool $stopped = false;
    private readonly CurlMultiHandle $multi;
    private readonly CurlHandle $handle;
    private ?\Throwable $failure = null;
    private readonly float $startedAt;
    private ?float $lastByteAt = null;

    /**
     * @param list<string> $headers
     * @param int|null $stopAfterBytes drop the connection once this many body bytes arrived
     * @param int|null $maxBytesPerSecond read the body no faster than this, as a slow client does
     * @param string|null $connectTo the host and port to connect to instead of the URL's, which the request still names
     */
    public function __construct(
        string $url,
        array $headers,
        string $method = 'GET',
        ?string $payload = null,
        private readonly ?int $stopAfterBytes = null,
        ?int $maxBytesPerSecond = null,
        int $timeoutSeconds = 60,
        ?string $connectTo = null,
    ) {
        if ($timeoutSeconds < 1 || $timeoutSeconds > 120) {
            throw new \InvalidArgumentException('Fixture HTTP timeout must be between one and 120 seconds.');
        }
        $this->handle = curl_init($url);
        curl_setopt_array($this->handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_HEADERFUNCTION => function (CurlHandle $handle, string $line): int {
                $trimmed = rtrim($line, "\r\n");
                if ($trimmed !== '') {
                    $this->headerLines[] = $trimmed;
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function (CurlHandle $handle, string $data): int {
                $this->body .= $data;
                $this->lastByteAt = microtime(true);
                if ($this->stopAfterBytes !== null && strlen($this->body) >= $this->stopAfterBytes) {
                    // Accepting fewer bytes than received makes curl drop the connection.
                    $this->stopped = true;

                    return 0;
                }

                return strlen($data);
            },
        ]);
        if ($connectTo !== null) {
            curl_setopt($this->handle, CURLOPT_CONNECT_TO, ['::' . $connectTo]);
        }
        if ($payload !== null) {
            curl_setopt($this->handle, CURLOPT_POSTFIELDS, $payload);
        }
        if ($maxBytesPerSecond !== null) {
            curl_setopt($this->handle, CURLOPT_MAX_RECV_SPEED_LARGE, $maxBytesPerSecond);
        }
        $this->multi = curl_multi_init();
        curl_multi_add_handle($this->multi, $this->handle);
        $this->startedAt = microtime(true);
    }

    /**
     * How far the body has come, for a failure message: a body that still grew just before
     * the deadline was slow, and one whose last byte is old had stalled.
     */
    public function progress(?int $expectedBytes = null): string
    {
        $now = microtime(true);

        return sprintf(
            '%d%s body bytes received in %.1f seconds%s',
            strlen($this->body),
            $expectedBytes === null ? '' : sprintf(' of about %d', $expectedBytes),
            $now - $this->startedAt,
            $this->lastByteAt === null ? '' : sprintf(', the last %.1f seconds ago', $now - $this->lastByteAt),
        );
    }

    /**
     * Drive the exchange until $until holds; false when it ends or $seconds pass first.
     *
     * @param callable(self): bool $until
     */
    public function until(callable $until, float $seconds = 15.0): bool
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $deadline = microtime(true) + $seconds;
        while (!$until($this)) {
            if ($this->done || microtime(true) >= $deadline) {
                return false;
            }
            $this->advance();
            if ($this->done) {
                continue;
            }
            curl_multi_select($this->multi, 0.05);
        }

        return true;
    }

    /**
     * @template TKey of array-key
     * @param array<TKey,self> $exchanges
     * @return array<TKey,self>
     */
    public static function completeAll(array $exchanges, float $seconds = 30.0): array
    {
        if (!is_finite($seconds) || $seconds <= 0) {
            throw new \InvalidArgumentException('HTTP batch timeout must be positive finite seconds.');
        }
        $deadline = hrtime(true) / 1e9 + $seconds;
        try {
            do {
                foreach ($exchanges as $exchange) {
                    $exchange->advance();
                }
                if (hrtime(true) / 1e9 >= $deadline) {
                    throw new RuntimeException('The HTTP batch did not finish in time.');
                }
                if (array_all($exchanges, static fn(self $exchange): bool => $exchange->done)) {
                    return $exchanges;
                }
                usleep(1000);
            } while (true);
        } catch (\Throwable $error) {
            foreach ($exchanges as $exchange) {
                $exchange->abort($error);
            }
            throw $error;
        }
    }

    /** Advance the exchange once without waiting, so one loop can drive many; true once it has finished. */
    public function poll(): bool
    {
        $this->advance();

        return $this->done;
    }

    private function advance(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->done) {
            return;
        }
        curl_multi_exec($this->multi, $running);
        if ($running === 0) {
            $this->finish();
        }
    }

    private function abort(\Throwable $error): void
    {
        if (!$this->done) {
            curl_multi_remove_handle($this->multi, $this->handle);
            $this->failure = $error;
            $this->done = true;
            if ($this->result === CURLE_OK) {
                $this->result = CURLE_ABORTED_BY_CALLBACK;
            }
        }
    }

    /** @param int|null $expectedBytes the body size the caller expects, named in the timeout message */
    public function complete(float $seconds = 30.0, ?int $expectedBytes = null): self
    {
        if (!$this->until(static fn(self $exchange): bool => $exchange->done, $seconds)) {
            throw new RuntimeException('The request did not finish in time: ' . $this->progress($expectedBytes) . '.');
        }

        return $this;
    }

    public function status(): int
    {
        return (int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE);
    }

    public function header(string $name): ?string
    {
        foreach ($this->headerLines as $line) {
            if (stripos($line, $name . ':') === 0) {
                return trim(substr($line, strlen($name) + 1));
            }
        }

        return null;
    }

    private function finish(): void
    {
        $info = curl_multi_info_read($this->multi);
        $result = is_array($info) ? $info['result'] : CURLE_OK;
        $this->result = $result;
        if ($result !== CURLE_OK && !($this->stopped && $result === CURLE_WRITE_ERROR)) {
            throw new RuntimeException('Request failed: ' . curl_strerror($result) . ' (' . $this->progress() . ').');
        }
        curl_multi_remove_handle($this->multi, $this->handle);
        $this->done = true;
    }
}

<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Swoole;

use App\Shared\Application\Service\OpenedFile;
use App\Shared\Infrastructure\Swoole\Async;
use Closure;
use RuntimeException;

/**
 * The xxh3 digest of a whole source file, taken by a media child that keeps its lease renewal and
 * its stop checks running while it reads.
 *
 * Inside Coroutine\run() the file hook hands every read(2) to Swoole's I/O thread, and a plain file
 * stream fills its buffer 8 KiB at a time, so a 3 GB source cost some 377,000 round trips to that
 * thread. The stream here fills its buffer one read size at a time instead. A hooked read already
 * yields to the scheduler; the digest also yields on a timer, so the renewal timer runs when the hook
 * is off. The check reaches the database and runs on a timer of its own.
 */
final readonly class SourceFileDigest
{
    /** Bytes per read, and the size the stream fills its buffer with. */
    public const int READ_BYTES = 1_048_576;
    /** The longest the digest runs without giving the scheduler a turn. */
    public const int YIELD_NANOSECONDS = 50_000_000;
    /** The longest the digest reads without running its check. */
    public const int CHECK_NANOSECONDS = 250_000_000;

    /** @var Closure(): int monotonic nanoseconds */
    private Closure $clock;
    /** @var Closure(): void */
    private Closure $yield;

    /**
     * @param (Closure(): int)|null $clock
     * @param (Closure(): void)|null $yield
     */
    public function __construct(private int $readBytes = self::READ_BYTES, ?Closure $clock = null, ?Closure $yield = null)
    {
        $this->clock = $clock ?? static fn(): int => hrtime(true);
        $this->yield = $yield ?? static fn() => Async::sleep(0.001);
    }

    /**
     * @param callable(): void $check runs before the first read and again once CHECK_NANOSECONDS have
     *        passed since it last returned; it throws to stop the digest
     */
    public function digest(string $path, callable $check): string
    {
        $stream = OpenedFile::at($path)->stream ?? throw new RuntimeException('The admitted source cannot be read.');
        stream_set_chunk_size($stream, $this->readBytes);
        $hash = hash_init('xxh3');
        $checkAt = ($this->clock)();
        $yieldAt = $checkAt + self::YIELD_NANOSECONDS;
        try {
            while (!feof($stream)) {
                if (($this->clock)() >= $checkAt) {
                    $check();
                    $checkAt = ($this->clock)() + self::CHECK_NANOSECONDS;
                }
                $bytes = fread($stream, $this->readBytes);
                if ($bytes === false) {
                    throw new RuntimeException('The admitted source cannot be read.');
                }
                hash_update($hash, $bytes);
                if (($this->clock)() >= $yieldAt) {
                    ($this->yield)();
                    $yieldAt = ($this->clock)() + self::YIELD_NANOSECONDS;
                }
            }
        } finally {
            fclose($stream);
        }

        return hash_final($hash);
    }
}

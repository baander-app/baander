<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Download\Application\Port\DownloadSlotInterface;
use App\Download\Application\Port\DownloadYieldReason;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A download child's side of its slot channel to the media worker runner. The runner says
 * `yield <reason>` once when it takes the slot back; the child then stops its command and exits.
 * While a live start waits for its first picture, the runner says `hold`, and `release` once the
 * start no longer holds: the child's work holds in between, and at most the hold bound after the
 * last `hold` line, so a lost release or a runner that stopped stepping holds the work no longer
 * than the runner's own bound would. The channel is read without blocking, so the child asks
 * between and during its commands.
 */
#[Exclude]
final class ChannelDownloadSlot implements DownloadSlotInterface
{
    private const string YIELD = '/\A' . MediaWorkerRunner::YIELD . ' ([a-z_]{1,32})\z/D';
    private const int LINE_BYTES = 64;
    /** Several lines per read, so a backlog the child left unread applies in one call. */
    private const int READ_BYTES = 1024;

    private ?DownloadYieldReason $reason = null;
    private string $buffer = '';
    private float $heldUntil = -INF;

    /** @param resource $channel */
    public function __construct(private $channel, private readonly float $holdSeconds = MediaWorkerRunner::DOWNLOAD_HOLD_SECONDS)
    {
        stream_set_blocking($this->channel, false);
    }

    public function yieldReason(): ?DownloadYieldReason
    {
        $this->read();

        return $this->reason;
    }

    public function held(): bool
    {
        $this->read();

        return self::now() < $this->heldUntil;
    }

    private function read(): void
    {
        if ($this->reason !== null) {
            return;
        }
        $read = fread($this->channel, self::READ_BYTES);
        if ($read === false || ($read === '' && feof($this->channel))) {
            throw new RuntimeException('The download\'s slot channel to the media worker closed.');
        }
        $this->buffer .= $read;
        while ($this->reason === null && ($newline = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $newline);
            $this->buffer = substr($this->buffer, $newline + 1);
            $this->apply($line);
        }
        if ($this->reason === null && strlen($this->buffer) >= self::LINE_BYTES) {
            throw new RuntimeException('The media worker sent an overlong line on a download\'s slot channel.');
        }
    }

    private function apply(string $line): void
    {
        if ($line === MediaWorkerRunner::HOLD || $line === MediaWorkerRunner::RELEASE) {
            $this->heldUntil = $line === MediaWorkerRunner::HOLD ? self::now() + $this->holdSeconds : -INF;

            return;
        }
        $this->reason = preg_match(self::YIELD, $line, $yield) === 1 ? DownloadYieldReason::tryFrom($yield[1]) : null;
        if ($this->reason === null) {
            throw new RuntimeException(sprintf('The media worker sent a malformed line on a download\'s slot channel: "%s".', $line));
        }
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}

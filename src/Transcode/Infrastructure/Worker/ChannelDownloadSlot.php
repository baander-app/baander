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
 * The channel is read without blocking, so the child asks between and during its commands.
 */
#[Exclude]
final class ChannelDownloadSlot implements DownloadSlotInterface
{
    private const string YIELD = '/\A' . MediaWorkerRunner::YIELD . ' ([a-z_]{1,32})\z/D';
    private const int LINE_BYTES = 64;

    private ?DownloadYieldReason $reason = null;
    private string $buffer = '';

    /** @param resource $channel */
    public function __construct(private $channel)
    {
        stream_set_blocking($this->channel, false);
    }

    public function yieldReason(): ?DownloadYieldReason
    {
        if ($this->reason !== null) {
            return $this->reason;
        }
        $read = fread($this->channel, self::LINE_BYTES);
        if ($read === false || ($read === '' && feof($this->channel))) {
            throw new RuntimeException('The download\'s slot channel to the media worker closed.');
        }
        $this->buffer .= $read;
        $newline = strpos($this->buffer, "\n");
        if ($newline === false) {
            return strlen($this->buffer) < self::LINE_BYTES ? null : throw new RuntimeException('The media worker sent an overlong line on a download\'s slot channel.');
        }
        $line = substr($this->buffer, 0, $newline);
        $this->reason = preg_match(self::YIELD, $line, $yield) === 1 ? DownloadYieldReason::tryFrom($yield[1]) : null;

        return $this->reason ?? throw new RuntimeException(sprintf('The media worker sent a malformed line on a download\'s slot channel: "%s".', $line));
    }
}

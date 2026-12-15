<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Transcode\Infrastructure\DiscMenu\DiscMenuFailure;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuSlotInterface;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A disc menu child's side of its slot channel to the media worker runner. The child says `park`
 * when it gives its native slot back and `resume` when it needs one; the runner answers a resume
 * with `slot <client> <generation>`, a native slot and a launch generation newer than any the
 * slot had. The adopt callback opens the native client under that identity before the child
 * runs native work again. To a parked child the runner may say `end` instead, which ends the
 * session.
 */
#[Exclude]
final class ChannelDiscMenuSlot implements DiscMenuSlotInterface
{
    public const string ENDED = 'The disc menu stopped to make room for other disc menus. Open it again to continue.';
    private const string GRANT = '/\Aslot ([A-Za-z0-9_.:-]{1,128}) ([1-9][0-9]{0,18})\z/D';
    private const int GRANT_BYTES = 256;

    private bool $held = true;
    private bool $requested = false;
    private string $buffer = '';

    /**
     * @param resource                              $channel
     * @param Closure(string $client, int $generation): void $adopt
     */
    public function __construct(
        private $channel,
        private readonly Closure $adopt,
    ) {
        stream_set_blocking($this->channel, false);
    }

    public function held(): bool
    {
        if ($this->held) {
            return true;
        }
        $read = fread($this->channel, self::GRANT_BYTES);
        if ($read === false || ($read === '' && feof($this->channel))) {
            throw new DiscMenuFailure('The disc menu lost its media slot.', 'The slot channel to the media worker closed.');
        }
        $this->buffer .= $read;
        $newline = strpos($this->buffer, "\n");
        if ($newline === false) {
            if (strlen($this->buffer) >= self::GRANT_BYTES) {
                throw new DiscMenuFailure('The disc menu lost its media slot.', 'The media worker sent an overlong slot grant.');
            }

            return false;
        }
        $line = substr($this->buffer, 0, $newline);
        $this->buffer = substr($this->buffer, $newline + 1);
        if ($line === MediaWorkerRunner::END) {
            throw new DiscMenuFailure(self::ENDED, 'The media worker ended the session, its longest-parked disc menu, to keep its parked menus within their cap.');
        }
        if (!$this->requested || preg_match(self::GRANT, $line, $grant) !== 1) {
            throw new DiscMenuFailure('The disc menu lost its media slot.', 'The media worker sent a malformed slot grant.');
        }
        ($this->adopt)($grant[1], (int) $grant[2]);
        $this->held = true;
        $this->requested = false;

        return true;
    }

    public function release(): void
    {
        if (!$this->held) {
            return;
        }
        $this->say(MediaWorkerRunner::PARK);
        $this->held = false;
    }

    public function request(): void
    {
        if ($this->held || $this->requested) {
            return;
        }
        $this->say(MediaWorkerRunner::RESUME);
        $this->requested = true;
    }

    private function say(string $line): void
    {
        if (@fwrite($this->channel, $line . "\n") !== strlen($line) + 1) {
            throw new DiscMenuFailure('The disc menu lost its media slot.', 'The slot channel to the media worker closed.');
        }
    }
}

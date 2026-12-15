<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Transcode\Infrastructure\DiscMenu\DiscMenuFailure;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuSlotInterface;

/**
 * A slot channel that grants a requested slot only after a number of polls, counting every call;
 * with an end message, it ends the session the first time it is polled while parked.
 */
final class ScriptedDiscMenuSlot implements DiscMenuSlotInterface
{
    public bool $granted = true;
    public int $releases = 0;
    public int $requests = 0;
    public int $polls = 0;
    private bool $requested = false;

    public function __construct(
        private readonly int $grantAfterPolls,
        private readonly ?string $endWhileParked = null,
    ) {
    }

    public function held(): bool
    {
        if (!$this->granted && !$this->requested && $this->endWhileParked !== null) {
            throw new DiscMenuFailure($this->endWhileParked, 'The scripted media worker ended the parked session.');
        }
        if (!$this->granted && $this->requested && ++$this->polls >= $this->grantAfterPolls) {
            $this->granted = true;
            $this->requested = false;
        }

        return $this->granted;
    }

    public function release(): void
    {
        ++$this->releases;
        $this->granted = false;
        $this->polls = 0;
    }

    public function request(): void
    {
        if (!$this->granted && !$this->requested) {
            $this->requested = true;
            ++$this->requests;
        }
    }
}

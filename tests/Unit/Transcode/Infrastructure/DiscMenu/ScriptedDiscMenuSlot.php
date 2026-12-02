<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Transcode\Infrastructure\DiscMenu\DiscMenuSlotInterface;

/** A slot channel that grants a requested slot only after a number of polls, counting every call. */
final class ScriptedDiscMenuSlot implements DiscMenuSlotInterface
{
    public bool $granted = true;
    public int $releases = 0;
    public int $requests = 0;
    public int $polls = 0;
    private bool $requested = false;

    public function __construct(private readonly int $grantAfterPolls)
    {
    }

    public function held(): bool
    {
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

<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A slot that is never handed back, for a session run outside the media worker's slot channel. */
#[Exclude]
final class KeptDiscMenuSlot implements DiscMenuSlotInterface
{
    public function held(): bool
    {
        return true;
    }

    public function release(): void
    {
    }

    public function request(): void
    {
    }
}

<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** Why a queued download waits. The values are stable API codes. */
enum QueueReason: string
{
    case Slot = 'slot';
    case Storage = 'storage';
}

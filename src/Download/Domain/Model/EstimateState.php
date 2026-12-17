<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** Where a measured size estimate stands. The values are stable API codes. */
enum EstimateState: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Ready = 'ready';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}

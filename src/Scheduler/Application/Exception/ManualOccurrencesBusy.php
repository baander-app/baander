<?php

declare(strict_types=1);

namespace App\Scheduler\Application\Exception;

use App\Shared\Application\Exception\RetryableFault;

/** Earlier manual requests took too long to record, and this one was not recorded. */
final class ManualOccurrencesBusy extends \RuntimeException implements RetryableFault
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('The manual run was not recorded, because earlier ones are still being recorded.', previous: $previous);
    }
}

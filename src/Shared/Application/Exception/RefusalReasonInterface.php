<?php

declare(strict_types=1);

namespace App\Shared\Application\Exception;

/**
 * A refusal whose cause the client may know by a stable code, though its message is not shown. The code is the
 * `details.reason` of the error envelope.
 */
interface RefusalReasonInterface extends \Throwable
{
    public function refusalReason(): string;
}

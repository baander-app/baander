<?php

declare(strict_types=1);

namespace App\Auth\Application\Exception;

use App\Shared\Application\Exception\RetryableFault;

/**
 * The passkey challenge store could not answer. Not a failed ceremony: the caller
 * answers 503 and the client retries.
 */
final class PasskeyChallengeUnavailableException extends \RuntimeException implements RetryableFault
{
    public const int RETRY_AFTER_SECONDS = 1;
}

<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

use RuntimeException;

/**
 * Ends a disc menu session as failed. The message is stored on the session for its owner, so
 * it never carries paths or process output; those go to the diagnostics, which only the log sees.
 */
final class DiscMenuFailure extends RuntimeException
{
    public function __construct(string $message, public readonly string $diagnostics = '')
    {
        parent::__construct($message);
    }
}

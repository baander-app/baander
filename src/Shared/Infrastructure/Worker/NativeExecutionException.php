<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class NativeExecutionException extends RuntimeException
{
    /**
     * @param bool $uncertain whether the request may have taken effect
     * @param bool $unanswered whether the daemon gave no reply, as while it stands still
     */
    public function __construct(string $message, public readonly bool $uncertain = true, public readonly bool $unanswered = false)
    {
        parent::__construct($message);
    }
}

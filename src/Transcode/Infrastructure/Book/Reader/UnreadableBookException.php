<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use App\Transcode\Infrastructure\Book\ReaderOutcome;
use RuntimeException;

final class UnreadableBookException extends RuntimeException
{
    public function __construct(public readonly ReaderOutcome $outcome, string $reason)
    {
        parent::__construct($reason);
    }
}

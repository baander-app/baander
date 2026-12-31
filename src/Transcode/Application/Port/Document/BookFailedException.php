<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use RuntimeException;

final class BookFailedException extends RuntimeException
{
    /** @param DocumentOutcome|null $outcome what was found in the file, null when the program could not run */
    public function __construct(public readonly ?DocumentOutcome $outcome)
    {
        parent::__construct('The book could not be prepared.');
    }
}

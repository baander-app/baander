<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use RuntimeException;

final class PagePictureFailedException extends RuntimeException
{
    /** @param DocumentOutcome|null $outcome what the program found in the file, null when it could not run */
    public function __construct(public readonly ?DocumentOutcome $outcome)
    {
        parent::__construct('The page could not be drawn.');
    }
}

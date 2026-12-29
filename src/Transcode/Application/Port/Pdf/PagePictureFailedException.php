<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Pdf;

use RuntimeException;

final class PagePictureFailedException extends RuntimeException
{
    /** @param PdfOutcome|null $outcome what the program found in the file, null when it could not run */
    public function __construct(public readonly ?PdfOutcome $outcome)
    {
        parent::__construct('The page could not be drawn.');
    }
}

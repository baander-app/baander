<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use RuntimeException;

final class PagePictureBusyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The page was not drawn in time.');
    }
}

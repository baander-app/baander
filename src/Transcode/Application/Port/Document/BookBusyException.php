<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use RuntimeException;

final class BookBusyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The book was not prepared in time.');
    }
}

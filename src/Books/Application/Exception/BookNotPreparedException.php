<?php

declare(strict_types=1);

namespace App\Books\Application\Exception;

use RuntimeException;

/** A readable book could not be prepared, and the next request tries again. */
final class BookNotPreparedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The book could not be prepared.');
    }
}

<?php

declare(strict_types=1);

namespace App\Reading\Application\Exception;

use RuntimeException;

/** The words of a page of a readable issue could not be read, and the next request tries again. */
final class PageWordsNotReadException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The words of the page could not be read.');
    }
}

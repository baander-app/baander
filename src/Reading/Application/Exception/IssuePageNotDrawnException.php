<?php

declare(strict_types=1);

namespace App\Reading\Application\Exception;

use RuntimeException;

/** One page of a readable issue has no picture, and the next request tries again. */
final class IssuePageNotDrawnException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The page could not be drawn.');
    }
}

<?php

declare(strict_types=1);

namespace App\Reading\Application\Exception;

use RuntimeException;

/** The PDF programs could not run on a file, or its cover could not be stored. */
final class UnreadableIssueFileException extends RuntimeException
{
}

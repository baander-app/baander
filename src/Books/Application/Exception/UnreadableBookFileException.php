<?php

declare(strict_types=1);

namespace App\Books\Application\Exception;

use RuntimeException;

/** The programs could not run on a file, or its cover could not be stored. */
final class UnreadableBookFileException extends RuntimeException
{
}

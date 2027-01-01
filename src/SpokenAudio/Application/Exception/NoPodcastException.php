<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Exception;

use RuntimeException;

/** A file is no feed of a podcast. */
final class NoPodcastException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The file is no feed of a podcast.');
    }
}

<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Exception;

use App\SpokenAudio\Domain\ValueObject\FileFailure;
use RuntimeException;

/** The file of an episode could not be fetched. It names no address, because that can hold the key of a subscriber. */
final class FileRefusedException extends RuntimeException
{
    public function __construct(public readonly FileFailure $reason)
    {
        parent::__construct("The file of an episode could not be fetched: {$reason->value}.");
    }
}

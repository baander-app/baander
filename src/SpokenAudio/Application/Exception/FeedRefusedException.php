<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Exception;

use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use RuntimeException;

/** A feed could not be read. It names no address, because that can hold the key of a subscriber. */
final class FeedRefusedException extends RuntimeException
{
    public function __construct(public readonly FeedRefusal $reason)
    {
        parent::__construct("The feed could not be read: {$reason->value}.");
    }
}

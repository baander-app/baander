<?php

declare(strict_types=1);

namespace App\Party\Domain\Exception;

/** The member may not do this to the party: it needs control of playback, or the host role. */
final class PartyControlDeniedException extends \DomainException
{
    public static function control(): self
    {
        return new self('Only a member with control of playback may do this.');
    }

    public static function host(): self
    {
        return new self('Only the host may do this.');
    }
}

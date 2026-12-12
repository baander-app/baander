<?php

declare(strict_types=1);

namespace App\Party\Domain\Exception;

/** The user takes no live part in the party, so the party's timeline does not hear them. */
final class NotAPartyMemberException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('The user is not a live member of the party.');
    }
}

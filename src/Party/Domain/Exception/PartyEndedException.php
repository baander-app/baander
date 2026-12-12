<?php

declare(strict_types=1);

namespace App\Party\Domain\Exception;

/** The party has ended, so its timeline takes no more commands or reports. */
final class PartyEndedException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('The party has ended.');
    }
}

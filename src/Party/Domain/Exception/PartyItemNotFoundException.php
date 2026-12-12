<?php

declare(strict_types=1);

namespace App\Party\Domain\Exception;

/** The party's queue holds no item with the public ID. */
final class PartyItemNotFoundException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('The party has no such queue item.');
    }
}

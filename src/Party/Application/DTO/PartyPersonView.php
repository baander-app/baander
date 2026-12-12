<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Shared\Domain\Model\PublicId;

/** A person a host may invite, as the people search finds them. */
final readonly class PartyPersonView
{
    public function __construct(
        public PublicId $userId,
        public string $displayName,
    ) {
    }
}

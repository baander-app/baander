<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** The owner of a party room gives it a new name. */
final readonly class RenamePartyRoomCommand
{
    public function __construct(
        public PublicId $roomId,
        public Uuid $ownerUserId,
        public string $name,
    ) {
    }
}

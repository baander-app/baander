<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Party\Domain\Model\PartyRoom;
use App\Shared\Domain\Model\Uuid;

/** Opens a party room that its owner starts parties in, under the name they give it. */
final readonly class CreatePartyRoomCommand
{
    /** The longest name a room takes, in characters, after its surrounding whitespace is dropped. */
    public const int MAX_NAME_LENGTH = PartyRoom::MAX_NAME_LENGTH;

    public function __construct(
        public Uuid $ownerUserId,
        public string $name,
    ) {
    }
}

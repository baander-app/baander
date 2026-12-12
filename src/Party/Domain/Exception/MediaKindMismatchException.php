<?php

declare(strict_types=1);

namespace App\Party\Domain\Exception;

use App\Party\Domain\ValueObject\PartyKind;

/** An item of one media kind was offered to a party of the other kind: a song to a watch party, or a video to a jam. */
final class MediaKindMismatchException extends \DomainException
{
    public function __construct(PartyKind $party)
    {
        parent::__construct(match ($party) {
            PartyKind::WatchParty => 'A watch party plays videos only.',
            PartyKind::Jam => 'A jam plays songs only.',
        });
    }
}

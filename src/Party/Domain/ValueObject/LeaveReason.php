<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/** Why a participant's participation ended. Only a removal can come with a bar; the others never bar anyone. */
enum LeaveReason: string
{
    case Left = 'left';
    case Removed = 'removed';
    case RemovedByAdministrator = 'removed_by_administrator';
    case AccessEnded = 'access_ended';
    case AccountDeleted = 'account_deleted';
    case PartyEnded = 'party_ended';
}

<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

/** An action of an administrator that leaves a record. The database accepts these values only. */
enum AdministratorAction: string
{
    /** Subject: the party. Affected user: its host. */
    case PartyEnded = 'party_ended';

    /** Subject: the party. Affected user: whom the administrator removed. Details: `member`, whether they were one. */
    case PartyMemberRemoved = 'party_member_removed';

    /** Subject: the room. Affected user: its owner. */
    case PartyRoomDeleted = 'party_room_deleted';

    /** Details: `limiters`, the names of the cleared ones, and `failed`, those a clear of all could not clear. */
    case RateLimitersCleared = 'rate_limiters_cleared';

    /** Affected user: whose setting it is. Details: `key`, `oldValue` and `newValue`; null means no stored choice. */
    case UserSettingChanged = 'user_setting_changed';

    /** Subject: the person of the catalog. Details: `operation`. */
    case PersonChanged = 'person_changed';
}

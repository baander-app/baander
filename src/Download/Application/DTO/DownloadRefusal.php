<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\CancellationReason;

/** Why a member may not download a video, as a stable code. */
enum DownloadRefusal: string
{
    /** The account is disabled or no longer exists. */
    case AccountDisabled = 'account_disabled';
    case GuestAccount = 'guest_account';
    case DownloadsDisabled = 'downloads_disabled';
    /** The member's own libraries do not hold the video; a party's grant does not count. */
    case MediaUnavailable = 'media_unavailable';

    public function cancellation(): CancellationReason
    {
        return match ($this) {
            self::AccountDisabled => CancellationReason::AccountDeparted,
            self::GuestAccount, self::DownloadsDisabled => CancellationReason::PermissionRevoked,
            self::MediaUnavailable => CancellationReason::AccessRevoked,
        };
    }
}

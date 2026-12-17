<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** Who or what cancelled a download or an estimate. The values are stable API codes. */
enum CancellationReason: string
{
    case Member = 'member';
    case PermissionRevoked = 'permission_revoked';
    case AccessRevoked = 'access_revoked';
    case AccountDeparted = 'account_departed';
    case Admin = 'admin';
}

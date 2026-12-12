<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

/** Why a setup link no longer sets an account up; the value is the reason the API reports. */
enum GuestSetupRefusal: string
{
    case Used = 'used';
    case Expired = 'expired';
    /** Unknown, replaced by a newer link, or for an account that is disabled. */
    case Invalid = 'invalid';
}

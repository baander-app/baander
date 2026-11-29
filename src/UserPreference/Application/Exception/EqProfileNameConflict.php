<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Exception;

use App\Shared\Application\Exception\ConflictException;

final class EqProfileNameConflict extends ConflictException
{
    public function __construct()
    {
        parent::__construct('A profile with this name already exists.', ['reason' => 'eq_profile_name_conflict']);
    }
}

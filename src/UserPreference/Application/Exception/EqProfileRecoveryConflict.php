<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Exception;

use App\Shared\Application\Exception\ConflictException;

final class EqProfileRecoveryConflict extends ConflictException
{
    public function __construct()
    {
        parent::__construct('The recovery key was already used for different profile settings.', ['reason' => 'eq_recovery_conflict']);
    }
}

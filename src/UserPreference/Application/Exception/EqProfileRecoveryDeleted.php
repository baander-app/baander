<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Exception;

use App\Shared\Application\Exception\ConflictException;

final class EqProfileRecoveryDeleted extends ConflictException
{
    public function __construct()
    {
        parent::__construct('The recovered profile was deleted.', ['reason' => 'eq_recovery_deleted']);
    }
}

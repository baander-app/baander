<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Exception;

final class EqOutputAssignmentNotFound extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Output assignment, device or profile not found.');
    }
}

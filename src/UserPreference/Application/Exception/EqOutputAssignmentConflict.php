<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Exception;

final class EqOutputAssignmentConflict extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('This output key or label is already assigned on the device.');
    }
}

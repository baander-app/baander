<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Exception;

final class EqDefaultProfileProtected extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Cannot delete the default profile.');
    }
}

<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Shared\Application\Exception\InvalidInputException;

/** Reads a guest account expiry as an administrator types it. */
final class GuestExpiryInput
{
    /** @throws InvalidInputException when the value is not day, week, month or never */
    public static function parse(string $value): GuestAccountExpiry
    {
        return GuestAccountExpiry::tryFrom($value) ?? throw new InvalidInputException(
            sprintf('Unknown expiry "%s". Use day, week, month or never.', $value),
            ['expiry' => ['Use day, week, month or never.']],
        );
    }
}

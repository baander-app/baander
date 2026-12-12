<?php

declare(strict_types=1);

namespace App\Auth\Application\Exception;

use App\Shared\Application\Exception\ConflictException;

/** The change applies to guest accounts only; HTTP answers 409 and console commands fail. */
final class NotAGuestAccountException extends ConflictException
{
    public const string REASON = 'not_a_guest_account';

    public static function forIdentifier(string $identifier): self
    {
        return new self(sprintf('User "%s" is not a guest account.', $identifier), ['reason' => self::REASON]);
    }
}

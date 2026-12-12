<?php

declare(strict_types=1);

namespace App\Auth\Application\Exception;

use RuntimeException;
use Throwable;

/**
 * A guest's passkey ceremony was refused: its challenge is unknown, spent or issued for another
 * account, or the authenticator's answer did not verify. The reasons are the ones passkey
 * registration reports; why the answer did not verify goes to the log only.
 */
final class GuestPasskeySetupRefusedException extends RuntimeException
{
    public const string INVALID_CHALLENGE = 'invalid_challenge';
    public const string REGISTRATION_FAILED = 'passkey_registration_failed';

    private function __construct(string $message, public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function invalidChallenge(Throwable $previous): self
    {
        return new self('Invalid or expired challenge.', self::INVALID_CHALLENGE, $previous);
    }

    public static function registrationFailed(Throwable $previous): self
    {
        return new self('Passkey registration verification failed.', self::REGISTRATION_FAILED, $previous);
    }
}

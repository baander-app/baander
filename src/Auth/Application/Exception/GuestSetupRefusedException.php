<?php

declare(strict_types=1);

namespace App\Auth\Application\Exception;

use App\Auth\Application\DTO\GuestSetupRefusal;
use RuntimeException;

/**
 * The setup link was used, expired or is not valid; GuestSetupController answers 410 with the
 * refusal as the reason.
 */
final class GuestSetupRefusedException extends RuntimeException
{
    private function __construct(public readonly GuestSetupRefusal $refusal)
    {
        parent::__construct(match ($refusal) {
            GuestSetupRefusal::Used => 'This setup link has already been used.',
            GuestSetupRefusal::Expired => 'This setup link has expired. Ask for a new one.',
            GuestSetupRefusal::Invalid => 'This setup link is not valid. Ask for a new one.',
        });
    }

    public static function because(GuestSetupRefusal $refusal): self
    {
        return new self($refusal);
    }
}

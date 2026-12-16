<?php

declare(strict_types=1);

namespace App\Auth\Application\Exception;

use RuntimeException;

/**
 * The account's access had ended (User::isAccessEndedAt(): disabled, or a guest past its
 * expiry) when token issuance took the user's row lock, after the grant had passed its own
 * access check. Nothing is issued or spent. Each grant answers it as its own access check
 * answers an ended account.
 */
final class AccountAccessEndedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The account\'s access ended before its tokens were issued.');
    }
}

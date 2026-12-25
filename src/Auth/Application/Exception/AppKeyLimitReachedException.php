<?php

declare(strict_types=1);

namespace App\Auth\Application\Exception;

use App\Shared\Application\Exception\ConflictException;

/** The member already holds the most app keys allowed; revoking one makes room. */
final class AppKeyLimitReachedException extends ConflictException
{
    public function __construct(int $limit)
    {
        parent::__construct(
            sprintf('You can have at most %d app keys. Revoke one before you make another.', $limit),
            ['reason' => 'app_key_limit', 'limit' => $limit],
        );
    }
}

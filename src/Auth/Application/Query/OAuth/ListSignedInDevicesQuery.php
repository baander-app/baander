<?php

declare(strict_types=1);

namespace App\Auth\Application\Query\OAuth;

use App\Shared\Domain\Model\Uuid;

/**
 * Lists the live refresh chains of a member's non-first-party clients.
 */
final readonly class ListSignedInDevicesQuery
{
    public function __construct(
        public Uuid $userId,
    ) {
    }
}

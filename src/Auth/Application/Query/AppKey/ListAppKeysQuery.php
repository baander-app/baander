<?php

declare(strict_types=1);

namespace App\Auth\Application\Query\AppKey;

use App\Shared\Domain\Model\Uuid;

/** Lists the member's app keys, newest first. */
final readonly class ListAppKeysQuery
{
    public function __construct(public Uuid $userId)
    {
    }
}

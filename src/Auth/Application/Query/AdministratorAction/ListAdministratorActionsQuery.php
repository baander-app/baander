<?php

declare(strict_types=1);

namespace App\Auth\Application\Query\AdministratorAction;

/**
 * One page of administrator actions, newest first: the admin panel's GET /api/admin/actions and `app:admin-action:list`.
 */
final readonly class ListAdministratorActionsQuery
{
    public const int DEFAULT_LIMIT = 50;
    public const int MAX_LIMIT = 100;

    public function __construct(
        /** 1 to MAX_LIMIT. */
        public int $limit = self::DEFAULT_LIMIT,
        public int $offset = 0,
    ) {
    }
}

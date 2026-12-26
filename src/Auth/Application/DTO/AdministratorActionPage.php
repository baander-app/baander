<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

/** A page of administrator actions, newest first, and the number of actions across all pages. */
final readonly class AdministratorActionPage
{
    /** @param list<RecordedAdministratorAction> $actions */
    public function __construct(
        public array $actions,
        public int $total,
    ) {
    }
}

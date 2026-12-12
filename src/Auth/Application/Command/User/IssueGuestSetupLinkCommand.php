<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

/** A new setup link for a guest: POST /api/admin/users/{publicId}/setup-link and `app:user:guest:link`. */
final readonly class IssueGuestSetupLinkCommand
{
    public function __construct(
        /** The guest's public ID or email address. */
        public string $identifier,
    ) {
    }
}

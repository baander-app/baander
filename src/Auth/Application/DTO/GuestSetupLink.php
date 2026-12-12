<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

use App\Auth\Domain\Model\User;
use DateTimeImmutable;

/** A guest account's setup link, as a super admin hands it to the friend. */
final readonly class GuestSetupLink
{
    public function __construct(
        public User $user,
        /** APP_URL/guest-setup#token=…; the fragment keeps the token out of access logs and Referer headers. */
        public string $url,
        public DateTimeImmutable $expiresAt,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** The account a Subsonic API request authenticated, after disablement and guest expiry checks. */
final readonly class SubsonicAccount
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public Uuid $userId,
        public string $email,
        public string $name,
        public array $roles,
    ) {
    }
}

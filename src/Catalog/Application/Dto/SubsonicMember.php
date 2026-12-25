<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** The account that a Subsonic request signed in as, and what it can read. */
final readonly class SubsonicMember
{
    /** @param string $username the name the account signs in with, its email address */
    public function __construct(
        public Uuid $id,
        public string $username,
        public LibraryReadScope $scope,
    ) {
    }
}

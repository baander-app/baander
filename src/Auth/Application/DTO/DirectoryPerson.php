<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

use App\Shared\Domain\Model\PublicId;

/** A person the directory found: their public ID and display name. */
final readonly class DirectoryPerson
{
    public function __construct(
        public PublicId $publicId,
        public string $displayName,
    ) {
    }
}

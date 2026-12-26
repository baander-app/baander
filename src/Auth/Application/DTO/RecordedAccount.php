<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

use App\Shared\Domain\Model\PublicId;

/** An account that a recorded action names, with its display name as it is now. */
final readonly class RecordedAccount
{
    public function __construct(
        public PublicId $publicId,
        public string $name,
    ) {
    }
}

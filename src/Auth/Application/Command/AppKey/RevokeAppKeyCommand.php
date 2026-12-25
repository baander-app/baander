<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\AppKey;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** Ends one of the member's app keys; the handler returns false when they have no such key. */
final readonly class RevokeAppKeyCommand
{
    public function __construct(
        public Uuid $userId,
        public PublicId $keyId,
    ) {
    }
}

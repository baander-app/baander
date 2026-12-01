<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A worker's lease on one session; every write by the worker is fenced by its token. */
final readonly class DiscMenuSessionClaim
{
    public function __construct(
        public Uuid $sessionId,
        public string $token,
        public Uuid $ownerId,
        public PublicId $videoPublicId,
    ) {
    }
}

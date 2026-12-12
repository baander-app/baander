<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * The host admits or declines a user's request to join. The user travels as the public ID the
 * caller named: the handler resolves it only after it knows the caller is the host.
 */
final readonly class AnswerJoinRequestCommand
{
    public function __construct(
        public Uuid $sessionId,
        public Uuid $hostUserId,
        public PublicId $userPublicId,
        public bool $admit,
    ) {
    }
}

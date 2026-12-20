<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\OAuth;

use App\Auth\Domain\Model\OAuth\ValueObject\ChainId;
use App\Shared\Domain\Model\Uuid;

/**
 * Revokes one of a member's signed-in devices: the live non-first-party chain it names.
 */
final readonly class RevokeSignedInDeviceCommand
{
    public function __construct(
        public Uuid $userId,
        public ChainId $chainId,
    ) {
    }

    /** @throws \InvalidArgumentException when the chain identifier is not a UUID */
    public static function forChain(Uuid $userId, string $chainId): self
    {
        return new self($userId, ChainId::fromString($chainId));
    }
}

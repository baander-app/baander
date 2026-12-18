<?php

declare(strict_types=1);

namespace App\Auth\Domain\Model\OAuth;

use App\Auth\Domain\Model\OAuth\ValueObject\ChainId;
use DateTimeImmutable;

/**
 * A live refresh chain of one of a member's non-first-party clients, as their device
 * management lists it. The device name falls back to the client name when the client
 * did not send one.
 */
final readonly class SignedInDevice
{
    public function __construct(
        private ChainId $chainId,
        private string $clientName,
        private ?string $deviceName,
        private ?DateTimeImmutable $lastUsedAt,
    ) {
    }

    public function getChainId(): ChainId
    {
        return $this->chainId;
    }

    public function getClientName(): string
    {
        return $this->clientName;
    }

    public function getDeviceName(): string
    {
        return $this->deviceName !== null && trim($this->deviceName) !== ''
            ? $this->deviceName
            : $this->clientName;
    }

    public function getLastUsedAt(): ?DateTimeImmutable
    {
        return $this->lastUsedAt;
    }
}

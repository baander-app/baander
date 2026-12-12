<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;

final readonly class JoinPartySessionCommand
{
    /**
     * @param ?string $deviceId the joining player's ID, which becomes the member's following device; null keeps the one they have
     *
     * @throws InvalidInputException when the device ID is malformed
     */
    public function __construct(
        private Uuid $userId,
        private Uuid $sessionId,
        private ?string $deviceId = null,
    ) {
        if ($deviceId !== null) {
            PartyInput::device($deviceId);
        }
    }

    public function getUserId(): Uuid { return $this->userId; }
    public function getSessionId(): Uuid { return $this->sessionId; }
    public function getDeviceId(): ?string { return $this->deviceId; }
}

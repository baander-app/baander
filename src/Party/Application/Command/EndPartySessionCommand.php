<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Domain\Model\Uuid;

/** Ends a party, by its host or by an administrator, who need not take part in it. */
final readonly class EndPartySessionCommand
{
    /**
     * @param ?Uuid $userId          the host who ends the party, or the super admin who ends it as an administrator; null for
     *                               an administrator at the console
     * @param bool  $byAdministrator whether an administrator ends the party; the user then need not host it
     */
    public function __construct(
        private Uuid $sessionId,
        private ?Uuid $userId,
        private bool $byAdministrator = false,
    ) {
    }

    public function getSessionId(): Uuid { return $this->sessionId; }
    public function getUserId(): ?Uuid { return $this->userId; }
    public function isByAdministrator(): bool { return $this->byAdministrator; }
}

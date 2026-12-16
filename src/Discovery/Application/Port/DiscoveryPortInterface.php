<?php

declare(strict_types=1);

namespace App\Discovery\Application\Port;

use App\Discovery\Domain\Model\PairingSession;
use App\Discovery\Domain\ValueObject\AuthenticationMethod;
use App\Discovery\Domain\ValueObject\PairingCode;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface DiscoveryPortInterface
{
    public function createPairingSession(
        Uuid $serverId,
        PublicId $serverPublicId,
        string $serverUrl,
        string $serverName,
        AuthenticationMethod $method,
    ): PairingSession;

    public function completePairing(PairingSession $session): void;

    public function findByPairingCode(string $pairingCode): ?PairingSession;

    /**
     * Locks the session with the code until the transaction ends and returns it as of the lock,
     * also when it was loaded earlier. Null when no session has the code, also when it was
     * deleted while the lock waited. Requires an open transaction.
     */
    public function lockByPairingCode(string $pairingCode): ?PairingSession;
}

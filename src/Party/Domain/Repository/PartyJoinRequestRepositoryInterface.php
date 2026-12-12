<?php

declare(strict_types=1);

namespace App\Party\Domain\Repository;

use App\Party\Domain\Model\PartyJoinRequest;
use App\Shared\Domain\Model\Uuid;

interface PartyJoinRequestRepositoryInterface
{
    /** Stores a new request. A request never changes, so saving a stored one writes nothing. */
    public function save(PartyJoinRequest $request): void;

    public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyJoinRequest;

    /** Settles the request by deleting it. */
    public function delete(PartyJoinRequest $request): void;
}

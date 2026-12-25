<?php

declare(strict_types=1);

namespace App\Party\Infrastructure;

use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Domain\Model\PartyInvitation;
use App\Party\Domain\Repository\PartyInvitationRepositoryInterface;
use App\Party\Domain\ValueObject\InvitationStanding;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final readonly class PartyInvitationService implements PartyInvitationPortInterface
{
    public function __construct(
        private PartyInvitationRepositoryInterface $invitationRepository,
    ) {
    }

    public function invite(Uuid $userId, Uuid $sessionId): bool
    {
        $held = $this->invitationRepository->findByUserAndSession($userId, $sessionId);
        if ($held?->getStanding() === InvitationStanding::Open) {
            return false;
        }
        if ($held !== null) {
            $this->invitationRepository->delete($held);
        }

        $this->invitationRepository->save(PartyInvitation::issue($userId, $sessionId));

        return true;
    }

    public function revoke(Uuid $userId, Uuid $sessionId): bool
    {
        $invitation = $this->invitationRepository->findByUserAndSession($userId, $sessionId);
        if ($invitation === null) {
            return false;
        }

        $this->invitationRepository->delete($invitation);

        return true;
    }

    public function decline(Uuid $userId, Uuid $sessionId, DateTimeImmutable $at): void
    {
        $invitation = $this->invitationRepository->findByUserAndSession($userId, $sessionId);
        if ($invitation?->decline($at) === true) {
            $this->invitationRepository->save($invitation);
        }
    }

    public function reopen(Uuid $userId, Uuid $sessionId): void
    {
        $invitation = $this->invitationRepository->findByUserAndSession($userId, $sessionId);
        if ($invitation?->reopen() === true) {
            $this->invitationRepository->save($invitation);
        }
    }

    public function standing(Uuid $userId, Uuid $sessionId): ?InvitationStanding
    {
        return $this->invitationRepository->findByUserAndSession($userId, $sessionId)?->getStanding();
    }

    public function countBySession(Uuid $sessionId): int
    {
        return $this->invitationRepository->countBySession($sessionId);
    }
}

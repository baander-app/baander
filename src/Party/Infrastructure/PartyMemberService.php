<?php

declare(strict_types=1);

namespace App\Party\Infrastructure;

use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Repository\PartyParticipantRepositoryInterface;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Infrastructure\Doctrine\LiveParticipationViolation;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final readonly class PartyMemberService implements PartyMemberPortInterface
{
    public function __construct(
        private PartyParticipantRepositoryInterface $participants,
    ) {
    }

    public function join(Uuid $userId, Uuid $sessionId, ?DateTimeImmutable $at = null): PartyParticipant
    {
        $participant = $this->participants->findByUserAndSession($userId, $sessionId);
        if ($participant === null) {
            $participant = PartyParticipant::join($userId, $sessionId, $at);
        } elseif (!$participant->isLive()) {
            $participant->rejoin($at);
        }

        try {
            $this->participants->save($participant);
        } catch (UniqueConstraintViolationException $violation) {
            throw LiveParticipationViolation::matches($violation)
                ? new PartyRefusedException(PartyRefusal::InAnotherParty, $violation)
                : $violation;
        }

        return $participant;
    }

    public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyParticipant
    {
        return $this->participants->findByUserAndSession($userId, $sessionId);
    }

    public function isMember(Uuid $userId, Uuid $sessionId): bool
    {
        return $this->participants->findByUserAndSession($userId, $sessionId)?->isMember() ?? false;
    }

    public function findMembersBySession(Uuid $sessionId): array
    {
        return $this->participants->findMembersBySession($sessionId);
    }

    public function countLiveBySession(Uuid $sessionId): int
    {
        return $this->participants->countLiveBySession($sessionId);
    }

    public function findBySessions(array $sessionIds): array
    {
        return $this->participants->findBySessions($sessionIds);
    }

    public function leave(Uuid $userId, Uuid $sessionId, LeaveReason $reason): bool
    {
        $participant = $this->participants->findByUserAndSession($userId, $sessionId);
        if ($participant === null || !$participant->isMember()) {
            return false;
        }

        $participant->leave($reason);
        $this->participants->save($participant);

        return true;
    }

    public function leaveAll(Uuid $sessionId, LeaveReason $reason): void
    {
        foreach ($this->participants->findMembersBySession($sessionId) as $participant) {
            if ($participant->isLive()) {
                $participant->leave($reason);
                $this->participants->save($participant);
            }
        }
    }

    public function save(PartyParticipant $participant): void
    {
        $this->participants->save($participant);
    }
}

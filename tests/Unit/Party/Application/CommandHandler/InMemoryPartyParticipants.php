<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Repository\PartyParticipantRepositoryInterface;
use App\Shared\Domain\Model\Uuid;

/**
 * Participations kept the way the Doctrine repository keeps their rows: one per user and party,
 * an ended one stays stored, and every read hands out a copy, so only what is saved is stored.
 */
final class InMemoryPartyParticipants implements PartyParticipantRepositoryInterface
{
    /** @var array<string, PartyParticipant> by session and user ID */
    private array $rows = [];

    /** @param ?\Closure(): void $guard runs before every read and write the code under test makes */
    public function __construct(
        private readonly ?\Closure $guard = null,
    ) {
    }

    public function save(PartyParticipant $participant): void
    {
        $this->guard?->__invoke();
        $this->put($participant);
    }

    public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyParticipant
    {
        $this->guard?->__invoke();

        return $this->stored($userId, $sessionId);
    }

    public function findMembersBySession(Uuid $sessionId): array
    {
        $this->guard?->__invoke();

        return array_values(array_filter(
            $this->inSession($sessionId),
            static fn (PartyParticipant $participant): bool => $participant->isMember(),
        ));
    }

    public function countLiveBySession(Uuid $sessionId): int
    {
        $this->guard?->__invoke();

        return count(array_filter(
            $this->inSession($sessionId),
            static fn (PartyParticipant $participant): bool => $participant->isLive(),
        ));
    }

    public function findBySessions(array $sessionIds): array
    {
        $this->guard?->__invoke();

        return array_merge(...array_map($this->inSession(...), $sessionIds));
    }

    /** Stores the participation as it is now, outside the code under test. */
    public function put(PartyParticipant $participant): void
    {
        $this->rows[self::key($participant->getUserId(), $participant->getSessionId())] = self::copy($participant);
    }

    /** The stored participation, read outside the code under test. */
    public function stored(Uuid $userId, Uuid $sessionId): ?PartyParticipant
    {
        $row = $this->rows[self::key($userId, $sessionId)] ?? null;

        return $row === null ? null : self::copy($row);
    }

    /** @return list<PartyParticipant> every stored participation in the session, live or ended, in storing order */
    public function inSession(Uuid $sessionId): array
    {
        $rows = array_filter($this->rows, static fn (PartyParticipant $row): bool => $row->getSessionId()->equals($sessionId));

        return array_map(self::copy(...), $rows) |> array_values(...);
    }

    private static function copy(PartyParticipant $participant): PartyParticipant
    {
        return PartyParticipant::reconstitute(clone $participant->getState());
    }

    private static function key(Uuid $userId, Uuid $sessionId): string
    {
        return $sessionId->toString() . '/' . $userId->toString();
    }
}

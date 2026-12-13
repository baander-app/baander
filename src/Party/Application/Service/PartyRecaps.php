<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\DTO\PartyRecap;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * An ended party's recap and who reads it. Everyone who took part reads it, whether they stayed
 * to the end or left before, unless they were removed; it stays readable for 30 days after the
 * end, when the daily purge deletes the party. A party room's parties stay readable while the
 * room exists, and the room's deletion deletes them.
 */
final readonly class PartyRecaps
{
    /** How long after its end a party's recap stays readable and the party is kept. */
    public const int DAYS = 30;

    public function __construct(
        private PartyMemberPortInterface $members,
        private PartyPublicIdentityPortInterface $identities,
    ) {
    }

    /** The recap the viewer reads at the instant; null while the party runs and when they may not read it. */
    public function forViewer(SyncedPartySession $session, Uuid $viewer, DateTimeImmutable $now): ?PartyRecap
    {
        $endedAt = $session->getEndedAt();

        return $endedAt !== null && $this->mayRead($session, $viewer, $now)
            ? new PartyRecap($session->getPublicId(), $session->getKind(), $endedAt, $this->identities->recapItems($session))
            : null;
    }

    /** Whether the viewer reads the party's recap at the instant; never while the party runs. */
    public function mayRead(SyncedPartySession $session, Uuid $viewer, DateTimeImmutable $now): bool
    {
        return $session->getEndedAt() !== null && self::isReadable($session, $this->members->findByUserAndSession($viewer, $session->getId()), $now);
    }

    /**
     * Whether the participation, null for a user who never took part, reads the recap of the
     * party at the instant; never while the party runs.
     */
    public static function isReadable(SyncedPartySession $session, ?PartyParticipant $participant, DateTimeImmutable $now): bool
    {
        $endedAt = $session->getEndedAt();
        if ($endedAt === null || $participant === null) {
            return false;
        }
        $removed = in_array($participant->getLeaveReason(), [LeaveReason::Removed, LeaveReason::RemovedByAdministrator], true);

        return !$removed && ($session->getRoomId() !== null || $endedAt->modify(sprintf('+%d days', self::DAYS)) > $now);
    }
}

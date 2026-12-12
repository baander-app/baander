<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\DTO\PartyLinkPreview;
use App\Party\Application\DTO\PartyViewerStatus;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Repository\PartyBarRepositoryInterface;
use App\Party\Domain\Repository\PartyJoinRequestRepositoryInterface;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * What a party's link shows a signed-in user. The first that holds decides: the party has ended;
 * they take live part in it; a decline or a removal bars them; the host invited them; their
 * request to join is pending; they may ask. Only the host's name and the party's kind come with
 * it, so a user who is not a member learns nothing else about the party.
 */
final readonly class PartyLinkPreviews
{
    /** How long after its end a party's recap stays readable to its members. */
    public const int RECAP_DAYS = 30;

    public function __construct(
        private PartyMemberPortInterface $members,
        private PartyInvitationPortInterface $invitations,
        private PartyBarRepositoryInterface $bars,
        private PartyJoinRequestRepositoryInterface $requests,
        private PartyPublicIdentityPortInterface $identities,
    ) {
    }

    /** The party should be settled first, so a party whose end fell due shows as ended. */
    public function preview(SyncedPartySession $session, Uuid $viewer, DateTimeImmutable $now): PartyLinkPreview
    {
        $sessionId = $session->getId();
        $participant = $this->members->findByUserAndSession($viewer, $sessionId);
        $preview = fn (PartyViewerStatus $status, mixed ...$details): PartyLinkPreview => new PartyLinkPreview(
            $session->getPublicId(),
            $session->getKind(),
            $this->hostName($session),
            $status,
            ...$details,
        );

        $endedAt = $session->getEndedAt();
        if ($endedAt !== null) {
            return $preview(PartyViewerStatus::Ended, recap: self::readsRecap($participant, $endedAt, $now));
        }
        if ($participant?->isLive() === true) {
            return $preview(PartyViewerStatus::Member);
        }

        $bar = $this->bars->findByUserAndSession($viewer, $sessionId);
        if ($bar !== null) {
            return $preview(PartyViewerStatus::Barred, barSource: $bar->getSource());
        }
        if ($this->invitations->isInvited($viewer, $sessionId)) {
            return $preview(PartyViewerStatus::Invited);
        }

        $request = $this->requests->findByUserAndSession($viewer, $sessionId);
        if ($request !== null && $request->isPendingAt($now)) {
            return $preview(PartyViewerStatus::Requested, requestLapsesAt: $request->lapsesAt());
        }

        return $preview(PartyViewerStatus::CanAsk);
    }

    /** A member reads the recap for 30 days after the end, unless they were removed from the party. */
    private static function readsRecap(?PartyParticipant $participant, DateTimeImmutable $endedAt, DateTimeImmutable $now): bool
    {
        $removed = in_array($participant?->getLeaveReason(), [LeaveReason::Removed, LeaveReason::RemovedByAdministrator], true);

        return $participant !== null && !$removed && $endedAt->modify(sprintf('+%d days', self::RECAP_DAYS)) > $now;
    }

    private function hostName(SyncedPartySession $session): ?string
    {
        $host = $session->getHostUserId();

        return $host === null ? null : $this->identities->userName($host);
    }
}

<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Application\DTO\PartyInvitationView;
use App\Party\Application\DTO\PartyJoinRequestView;
use App\Party\Application\DTO\PartyPendingInvitationView;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** Reads of a party's people for the screens that list them, each in one statement. */
interface PartyMembershipReadPortInterface
{
    /**
     * The party's requests to join that are still pending at the instant, oldest first.
     *
     * @return list<PartyJoinRequestView>
     */
    public function pendingRequests(Uuid $sessionId, DateTimeImmutable $at): array;

    /**
     * The party's invitations, oldest first: by invitation time, then by ID.
     *
     * @return list<PartyInvitationView>
     */
    public function invitations(Uuid $sessionId): array;

    /**
     * The invitations the user holds and has not declined to parties that are running and that
     * the user takes no live part in, newest first.
     *
     * @return list<PartyPendingInvitationView>
     */
    public function pendingInvitations(Uuid $userId): array;

    /**
     * The other users who took part in the user's parties, the most recent companion first.
     *
     * @return list<Uuid>
     */
    public function recentCompanions(Uuid $userId, int $limit): array;
}

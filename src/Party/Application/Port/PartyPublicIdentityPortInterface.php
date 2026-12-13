<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Application\DTO\PartyInvitationView;
use App\Party\Application\DTO\PartyMemberView;
use App\Party\Application\DTO\PartyQueueItemView;
use App\Party\Application\DTO\PartySessionView;
use App\Party\Domain\Model\PartyInvitation;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

interface PartyPublicIdentityPortInterface
{
    /**
     * The party as members see it at the database instant it was read at. With participants,
     * the view also holds them as members, their users resolved in one lookup, and the party's
     * queue.
     *
     * @param ?list<PartyParticipant> $participants
     * @param ?Uuid                   $viewer       the user the party is shown to, who sees their own following device
     */
    public function session(SyncedPartySession $session, DateTimeImmutable $observedAt, ?array $participants = null, ?Uuid $viewer = null): PartySessionView;

    /** @param ?Uuid $viewer the user the member is shown to; the member alone sees their following device */
    public function member(PartyParticipant $participant, SyncedPartySession $session, ?Uuid $viewer = null): PartyMemberView;

    /**
     * The items the party played or skipped, in queue order, read in one statement.
     *
     * @return list<PartyQueueItemView>
     */
    public function recapItems(SyncedPartySession $session): array;

    /**
     * The session's participants with their roles and their users' public IDs and display names,
     * in the given order. All users are resolved in one lookup.
     *
     * @param list<PartyParticipant> $participants
     * @param ?Uuid                  $viewer       the user the members are shown to, who sees their own following device
     *
     * @return list<PartyMemberView>
     */
    public function members(array $participants, SyncedPartySession $session, ?Uuid $viewer = null): array;

    /**
     * The invitations with their users' public IDs, in the given order. All users are resolved
     * in one lookup.
     *
     * @param list<PartyInvitation> $invitations
     *
     * @return list<PartyInvitationView>
     */
    public function invitations(array $invitations): array;

    public function userId(PublicId $publicId): Uuid;

    public function userPublicId(Uuid $id): PublicId;

    /** The user's name; null once their account is gone. */
    public function userName(Uuid $id): ?string;
}

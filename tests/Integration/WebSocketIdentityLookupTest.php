<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\Doctrine\Repository\PartyInvitationRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Party\Infrastructure\PartyInvitationService;
use App\Party\Infrastructure\PartyMemberService;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\WebSocketIdentityLookup;
use PHPUnit\Framework\TestCase;

/**
 * A socket message that names a party finds it only through the sender's membership: a live
 * participation, or one the party's end closed. A user who is not a member is answered as for a
 * public ID that no party has.
 */
final class WebSocketIdentityLookupTest extends TestCase
{
    use OwnershipPersistenceHarness;

    public function testAPartyIsFoundByItsPublicIdOnlyForAUserWhoTakesPartInIt(): void
    {
        $host = $this->createUser();
        $member = $this->createUser();
        $invited = $this->createUser();
        $revoked = $this->createUser();
        $left = $this->createUser();
        $uninvited = $this->createUser();
        $members = $this->members();
        $party = $this->party($host);
        // The uninvited user is a member elsewhere: of a party of their own.
        $elsewhere = $this->party($uninvited);
        $invitations = new PartyInvitationService(new PartyInvitationRepository($this->manager));
        foreach ([$member, $invited, $revoked, $left] as $user) {
            $invitations->invite($user, $party->getId());
        }
        foreach ([$member, $revoked, $left] as $user) {
            $members->join($user, $party->getId());
        }
        // A revoke deletes the user's invitation and ends their participation; a leave ends it too.
        self::assertTrue($invitations->revoke($revoked, $party->getId()));
        self::assertTrue($members->leave($revoked, $party->getId(), LeaveReason::Removed));
        self::assertTrue($members->leave($left, $party->getId(), LeaveReason::Left));
        $this->manager->clear();

        $lookup = new WebSocketIdentityLookup($this->manager->getConnection());

        self::assertTrue($lookup->partyIdForMember($party->getPublicId(), $host)?->equals($party->getId()), 'The host takes part in the party.');
        self::assertTrue($lookup->partyIdForMember($party->getPublicId(), $member)?->equals($party->getId()), 'A user who joined takes part.');
        self::assertTrue($lookup->partyIdForMember($elsewhere->getPublicId(), $uninvited)?->equals($elsewhere->getId()));
        self::assertNull($lookup->partyIdForMember($party->getPublicId(), $invited), 'An invitation alone is no participation.');
        self::assertNull($lookup->partyIdForMember($party->getPublicId(), $uninvited));
        self::assertNull($lookup->partyIdForMember($party->getPublicId(), $revoked));
        self::assertNull($lookup->partyIdForMember($party->getPublicId(), $left));
        // The ended participations are still stored: the lookup tells them apart from live ones.
        self::assertSame(1, $this->countOwnedRows('party_participants', 'user_id', $revoked));
        self::assertSame(1, $this->countOwnedRows('party_participants', 'user_id', $left));
        self::assertNull($lookup->partyIdForMember(new PublicId(), $host), 'No party has the public ID.');

        // Joining again resumes the participation, and the party is found again.
        $members->join($left, $party->getId());
        $afterRejoin = new WebSocketIdentityLookup($this->manager->getConnection());
        self::assertTrue($afterRejoin->partyIdForMember($party->getPublicId(), $left)?->equals($party->getId()));
    }

    public function testAnEndedPartyIsFoundForItsMembersUntilTheyLeaveIt(): void
    {
        $host = $this->createUser();
        $member = $this->createUser();
        $leaver = $this->createUser();
        $members = $this->members();
        $party = $this->party($host);
        $members->join($member, $party->getId());
        $members->join($leaver, $party->getId());
        // The leaver left before the end, so the end closes only the others' participations.
        self::assertTrue($members->leave($leaver, $party->getId(), LeaveReason::Left));
        $party->endSession();
        (new SyncedPartySessionRepository($this->manager))->save($party);
        $members->leaveAll($party->getId(), LeaveReason::PartyEnded);
        $this->manager->clear();

        $lookup = new WebSocketIdentityLookup($this->manager->getConnection());

        self::assertTrue($lookup->partyIdForMember($party->getPublicId(), $host)?->equals($party->getId()), 'The party\'s end keeps its host a member.');
        self::assertTrue($lookup->partyIdForMember($party->getPublicId(), $member)?->equals($party->getId()), 'The party\'s end keeps its members.');
        self::assertNull($lookup->partyIdForMember($party->getPublicId(), $leaver), 'A user who left before the end is no member.');

        // A member who leaves the ended party is no longer a member of it.
        self::assertTrue($members->leave($member, $party->getId(), LeaveReason::Left));
        $afterLeave = new WebSocketIdentityLookup($this->manager->getConnection());
        self::assertNull($afterLeave->partyIdForMember($party->getPublicId(), $member));
        self::assertTrue($afterLeave->partyIdForMember($party->getPublicId(), $host)?->equals($party->getId()));
    }

    /** A stored party whose host takes part in it, as a created party's host does. */
    private function party(Uuid $host): SyncedPartySession
    {
        $party = SyncedPartySession::create($host, PartyKind::WatchParty);
        (new SyncedPartySessionRepository($this->manager))->save($party);
        $this->members()->join($host, $party->getId());

        return $party;
    }

    private function members(): PartyMemberService
    {
        return new PartyMemberService(new PartyParticipantRepository($this->manager));
    }
}

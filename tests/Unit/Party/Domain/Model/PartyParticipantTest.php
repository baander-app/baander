<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Domain\Model;

use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MemberState;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;

final class PartyParticipantTest extends TestCase
{
    public function testAJoinedParticipantIsLiveAndFollowing(): void
    {
        $user = Uuid::v4();
        $party = Uuid::v4();

        $participant = PartyParticipant::join($user, $party);

        self::assertTrue($user->equals($participant->getUserId()));
        self::assertTrue($party->equals($participant->getSessionId()));
        self::assertTrue($participant->isLive());
        self::assertTrue($participant->isMember());
        self::assertNull($participant->getLeftAt());
        self::assertNull($participant->getLeaveReason());
        self::assertSame(MemberState::Following, $participant->getMemberState());
        self::assertNull($participant->getFollowDevice());
        self::assertNull($participant->getLeaseExpiresAt());
    }

    public function testLeavingRecordsWhenAndWhyAndKeepsTheParticipation(): void
    {
        $participant = PartyParticipant::join(Uuid::v4(), Uuid::v4());
        $id = $participant->getId();

        $participant->leave(LeaveReason::Removed);

        self::assertFalse($participant->isLive());
        self::assertNotNull($participant->getLeftAt());
        self::assertSame(LeaveReason::Removed, $participant->getLeaveReason());
        self::assertTrue($id->equals($participant->getId()));
    }

    public function testAParticipationThatEndedWithThePartyKeepsItsMemberInIt(): void
    {
        $endedWithTheParty = PartyParticipant::join(Uuid::v4(), Uuid::v4());
        $left = PartyParticipant::join(Uuid::v4(), Uuid::v4());

        $endedWithTheParty->leave(LeaveReason::PartyEnded);
        $left->leave(LeaveReason::Left);

        self::assertFalse($endedWithTheParty->isLive());
        self::assertTrue($endedWithTheParty->isMember());
        self::assertFalse($left->isMember());
    }

    public function testJoiningAgainResumesTheSameParticipation(): void
    {
        $participant = PartyParticipant::join(Uuid::v4(), Uuid::v4());
        $id = $participant->getId();
        $publicId = $participant->getPublicId()->toString();
        $participant->leave(LeaveReason::Left);

        $participant->rejoin();

        self::assertTrue($participant->isLive());
        self::assertNull($participant->getLeftAt());
        self::assertNull($participant->getLeaveReason());
        self::assertSame(MemberState::Following, $participant->getMemberState());
        self::assertTrue($id->equals($participant->getId()));
        self::assertSame($publicId, $participant->getPublicId()->toString());
    }

    public function testPlaybackPreferencesAreSetAndCleared(): void
    {
        $participant = PartyParticipant::join(Uuid::v4(), Uuid::v4());

        $participant->setAudioProfile('stereo-aac');
        $participant->setSubtitleTrack('track-2');

        self::assertSame('stereo-aac', $participant->getAudioProfileId());
        self::assertSame('track-2', $participant->getSubtitleTrackId());

        $participant->setAudioProfile(null);
        $participant->setSubtitleTrack(null);

        self::assertNull($participant->getAudioProfileId());
        self::assertNull($participant->getSubtitleTrackId());
    }
}

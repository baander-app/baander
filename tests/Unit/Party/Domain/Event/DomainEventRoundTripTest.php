<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Domain\Event;

use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartyInvitationIssued;
use App\Party\Domain\Event\PartyItemCompleted;
use App\Party\Domain\Event\PartyJoinRequestSettled;
use App\Party\Domain\Event\PartyJoinRequested;
use App\Party\Domain\Event\PartySessionCreated;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\ValueObject\JoinRequestOutcome;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DomainEventRoundTripTest extends TestCase
{
    public function testPartySessionCreatedRoundTrip(): void
    {
        $occurredAt = new DateTimeImmutable('2026-04-25T12:00:00+00:00');
        $sessionId = Uuid::v4();
        $hostUserId = Uuid::v4();

        $original = new PartySessionCreated(
            sessionId: $sessionId,
            hostUserId: $hostUserId,
            kind: PartyKind::Jam,
            maxMembers: 15,
            occurredAt: $occurredAt,
        );

        $payload = $original->toPayload();
        $restored = PartySessionCreated::fromPayload($payload);

        $this->assertSame('party.session_created', $original->eventName());
        $this->assertSame($original->eventName(), $restored->eventName());
        $this->assertTrue($original->getSessionId()->equals($restored->getSessionId()));
        $this->assertTrue($original->getHostUserId()->equals($restored->getHostUserId()));
        $this->assertSame(PartyKind::Jam, $restored->getKind());
        $this->assertSame(15, $restored->getMaxMembers());
        $this->assertSame($occurredAt->format(DateTimeImmutable::ATOM), $restored->occurredAt()->format(DateTimeImmutable::ATOM));
    }

    public function testPartySessionEndedRoundTrip(): void
    {
        $occurredAt = new DateTimeImmutable('2026-04-25T14:30:00+00:00');
        $sessionId = Uuid::v4();
        $hostUserId = Uuid::v4();

        $original = new PartySessionEnded(
            sessionId: $sessionId,
            hostUserId: $hostUserId,
            occurredAt: $occurredAt,
        );

        $payload = $original->toPayload();
        $restored = PartySessionEnded::fromPayload($payload);

        $this->assertSame('party.session_ended', $original->eventName());
        $this->assertSame($original->eventName(), $restored->eventName());
        $this->assertTrue($original->getSessionId()->equals($restored->getSessionId()));
        $this->assertTrue($original->getHostUserId()->equals($restored->getHostUserId()));
        $this->assertSame($occurredAt->format(DateTimeImmutable::ATOM), $restored->occurredAt()->format(DateTimeImmutable::ATOM));
    }

    public function testMemberJoinedRoundTrip(): void
    {
        $occurredAt = new DateTimeImmutable('2026-04-25T15:00:00+00:00');
        $sessionId = Uuid::v4();
        $userId = Uuid::v4();

        $original = new MemberJoined(
            sessionId: $sessionId,
            userId: $userId,
            role: 'host',
            occurredAt: $occurredAt,
        );

        $payload = $original->toPayload();
        $restored = MemberJoined::fromPayload($payload);

        $this->assertSame('party.member_joined', $original->eventName());
        $this->assertSame($original->eventName(), $restored->eventName());
        $this->assertTrue($original->getSessionId()->equals($restored->getSessionId()));
        $this->assertTrue($original->getUserId()->equals($restored->getUserId()));
        $this->assertSame('host', $restored->getRole());
        $this->assertSame($occurredAt->format(DateTimeImmutable::ATOM), $restored->occurredAt()->format(DateTimeImmutable::ATOM));
    }

    public function testMemberLeftRoundTrip(): void
    {
        $occurredAt = new DateTimeImmutable('2026-10-10T12:00:00+00:00');
        $original = new MemberLeft(Uuid::v4(), Uuid::v4(), $occurredAt);

        $restored = MemberLeft::fromPayload($original->toPayload());

        $this->assertSame('party.member_left', $restored->eventName());
        $this->assertTrue($original->getSessionId()->equals($restored->getSessionId()));
        $this->assertTrue($original->getUserId()->equals($restored->getUserId()));
        $this->assertSame($occurredAt->format(DateTimeImmutable::ATOM), $restored->occurredAt()->format(DateTimeImmutable::ATOM));
    }

    public function testPartyTimelineChangedRoundTrip(): void
    {
        $occurredAt = new DateTimeImmutable('2026-11-17T09:00:01+00:00');
        $observedAt = new DateTimeImmutable('2026-11-17T09:00:00.125000+00:00');
        $original = new PartyTimelineChanged(
            sessionId: Uuid::v4(),
            sessionPublicId: new PublicId(),
            revision: 7,
            playbackState: PlaybackState::Paused,
            position: 42.5,
            anchorPosition: 40.0,
            observedAt: $observedAt,
            occurredAt: $occurredAt,
        );

        $restored = PartyTimelineChanged::fromPayload($original->toPayload());

        $this->assertSame('party.timeline_changed', $restored->eventName());
        $this->assertTrue($original->getSessionId()->equals($restored->getSessionId()));
        $this->assertSame($original->getSessionPublicId()->toString(), $restored->getSessionPublicId()->toString());
        $this->assertSame(7, $restored->getRevision());
        $this->assertSame(PlaybackState::Paused, $restored->getPlaybackState());
        $this->assertSame(42.5, $restored->getPosition());
        $this->assertSame(40.0, $restored->getAnchorPosition());
        $this->assertEquals($observedAt, $restored->getObservedAt(), 'The instant keeps its microseconds.');
        $this->assertSame($occurredAt->format(DateTimeImmutable::ATOM), $restored->occurredAt()->format(DateTimeImmutable::ATOM));
    }

    public function testPartyItemCompletedRoundTripsWithItsFollowersAndTheInstantToTheMicrosecond(): void
    {
        $endedAt = new DateTimeImmutable('2026-12-12T20:40:00.250000+00:00');
        $followers = [Uuid::v4(), Uuid::v4()];
        $original = new PartyItemCompleted(
            sessionId: Uuid::v4(),
            itemId: Uuid::v4(),
            videoId: null,
            songId: Uuid::v4(),
            followerIds: $followers,
            occurredAt: $endedAt,
        );

        $json = json_encode($original->toPayload(), JSON_THROW_ON_ERROR);
        $restored = PartyItemCompleted::fromPayload(json_decode($json, true, flags: JSON_THROW_ON_ERROR));

        $this->assertSame('party.item_completed', $restored->eventName());
        $this->assertTrue($original->getSessionId()->equals($restored->getSessionId()));
        $this->assertTrue($original->getItemId()->equals($restored->getItemId()));
        $this->assertNull($restored->getVideoId());
        $this->assertTrue($original->getSongId()?->equals($restored->getSongId()));
        $this->assertSame(
            array_map(static fn (Uuid $id): string => $id->toString(), $followers),
            array_map(static fn (Uuid $id): string => $id->toString(), $restored->getFollowerIds()),
        );
        $this->assertEquals($endedAt, $restored->occurredAt());
    }

    public function testAPartyThatEndedWithoutAHostRoundTripsWithoutOne(): void
    {
        $original = new PartySessionEnded(sessionId: Uuid::v4(), hostUserId: null);

        $restored = PartySessionEnded::fromPayload($original->toPayload());

        $this->assertNull($restored->getHostUserId());
        $this->assertTrue($original->getSessionId()->equals($restored->getSessionId()));
    }

    public function testPartySessionCreatedPayloadHasExpectedKeys(): void
    {
        $event = new PartySessionCreated(
            sessionId: Uuid::v4(),
            hostUserId: Uuid::v4(),
            kind: PartyKind::WatchParty,
            maxMembers: 10,
        );

        $payload = $event->toPayload();

        $this->assertArrayHasKey('session_id', $payload);
        $this->assertArrayHasKey('host_user_id', $payload);
        $this->assertSame('watch_party', $payload['kind']);
        $this->assertArrayHasKey('max_members', $payload);
        $this->assertArrayHasKey('occurred_at', $payload);
    }

    public function testMemberJoinedPayloadHasExpectedKeys(): void
    {
        $event = new MemberJoined(
            sessionId: Uuid::v4(),
            userId: Uuid::v4(),
            role: 'member',
        );

        $payload = $event->toPayload();

        $this->assertArrayHasKey('session_id', $payload);
        $this->assertArrayHasKey('user_id', $payload);
        $this->assertArrayHasKey('role', $payload);
        $this->assertArrayHasKey('occurred_at', $payload);
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function invitations(): iterable
    {
        yield 'an invitation by name' => ['Anna', false];
        yield 'an admission whose host is gone' => [null, true];
    }

    #[DataProvider('invitations')]
    public function testPartyInvitationIssuedRoundTrip(?string $hostName, bool $admitted): void
    {
        $occurredAt = new DateTimeImmutable('2026-12-12T20:00:00+00:00');
        $original = new PartyInvitationIssued(Uuid::v4(), new PublicId(), Uuid::v4(), PartyKind::Jam, $hostName, $admitted, $occurredAt);

        $restored = PartyInvitationIssued::fromPayload($original->toPayload());

        $this->assertSame('party.invited', $restored->eventName());
        $this->assertTrue($original->getSessionId()->equals($restored->getSessionId()));
        $this->assertTrue($original->getSessionPublicId()->equals($restored->getSessionPublicId()));
        $this->assertTrue($original->getUserId()->equals($restored->getUserId()));
        $this->assertSame(PartyKind::Jam, $restored->getKind());
        $this->assertSame($hostName, $restored->getHostName());
        $this->assertSame($admitted, $restored->isAdmission());
        $this->assertEquals($occurredAt, $restored->occurredAt());
    }

    public function testPartyJoinRequestedRoundTrip(): void
    {
        $occurredAt = new DateTimeImmutable('2026-12-12T20:00:00+00:00');
        $original = new PartyJoinRequested(Uuid::v4(), Uuid::v4(), $occurredAt);

        $restored = PartyJoinRequested::fromPayload($original->toPayload());

        $this->assertSame('party.join_requested', $restored->eventName());
        $this->assertTrue($original->getSessionId()->equals($restored->getSessionId()));
        $this->assertTrue($original->getUserId()->equals($restored->getUserId()));
        $this->assertEquals($occurredAt, $restored->occurredAt());
    }

    public function testPartyJoinRequestSettledRoundTrip(): void
    {
        $occurredAt = new DateTimeImmutable('2026-12-12T20:00:00+00:00');
        foreach (JoinRequestOutcome::cases() as $outcome) {
            $original = new PartyJoinRequestSettled(Uuid::v4(), Uuid::v4(), $outcome, $occurredAt);

            $restored = PartyJoinRequestSettled::fromPayload($original->toPayload());

            $this->assertSame('party.join_request_settled', $restored->eventName());
            $this->assertTrue($original->getSessionId()->equals($restored->getSessionId()));
            $this->assertTrue($original->getUserId()->equals($restored->getUserId()));
            $this->assertSame($outcome, $restored->getOutcome());
            $this->assertEquals($occurredAt, $restored->occurredAt());
        }
    }
}

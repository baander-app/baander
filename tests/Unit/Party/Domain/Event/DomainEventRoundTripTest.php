<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Domain\Event;

use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartySessionCreated;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PlaybackStateChanged;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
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

    public function testPlaybackStateChangedRoundTrip(): void
    {
        $occurredAt = new DateTimeImmutable('2026-11-17T09:00:01+00:00');
        $updatedAt = new DateTimeImmutable('2026-11-17T09:00:00+00:00');
        $original = new PlaybackStateChanged(
            sessionId: Uuid::v4(),
            sessionPublicId: new PublicId(),
            playbackState: PlaybackState::Paused,
            currentPosition: 42.5,
            anchorPosition: 40.0,
            updatedAt: $updatedAt,
            occurredAt: $occurredAt,
        );

        $restored = PlaybackStateChanged::fromPayload($original->toPayload());

        $this->assertSame('party.playback_state_changed', $restored->eventName());
        $this->assertTrue($original->getSessionId()->equals($restored->getSessionId()));
        $this->assertSame($original->getSessionPublicId()->toString(), $restored->getSessionPublicId()->toString());
        $this->assertSame(PlaybackState::Paused, $restored->getPlaybackState());
        $this->assertSame(42.5, $restored->getCurrentPosition());
        $this->assertSame(40.0, $restored->getAnchorPosition());
        $this->assertSame($updatedAt->format(DateTimeImmutable::ATOM), $restored->getUpdatedAt()->format(DateTimeImmutable::ATOM));
        $this->assertSame($occurredAt->format(DateTimeImmutable::ATOM), $restored->occurredAt()->format(DateTimeImmutable::ATOM));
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
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\SyncPlaybackCommand;
use App\Party\Application\CommandHandler\SyncPlaybackHandler;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Model\SyncedPartySessionState;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Party\Infrastructure\PartyMemberService;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A sync answers with the party's position on its server-held timeline, whatever position the
 * client reports. The ports here keep one party and its participations in memory.
 */
final class SyncPlaybackHandlerTest extends TestCase
{
    private ?SyncedPartySession $session = null;
    private InMemoryPartyParticipants $participants;
    private Uuid $member;
    private SyncPlaybackHandler $handler;

    protected function setUp(): void
    {
        $this->member = Uuid::v4();
        $this->participants = new InMemoryPartyParticipants();

        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('findByUuid')->willReturnCallback(
            fn (Uuid $id): ?SyncedPartySession => $this->session?->getId()->equals($id) === true ? $this->session : null,
        );

        $this->handler = new SyncPlaybackHandler($sessions, new PartyMemberService($this->participants));
    }

    public function testAMemberOfAPausedPartyIsAnsweredWithThePausedPosition(): void
    {
        $this->party(PlaybackState::Paused, anchorPosition: 42.5, anchorAt: new DateTimeImmutable('-1 hour'));

        $position = ($this->handler)(new SyncPlaybackCommand($this->sessionId(), $this->member, 999.0, 0.2));

        self::assertSame(42.5, $position);
    }

    public function testAMemberOfAPlayingPartyIsAnsweredWithThePositionTheTimelineHasReached(): void
    {
        $this->party(PlaybackState::Playing, anchorPosition: 100.0, anchorAt: new DateTimeImmutable('-5 seconds'));

        $position = ($this->handler)(new SyncPlaybackCommand($this->sessionId(), $this->member, 0.0, 0.2));

        self::assertEqualsWithDelta(105.0, $position, 0.5);
    }

    public function testAMemberWhoseParticipationEndedWithThePartyIsAnsweredWithWhereItStopped(): void
    {
        $this->party(PlaybackState::Stopped, anchorPosition: 1234.5, anchorAt: new DateTimeImmutable('-2 hours'), ended: true);
        $this->endParticipation($this->member, LeaveReason::PartyEnded);

        $position = ($this->handler)(new SyncPlaybackCommand($this->sessionId(), $this->member, 0.0, 0.2));

        self::assertSame(1234.5, $position);
    }

    public function testAUserWhoLeftAnEndedPartyIsRefused(): void
    {
        $this->party(PlaybackState::Stopped, anchorPosition: 1234.5, anchorAt: new DateTimeImmutable('-2 hours'), ended: true);
        $this->endParticipation($this->member, LeaveReason::Left);

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage('Party membership required.');

        ($this->handler)(new SyncPlaybackCommand($this->sessionId(), $this->member, 0.0, 0.2));
    }

    /** @return iterable<string, array{?LeaveReason}> how the user's participation ended, or null when they never took part */
    public static function nonMembers(): iterable
    {
        yield 'a user who never took part' => [null];
        yield 'a user who left' => [LeaveReason::Left];
        yield 'a user who was removed' => [LeaveReason::Removed];
    }

    #[DataProvider('nonMembers')]
    public function testAUserWhoIsNotAMemberIsRefused(?LeaveReason $left): void
    {
        $this->party(PlaybackState::Playing, anchorPosition: 10.0, anchorAt: new DateTimeImmutable());
        $user = Uuid::v4();
        if ($left !== null) {
            $this->participants->put(PartyParticipant::join($user, $this->sessionId()));
            $this->endParticipation($user, $left);
        }

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage('Party membership required.');

        ($this->handler)(new SyncPlaybackCommand($this->sessionId(), $user, 10.0, 0.2));
    }

    public function testASyncOfAPartyThatDoesNotExistIsRefused(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage('Party membership required.');

        ($this->handler)(new SyncPlaybackCommand(Uuid::v4(), $this->member, 10.0, 0.2));
    }

    /** Stores a party whose timeline took the position at the instant, and its member's live participation. */
    private function party(PlaybackState $state, float $anchorPosition, DateTimeImmutable $anchorAt, bool $ended = false): void
    {
        $this->session = SyncedPartySession::reconstitute(new SyncedPartySessionState(
            id: Uuid::v4(),
            publicId: new PublicId(),
            kind: PartyKind::WatchParty,
            hostUserId: Uuid::v4(),
            maxMembers: 10,
            playState: $state,
            anchorPosition: $anchorPosition,
            anchorAt: $anchorAt,
            endedAt: $ended ? new DateTimeImmutable('-1 hour') : null,
        ));
        $this->participants->put(PartyParticipant::join($this->member, $this->sessionId()));
    }

    private function endParticipation(Uuid $userId, LeaveReason $reason): void
    {
        $participation = $this->participants->stored($userId, $this->sessionId()) ?? self::fail('The user takes no part in the party.');
        $participation->leave($reason);
        $this->participants->put($participation);
    }

    private function sessionId(): Uuid
    {
        return $this->session?->getId() ?? self::fail('No party is stored.');
    }
}

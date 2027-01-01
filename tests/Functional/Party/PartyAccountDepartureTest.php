<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Application\Command\User\EnableUserCommand;
use App\Auth\Application\CommandHandler\User\DeleteUserHandler;
use App\Auth\Application\CommandHandler\User\DisableUserHandler;
use App\Auth\Application\Service\ChainConnectionCloser;
use App\Auth\Application\Service\CredentialChangeRevoker;
use App\Auth\Application\Service\SuperAdminContinuity;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\AppKeyRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\RefreshTokenRepositoryInterface;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Party\Application\Service\PartyAccountDeparture;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Shared\Deletions;
use App\Tests\Functional\Auth\SetsUpGuests;
use App\Tests\Functional\TestCase;
use App\Transcode\Domain\Model\TranscodeSession;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Deleting or disabling an account, the guest expiry included, takes the user out of their party
 * inside the transaction that deletes or disables it: the participation ends with the reason
 * "account deleted" or "access ended", and the party carries on as after any leave. The host role
 * passes to the earliest-joined member who may host; with none, a playing party plays out its
 * item and any other party ends. The departure advances the party's revision and dispatches no
 * party event, since the transaction could still roll back; the live rooms learn of it from the
 * committed revision.
 *
 * Every party plays a movie its host created; a guest account stands for a member who may not
 * host. Guests are created before the library, because creating one clears the entity manager
 * and would detach the library the movie is persisted into.
 */
final class PartyAccountDepartureTest extends TestCase
{
    use PartyFixtures;
    use PartyPlayableMedia;
    use SetsUpGuests;

    /** @var list<class-string> the party events dispatched since listenForPartyEvents() */
    private array $partyEvents = [];

    protected function tearDown(): void
    {
        $this->removePlayableMedia();
        parent::tearDown();
    }

    public function testAGuestWhoseExpiryPassesLeavesTheirPartyWithAccessEndedAndTheOthersSeeThemGo(): void
    {
        $guest = $this->createGuest(GuestAccountExpiry::Day)->user;
        $library = $this->library();
        $host = $this->viewer($library);
        $party = $this->createParty($host, $this->video($library));
        $this->invite($host, $guest, $party);
        $this->join($guest, $party);
        $before = $this->partyRow($party);
        $this->expire($guest);
        $this->listenForPartyEvents();

        $expiry = new CommandTester(new Application($this->client->getKernel())->find('app:user:guest:expire'));

        self::assertSame(Command::SUCCESS, $expiry->execute([]), $expiry->getDisplay());
        self::assertStringContainsString('Disabled 1 expired guest account', $expiry->getDisplay());
        self::assertSame('access_ended', $this->leaveReason($guest, $party));
        $after = $this->partyRow($party);
        self::assertSame([$host->getId()->toString(), null], [$after['host_user_id'], $after['ended_at']]);
        self::assertGreaterThan($before['revision'], $after['revision'], 'The departure reaches the live room as a new revision.');
        self::assertSame([], $this->partyEvents, 'Nothing is pushed before the disable commits.');
        $members = $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $party, $host), 200, 'data')['data']['members'];
        self::assertSame([$host->getPublicId()->toString()], array_column($members, 'userId'));
    }

    public function testDisablingTheHostHandsTheRoleToTheEarliestJoinedMemberWhoMayHostAndEnablingLetsThemBackIn(): void
    {
        $guest = $this->createGuest()->user;
        $library = $this->library();
        $host = $this->viewer($library);
        $first = $this->viewer($library);
        $second = $this->viewer($library);
        $party = $this->createParty($host, $this->video($library));
        foreach ([$guest, $first, $second] as $member) {
            $this->invite($host, $member, $party);
            $this->join($member, $party);
        }

        $this->bus()->dispatch(new DisableUserCommand($host->getPublicId()->toString()));

        self::assertSame('access_ended', $this->leaveReason($host, $party));
        self::assertSame($first->getId()->toString(), $this->partyRow($party)['host_user_id']);
        self::assertSame(0, $this->barCount($host), 'An account whose access ended is not barred.');

        $this->bus()->dispatch(new EnableUserCommand($host->getPublicId()->toString()));
        $this->join($host, $party);

        self::assertNull($this->leaveReason($host, $party));
    }

    public function testDeletingTheHostsAccountHandsTheRoleOnAndKeepsTheParty(): void
    {
        $guest = $this->createGuest()->user;
        $library = $this->library();
        $host = $this->viewer($library);
        $member = $this->viewer($library);
        $party = $this->createParty($host, $this->video($library));
        foreach ([$guest, $member] as $joining) {
            $this->invite($host, $joining, $party);
            $this->join($joining, $party);
        }
        $before = $this->partyRow($party);
        $this->listenForPartyEvents();

        $this->bus()->dispatch(new DeleteUserCommand($host->getPublicId()->toString()));

        $after = $this->partyRow($party);
        self::assertSame([$member->getId()->toString(), null], [$after['host_user_id'], $after['ended_at']]);
        self::assertGreaterThan($before['revision'], $after['revision'], 'The departure reaches the live room as a new revision.');
        self::assertSame([], $this->partyEvents, 'Nothing is pushed before the deletion commits.');
        self::assertSame(['live' => 2, 'ended' => 0], $this->participations($party), 'The deleted host\'s participation went with the account.');
    }

    public function testDeletingTheLastMemberWhoMayHostWhilePlayingLeavesThePartyToPlayOutItsItem(): void
    {
        [$host, $guest, $party] = $this->partyOfAHostAndAGuest();
        $this->startPlaying($host, $guest, $party);

        $this->bus()->dispatch(new DeleteUserCommand($host->getPublicId()->toString()));

        $after = $this->partyRow($party);
        self::assertSame(
            [null, null, 'playing', 'tail_end'],
            [$after['host_user_id'], $after['ended_at'], $after['play_state'], $after['state_deadline_kind']],
            'Nobody hosts, and the party plays its item to the end.',
        );
        self::assertNull($this->leaveReason($guest, $party));
    }

    public function testDeletingTheLastMemberWhoMayHostWhilePausedEndsTheParty(): void
    {
        [$host, $guest, $party] = $this->partyOfAHostAndAGuest();
        $this->startPlaying($host, $guest, $party);
        $this->command($host, $party, 'pause');

        $this->bus()->dispatch(new DeleteUserCommand($host->getPublicId()->toString()));

        self::assertNotNull($this->partyRow($party)['ended_at']);
        self::assertSame('party_ended', $this->leaveReason($guest, $party));
    }

    public function testDeletingTheLastMembersAccountEndsThePartyAndKeepsItForItsFormerMembers(): void
    {
        $library = $this->library();
        $host = $this->viewer($library);
        $former = $this->viewer($library);
        $party = $this->createParty($host, $this->video($library));
        $this->invite($host, $former, $party);
        $this->join($former, $party);
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/leave', $former), 200);

        $this->bus()->dispatch(new DeleteUserCommand($host->getPublicId()->toString()));

        $after = $this->partyRow($party);
        self::assertNull($after['host_user_id']);
        self::assertNotNull($after['ended_at']);
        self::assertSame('left', $this->leaveReason($former, $party));
    }

    public function testDeletingAHostPassesTheRoleInTheirLivePartyAndLeavesTheirEndedPartyAndItemsWithoutThem(): void
    {
        $library = $this->library();
        $host = $this->viewer($library);
        $member = $this->viewer($library);
        $ended = $this->createParty($host, $this->video($library));
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::PARTY_SESSIONS_URI . $ended, $host), 200);
        $live = $this->createParty($host, $this->video($library));
        $this->invite($host, $member, $live);
        $this->join($member, $live);

        $this->bus()->dispatch(new DeleteUserCommand($host->getPublicId()->toString()));

        self::assertSame($member->getId()->toString(), $this->partyRow($live)['host_user_id']);
        self::assertNull($this->partyRow($ended)['host_user_id']);
        $adder = [null, $host->getName()];
        self::assertSame([[$adder], [$adder]], [$this->adders($ended), $this->adders($live)], 'Each item keeps the name of the deleted user who added it.');
    }

    public function testDeletingAMemberWhoEncodesForThePartyRemovesTheirTranscodeSessionJobAndRuntimeState(): void
    {
        $movies = $this->mediaLibrary('movie');
        $video = $this->playableVideo($movies);
        $host = $this->viewer($movies);
        $party = $this->createParty($host, $video);
        $member = $this->createTestUser();
        $this->invite($host, $member, $party);
        $this->join($member, $party);
        $session = $this->startUnderParty($member, $video, $party);
        $before = $this->transcodeRows($session);

        $this->bus()->dispatch(new DeleteUserCommand($member->getPublicId()->toString()));

        self::assertSame(['sessions' => 1, 'jobs' => 1, 'runtime' => 1], $before);
        self::assertSame(['sessions' => 0, 'jobs' => 0, 'runtime' => 0], $this->transcodeRows($session), 'The deletion cascades to the member\'s encode and its runtime state.');
    }

    public function testDisablingAUserWhoIsInNoPartyChangesNothingInParty(): void
    {
        $library = $this->library();
        $host = $this->viewer($library);
        $former = $this->viewer($library);
        $party = $this->createParty($host, $this->video($library));
        $this->invite($host, $former, $party);
        $this->join($former, $party);
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/leave', $former), 200);
        $partyBefore = $this->partyRow($party);
        $participationBefore = $this->participation($former, $party);
        $this->listenForPartyEvents();

        $this->bus()->dispatch(new DisableUserCommand($former->getPublicId()->toString()));

        self::assertSame($partyBefore, $this->partyRow($party));
        self::assertSame($participationBefore, $this->participation($former, $party));
        self::assertSame([], $this->partyEvents);
    }

    public function testAFailingParticipantRollsTheDeletionBackWithThePartysLeave(): void
    {
        [$host, $member, $party] = $this->partyOfAHostAndAMember();
        $failure = new \RuntimeException('participant failed');
        $hostWhenItFailed = null;
        $failing = $this->createStub(AccountDepartureParticipantInterface::class);
        $failing->method('depart')->willReturnCallback(function () use ($party, $failure, &$hostWhenItFailed): never {
            $hostWhenItFailed = $this->partyRow($party)['host_user_id'];

            throw $failure;
        });

        $failed = null;
        try {
            $this->deleteHandler([$this->partyDeparture(), $failing])(new DeleteUserCommand($host->getPublicId()->toString()));
        } catch (\RuntimeException $exception) {
            $failed = $exception;
        }

        self::assertSame($failure, $failed, 'The participant\'s failure must fail the deletion.');
        self::assertSame($member->getId()->toString(), $hostWhenItFailed, 'The party had passed its host role when the next participant failed.');
        $this->entityManager->clear();
        self::assertNotNull($this->userRepository->findByUuid($host->getId()));
        self::assertNull($this->leaveReason($host, $party));
        self::assertSame($host->getId()->toString(), $this->partyRow($party)['host_user_id']);
        self::assertNull($this->leaveReason($member, $party));
    }

    public function testADisableWhoseRevocationFailsRollsBackAndTellsNoMember(): void
    {
        [$host, $member, $party] = $this->partyOfAHostAndAMember();
        $before = $this->partyRow($party);
        $reasonWhenItFailed = null;
        $revocationFailure = function () use ($member, $party, &$reasonWhenItFailed): \RuntimeException {
            $reasonWhenItFailed = $this->leaveReason($member, $party);

            return new \RuntimeException('revocation failed');
        };
        $this->listenForPartyEvents();

        $failed = null;
        try {
            $this->disableHandler($revocationFailure)(new DisableUserCommand($member->getPublicId()->toString()));
        } catch (\RuntimeException $exception) {
            $failed = $exception;
        }

        self::assertSame('revocation failed', $failed?->getMessage(), 'The revocation\'s failure must fail the disable.');
        self::assertSame('access_ended', $reasonWhenItFailed, 'The member had left the party when the revocation failed.');
        $this->entityManager->clear();
        self::assertFalse($this->userRepository->findByUuid($member->getId())?->isDisabled());
        self::assertNull($this->leaveReason($member, $party));
        self::assertSame($before, $this->partyRow($party));
        self::assertSame([], $this->partyEvents);
    }

    /** @return array{User, User, string} the host, a guest who joined, and the party, which plays a movie an hour long */
    private function partyOfAHostAndAGuest(): array
    {
        $guest = $this->createGuest()->user;
        $library = $this->library();
        $host = $this->viewer($library);
        $party = $this->createParty($host, $this->hourLongVideo($this->video($library)));
        $this->invite($host, $guest, $party);
        $this->join($guest, $party);

        return [$host, $guest, $party];
    }

    /** @return array{User, User, string} the host, a member who may host, and the party */
    private function partyOfAHostAndAMember(): array
    {
        $library = $this->library();
        $host = $this->viewer($library);
        $member = $this->viewer($library);
        $party = $this->createParty($host, $this->video($library));
        $this->invite($host, $member, $party);
        $this->join($member, $party);

        return [$host, $member, $party];
    }

    private function hourLongVideo(VideoEntity $video): VideoEntity
    {
        $video->setDuration(3600);
        $this->entityManager->flush();

        return $video;
    }

    /** The host starts the item, and it plays once both players report it loaded. */
    private function startPlaying(User $host, User $member, string $party): void
    {
        $item = $this->command($host, $party, 'start')['party']['currentItem']['publicId'];
        $this->report($host, $party, ['deviceId' => 'host-tv', 'itemId' => $item, 'health' => 'in_sync', 'loaded' => true]);
        $playing = $this->report($member, $party, ['deviceId' => 'guest-phone', 'itemId' => $item, 'health' => 'in_sync', 'loaded' => true]);

        self::assertSame('playing', $playing['playbackState']);
    }

    /** @return array<string, mixed> the command's answer */
    private function command(User $user, string $party, string $action): array
    {
        $response = $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/commands', $user, [
            'requestId' => Uuid::generate()->toString(),
            'action' => $action,
        ]);

        return $this->assertJsonResponse($response, 200, 'data')['data'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed> the party after the report
     */
    private function report(User $user, string $party, array $body): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/reports', $user, $body), 200, 'data')['data'];
    }

    private function bus(): MessageBusInterface
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    /** Records the party events that reach the live room listener from now on. */
    private function listenForPartyEvents(): void
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        foreach ([MemberLeft::class, PartyTimelineChanged::class, PartySessionEnded::class] as $event) {
            $dispatcher->addListener($event, function (object $dispatched): void {
                $this->partyEvents[] = $dispatched::class;
            });
        }
    }

    private function partyDeparture(): AccountDepartureParticipantInterface
    {
        $departure = self::getContainer()->get(PartyAccountDeparture::class);
        self::assertInstanceOf(PartyAccountDeparture::class, $departure);

        return $departure;
    }

    /** @param list<AccountDepartureParticipantInterface> $participants */
    private function deleteHandler(array $participants): DeleteUserHandler
    {
        return new DeleteUserHandler(
            new UserLookup($this->userRepository),
            $this->userRepository,
            Deletions::in($this->transaction(), $this->entityManager->getConnection()),
            new SuperAdminContinuity($this->userRepository),
            $this->createStub(LiveConnectionsPortInterface::class),
            new NullLogger(),
            $participants,
        );
    }

    /**
     * The production disable, whose revocation of the user's refresh tokens fails.
     *
     * @param \Closure(): \Throwable $revocationFailure what the revocation throws, made when it fails
     */
    private function disableHandler(\Closure $revocationFailure): DisableUserHandler
    {
        $accessTokens = self::getContainer()->get(AccessTokenRepositoryInterface::class);
        self::assertInstanceOf(AccessTokenRepositoryInterface::class, $accessTokens);
        $refreshTokens = $this->createStub(RefreshTokenRepositoryInterface::class);
        $refreshTokens->method('revokeForUser')->willReturnCallback(static fn (): never => throw $revocationFailure());
        $liveConnections = $this->createStub(LiveConnectionsPortInterface::class);

        return new DisableUserHandler(
            new UserLookup($this->userRepository),
            $this->userRepository,
            new CredentialChangeRevoker($this->userRepository, $accessTokens, $refreshTokens, $this->createStub(AppKeyRepositoryInterface::class), new ChainConnectionCloser($liveConnections, new NullLogger())),
            Deletions::in($this->transaction(), $this->entityManager->getConnection()),
            new SuperAdminContinuity($this->userRepository),
            $liveConnections,
            new NullLogger(),
            [$this->partyDeparture()],
            [],
        );
    }

    private function transaction(): TransactionPortInterface
    {
        $transaction = self::getContainer()->get(TransactionPortInterface::class);
        self::assertInstanceOf(TransactionPortInterface::class, $transaction);

        return $transaction;
    }

    private function expire(User $guest): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE users SET guest_expires_at = now() - interval '1 minute' WHERE id = ?",
            [$guest->getId()->toString()],
        );
        $this->entityManager->clear();
    }

    /** @return array<string, mixed> the party's row as stored */
    private function partyRow(string $party): array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT host_user_id, ended_at, revision, play_state, state_deadline_kind, state_deadline_at, updated_at FROM party_sessions WHERE public_id = ?',
            [$party],
        );
        self::assertIsArray($row, 'The party is kept.');

        return $row;
    }

    /** @return list<array{?string, ?string}> the adder and the recorded adder's name of each of the party's items, in queue order */
    private function adders(string $party): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT i.added_by, i.added_by_name FROM party_items i JOIN party_sessions s ON s.id = i.session_id WHERE s.public_id = ? ORDER BY i.position, i.id',
            [$party],
        );

        return array_map(static fn (array $row): array => [$row['added_by'], $row['added_by_name']], $rows);
    }

    /** @return array<string, mixed>|null the user's participation in the party as stored, or null when they have none */
    private function participation(User $user, string $party): ?array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT p.joined_at, p.left_at, p.left_reason, p.updated_at FROM party_participants p JOIN party_sessions s ON s.id = p.session_id'
            . ' WHERE p.user_id = ? AND s.public_id = ?',
            [$user->getId()->toString(), $party],
        );

        return $row === false ? null : $row;
    }

    /** Why the user's participation ended; null while it is live. */
    private function leaveReason(User $user, string $party): ?string
    {
        $participation = $this->participation($user, $party);
        self::assertNotNull($participation, 'The user has a participation in the party.');
        $reason = $participation['left_reason'];
        self::assertTrue($reason === null || is_string($reason));

        return $reason;
    }

    /** @return array{live: int, ended: int} the party's participations, live and ended */
    private function participations(string $party): array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT count(*) FILTER (WHERE p.left_at IS NULL) AS live, count(*) FILTER (WHERE p.left_at IS NOT NULL) AS ended'
            . ' FROM party_participants p JOIN party_sessions s ON s.id = p.session_id WHERE s.public_id = ?',
            [$party],
        );
        self::assertIsArray($row);

        return ['live' => (int) $row['live'], 'ended' => (int) $row['ended']];
    }

    /** @return array{sessions: int, jobs: int, runtime: int} the stored rows of the session, its job and its runtime state */
    private function transcodeRows(TranscodeSession $session): array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT (SELECT count(*) FROM transcode_sessions WHERE id = :session) AS sessions,'
            . ' (SELECT count(*) FROM transcode_jobs WHERE id = :job) AS jobs,'
            . ' (SELECT count(*) FROM transcode_runtime_state WHERE job_id = :job OR session_id = :session) AS runtime',
            ['session' => $session->getId()->toString(), 'job' => $session->getJobId()->toString()],
        );
        self::assertIsArray($row);

        return ['sessions' => (int) $row['sessions'], 'jobs' => (int) $row['jobs'], 'runtime' => (int) $row['runtime']];
    }

    private function barCount(User $user): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT count(*) FROM party_bars WHERE user_id = ?', [$user->getId()->toString()]);
    }
}

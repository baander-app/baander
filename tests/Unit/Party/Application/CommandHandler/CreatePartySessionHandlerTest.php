<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\CommandHandler\CreatePartySessionHandler;
use App\Party\Application\DTO\PartyMedia;
use App\Party\Application\DTO\PartyMediaReference;
use App\Party\Application\DTO\PartyMediaType;
use App\Party\Application\Exception\PartyMediaNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyMediaPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Port\PartyUserLockPortInterface;
use App\Party\Application\Service\PartyQueueing;
use App\Party\Application\Settings\PartySettingDefinitions;
use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Event\PartySessionCreated;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\Repository\PartyRoomRepositoryInterface;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Application\PartySettings;
use App\Tests\Unit\Party\Application\PartyTurns;
use DateTimeImmutable;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A party is created in one transaction, and the events leave after the commit. The ports here
 * record what was stored, in order: the session port creates the session the handler asks for.
 * The server's party settings are the production definitions over in-memory stores, and the
 * session port counts the running parties it was told of. The media port knows the media in
 * $catalog, by public ID, and answers the episodes in $following after any episode. A creator
 * takes live part in another party while `$elsewhere` says so, and the creator's row lock fails
 * while `$departed` says the account was disabled or deleted.
 */
final class CreatePartySessionHandlerTest extends TestCase
{
    private bool $inTransaction = false;
    private int $transactions = 0;
    /** @var list<string> what was stored, in order */
    private array $written = [];
    /** @var list<PartyKind> the kind of each session the port was asked to create */
    private array $createdKinds = [];
    /** @var list<int> the member limit of each session the port was asked to create */
    private array $createdLimits = [];
    private ?SyncedPartySession $createdSession = null;
    private ?SyncedPartySession $savedSession = null;
    /** @var list<PartyItem> */
    private array $savedItems = [];
    /** @var list<array{string, string}> the user and session of each participation */
    private array $joined = [];
    /** @var list<array{string, string}> the user and session of each invitation */
    private array $invited = [];
    /** @var list<object> */
    private array $dispatched = [];
    /** The parties that have not ended, as the session port counts them. */
    private int $running = 0;
    /** Whether the creator takes live part in another party. */
    private bool $elsewhere = false;
    /** Whether the creator's account was disabled or deleted before their row was locked. */
    private bool $departed = false;
    /** @var list<bool> for each look for a party elsewhere, whether it ran inside the transaction */
    private array $elsewhereAsked = [];
    /** @var array<string, non-empty-list<PartyMedia>> what each public ID names, as the creator sees it */
    private array $catalog = [];
    /** @var list<PartyMedia> the episodes after any episode */
    private array $following = [];
    /** @var list<int> the limit of each request for following episodes */
    private array $followingAsked = [];
    private PartySettings $settings;
    private PartyTurns $turns;
    private CreatePartySessionHandler $handler;

    protected function setUp(): void
    {
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('createSession')->willReturnCallback(function (Uuid $host, PartyKind $kind, int $maxMembers = 10): SyncedPartySession {
            $this->write('session');
            $this->createdKinds[] = $kind;
            $this->createdLimits[] = $maxMembers;

            return $this->createdSession = SyncedPartySession::create($host, $kind, $maxMembers);
        });
        $sessions->method('save')->willReturnCallback(function (SyncedPartySession $session): void {
            $this->write('cued session');
            $this->savedSession = SyncedPartySession::reconstitute(clone $session->getState());
        });
        $sessions->method('lockCreations')->willReturnCallback(function (): void {
            $this->write('creations locked');
        });
        $sessions->method('countRunning')->willReturnCallback(function (): int {
            $this->write('running counted');

            return $this->running;
        });
        $sessions->method('findActiveSessionsForMember')->willReturnCallback(function (Uuid $userId): array {
            $this->elsewhereAsked[] = $this->inTransaction;

            return $this->elsewhere ? [SyncedPartySession::create($userId, PartyKind::Jam)] : [];
        });
        $userLocks = $this->createStub(PartyUserLockPortInterface::class);
        $userLocks->method('holdForJoin')->willReturnCallback(function (): bool {
            $this->write('creator locked');

            return !$this->departed;
        });

        $items = $this->createStub(PartyItemRepositoryInterface::class);
        $items->method('save')->willReturnCallback(function (PartyItem $item): void {
            $this->write('item');
            $this->savedItems[$item->getPosition()] = PartyItem::reconstitute(clone $item->getState());
            ksort($this->savedItems);
        });

        $members = $this->createStub(PartyMemberPortInterface::class);
        $members->method('join')->willReturnCallback(function (Uuid $userId, Uuid $sessionId, ?DateTimeImmutable $at = null): PartyParticipant {
            $this->write('participation');
            $this->joined[] = [$userId->toString(), $sessionId->toString()];

            return PartyParticipant::join($userId, $sessionId, $at);
        });

        $invitations = $this->createStub(PartyInvitationPortInterface::class);
        $invitations->method('invite')->willReturnCallback(function (Uuid $userId, Uuid $sessionId): bool {
            $this->write('invitation');
            $this->invited[] = [$userId->toString(), $sessionId->toString()];

            return true;
        });

        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            ++$this->transactions;
            $this->inTransaction = true;
            try {
                return $operation();
            } finally {
                $this->inTransaction = false;
            }
        });

        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (object $event): object {
            self::assertFalse($this->inTransaction, 'The events leave after the commit.');
            $this->dispatched[] = $event;

            return $event;
        });

        $media = $this->createStub(PartyMediaPortInterface::class);
        $media->method('resolve')->willReturnCallback(fn (Uuid $userId, PartyMediaReference $reference): array => $this->catalog[$reference->id->toString()]
            ?? throw new PartyMediaNotFoundException());
        $media->method('followingEpisodes')->willReturnCallback(function (Uuid $userId, PartyMedia $episode, int $limit): array {
            $this->followingAsked[] = $limit;

            return array_slice($this->following, 0, $limit);
        });
        $identities = $this->createStub(PartyPublicIdentityPortInterface::class);
        $identities->method('userName')->willReturn('Host name');

        $this->settings = new PartySettings();
        $this->turns = new PartyTurns(new DateTimeImmutable('2026-12-12T12:00:00.250000+00:00'));
        $this->handler = new CreatePartySessionHandler(
            $sessions,
            $members,
            $items,
            $events,
            $invitations,
            $transaction,
            $this->settings->limits(),
            $this->settings->hosting(),
            $this->turns->timelines($sessions, $members, $transaction, $events, $this->settings->hosting()),
            new PartyQueueing($media, $identities),
            $userLocks,
            $this->createStub(PartyRoomRepositoryInterface::class),
        );
    }

    public function testCreatesAWatchPartyWhoseQueueStartsWithTheVideoCuedAsItsCurrentItem(): void
    {
        $host = Uuid::v4();
        $video = $this->media(MediaKind::Video, 'The movie');

        $session = ($this->handler)($this->create($host, $video));

        self::assertSame([PartyKind::WatchParty], $this->createdKinds);
        self::assertSame($this->createdSession, $session);
        self::assertSame(PartyKind::WatchParty, $session->getKind());
        self::assertTrue($session->isHostedBy($host));

        self::assertCount(1, $this->savedItems);
        [$item] = $this->savedItems;
        self::assertTrue($item->getSessionId()->equals($session->getId()));
        self::assertSame(MediaKind::Video, $item->getMediaKind());
        self::assertTrue($item->getMediaId()?->equals($video->mediaId));
        self::assertSame(0, $item->getPosition());
        self::assertSame(ItemState::Queued, $item->getItemState());
        self::assertTrue($item->getAddedBy()?->equals($host));
        self::assertSame('The movie', $item->getSnapshot()->title);
        self::assertSame('Host name', $item->getSnapshot()->addedByName);

        self::assertNotNull($this->savedSession);
        self::assertTrue($this->savedSession->getCurrentItemId()?->equals($item->getId()), 'The stored session plays the first item.');
        self::assertSame(PlaybackState::Stopped, $this->savedSession->getPlaybackState());
        self::assertSame(0.0, $this->savedSession->getAnchorPosition());
        self::assertEquals($this->turns->now, $this->savedSession->getAnchorAt(), 'The timeline is anchored on the party clock.');
    }

    public function testTheNewPartyFallsDueWhenTheHostsPlayerStopsReporting(): void
    {
        ($this->handler)($this->create(Uuid::v4()));

        // Nothing plays and no state deadline runs: the host's 60 s lease is the first thing due.
        self::assertEquals($this->turns->now->modify('+60 seconds'), $this->savedSession?->getDeadlineAt());
    }

    public function testTheHostTakesPartAndHoldsAnInvitationWrittenWithTheSessionInOneTransaction(): void
    {
        $host = Uuid::v4();

        $session = ($this->handler)($this->create($host));

        $participation = [[$host->toString(), $session->getId()->toString()]];
        self::assertSame($participation, $this->joined);
        self::assertSame($participation, $this->invited);
        // The count follows the creations lock, so it sees every earlier creation committed. The
        // item refers to the stored session, and the session then to the stored item; the session
        // is stored once the host's participation sets when it next falls due.
        self::assertSame(
            ['creator locked', 'creations locked', 'running counted', 'session', 'item', 'participation', 'cued session', 'invitation'],
            $this->written,
        );
        self::assertSame([false, true], $this->elsewhereAsked, 'A party elsewhere is looked for before the catalogue reads and again under the creator\'s lock.');
        self::assertSame(1, $this->transactions, 'The session, its first item, the participation and the invitation share one transaction.');
    }

    public function testTheEventsNameTheWatchPartyAndItsHostAfterTheCommit(): void
    {
        $host = Uuid::v4();

        $session = ($this->handler)($this->create($host));

        self::assertSame([PartySessionCreated::class, MemberJoined::class], array_map(get_class(...), $this->dispatched));
        [$created, $joined] = $this->dispatched;
        self::assertInstanceOf(PartySessionCreated::class, $created);
        self::assertTrue($created->getSessionId()->equals($session->getId()));
        self::assertTrue($created->getHostUserId()->equals($host));
        self::assertSame(PartyKind::WatchParty, $created->getKind());
        self::assertSame(10, $created->getMaxMembers());
        self::assertInstanceOf(MemberJoined::class, $joined);
        self::assertTrue($joined->getSessionId()->equals($session->getId()));
        self::assertTrue($joined->getUserId()->equals($host));
        self::assertSame(MemberRole::Host->value, $joined->getRole());
    }

    public function testPassesCustomMaxMembersToSessionAndEvent(): void
    {
        ($this->handler)($this->create(Uuid::v4(), maxMembers: 20));

        self::assertSame([20], $this->createdLimits);
        $created = $this->dispatched[0];
        self::assertInstanceOf(PartySessionCreated::class, $created);
        self::assertSame(20, $created->getMaxMembers());
    }

    public function testAPartyIsCreatedWhileOneMorePartyMayRun(): void
    {
        $this->settings->setSystem(PartySettingDefinitions::MAX_CONCURRENT, 3);
        $this->running = 2;

        ($this->handler)($this->create(Uuid::v4()));

        self::assertNotNull($this->createdSession);
        self::assertCount(2, $this->dispatched);
    }

    public function testAtTheConcurrentLimitTheCreationIsRefusedUnderTheLockAndWritesNothing(): void
    {
        $this->settings->setSystem(PartySettingDefinitions::MAX_CONCURRENT, 3);
        $this->running = 3;

        $refused = $this->refusalOf($this->create(Uuid::v4()));

        self::assertSame(PartyRefusal::ConcurrentLimit, $refused->refusal);
        self::assertSame(['reason' => 'party_concurrent_limit'], $refused->details);
        self::assertSame(['creator locked', 'creations locked', 'running counted'], $this->written, 'The count is taken under the lock, and nothing follows it.');
        self::assertSame(1, $this->transactions);
        self::assertSame([], $this->dispatched);
    }

    public function testACreatorLiveInAnotherPartyIsToldToLeaveItFirstBeforeAnythingIsLockedOrWritten(): void
    {
        $this->elsewhere = true;

        $refused = $this->refusalOf($this->create(Uuid::v4()));

        self::assertSame(PartyRefusal::InAnotherParty, $refused->refusal);
        self::assertSame(['reason' => 'party_in_another_party'], $refused->details);
        $this->assertNothingHappened();
    }

    public function testACreatorDisabledOrDeletedBeforeTheirRowIsLockedCreatesNothing(): void
    {
        $this->departed = true;

        try {
            ($this->handler)($this->create(Uuid::v4()));
            self::fail('The creation was not refused.');
        } catch (AccessDeniedException) {
        }

        self::assertSame(['creator locked'], $this->written);
        self::assertSame([], $this->dispatched);
    }

    public function testWithPartiesSwitchedOffTheCreationIsRefusedBeforeAnythingIsLockedOrWritten(): void
    {
        $this->settings->setSystem(PartySettingDefinitions::ENABLED, false);

        $refused = $this->refusalOf($this->create(Uuid::v4()));

        self::assertSame(PartyRefusal::SwitchedOff, $refused->refusal);
        self::assertSame(['reason' => 'parties_switched_off'], $refused->details);
        $this->assertNothingHappened();
    }

    public function testAUserWhoMayNotHostIsRefusedBeforeAnythingIsLockedOrWritten(): void
    {
        $host = Uuid::v4();
        $this->settings->setForUser($host, PartySettingDefinitions::MAY_HOST, false);

        $refused = $this->refusalOf($this->create($host));

        self::assertSame(PartyRefusal::MayNotHost, $refused->refusal);
        self::assertSame(['reason' => 'party_may_not_host'], $refused->details);
        $this->assertNothingHappened();
    }

    public function testAnotherUsersPermissionDoesNotDecideTheHosts(): void
    {
        $host = Uuid::v4();
        $this->settings->setForUser(Uuid::v4(), PartySettingDefinitions::MAY_HOST, false);

        $session = ($this->handler)($this->create($host));

        self::assertTrue($session->isHostedBy($host));
    }

    public function testSwitchedOffPartiesAreReportedBeforeTheHostsPermission(): void
    {
        $host = Uuid::v4();
        $this->settings->setSystem(PartySettingDefinitions::ENABLED, false);
        $this->settings->setForUser($host, PartySettingDefinitions::MAY_HOST, false);

        self::assertSame(PartyRefusal::SwitchedOff, $this->refusalOf($this->create($host))->refusal);
    }

    public function testTheHostsPermissionIsReportedBeforeTheConcurrentLimit(): void
    {
        $host = Uuid::v4();
        $this->settings->setSystem(PartySettingDefinitions::MAX_CONCURRENT, 1);
        $this->running = 1;
        $this->settings->setForUser($host, PartySettingDefinitions::MAY_HOST, false);

        self::assertSame(PartyRefusal::MayNotHost, $this->refusalOf($this->create($host))->refusal);
    }

    public function testFromCurrentPlaybackTheItemPlaysAtItsPositionFollowedByTheQueue(): void
    {
        $current = $this->media(MediaKind::Video, 'Now');
        $next = $this->media(MediaKind::Video, 'Next');

        ($this->handler)(new CreatePartySessionCommand(
            Uuid::v4(),
            PartyKind::WatchParty,
            self::reference(PartyMediaType::Video, $current),
            [self::reference(PartyMediaType::Video, $next)],
            position: 754.5,
        ));

        self::assertSame(['Now', 'Next'], $this->savedTitles());
        self::assertSame([0, 1], array_map(static fn (PartyItem $item): int => $item->getPosition(), $this->savedItems));
        self::assertNotNull($this->savedSession);
        self::assertTrue($this->savedSession->getCurrentItemId()?->equals($this->savedItems[0]->getId()));
        self::assertSame(PlaybackState::Playing, $this->savedSession->getPlaybackState());
        self::assertSame(754.5, $this->savedSession->getAnchorPosition());
        self::assertNull($this->savedSession->getStateDeadlineKind(), 'No ready check precedes an item that already plays.');
        self::assertSame([], $this->followingAsked, 'A current queue replaces the following episodes.');
    }

    public function testWhatTheCreatorCannotSeeOfTheCurrentQueueStaysOut(): void
    {
        $current = $this->media(MediaKind::Video, 'Now');
        $visible = $this->media(MediaKind::Video, 'Visible');

        ($this->handler)(new CreatePartySessionCommand(
            Uuid::v4(),
            PartyKind::WatchParty,
            self::reference(PartyMediaType::Video, $current),
            [new PartyMediaReference(PartyMediaType::Video, new PublicId()), self::reference(PartyMediaType::Video, $visible)],
            position: 0.0,
        ));

        self::assertSame(['Now', 'Visible'], $this->savedTitles());
    }

    public function testAFirstItemTheCreatorCannotSeeCreatesNothing(): void
    {
        try {
            ($this->handler)(new CreatePartySessionCommand(Uuid::v4(), PartyKind::WatchParty, new PartyMediaReference(PartyMediaType::Video, new PublicId())));
            self::fail('The creation went ahead.');
        } catch (PartyMediaNotFoundException) {
        }

        $this->assertNothingHappened();
    }

    public function testFromAnEpisodeTheFollowingEpisodesAreQueuedUpToTheQueueLimit(): void
    {
        $episode = $this->media(MediaKind::Video, 'Episode 3', episode: true);
        $this->following = array_map(fn (int $number): PartyMedia => $this->media(MediaKind::Video, 'Episode ' . $number, episode: true), range(4, 6));

        ($this->handler)(new CreatePartySessionCommand(Uuid::v4(), PartyKind::WatchParty, self::reference(PartyMediaType::Episode, $episode)));

        self::assertSame(['Episode 3', 'Episode 4', 'Episode 5', 'Episode 6'], $this->savedTitles());
        self::assertSame([PartyTimeline::QUEUE_LIMIT - 1], $this->followingAsked);
        self::assertNotNull($this->savedSession);
        self::assertSame(PlaybackState::Stopped, $this->savedSession->getPlaybackState(), 'A party started from an item waits for its ready check.');
    }

    public function testAVideoQueuesNoFollowingEpisodes(): void
    {
        $this->following = [$this->media(MediaKind::Video, 'Episode 4', episode: true)];

        ($this->handler)($this->create(Uuid::v4()));

        self::assertSame([], $this->followingAsked);
        self::assertCount(1, $this->savedItems);
    }

    public function testTheQueueHoldsAtMostTheQueueLimit(): void
    {
        $current = $this->media(MediaKind::Video, 'Now');
        $queue = array_map(fn (int $index): PartyMediaReference => self::reference(PartyMediaType::Video, $this->media(MediaKind::Video, 'Queued ' . $index)), range(1, PartyTimeline::QUEUE_LIMIT));

        ($this->handler)(new CreatePartySessionCommand(Uuid::v4(), PartyKind::WatchParty, self::reference(PartyMediaType::Video, $current), $queue, position: 0.0));

        $titles = $this->savedTitles();
        self::assertCount(PartyTimeline::QUEUE_LIMIT, $titles);
        self::assertSame('Queued ' . (PartyTimeline::QUEUE_LIMIT - 1), array_last($titles));
    }

    public function testAnAlbumInAJamQueuesItsSongs(): void
    {
        $songs = [$this->media(MediaKind::Song, 'One'), $this->media(MediaKind::Song, 'Two')];
        $album = new PublicId();
        $this->catalog[$album->toString()] = $songs;

        ($this->handler)(new CreatePartySessionCommand(Uuid::v4(), PartyKind::Jam, new PartyMediaReference(PartyMediaType::Album, $album)));

        self::assertSame([PartyKind::Jam], $this->createdKinds);
        self::assertSame(['One', 'Two'], $this->savedTitles());
        self::assertSame([MediaKind::Song, MediaKind::Song], array_map(static fn (PartyItem $item): MediaKind => $item->getMediaKind(), $this->savedItems));
    }

    public function testAnItemOfAnotherKindThanThePartysIsInvalidInput(): void
    {
        $this->expectException(InvalidInputException::class);

        new CreatePartySessionCommand(Uuid::v4(), PartyKind::WatchParty, new PartyMediaReference(PartyMediaType::Song, new PublicId()));
    }

    /** Media the creator can see, known to the media port by its public ID. */
    private function media(MediaKind $kind, string $title, bool $episode = false): PartyMedia
    {
        $media = new PartyMedia($kind, Uuid::v4(), new PublicId(), $title, episodeId: $episode ? new PublicId() : null);
        $this->catalog[$media->publicId->toString()] = [$media];

        return $media;
    }

    private static function reference(PartyMediaType $type, PartyMedia $media): PartyMediaReference
    {
        return new PartyMediaReference($type, $media->publicId);
    }

    /** A watch party the host starts from a video, known to the media port unless given. */
    private function create(Uuid $host, ?PartyMedia $video = null, int $maxMembers = 10): CreatePartySessionCommand
    {
        $video ??= $this->media(MediaKind::Video, 'A movie');

        return new CreatePartySessionCommand($host, PartyKind::WatchParty, self::reference(PartyMediaType::Video, $video), maxMembers: $maxMembers);
    }

    /** @return list<string> */
    private function savedTitles(): array
    {
        return array_map(static fn (PartyItem $item): string => $item->getSnapshot()->title, $this->savedItems);
    }

    private function refusalOf(CreatePartySessionCommand $command): PartyRefusedException
    {
        try {
            $session = ($this->handler)($command);
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (PartyRefusedException $refused) {
            return $refused;
        }

        self::fail('The creation was not refused; it created party ' . $session->getId()->toString() . '.');
    }

    private function assertNothingHappened(): void
    {
        self::assertSame([], $this->written);
        self::assertSame(0, $this->transactions);
        self::assertSame([], $this->dispatched);
    }

    private function write(string $what): void
    {
        self::assertTrue($this->inTransaction, 'The ' . $what . ' is written inside the transaction.');
        $this->written[] = $what;
    }
}

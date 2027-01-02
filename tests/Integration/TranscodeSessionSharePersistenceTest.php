<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Security\SecurityUser;
use App\Catalog\Application\Port\DiscTitleSource;
use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Tests\Fixtures\Catalog\InMemoryDiscTitleVideoLookup;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use App\Tests\Fixtures\Transcode\CopyStartRace;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\CommandHandler\CreateTranscodeSessionHandler;
use App\Transcode\Application\DTO\CopyPresentation;
use App\Transcode\Application\DTO\CopyPresentationInput;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuOverlay;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuTitle;
use App\Transcode\Application\DTO\HeldTranscodeSession;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PlaybackEndReason;
use App\Transcode\Application\DTO\TranscodeSessionDto;
use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use App\Transcode\Application\Port\EncodePresentationPort;
use App\Transcode\Application\Port\PlaybackAccessInterface;
use App\Transcode\Application\Port\TranscodePublicViewInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Shared\Infrastructure\Doctrine\Type\CustomTypesRegistrar;
use App\Tests\Support\LockOrder\RecordedConnection;
use App\Transcode\Application\Service\CopyPresentationService;
use App\Transcode\Application\Service\DiscMenuSessions;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Application\Service\TranscodeSessionControl;
use App\Transcode\Application\Service\TranscodeSessionShare;
use App\Transcode\Application\Service\TranscodeStartupWait;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Infrastructure\Auth\AuthorizedPlayback;
use App\Transcode\Infrastructure\Doctrine\DiscMenuSessionStore;
use App\Transcode\Infrastructure\Doctrine\Repository\TranscodeJobRepository;
use App\Transcode\Infrastructure\Doctrine\Repository\TranscodeSessionRepository;
use App\Transcode\Infrastructure\Doctrine\TranscodeRuntimeState;
use App\Transcode\Infrastructure\Doctrine\TranscodeSessionShareStore;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use App\Transcode\Infrastructure\Transcode\TranscodeJobService;
use App\Transcode\Infrastructure\Transcode\TranscodeSessionService;
use App\Transcode\Infrastructure\VideoQualityChoices;
use App\Transcode\Interface\Controller\TranscodeSessionController;
use App\Transcode\Interface\Request\CreateTranscodeSessionRequest;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

require_once dirname(__DIR__) . '/Fixtures/Transcode/copy-start-race.php';

/**
 * A user's share of video sessions and the reclaim of silent sessions, through the real start
 * handler, signed start, session endpoint, copy start of delivery negotiation and disc menu open, on
 * migrated PostgreSQL.
 *
 * Each test copies the transcode tables into a schema of its own inside the rolled-back transaction,
 * so the count of occupied video slots sees only the test's rows.
 */
final class TranscodeSessionSharePersistenceTest extends TestCase
{
    use OwnershipPersistenceHarness;

    private const array TABLES = ['videos', 'transcode_jobs', 'transcode_sessions', 'transcode_runtime_state', 'transcode_control_receipts', 'disc_menu_sessions', 'media_slot_holders', 'worker_deployment_leases'];

    public function testAStartPastTheShareEndsTheUsersLongestSilentSessionAndIsRefusedWhileEveryOtherPlays(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 8);
        $finished = $this->seed($stack, $user, $this->video(), 'finished', '360p', '20 minutes', 'complete');
        $silent = $this->seed($stack, $user, $this->video(), 'silent', '360p', '5 minutes');
        $playing = [];
        foreach (range(1, 4) as $index) {
            $playing[] = $this->seed($stack, $user, $this->video(), 'playing-' . $index, '360p', '10 seconds');
        }

        $started = $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p');

        self::assertCount(1, $started);
        self::assertSame('cancelled', $this->sessionState($connection, $finished), 'The finished film was silent longest.');
        self::assertSame('complete', $this->outcome($connection, $finished), 'A finished execution holds no slot and is not cancelled.');
        self::assertSame(0, (int) $connection->fetchOne('SELECT reference_count FROM transcode_jobs j JOIN transcode_sessions s ON s.job_id = j.id WHERE s.id = ?', [$finished->toString()]));
        self::assertSame(PlaybackEndReason::Expired, $stack['playback']->endReason(...$this->playbackOf($connection, $finished)));
        self::assertSame('active', $this->sessionState($connection, $silent));
        self::assertSame(6, $this->held($connection, $user));

        $connection->executeStatement('UPDATE transcode_sessions SET updated_at = clock_timestamp() WHERE user_id = ?', [$user->toString()]);
        $refusal = $this->refusal(fn () => $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));

        self::assertSame(['reason' => 'transcode_session_limit', 'limit' => 6], $refusal->details);
        self::assertSame(6, $this->held($connection, $user));
        self::assertSame(7, (int) $connection->fetchOne('SELECT count(*) FROM transcode_sessions'), 'The refused start created no session.');
        foreach ([$silent, ...$playing] as $session) {
            self::assertSame('active', $this->sessionState($connection, $session));
        }
    }

    public function testWhileAVideoSlotIsFreeAStartLeavesOtherUsersSilentSessionsAlone(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 3);
        $other = $this->seed($stack, Uuid::generate(), $this->video(), 'other', '720p', '3 hours');

        self::assertCount(1, $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));
        self::assertSame('active', $this->sessionState($connection, $other));
        self::assertSame('accepted', $this->outcome($connection, $other));
    }

    public function testAStartThatFindsNoFreeVideoSlotEndsTheSessionSilentForSeventyMinutesOnly(): void
    {
        $connection = $this->isolate();
        $first = Uuid::generate();
        $stack = $this->stack($first, 2);
        $owner = Uuid::generate();
        $abandoned = $this->seed($stack, $owner, $this->video(), 'abandoned', '720p', '71 minutes');
        // A paused player renews its sign of life once an hour when it signs its stream URL.
        $paused = $this->seed($stack, $owner, $this->video(), 'paused', '720p', '65 minutes');

        self::assertCount(1, $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));
        self::assertSame('cancelled', $this->sessionState($connection, $abandoned));
        self::assertSame('cancelled', $this->outcome($connection, $abandoned), 'The worker reads the cancellation and gives up the slot.');
        self::assertSame(PlaybackEndReason::Expired, $this->stack($owner, 2)['playback']->endReason(...$this->playbackOf($connection, $abandoned)));
        self::assertSame('active', $this->sessionState($connection, $paused));

        $second = Uuid::generate();
        try {
            $this->stack($second, 2)['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p');
            self::fail('A start that finds every slot held by sessions that reported playback within 70 minutes waits and is refused.');
        } catch (\Throwable $failure) {
            self::assertInstanceOf(TranscodeStartupUnavailableException::class, HandlerFailure::cause($failure));
        }
        self::assertSame('active', $this->sessionState($connection, $paused));
        self::assertSame('accepted', $this->outcome($connection, $paused));
        self::assertSame(1, $this->held($connection, $first));
    }

    /** @return iterable<string, array{bool}> */
    public static function startPaths(): iterable
    {
        yield 'a signed start' => [false];
        yield 'a copy start' => [true];
    }

    #[DataProvider('startPaths')]
    public function testAnAdmissionPastItsDeadlineNoLongerCountsTowardTheUsersShare(bool $copy): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 8);
        // Its web worker stopped while the start waited, so no worker took the execution and the start never expired it.
        $abandoned = $this->seed($stack, $user, $this->video(), 'abandoned', '360p', '10 seconds', 'pending');
        $this->passDeadline($connection, $abandoned);
        $playing = [];
        foreach (range(1, 5) as $index) {
            $playing[] = $this->seed($stack, $user, $this->video(), 'playing-' . $index, '360p', '10 seconds');
        }

        if ($copy) {
            $this->copy($stack, $user, $this->video());
        } else {
            self::assertCount(1, $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));
        }

        foreach ($playing as $session) {
            self::assertSame('active', $this->sessionState($connection, $session));
        }
        self::assertSame('refused', $this->outcome($connection, $abandoned), 'The worker refuses the execution its start no longer waits for.');
        self::assertSame(6, $this->held($connection, $user));
    }

    public function testAStartThatFindsNoFreeVideoSlotPassesOverAnAdmissionPastItsDeadline(): void
    {
        $connection = $this->isolate();
        $stack = $this->stack(Uuid::generate(), 1);
        $lost = $this->seed($stack, Uuid::generate(), $this->video(), 'lost', '720p', '80 minutes', 'pending');
        $this->passDeadline($connection, $lost);
        $abandoned = $this->seed($stack, Uuid::generate(), $this->video(), 'abandoned', '720p', '71 minutes');

        self::assertCount(1, $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));

        self::assertSame('cancelled', $this->sessionState($connection, $abandoned));
        self::assertSame('cancelled', $this->outcome($connection, $abandoned), 'The worker reads the cancellation and gives up the slot.');
    }

    public function testOneMemberCannotHoldMoreDiscMenusThanTheShareByInventingPlayers(): void
    {
        $connection = $this->isolate();
        $member = Uuid::generate();
        $stack = $this->stack($member, 8);
        $video = $this->video();
        $menus = $this->discMenus($stack, $video);
        $opened = array_map(fn (): Uuid => $menus->open($member, Uuid::v7(), $this->publicId($connection, $video))->id, range(1, 6));

        $refusal = $this->refusal(fn () => $menus->open($member, Uuid::v7(), $this->publicId($connection, $video)));
        self::assertSame(['reason' => 'transcode_session_limit', 'limit' => 6], $refusal->details);
        $refusal = $this->refusal(fn () => $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));
        self::assertSame(['reason' => 'transcode_session_limit', 'limit' => 6], $refusal->details, 'Disc menus and transcode sessions count toward one share.');
        self::assertSame(6, $this->openMenus($connection, $member));

        $this->idle($connection, $opened[2], '3 minutes');
        $menus->open($member, Uuid::v7(), $this->publicId($connection, $video));

        self::assertSame(['closed', 1], $this->menu($connection, $opened[2]), 'A menu nobody used for two minutes gives way, as a silent transcode session does.');
        self::assertSame(6, $this->openMenus($connection, $member));
    }

    public function testReopeningTheMenuOnAPlayerClosesOnlyThatPlayersMenuAndTakesNoMoreRoom(): void
    {
        $connection = $this->isolate();
        $member = Uuid::generate();
        $stack = $this->stack($member, 8);
        $video = $this->video();
        $menus = $this->discMenus($stack, $video);
        $public = $this->publicId($connection, $video);
        $playing = array_map(fn (int $index): Uuid => $this->seed($stack, $member, $this->video(), 'playing-' . $index, '360p', '10 seconds'), range(1, 4));
        $player = Uuid::v7();
        $first = $menus->open($member, $player, $public);
        $elsewhere = $menus->open($member, Uuid::v7(), $public);
        $neighbour = $menus->open(Uuid::generate(), $player, $public);

        $second = $menus->open($member, $player, $public);

        self::assertSame(DiscMenuStatus::Preparing, $second->status);
        self::assertSame(['closed', 1], $this->menu($connection, $first->id), 'A close advances the revision, so a watching player receives it.');
        self::assertSame(['preparing', 0], $this->menu($connection, $elsewhere->id));
        self::assertSame(['preparing', 0], $this->menu($connection, $neighbour->id));
        foreach ($playing as $session) {
            self::assertSame('active', $this->sessionState($connection, $session));
        }

        $worker = new DiscMenuSessionStore($this->manager);
        $claim = $worker->claim($second->id, 'menu-worker', 30);
        self::assertNotNull($claim);
        self::assertTrue($worker->publish($claim, DiscMenuStatus::Menu, new DiscMenuState(), 0));
        $connection->executeStatement("UPDATE disc_menu_sessions SET lease_expires_at = CURRENT_TIMESTAMP - interval '1 second' WHERE id = ?", [$second->id->toString()]);

        $menus->open($member, $player, $public);

        self::assertSame('closed', $this->menu($connection, $second->id)[0], 'A menu whose worker stopped gives way as well.');
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function silentDiscMenus(): iterable
    {
        yield 'a menu without input for 71 minutes' => ['menu', '71 minutes', true];
        yield 'a menu without input for 65 minutes' => ['menu', '65 minutes', false];
        yield 'a pop-up over its title without input for 71 minutes' => ['popup', '71 minutes', true];
        yield 'a title without a pop-up, which gave its slot back' => ['content', '3 hours', false];
    }

    #[DataProvider('silentDiscMenus')]
    public function testAnotherMembersStartThatFindsNoFreeVideoSlotEndsADiscMenuSilentForSeventyMinutes(string $showing, string $silentFor, bool $ended): void
    {
        $connection = $this->isolate();
        $member = Uuid::generate();
        $video = $this->video();
        $menu = $this->discMenus($this->stack($member, 1), $video)->open($member, Uuid::v7(), $this->publicId($connection, $video));
        $worker = new DiscMenuSessionStore($this->manager);
        $claim = $worker->claim($menu->id, 'menu-worker', 30);
        self::assertNotNull($claim);
        $title = new DiscMenuTitle($this->publicId($connection, $video), 1, 0.0, null, null, 1, 1, null, null);
        $state = match ($showing) {
            'menu' => new DiscMenuState(overlay: new DiscMenuOverlay(1, 1, 1, [], false)),
            'popup' => new DiscMenuState(overlay: new DiscMenuOverlay(1, 0, 0, [], false, 1920, 1080, true), title: $title),
            default => new DiscMenuState(title: $title),
        };
        self::assertTrue($worker->publish($claim, $showing === 'menu' ? DiscMenuStatus::Menu : DiscMenuStatus::Content, $state, 0));
        $this->idle($connection, $menu->id, $silentFor);

        self::assertCount(1, $this->stack(Uuid::generate(), 1)['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));

        self::assertSame($ended ? 'closed' : ($showing === 'menu' ? 'menu' : 'content'), $this->menu($connection, $menu->id)[0]);
        if ($ended) {
            self::assertFalse($worker->renew($claim, 30, 60), 'Its worker stops the runtime and gives up the slot.');
        }
    }

    /** @return iterable<string, array{int, list<string>}> */
    public static function sharesBesideAMenu(): iterable
    {
        yield 'a share of one starts the lowest tier beside the menu' => [1, ['360p']];
        yield 'a share of two' => [2, ['360p']];
        yield 'a share of three' => [3, ['360p', '720p']];
        yield 'the default share of six' => [6, ['360p', '720p', '1080p']];
    }

    /** @param list<string> $tiers */
    #[DataProvider('sharesBesideAMenu')]
    public function testATitleStartedFromAnOpenMenuStartsFewerTiersInsteadOfBeingRefused(int $sessionsPerUser, array $tiers): void
    {
        $connection = $this->isolate();
        $member = Uuid::generate();
        $stack = $this->stack($member, 8, sessionsPerUser: $sessionsPerUser);
        $disc = $this->video(1080);
        $player = Uuid::v7();
        $menu = $this->discMenus($stack, $disc)->open($member, $player, $this->publicId($connection, $disc));
        $title = $this->video(1080);

        self::assertCount(count($tiers), $stack['playback']->start($title, $player->toString()));

        $started = $connection->fetchFirstColumn(
            'SELECT j.quality_tier_name FROM transcode_sessions s JOIN transcode_jobs j ON j.id = s.job_id WHERE s.user_id = ?',
            [$member->toString()],
        );
        self::assertEqualsCanonicalizing($tiers, $started);
        self::assertSame(['preparing', 0], $this->menu($connection, $menu->id), 'The menu stays open for the way back.');
    }

    public function testDiscMenusOccupyAVideoSlotOnlyWhileTheirRuntimeNeedsOne(): void
    {
        $connection = $this->isolate();
        $video = $this->video();
        $menus = $this->discMenus($this->stack(Uuid::generate(), 8), $video);
        $public = $this->publicId($connection, $video);
        $worker = new DiscMenuSessionStore($this->manager);
        $share = new TranscodeSessionShareStore($connection, new DeploymentProfile());
        $owners = [];
        $open = function (string $name) use ($menus, $public, &$owners): Uuid {
            $owners[$name] = Uuid::generate();

            return $menus->open($owners[$name], Uuid::v7(), $public)->id;
        };
        $show = function (Uuid $session, DiscMenuStatus $status, DiscMenuState $state) use ($worker): void {
            $claim = $worker->claim($session, 'menu-worker', 30);
            self::assertNotNull($claim);
            self::assertTrue($worker->publish($claim, $status, $state, 0));
        };
        $title = new DiscMenuState(title: new DiscMenuTitle($public, 1, 0.0, null, null, 1, 1, null, null));
        $popup = new DiscMenuOverlay(1, 0, 0, [], false, 1920, 1080, true);

        $open('waiting');
        $connection->executeStatement("UPDATE disc_menu_sessions SET client_read_at = CURRENT_TIMESTAMP - interval '61 seconds' WHERE id = ?", [$open('abandoned')->toString()]);
        $preparing = $open('preparing');
        self::assertNotNull($worker->claim($preparing, 'menu-worker', 30));
        $show($open('menu'), DiscMenuStatus::Menu, new DiscMenuState());
        $lapsed = $open('lapsed');
        $show($lapsed, DiscMenuStatus::Menu, new DiscMenuState());
        $connection->executeStatement("UPDATE disc_menu_sessions SET lease_expires_at = CURRENT_TIMESTAMP - interval '1 second' WHERE id = ?", [$lapsed->toString()]);
        $show($open('title'), DiscMenuStatus::Content, $title);
        $show($open('popup'), DiscMenuStatus::Content, new DiscMenuState(overlay: $popup, title: $title->title));

        $holdsSlot = array_map(static fn (Uuid $owner): array => array_map(
            static fn (HeldTranscodeSession $held): bool => $held->holdsSlot,
            $share->heldBy($owner),
        ), $owners);
        self::assertSame([
            'waiting' => [true],
            'abandoned' => [false],
            'preparing' => [true],
            'menu' => [true],
            'lapsed' => [false],
            'title' => [false],
            'popup' => [true],
        ], $holdsSlot, 'Every open menu counts toward its member\'s share; only some hold a slot.');
        self::assertSame(4, $share->occupiedVideoSlots());

        $connection->executeStatement("UPDATE disc_menu_sessions SET status = 'failed' WHERE owner_user_id = ?", [$owners['menu']->toString()]);
        self::assertSame(3, $share->occupiedVideoSlots());
        self::assertSame([], $share->heldBy($owners['menu']));
    }

    public function testAStartWhoseSecondTierIsRefusedForItsMediaEndsNoneOfTheUsersSessions(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $selections = 0;
        $presentations = $this->createStub(EncodePresentationPort::class);
        // The film's link is retargeted outside its library between the two tiers.
        $presentations->method('select')->willReturnCallback(static function () use (&$selections): PresentationSelection {
            return ++$selections === 1
                ? new PresentationSelection('encode', 'source', 0, 1, 'mp4', 'configuration')
                : throw new ConflictException('Playback media is unavailable.');
        });
        $stack = $this->stack($user, 8, presentations: $presentations);
        $silent = [];
        foreach (range(1, 2) as $index) {
            $silent[] = $this->seed($stack, $user, $this->video(), 'silent-' . $index, '360p', '5 minutes');
        }
        foreach (range(1, 4) as $index) {
            $this->seed($stack, $user, $this->video(), 'playing-' . $index, '360p', '5 seconds');
        }
        $film = $this->video();

        $refusal = $this->refusal(fn () => $stack['playback']->start($film, Uuid::generate()->toString()));

        self::assertSame('Playback media is unavailable.', $refusal->getMessage());
        foreach ($silent as $session) {
            self::assertSame('active', $this->sessionState($connection, $session));
        }
        self::assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM transcode_sessions WHERE video_id = ?', [$film->toString()]));
        self::assertSame(6, $this->held($connection, $user));
    }

    public function testSessionsOfOneClientCountOneByOne(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 8);
        $request = Uuid::generate()->toString();
        [$film, $series] = [$this->video(), $this->video()];
        foreach (['360p', '480p', '720p', '1080p'] as $tier) {
            $this->seed($stack, $user, $film, $request, $tier, '5 seconds');
        }
        foreach (['360p', '720p'] as $tier) {
            $this->seed($stack, $user, $series, $request, $tier, '5 seconds');
        }

        $refusal = $this->refusal(fn () => $stack['playback']->start($this->video(), $request, qualityTier: '360p'));

        self::assertSame('transcode_session_limit', $refusal->details['reason']);
        self::assertSame(6, $this->held($connection, $user));
    }

    /** A player whose start answer did not arrive signs the start again, as the same client request. */
    public function testAStartRepeatedForItsPlaybackHandsBackItsSessionsAndTakesNoMoreOfTheShare(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 8);
        $film = $this->video(1080);
        $request = Uuid::generate()->toString();

        $first = $stack['playback']->start($film, $request);
        $again = $stack['playback']->start($film, $request);

        self::assertCount(3, $first);
        self::assertEquals($first, $again);
        self::assertSame(3, (int) $connection->fetchOne('SELECT count(*) FROM transcode_sessions WHERE video_id = ?', [$film->toString()]));
        self::assertSame(3, $this->held($connection, $user));
    }

    /**
     * One tier finds a worker and the other none before the deadline: the start answers that it is
     * unavailable, keeps the accepted tier for its client and leaves nothing pending. The client's
     * next start, once a slot is free, gets the kept session back and starts the other tier anew.
     */
    public function testAStartWhoseTierNoWorkerAcceptedKeepsTheAcceptedTierForItsNextAttempt(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 2);
        $other = $this->seed($stack, Uuid::generate(), $this->video(), 'other-viewer', '720p', '5 seconds');
        $film = $this->video(1080);
        $request = Uuid::generate()->toString();
        $tiers = static fn (): array => $connection->fetchAllKeyValue(
            'SELECT j.quality_tier_name, s.id || \':\' || s.state || \':\' || r.outcome || \':\' || j.reference_count FROM transcode_jobs j'
            . ' JOIN transcode_runtime_state r ON r.job_id = j.id JOIN transcode_sessions s ON s.id = r.session_id WHERE j.video_id = ? ORDER BY j.quality_tier_name',
            [$film->toString()],
        );

        try {
            $stack['playback']->start($film, $request);
            self::fail('A tier no worker accepted fails the start.');
        } catch (TranscodeStartupUnavailableException) {
        }
        $first = $tiers();
        [$kept] = explode(':', $first['360p']);
        self::assertStringEndsWith(':pending:accepted:1', $first['360p']);
        self::assertStringEndsWith(':failed:refused:0', $first['720p'], 'The tier no worker accepted is refused and releases its job.');

        $connection->executeStatement("UPDATE transcode_runtime_state SET outcome = 'cancelled' WHERE session_id = ?", [$other->toString()]);
        $again = $stack['playback']->start($film, $request);

        self::assertCount(2, $again);
        $second = $tiers();
        self::assertSame($kept, explode(':', $second['360p'])[0], 'The accepted tier is handed back.');
        self::assertStringEndsWith(':pending:accepted:1', $second['720p']);
        self::assertSame(2, $this->held($connection, $user));
    }

    public function testASessionStartedThroughTheSessionEndpointCountsLikeASignedStart(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 8);
        foreach (range(1, 5) as $ignored) {
            self::assertCount(1, $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));
        }
        $response = $stack['controller']->create($this->sessionRequest($connection, $this->video()));
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(6, $this->held($connection, $user));

        self::assertSame('transcode_session_limit', $this->refusal(fn () => $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'))->details['reason']);
        self::assertSame('transcode_session_limit', $this->refusal(fn () => $stack['controller']->create($this->sessionRequest($connection, $this->video())))->details['reason']);
        self::assertSame(6, $this->held($connection, $user));
    }

    public function testAThreeTierStartThatWouldPassTheShareCreatesNoSessionAndEndsNone(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 8);
        $silent = $this->seed($stack, $user, $this->video(), 'silent', '360p', '5 minutes');
        foreach (range(1, 4) as $index) {
            $this->seed($stack, $user, $this->video(), 'playing-' . $index, '360p', '5 seconds');
        }
        $film = $this->video(1080);

        // Five held, one of them silent, and three tiers to start: seven would remain.
        $refusal = $this->refusal(fn () => $stack['playback']->start($film, Uuid::generate()->toString()));

        self::assertSame('transcode_session_limit', $refusal->details['reason']);
        self::assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM transcode_sessions WHERE video_id = ?', [$film->toString()]));
        self::assertSame('active', $this->sessionState($connection, $silent));
        self::assertSame(5, $this->held($connection, $user));
    }

    public function testATierRefusedAfterAnotherStartTookTheRoomCancelsTheSessionsTheStartCreated(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $raced = false;
        $stack = null;
        // Once the first tier is admitted, another start of the same user fills the share before the second.
        $stack = $this->stack($user, 8, function () use (&$raced, &$stack, $user): void {
            if ($raced) {
                return;
            }
            $raced = true;
            foreach (range(1, 3) as $index) {
                $this->seed($stack, $user, $this->video(), 'other-start-' . $index, '360p', '1 second');
            }
        });
        foreach (range(1, 2) as $index) {
            $this->seed($stack, $user, $this->video(), 'playing-' . $index, '360p', '5 seconds');
        }
        $film = $this->video(1080);

        $refusal = $this->refusal(fn () => $stack['playback']->start($film, Uuid::generate()->toString()));

        self::assertTrue($raced);
        self::assertSame('transcode_session_limit', $refusal->details['reason']);
        $created = $connection->fetchAllAssociative('SELECT s.state, r.outcome FROM transcode_sessions s JOIN transcode_runtime_state r ON r.session_id = s.id WHERE s.video_id = ?', [$film->toString()]);
        self::assertSame([['state' => 'cancelled', 'outcome' => 'cancelled']], $created, 'The first tier was admitted, then cancelled with its execution.');
        self::assertSame(5, $this->held($connection, $user));
    }

    /**
     * Two starts at once, one below the share: a start of the same user waits for the first one's
     * lock and then finds the share full; a start of another user does not wait.
     */
    #[DataProvider('contenders')]
    public function testConcurrentStartsOfOneUserTakeTurnsAndLeaveExactlyTheShare(bool $sameUser): void
    {
        CustomTypesRegistrar::register();
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        self::assertIsString($url);
        $params = new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url);
        $configuration = new Configuration();
        $configuration->setMiddlewares([new BaanderDriverMiddleware()]);
        $writer = RecordedConnection::open($params, $configuration);
        $observer = DriverManager::getConnection($params, $configuration);
        $schema = 'transcode_share_race_' . (random_bytes(6) |> bin2hex(...));
        $process = null;
        $output = tmpfile();
        self::assertIsResource($output);
        try {
            $writer->executeStatement('CREATE SCHEMA ' . $schema);
            foreach (self::TABLES as $table) {
                $writer->executeStatement(sprintf('CREATE TABLE %1$s.%2$s (LIKE public.%2$s INCLUDING ALL)', $schema, $table));
            }
            foreach ([$writer, $observer] as $connection) {
                $connection->executeStatement(sprintf('SET search_path TO %s, public', $schema));
            }
            $user = Uuid::generate();
            $runtime = new TranscodeRuntimeState($writer, self::transaction($writer));
            $stack = ['connection' => $writer, 'runtime' => $runtime];
            foreach (range(1, 5) as $index) {
                $this->seed($stack, $user, Uuid::generate(), 'playing-' . $index, '360p', '5 seconds');
            }
            $share = self::share($writer, $runtime, new DeploymentProfile());

            $writer->beginTransaction();
            $share->lock($user);
            $share->makeRoom($user, Uuid::generate(), 'first-start');
            $this->seed($stack, $user, Uuid::generate(), 'first-start', '360p', '0 seconds');
            $applicationName = 'transcode_share_race_' . (random_bytes(6) |> bin2hex(...));
            $process = proc_open(
                [PHP_BINARY, '-r', self::CONTENDER, '--', dirname(__DIR__, 2) . '/vendor/autoload.php', $schema, $applicationName, ($sameUser ? $user : Uuid::generate())->toString()],
                [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
                $pipes,
            );
            self::assertIsResource($process);
            if ($sameUser) {
                $deadline = microtime(true) + 3;
                do {
                    $waiting = (int) $observer->fetchOne("SELECT count(*) FROM pg_stat_activity WHERE application_name = :name AND wait_event_type = 'Lock' AND wait_event = 'advisory'", ['name' => $applicationName]);
                    if ($waiting === 1) {
                        break;
                    }
                    usleep(1000);
                } while (microtime(true) < $deadline);
                self::assertSame(1, $waiting, 'The second start must wait for the user\'s lock.');
                self::assertSame(5, $this->held($observer, $user));
                $writer->commit();
            }
            $status = proc_close($process);
            $process = null;
            rewind($output);
            $result = (string) stream_get_contents($output);
            self::assertSame(0, $status, $result);
            self::assertSame($sameUser ? 'refused' : 'admitted', $result);
            if (!$sameUser) {
                $writer->commit();
            }
            self::assertSame(6, $this->held($observer, $user));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
            fclose($output);
            if ($writer->isTransactionActive()) {
                $writer->rollBack();
            }
            $writer->executeStatement('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
            $writer->close();
            $observer->close();
        }
    }

    /**
     * A playback report on a second connection renews the user's longest silent session while a start
     * of that user, in a separate process, waits for the session's lock: the start ends the user's
     * next silent session instead.
     */
    public function testAStartWhoseLongestSilentSessionReportsPlaybackMeanwhileEndsTheNextSilentOne(): void
    {
        $writer = CopyStartRace::connect();
        $observer = CopyStartRace::connect();
        $schema = 'transcode_share_renewal_' . (random_bytes(6) |> bin2hex(...));
        $process = null;
        $output = tmpfile();
        self::assertIsResource($output);
        try {
            $writer->executeStatement('CREATE SCHEMA ' . $schema);
            foreach (self::TABLES as $table) {
                $writer->executeStatement(sprintf('CREATE TABLE %1$s.%2$s (LIKE public.%2$s INCLUDING ALL)', $schema, $table));
            }
            foreach ([$writer, $observer] as $connection) {
                $connection->executeStatement(sprintf('SET search_path TO %s, public', $schema));
            }
            $user = Uuid::generate();
            $stack = ['connection' => $writer, 'runtime' => new TranscodeRuntimeState($writer, self::transaction($writer))];
            $woke = $this->seed($stack, $user, Uuid::generate(), 'woke', '360p', '10 minutes');
            $silent = $this->seed($stack, $user, Uuid::generate(), 'silent', '360p', '5 minutes');
            foreach (range(1, 4) as $index) {
                $this->seed($stack, $user, Uuid::generate(), 'playing-' . $index, '360p', '5 seconds');
            }

            // The report holds the session's row until it commits.
            $writer->beginTransaction();
            $writer->executeStatement('UPDATE transcode_sessions SET updated_at = clock_timestamp() WHERE id = ?', [$woke->toString()]);
            $applicationName = 'transcode_share_renewal_' . (random_bytes(6) |> bin2hex(...));
            $process = proc_open(
                [PHP_BINARY, '-r', self::CONTENDER, '--', dirname(__DIR__, 2) . '/vendor/autoload.php', $schema, $applicationName, $user->toString()],
                [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
                $pipes,
            );
            self::assertIsResource($process);
            $deadline = microtime(true) + 8;
            do {
                $waiting = (int) $observer->fetchOne("SELECT count(*) FROM pg_stat_activity WHERE application_name = :name AND wait_event_type = 'Lock' AND wait_event IN ('transactionid', 'tuple')", ['name' => $applicationName]);
                if ($waiting === 1) {
                    break;
                }
                usleep(1000);
            } while (microtime(true) < $deadline);
            self::assertSame(1, $waiting, 'The start must wait for the reporting session\'s row.');
            $writer->commit();
            $status = proc_close($process);
            $process = null;
            rewind($output);
            $result = (string) stream_get_contents($output);

            self::assertSame(0, $status, $result);
            self::assertSame('admitted', $result);
            self::assertSame('active', $this->sessionState($observer, $woke));
            self::assertSame('cancelled', $this->sessionState($observer, $silent));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
            fclose($output);
            if ($writer->isTransactionActive()) {
                $writer->rollBack();
            }
            $writer->executeStatement('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
            $writer->close();
            $observer->close();
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function contenders(): iterable
    {
        yield 'the same user' => [true];
        yield 'another user' => [false];
    }

    public function testACopyStartPastTheShareEndsTheUsersLongestSilentSessionAndIsRefusedWhileEveryOtherPlays(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 8);
        $silent = $this->seed($stack, $user, $this->video(), 'silent', '360p', '5 minutes');
        foreach (range(1, 5) as $index) {
            $this->seed($stack, $user, $this->video(), 'playing-' . $index, '360p', '10 seconds');
        }

        $this->copy($stack, $user, $this->video());

        self::assertSame('cancelled', $this->sessionState($connection, $silent));
        self::assertSame('cancelled', $this->outcome($connection, $silent), 'The worker reads the cancellation and gives up the slot.');
        self::assertSame(6, $this->held($connection, $user));

        $connection->executeStatement('UPDATE transcode_sessions SET updated_at = clock_timestamp() WHERE user_id = ?', [$user->toString()]);
        $refusal = $this->refusal(fn () => $this->copy($stack, $user, $this->video()));

        self::assertSame(['reason' => 'transcode_session_limit', 'limit' => 6], $refusal->details);
        self::assertSame(6, $this->held($connection, $user));
        self::assertSame(7, (int) $connection->fetchOne('SELECT count(*) FROM transcode_sessions'), 'The refused copy start created no session.');
    }

    public function testCopyAndEncodeSessionsCountTowardOneShare(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 8);
        $copied = $this->sessionId($connection, $this->copy($stack, $user, $this->video())->sessionId);
        foreach (range(1, 2) as $ignored) {
            $this->copy($stack, $user, $this->video());
        }
        self::assertCount(1, $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));
        $encoded = Uuid::fromString((string) $connection->fetchOne(
            "SELECT s.id FROM transcode_sessions s JOIN transcode_jobs j ON j.id = s.job_id WHERE s.user_id = ? AND j.quality_tier_name = '360p'",
            [$user->toString()],
        ));
        foreach (range(1, 2) as $ignored) {
            self::assertCount(1, $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));
        }
        self::assertSame(6, $this->held($connection, $user));

        $this->silence($connection, $copied, '5 minutes');
        self::assertCount(1, $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));
        self::assertSame('cancelled', $this->sessionState($connection, $copied), 'A silent copy session gives way to an encode start.');

        $this->silence($connection, $encoded, '5 minutes');
        $this->copy($stack, $user, $this->video());
        self::assertSame('cancelled', $this->sessionState($connection, $encoded), 'A silent encode session gives way to a copy start.');
        self::assertSame(6, $this->held($connection, $user));

        self::assertSame('transcode_session_limit', $this->refusal(fn () => $this->copy($stack, $user, $this->video()))->details['reason']);
        self::assertSame('transcode_session_limit', $this->refusal(fn () => $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'))->details['reason']);
        self::assertSame(6, $this->held($connection, $user));
    }

    /**
     * A copy runs in a video slot under the transcode capability and in a shared copy slot under remux.
     *
     * @return iterable<string, array{bool}>
     */
    public static function copyDeployments(): iterable
    {
        yield 'transcode' => [false];
        yield 'remux' => [true];
    }

    #[DataProvider('copyDeployments')]
    public function testWhileASlotIsFreeACopyStartLeavesOtherUsersSilentSessionsAlone(bool $remux): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 2, remux: $remux);
        $other = $this->seed($stack, Uuid::generate(), $this->video(), 'other', 'copy', '3 hours');

        $this->copy($stack, $user, $this->video());

        self::assertSame('active', $this->sessionState($connection, $other));
        self::assertSame('accepted', $this->outcome($connection, $other));
    }

    #[DataProvider('copyDeployments')]
    public function testACopyStartThatFindsNoFreeSlotEndsTheSessionSilentForSeventyMinutesOnly(bool $remux): void
    {
        $connection = $this->isolate();
        $first = Uuid::generate();
        $stack = $this->stack($first, 2, remux: $remux);
        $owner = Uuid::generate();
        $abandoned = $this->seed($stack, $owner, $this->video(), 'abandoned', 'copy', '71 minutes');
        // A paused player renews its sign of life once an hour when it signs its stream URL.
        $paused = $this->seed($stack, $owner, $this->video(), 'paused', 'copy', '65 minutes');

        $this->copy($stack, $first, $this->video());

        self::assertSame('cancelled', $this->sessionState($connection, $abandoned));
        self::assertSame('cancelled', $this->outcome($connection, $abandoned), 'The worker reads the cancellation and gives up the slot.');
        self::assertSame('active', $this->sessionState($connection, $paused));

        $second = Uuid::generate();
        try {
            $this->copy($this->stack($second, 2, remux: $remux), $second, $this->video());
            self::fail('A copy start that finds every slot held by sessions that reported playback within 70 minutes waits and is refused.');
        } catch (TranscodeStartupUnavailableException) {
        }
        self::assertSame('active', $this->sessionState($connection, $paused));
        self::assertSame('accepted', $this->outcome($connection, $paused));
        self::assertSame(1, $this->held($connection, $first));
    }

    /** The share ends a finished copy without cancelling its execution, which stays complete. */
    public function testAFinishedCopyThatGaveWayStartsAgainForItsClientWithANewSession(): void
    {
        $connection = $this->isolate();
        $user = Uuid::generate();
        $stack = $this->stack($user, 8);
        [$film, $client] = [$this->video(), Uuid::generate()->toString()];
        $first = $this->copy($stack, $user, $film, $client);
        $finished = $this->sessionId($connection, $first->sessionId);
        $connection->executeStatement("UPDATE transcode_runtime_state SET outcome = 'complete' WHERE session_id = ?", [$finished->toString()]);
        $this->silence($connection, $finished, '20 minutes');
        $paused = $this->seed($stack, $user, $this->video(), 'paused', '360p', '5 minutes');
        foreach (range(1, 4) as $index) {
            $this->seed($stack, $user, $this->video(), 'playing-' . $index, '360p', '10 seconds');
        }
        self::assertCount(1, $stack['playback']->start($this->video(), Uuid::generate()->toString(), qualityTier: '360p'));
        self::assertSame('cancelled', $this->sessionState($connection, $finished));
        self::assertSame('complete', $this->outcome($connection, $finished));

        $again = $this->copy($stack, $user, $film, $client);

        self::assertFalse($again->sessionId->equals($first->sessionId), 'The ended session is not handed back.');
        self::assertSame($first->jobId->toString(), $again->jobId->toString());
        self::assertSame('cancelled', $this->sessionState($connection, $paused), 'The new session made room like any other start.');
        self::assertSame(6, $this->held($connection, $user));
    }

    /**
     * Two copy starts of one user at once, one below the share, each on a connection and ORM identity
     * map of its own as two delivery negotiations run: the second waits for the first one's lock and
     * then finds the share full.
     */
    public function testConcurrentCopyStartsOfOneUserLeaveExactlyTheShare(): void
    {
        $writer = CopyStartRace::connect();
        $observer = CopyStartRace::connect();
        $schema = 'transcode_copy_race_' . (random_bytes(6) |> bin2hex(...));
        $contender = null;
        try {
            $writer->executeStatement('CREATE SCHEMA ' . $schema);
            foreach (self::TABLES as $table) {
                $writer->executeStatement(sprintf('CREATE TABLE %1$s.%2$s (LIKE public.%2$s INCLUDING ALL)', $schema, $table));
            }
            foreach ([$writer, $observer] as $connection) {
                $connection->executeStatement(sprintf('SET search_path TO %s, public', $schema));
            }
            $user = Uuid::generate();
            $stack = ['connection' => $writer, 'runtime' => new TranscodeRuntimeState($writer, self::transaction($writer))];
            foreach (range(1, 5) as $index) {
                $this->seed($stack, $user, Uuid::generate(), 'playing-' . $index, '360p', '5 seconds');
            }
            $application = 'transcode_copy_race_' . (random_bytes(6) |> bin2hex(...));
            $contender = $this->contender($schema, $application, $user);
            // The first start has created its session and not yet committed when the second one starts.
            $first = CopyStartRace::service($writer, self::beforeCommit($writer, function () use ($contender, $observer, $application, $user): void {
                self::assertSame(3, fwrite($contender['input'], "go\n"));
                fflush($contender['input']);
                $this->awaitAdvisoryWait($observer, $application, $contender['process']);
                self::assertSame(5, $this->held($observer, $user));
            }));

            $first->start(CopyStartRace::input($user));

            self::assertSame('refused', $this->outcomeOf($contender));
            self::assertSame(6, $this->held($observer, $user));
        } finally {
            if ($contender !== null && is_resource($contender['process'])) {
                proc_terminate($contender['process'], 9);
                proc_close($contender['process']);
            }
            if ($writer->isTransactionActive()) {
                $writer->rollBack();
            }
            $writer->executeStatement('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
            $writer->close();
            $observer->close();
        }
    }

    /** A start's room check from a separate PHP process on its own connection; prints whether it was admitted. */
    private const string CONTENDER = <<<'PHP'
require $argv[1];
\App\Shared\Infrastructure\Doctrine\Type\CustomTypesRegistrar::register();
$params = (new \Doctrine\DBAL\Tools\DsnParser(['postgresql' => 'pdo_pgsql']))->parse(getenv('OUTBOX_TEST_DATABASE_URL'));
$configuration = new \Doctrine\DBAL\Configuration();
$configuration->setMiddlewares([new \App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware()]);
$connection = \Doctrine\DBAL\DriverManager::getConnection($params, $configuration);
$connection->executeStatement('SET search_path TO ' . $argv[2] . ', public');
$connection->executeQuery("SELECT set_config('application_name', :name, false)", ['name' => $argv[3]])->free();
$connection->executeStatement("SET lock_timeout TO '5s'");
$connection->executeStatement("SET statement_timeout TO '8s'");
$transaction = new class ($connection) implements \App\Shared\Application\Port\TransactionPortInterface {
    public function __construct(private readonly \Doctrine\DBAL\Connection $connection) {}
    public function run(callable $operation): mixed { return $this->connection->transactional(static fn (): mixed => $operation()); }
};
$settings = new class implements \App\Shared\Application\Port\SystemSettingsPortInterface {
    public function get(string $key): bool|int|string { return $key === \App\Transcode\Application\Settings\TranscodeSettingDefinitions::SESSIONS_PER_USER ? 6 : throw new \LogicException($key); }
};
$share = new \App\Transcode\Application\Service\TranscodeSessionShare(
    new \App\Transcode\Infrastructure\Doctrine\TranscodeSessionShareStore($connection, new \App\Shared\Application\DTO\DeploymentProfile()),
    new \App\Transcode\Infrastructure\Doctrine\TranscodeRuntimeState($connection, $transaction),
    $transaction,
    $settings,
    new \App\Shared\Application\DTO\DeploymentProfile(),
    new \Symfony\Component\Clock\NativeClock(),
);
$user = \App\Shared\Domain\Model\Uuid::fromString($argv[4]);
try {
    $transaction->run(static function () use ($share, $user): void {
        $share->lock($user);
        $share->makeRoom($user, \App\Shared\Domain\Model\Uuid::generate(), 'second-start');
    });
    echo 'admitted';
} catch (\App\Transcode\Application\Exception\TranscodeSessionLimitException) {
    echo 'refused';
}
PHP;

    private function isolate(): Connection
    {
        $connection = $this->manager->getConnection();
        $schema = 'transcode_share_' . (random_bytes(6) |> bin2hex(...));
        $connection->executeStatement('CREATE SCHEMA ' . $schema);
        foreach (self::TABLES as $table) {
            $connection->executeStatement(sprintf('CREATE TABLE %1$s.%2$s (LIKE public.%2$s INCLUDING ALL)', $schema, $table));
        }
        $connection->executeStatement(sprintf('SET LOCAL search_path TO %s, public', $schema));

        return $connection;
    }

    private function video(int $height = 720): Uuid
    {
        $video = Uuid::generate();
        $this->manager->getConnection()->executeStatement(
            'INSERT INTO videos (id, public_id, path, hash, width, height, created_at, updated_at)'
            . " VALUES (:id, :public, '/media/share.mkv', :hash, :width, :height, clock_timestamp(), clock_timestamp())",
            ['id' => $video->toString(), 'public' => new PublicId()->toString(), 'hash' => random_bytes(16) |> bin2hex(...), 'width' => intdiv($height * 16, 9), 'height' => $height],
        );

        return $video;
    }

    /**
     * A session another start admitted, its execution in the given outcome and its last sign of life the given time ago.
     *
     * @param array{connection: Connection, runtime: TranscodeRuntimeState} $stack
     */
    private function seed(array $stack, Uuid $user, Uuid $video, string $request, string $tier, string $silentFor, string $outcome = 'accepted'): Uuid
    {
        ['connection' => $connection, 'runtime' => $runtime] = $stack;
        [$job, $session] = [Uuid::generate(), Uuid::generate()];
        $connection->executeStatement(
            'INSERT INTO transcode_jobs (id, public_id, video_id, quality_tier_name, status, reference_count, output_directory, owner_user_id, request_id, created_at, updated_at)'
            . " VALUES (:job, :public, :video, :tier, :status, 1, '/fixture/share', :user, :request, clock_timestamp(), clock_timestamp())",
            ['job' => $job->toString(), 'public' => new PublicId()->toString(), 'video' => $video->toString(), 'tier' => $tier,
                'status' => $outcome === 'complete' ? 'completed' : 'in_progress', 'user' => $user->toString(), 'request' => $request],
        );
        $connection->executeStatement(
            'INSERT INTO transcode_sessions (id, public_id, user_id, job_id, video_id, state, created_at, updated_at)'
            . " VALUES (:session, :public, :user, :job, :video, 'active', clock_timestamp(), clock_timestamp())",
            ['session' => $session->toString(), 'public' => new PublicId()->toString(), 'user' => $user->toString(), 'job' => $job->toString(), 'video' => $video->toString()],
        );
        $connection->transactional(static fn (): mixed => $runtime->admit($job, $session, $request, new DesiredTranscodeState(AudioProfile::streamingStereo())));
        $connection->executeStatement('UPDATE transcode_runtime_state SET outcome = ? WHERE job_id = ?', [$outcome, $job->toString()]);
        $connection->executeStatement('UPDATE transcode_sessions SET updated_at = clock_timestamp() - CAST(? AS interval) WHERE id = ?', [$silentFor, $session->toString()]);

        return $session;
    }

    /**
     * The production start paths for one admin user, with a worker that accepts a pending execution
     * while fewer executions than the slots of the video kind run: the video slots, or under remux the
     * shared copy slots.
     *
     * @param (\Closure(): void)|null $afterAdmission runs each time a start has admitted one of its tiers
     * @param EncodePresentationPort|null $presentations selects each tier's presentation, the same one for every tier by default
     * @return array{connection: Connection, runtime: TranscodeRuntimeState, playback: AuthorizedPlayback, controller: TranscodeSessionController, copy: CopyPresentationService, share: TranscodeSessionShare, profile: DeploymentProfile}
     */
    private function stack(Uuid $user, int $slots, ?\Closure $afterAdmission = null, bool $remux = false, ?EncodePresentationPort $presentations = null, int $sessionsPerUser = 6): array
    {
        $connection = $this->manager->getConnection();
        $transaction = self::transaction($connection);
        $runtime = new TranscodeRuntimeState($connection, $transaction);
        $storage = $this->createStub(TranscodeStoragePortInterface::class);
        $storage->method('forGeneration')->willReturnSelf();
        $storage->method('resolveJobDirectory')->willReturn('/fixture/share/generation-1');
        $jobs = new TranscodeJobService(new TranscodeJobRepository($this->manager), $storage, new EventDispatcher(), $runtime, $transaction, new NullLogger());
        $repository = new TranscodeSessionRepository($this->manager);
        $sessions = new TranscodeSessionService($repository, new TranscodeSessionControl($repository, $runtime, $jobs, $transaction));
        $worker = new MediaWorkerIdentity('baander.app:workers', str_repeat('c', 32), 'media', 1);
        $sleeper = $this->createStub(SleeperInterface::class);
        $sleeper->method('sleep')->willReturnCallback(static function () use ($connection, $runtime, $worker, $slots): void {
            if ((int) $connection->fetchOne("SELECT count(*) FROM transcode_runtime_state WHERE outcome IN ('accepted', 'ready')") >= $slots) {
                return;
            }
            $job = $connection->fetchOne("SELECT job_id FROM transcode_runtime_state WHERE outcome = 'pending' ORDER BY updated_at, job_id LIMIT 1");
            $claim = is_string($job) ? $runtime->claim(Uuid::fromString($job), $worker) : null;
            if ($claim !== null) {
                self::assertTrue($runtime->observe($claim, 'accepted'));
            }
        });
        if ($presentations === null) {
            $presentations = $this->createStub(EncodePresentationPort::class);
            $presentations->method('select')->willReturn(new PresentationSelection('encode', 'source', 0, 1, 'mp4', 'configuration'));
        }
        $profile = $remux ? new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: $slots) : new DeploymentProfile(videoEncoderSlots: $slots);
        $share = self::share($connection, $runtime, $profile, $sessionsPerUser);
        $startup = new TranscodeStartupWait($runtime, $sleeper, $share);
        $handler = new CreateTranscodeSessionHandler(new MediaExecutionPolicy($profile), $jobs, $sessions, $storage, $runtime, $transaction, $startup, $presentations, self::settings($sessionsPerUser), $share);
        $admit = static function (CreateTranscodeSessionCommand $command) use ($handler, $afterAdmission): TranscodeSession {
            $session = $handler($command);
            $afterAdmission?->__invoke();

            return $session;
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([CreateTranscodeSessionCommand::class => [$admit]]))]);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($user->toString(), 'viewer@baander.app', '', ['ROLE_ADMIN']));
        $security->method('isGranted')->willReturn(true);
        $tiers = $this->createStub(AllowedQualityTiersPortInterface::class);
        $tiers->method('qualifiedTierNames')->willReturn(['360p', '480p', '720p', '1080p', '1440p', '4K']);
        $playback = new AuthorizedPlayback($security, $connection, $bus, new NativeClock(), $tiers, $share, $presentations, new MediaExecutionPolicy($profile), new VideoQualityChoices($tiers, self::unreportedWorker()), $startup, $profile);
        $publicView = $this->createStub(TranscodePublicViewInterface::class);
        $publicView->method('videoId')->willReturnCallback(static function (PublicId $video) use ($connection): ?Uuid {
            $id = $connection->fetchOne('SELECT id FROM videos WHERE public_id = ?', [$video->toString()]);

            return is_string($id) ? Uuid::fromString($id) : null;
        });
        $publicView->method('session')->willReturnCallback(static fn (TranscodeSession $session): TranscodeSessionDto => TranscodeSessionDto::fromModel($session, new PublicId(), new PublicId(), new PublicId()));
        $controller = new TranscodeSessionController($security, $bus, $sessions, $playback, $publicView);
        $copy = new CopyPresentationService(new MediaExecutionPolicy($profile), $jobs, $sessions, $storage, $runtime, $transaction, $sleeper, $share, self::settings());

        return ['connection' => $connection, 'runtime' => $runtime, 'playback' => $playback, 'controller' => $controller, 'copy' => $copy, 'share' => $share, 'profile' => $profile];
    }

    /**
     * The disc menu open over the stack's share, for videos that are disc titles.
     *
     * @param array{connection: Connection, runtime: TranscodeRuntimeState, share: TranscodeSessionShare, profile: DeploymentProfile} $stack
     */
    private function discMenus(array $stack, Uuid ...$videos): DiscMenuSessions
    {
        $connection = $stack['connection'];
        $titles = new InMemoryDiscTitleVideoLookup();
        foreach ($videos as $video) {
            $titles->add(new DiscTitleSource(Uuid::generate(), Uuid::generate(), '/media/share', 'Film', DiscFormat::Dvd, 'dvd:title:1', 1, $this->publicId($connection, $video), [0.0]));
        }
        $publicView = $this->createStub(TranscodePublicViewInterface::class);
        $publicView->method('videoId')->willReturnCallback(static function (PublicId $video) use ($connection): ?Uuid {
            $id = $connection->fetchOne('SELECT id FROM videos WHERE public_id = ?', [$video->toString()]);

            return is_string($id) ? Uuid::fromString($id) : null;
        });

        return new DiscMenuSessions(
            new DiscMenuSessionStore($this->manager),
            $this->createStub(DiscMenuFilesInterface::class),
            $titles,
            $this->createStub(PlaybackAccessInterface::class),
            $publicView,
            new MediaExecutionPolicy($stack['profile']),
            $stack['share'],
            $stack['runtime'],
            self::transaction($connection),
        );
    }

    private function publicId(Connection $connection, Uuid $video): PublicId
    {
        return PublicId::fromString((string) $connection->fetchOne('SELECT public_id FROM videos WHERE id = ?', [$video->toString()]));
    }

    /** Moves the disc menu's last member input the given time into the past. */
    private function idle(Connection $connection, Uuid $menu, string $silentFor): void
    {
        $connection->executeStatement('UPDATE disc_menu_sessions SET idle_since = clock_timestamp() - CAST(? AS interval) WHERE id = ?', [$silentFor, $menu->toString()]);
    }

    /**
     * @phpstan-impure
     * @return array{string, int} the disc menu's status and revision
     */
    private function menu(Connection $connection, Uuid $menu): array
    {
        $row = $connection->fetchAssociative('SELECT status, revision FROM disc_menu_sessions WHERE id = ?', [$menu->toString()]);
        self::assertIsArray($row);

        return [(string) $row['status'], (int) $row['revision']];
    }

    private function openMenus(Connection $connection, Uuid $member): int
    {
        return (int) $connection->fetchOne("SELECT count(*) FROM disc_menu_sessions WHERE owner_user_id = ? AND status IN ('preparing', 'menu', 'content')", [$member->toString()]);
    }

    /**
     * A copy start as delivery negotiation makes it for a film the client can play once repackaged.
     *
     * @param array{copy: CopyPresentationService} $stack
     */
    private function copy(array $stack, Uuid $user, Uuid $video, ?string $client = null): CopyPresentation
    {
        return $stack['copy']->start(new CopyPresentationInput($user, $video, 'source-hash', 0, 1, 'mp4', 1280, 720, $client ?? Uuid::generate()->toString()));
    }

    /** The start's transaction, which runs the given step after the start's work and before its commit. */
    private static function beforeCommit(Connection $connection, \Closure $step): TransactionPortInterface
    {
        return new class ($connection, $step) implements TransactionPortInterface {
            public function __construct(private readonly Connection $connection, private ?\Closure $step)
            {
            }

            public function run(callable $operation): mixed
            {
                return $this->connection->transactional(function () use ($operation): mixed {
                    $result = $operation();
                    [$step, $this->step] = [$this->step, null];
                    $step?->__invoke();

                    return $result;
                });
            }
        };
    }

    /**
     * A copy start of the user in a separate PHP process, loaded and waiting for "go" on its input.
     *
     * @return array{process: resource, input: resource, output: resource, errors: resource}
     */
    private function contender(string $schema, string $application, Uuid $user): array
    {
        $errors = tmpfile();
        self::assertIsResource($errors);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Transcode/copy-start-race.php', $schema, $application, $user->toString()],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errors],
            $pipes,
        );
        self::assertIsResource($process);
        $contender = ['process' => $process, 'input' => $pipes[0], 'output' => $pipes[1], 'errors' => $errors];
        [$read, $write, $except] = [[$pipes[1]], [], []];
        self::assertSame(1, stream_select($read, $write, $except, 30), 'The contender must finish loading before the first start.');
        if (fgets($pipes[1]) !== "ready\n") {
            rewind($errors);
            self::fail('The contender did not load: ' . stream_get_contents($errors));
        }

        return $contender;
    }

    /** @param resource $process */
    private function awaitAdvisoryWait(Connection $observer, string $application, $process): void
    {
        $deadline = microtime(true) + BlockedLockWait::LONGEST_SECONDS;
        while (microtime(true) < $deadline && proc_get_status($process)['running']) {
            $waiting = (int) $observer->fetchOne("SELECT count(*) FROM pg_stat_activity WHERE application_name = :name AND wait_event_type = 'Lock' AND wait_event = 'advisory'", ['name' => $application]);
            if ($waiting === 1) {
                return;
            }
            usleep(1000);
        }
        self::fail('The second copy start must wait for the user\'s lock.');
    }

    /** @param array{process: resource, input: resource, output: resource, errors: resource} $contender */
    private function outcomeOf(array $contender): string
    {
        fclose($contender['input']);
        [$read, $write, $except] = [[$contender['output']], [], []];
        self::assertSame(1, stream_select($read, $write, $except, 15), 'The released contender must finish.');
        $outcome = (string) stream_get_contents($contender['output']);
        fclose($contender['output']);
        rewind($contender['errors']);
        $errors = (string) stream_get_contents($contender['errors']);
        fclose($contender['errors']);
        self::assertSame(0, proc_close($contender['process']), $errors . $outcome);

        return $outcome;
    }

    private function sessionId(Connection $connection, PublicId $session): Uuid
    {
        return Uuid::fromString((string) $connection->fetchOne('SELECT id FROM transcode_sessions WHERE public_id = ?', [$session->toString()]));
    }

    /** Moves the session's pending admission past its deadline. */
    private function passDeadline(Connection $connection, Uuid $session): void
    {
        $connection->executeStatement("UPDATE transcode_runtime_state SET admission_deadline = clock_timestamp() - interval '1 hour' WHERE session_id = ?", [$session->toString()]);
    }

    private function silence(Connection $connection, Uuid $session, string $silentFor): void
    {
        $connection->executeStatement('UPDATE transcode_sessions SET updated_at = clock_timestamp() - CAST(? AS interval) WHERE id = ?', [$silentFor, $session->toString()]);
    }

    private static function transaction(Connection $connection): TransactionPortInterface
    {
        return new class ($connection) implements TransactionPortInterface {
            public function __construct(private readonly Connection $connection) {}
            public function run(callable $operation): mixed
            {
                return $this->connection->transactional(static fn (): mixed => $operation());
            }
        };
    }

    /** The server settings at their defaults, with the given share of sessions per user. */
    private static function settings(int $sessionsPerUser = 6): SystemSettingsPortInterface
    {
        return new readonly class ($sessionsPerUser) implements SystemSettingsPortInterface {
            public function __construct(private int $sessionsPerUser)
            {
            }

            public function get(string $key): int|string
            {
                return match ($key) {
                    TranscodeSettingDefinitions::AAC_IMPLEMENTATION => 'bac',
                    TranscodeSettingDefinitions::SESSIONS_PER_USER => $this->sessionsPerUser,
                    default => throw new \LogicException($key),
                };
            }
        };
    }

    private static function share(Connection $connection, TranscodeRuntimeState $runtime, DeploymentProfile $profile, int $sessionsPerUser = 6): TranscodeSessionShare
    {
        return new TranscodeSessionShare(new TranscodeSessionShareStore($connection, $profile), $runtime, self::transaction($connection), self::settings($sessionsPerUser), $profile, new NativeClock());
    }

    private function sessionRequest(Connection $connection, Uuid $video): CreateTranscodeSessionRequest
    {
        return new CreateTranscodeSessionRequest(
            videoId: (string) $connection->fetchOne('SELECT public_id FROM videos WHERE id = ?', [$video->toString()]),
            qualityTier: '360p',
            audioProfile: 'streaming_5.1',
            priority: 'high',
            requestId: Uuid::generate()->toString(),
        );
    }

    /** @param \Closure(): mixed $start */
    private function refusal(\Closure $start): ConflictException
    {
        try {
            $start();
        } catch (\Throwable $failure) {
            $cause = HandlerFailure::cause($failure);
            self::assertInstanceOf(ConflictException::class, $cause, (string) $cause);

            return $cause;
        }
        self::fail('The start was admitted.');
    }

    /** The sessions that count toward the user's share. */
    private function held(Connection $connection, Uuid $user): int
    {
        return (int) $connection->fetchOne(
            'SELECT count(*) FROM transcode_sessions s JOIN transcode_runtime_state r ON r.job_id = s.job_id AND r.session_id = s.id'
            . " WHERE s.user_id = ? AND s.state IN ('pending', 'preparing', 'active', 'paused') AND r.outcome IN ('pending', 'accepted', 'ready', 'complete')",
            [$user->toString()],
        );
    }

    /** @phpstan-impure */
    private function sessionState(Connection $connection, Uuid $session): string
    {
        return (string) $connection->fetchOne('SELECT state FROM transcode_sessions WHERE id = ?', [$session->toString()]);
    }

    /** @phpstan-impure */
    private function outcome(Connection $connection, Uuid $session): string
    {
        return (string) $connection->fetchOne('SELECT r.outcome FROM transcode_runtime_state r JOIN transcode_sessions s ON s.job_id = r.job_id WHERE s.id = ?', [$session->toString()]);
    }

    /** @return array{Uuid, string, list<PublicId>} the video, client and jobs the session's client names when it refreshes */
    private function playbackOf(Connection $connection, Uuid $session): array
    {
        $row = $connection->fetchAssociative('SELECT s.video_id, j.request_id, j.public_id FROM transcode_sessions s JOIN transcode_jobs j ON j.id = s.job_id WHERE s.id = ?', [$session->toString()]);
        self::assertIsArray($row);

        return [Uuid::fromString($row['video_id']), $row['request_id'], [PublicId::fromString($row['public_id'])]];
    }

    private static function unreportedWorker(): WorkerEncoderCapabilitiesSnapshotStore
    {
        return new WorkerEncoderCapabilitiesSnapshotStore(sys_get_temp_dir() . '/baander-absent-capabilities-' . bin2hex(random_bytes(6)) . '.json');
    }
}

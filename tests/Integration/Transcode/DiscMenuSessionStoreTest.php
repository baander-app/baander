<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Integration\OwnershipPersistenceHarness;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuControl;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuInput;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuOverlay;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuTitle;
use App\Transcode\Application\DTO\HeldTranscodeSession;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuRuntimeProcess;
use App\Transcode\Infrastructure\Doctrine\DiscMenuSessionStore;
use App\Transcode\Infrastructure\Doctrine\TranscodeSessionShareStore;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;

final class DiscMenuSessionStoreTest extends TestCase
{
    use OwnershipPersistenceHarness;

    private const int LEASE = 30;
    private const int SILENCE = 60;

    private DiscMenuSessionStore $store;
    private PublicId $video;

    private function store(): DiscMenuSessionStore
    {
        return $this->store ??= new DiscMenuSessionStore($this->manager);
    }

    private function video(): PublicId
    {
        if (!isset($this->video)) {
            $entity = new VideoEntity(new PublicId(), '/media/disc-menu-test/VIDEO_TS', bin2hex(random_bytes(16)));
            $this->manager->persist($entity);
            $this->manager->flush();
            $this->video = $entity->getPublicId();
        }

        return $this->video;
    }

    public function testTheMappingMatchesTheMigratedTable(): void
    {
        $this->assertSchemaComparisonIsClean(['disc_menu_sessions']);
    }

    public function testTheWorkerQueueReadsThePartialIndexOfPreparingSessions(): void
    {
        $connection = $this->manager->getConnection();
        $connection->executeStatement('SET LOCAL enable_seqscan = off');

        $plan = (string) $connection->fetchOne(
            "EXPLAIN (FORMAT JSON) SELECT id FROM disc_menu_sessions WHERE status = 'preparing'"
            . ' AND (claim_token IS NULL OR lease_expires_at <= CURRENT_TIMESTAMP) ORDER BY created_at, id LIMIT 100',
        );

        self::assertStringContainsString('"Index Name": "idx_disc_menu_sessions_created_at_id"', $plan);
        self::assertStringNotContainsString('"Node Type": "Sort"', $plan, 'The index gives the queue order.');
    }

    /** A start counts the open sessions of every member, and final sessions stay in the table for a day. */
    public function testTheCountOfOpenSessionsReadsThePartialIndexOfOpenSessions(): void
    {
        $connection = $this->manager->getConnection();
        $connection->executeStatement('SET LOCAL enable_seqscan = off');

        $plan = (string) $connection->fetchOne(
            "EXPLAIN (FORMAT JSON) SELECT count(*) FROM disc_menu_sessions d WHERE d.status IN ('preparing', 'menu', 'content')",
        );

        self::assertStringContainsString('"Index Name": "uniq_disc_menu_sessions_owner_user_id_client_id"', $plan);
    }

    /**
     * The purge as the store sends it, over 20,000 analyzed sessions, prepared with its limit and
     * forced to a generic plan: the literal statuses alone must prove the partial index's
     * predicate, and the batch must reach its rows by primary key, not by a scan of the table.
     */
    public function testThePurgeOfFinalSessionsReadsThePartialIndexAndDeletesByPrimaryKey(): void
    {
        $connection = $this->manager->getConnection();
        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO disc_menu_sessions (
                    id, owner_user_id, client_id, video_id, video_public_id, status, revision, state, inputs,
                    last_input_sequence, forwarded_input_sequence, client_read_at, idle_since, created_at, updated_at
                )
                SELECT gen_random_uuid(), :owner, gen_random_uuid(), v.id, v.public_id,
                    CASE WHEN g % 10 = 0 THEN 'menu' WHEN g % 2 = 0 THEN 'closed' ELSE 'failed' END, 1, '{}', '[]', 0, 0,
                    now(), now(), now() - make_interval(secs => g * 30), now() - make_interval(secs => g * 30 - 20)
                FROM videos v, generate_series(1, 20000) g WHERE v.public_id = :video
                SQL,
            ['owner' => $this->createUser()->toString(), 'video' => $this->video()->toString()],
        );
        $connection->executeStatement('ANALYZE disc_menu_sessions');
        $connection->executeStatement("SET LOCAL plan_cache_mode = 'force_generic_plan'");
        $connection->executeStatement(
            'PREPARE purge_final(integer) AS ' . str_replace(':limit', '$1', DiscMenuSessionStore::DELETE_FINAL),
        );
        $plan = (string) $connection->fetchOne('EXPLAIN (FORMAT JSON) EXECUTE purge_final(1000)');
        $connection->executeStatement('DEALLOCATE purge_final');

        self::assertStringContainsString('"Index Name": "idx_disc_menu_sessions_created_at_id_final"', $plan, $plan);
        self::assertStringContainsString('"Index Name": "disc_menu_sessions_pkey"', $plan, $plan);
        self::assertStringNotContainsString('"Node Type": "Seq Scan"', $plan, $plan);
        self::assertStringNotContainsString('"Node Type": "Sort"', $plan, 'The index gives the purge order.');
    }

    /**
     * The sweep's failure of lapsed sessions as the store sends it, over 20,000 analyzed sessions of
     * which three in a hundred are open: a player has one open session at a time, so open rows stay
     * few beside a day of final ones. Under a custom plan, which the store's unnamed statements get,
     * and under a generic plan, the select must reach the open rows through the partial unique index
     * of open sessions or the owner's status index, alone or combined, and the update its batch by
     * primary key; neither may scan the table.
     */
    public function testTheFailureOfLapsedSessionsReadsAnIndexOfOpenSessionsAndUpdatesByPrimaryKey(): void
    {
        $connection = $this->manager->getConnection();
        $owners = array_map(fn (): string => $this->createUser()->toString(), range(1, 8));
        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO disc_menu_sessions (
                    id, owner_user_id, client_id, video_id, video_public_id, status, revision, state, inputs,
                    last_input_sequence, forwarded_input_sequence, claim_token, lease_expires_at, client_read_at,
                    idle_since, created_at, updated_at
                )
                SELECT gen_random_uuid(), o.owner, gen_random_uuid(), v.id, v.public_id,
                    CASE g % 100 WHEN 0 THEN 'menu' WHEN 1 THEN 'content' WHEN 50 THEN 'preparing'
                        ELSE (CASE WHEN g % 2 = 0 THEN 'closed' ELSE 'failed' END) END, 1, '{}', '[]', 0, 0,
                    CASE WHEN g % 100 IN (0, 1) THEN 'worker.baander.app' END,
                    CASE WHEN g % 100 IN (0, 1) THEN now() + make_interval(secs => CASE WHEN g % 1000 IN (0, 1) THEN -60 ELSE 30 END) END,
                    now(), now(), now() - make_interval(secs => g * 30), now() - make_interval(secs => g * 30 - 20)
                FROM videos v, generate_series(1, 20000) g
                JOIN unnest(CAST(:owners AS uuid ARRAY)) WITH ORDINALITY AS o(owner, member) ON o.member = 1 + g % 8
                WHERE v.public_id = :video
                SQL,
            ['owners' => '{' . implode(',', $owners) . '}', 'video' => $this->video()->toString()],
        );
        $connection->executeStatement('ANALYZE disc_menu_sessions');

        foreach (['force_custom_plan', 'force_generic_plan'] as $mode) {
            $connection->executeStatement("SET LOCAL plan_cache_mode = '{$mode}'");
            $connection->executeStatement(
                'PREPARE fail_lapsed(text, integer) AS '
                . str_replace([':reason', ':limit'], ['$1', '$2'], DiscMenuSessionStore::FAIL_LAPSED),
            );
            $plan = (string) $connection->fetchOne("EXPLAIN (FORMAT JSON) EXECUTE fail_lapsed('stopped', 1000)");
            $connection->executeStatement('DEALLOCATE fail_lapsed');

            self::assertMatchesRegularExpression(
                '/"Index Name": "(idx_disc_menu_sessions_owner_user_id_status|uniq_disc_menu_sessions_owner_user_id_client_id)"/',
                $plan,
                $mode . $plan,
            );
            self::assertStringContainsString('"Index Name": "disc_menu_sessions_pkey"', $plan, $mode . $plan);
            self::assertStringNotContainsString('"Node Type": "Seq Scan"', $plan, $mode . $plan);
        }
    }

    public function testTheSweepFailsAMenuOrTitleWhoseWorkerStoppedAsItsPlayersReadWould(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $menu = $this->lapsedMenu($owner, $player);
        $title = $this->open($owner, Uuid::v7());
        $titleClaim = $this->claim($title->id);
        $playing = new DiscMenuState(title: new DiscMenuTitle($this->video(), 1, 0.0, null, null, 1, 1, null, null));
        self::assertTrue($this->store()->publish($titleClaim, DiscMenuStatus::Content, $playing, 0));
        $this->expire($title->id);
        // Too late to finish: the title stays open and only the claim goes.
        $this->store()->finish($titleClaim, DiscMenuStatus::Closed, $playing);
        self::assertNull($this->column($title->id, 'claim_token'));
        $readByItsPlayer = $this->lapsedMenu($owner, Uuid::v7());
        $failedByARead = $this->store()->read($readByItsPlayer->id, $owner, $readByItsPlayer->clientId);
        self::assertSame(DiscMenuStatus::Failed, $failedByARead?->status);
        $running = $this->open($owner, Uuid::v7());
        $this->menu($running->id);
        $waiting = $this->open($owner, Uuid::v7());
        $reclaimable = $this->open($owner, Uuid::v7());
        $this->claim($reclaimable->id);
        $this->expire($reclaimable->id);
        $unchanged = [$running->id, $waiting->id, $reclaimable->id, $readByItsPlayer->id];
        $before = array_map($this->statusAndRevision(...), $unchanged);

        self::assertSame(2, $this->store()->failLapsedSessions(100));

        $failedMenu = $this->store()->read($menu->id, $owner, $player);
        self::assertSame(DiscMenuStatus::Failed, $failedMenu?->status);
        self::assertSame(2, $failedMenu->revision);
        self::assertSame('The disc menu stopped because its media worker stopped. Open it again.', $failedMenu->state->error);
        self::assertEquals($this->menuState()->presentations, $failedMenu->state->presentations);
        self::assertEquals($failedByARead->state, $failedMenu->state, 'The sweep gives the answer a read by the player gives.');
        $failedTitle = $this->store()->read($title->id, $owner, $title->clientId);
        self::assertSame(DiscMenuStatus::Failed, $failedTitle?->status);
        self::assertSame(2, $failedTitle->revision);
        self::assertEquals(new DiscMenuState($playing->presentations, $playing->overlay, $playing->title, $failedMenu->state->error), $failedTitle->state);
        self::assertSame($before, array_map($this->statusAndRevision(...), $unchanged), 'A live lease and a preparing session are not lapsed.');
        self::assertSame(0, $this->store()->failLapsedSessions(100));
    }

    public function testASessionTheSweepFailedIsDeletedADayAfterItFailed(): void
    {
        $session = $this->lapsedMenu($this->createUser(), Uuid::v7());
        $this->age($session->id, 'created_at', 2 * 86_400 + 60);
        $this->age($session->id, 'updated_at', 2 * 86_400);

        self::assertSame(1, $this->store()->failLapsedSessions(100));
        self::assertSame(0, $this->store()->deleteFinal(100), 'It failed just now.');
        $this->age($session->id, 'updated_at', 86_400);
        self::assertSame(0, $this->store()->deleteFinal(100), 'Exactly a day is not yet more than a day.');
        $this->age($session->id, 'updated_at', 86_400 + 1);
        self::assertSame(1, $this->store()->deleteFinal(100));
        self::assertSame([], $this->stored([$session->id]));
    }

    public function testASessionTheSweepFailedNoLongerCountsAmongItsMembersHeldSessions(): void
    {
        $owner = $this->createUser();
        $session = $this->lapsedMenu($owner, Uuid::v7());
        $share = new TranscodeSessionShareStore($this->manager->getConnection(), new DeploymentProfile());
        $held = static fn (): array => array_map(
            static fn (HeldTranscodeSession $heldSession): string => $heldSession->sessionId->toString(),
            $share->heldBy($owner),
        );
        self::assertSame([$session->id->toString()], $held(), 'A lapsed menu counts until it fails.');

        $this->store()->failLapsedSessions(100);

        self::assertSame([], $held());
    }

    public function testTheSweepFailsMoreLapsedSessionsThanOneBatchAcrossBatches(): void
    {
        $owner = $this->createUser();
        $sessions = array_map(fn (): Uuid => $this->lapsedMenu($owner, Uuid::v7())->id, range(1, 5));

        $failedPerBatch = array_map(fn (): int => $this->store()->failLapsedSessions(2), range(1, 4));

        self::assertSame([2, 2, 1, 0], $failedPerBatch);
        self::assertSame(
            ['failed'],
            $this->manager->getConnection()->fetchFirstColumn(
                'SELECT DISTINCT status FROM disc_menu_sessions WHERE id IN (?)',
                [array_map(static fn (Uuid $id): string => $id->toString(), $sessions)],
                [ArrayParameterType::STRING],
            ),
        );
    }

    public function testFinalSessionsADayAfterTheirEndAreDeletedAndOpenSessionsUnderALiveLeaseStayAtAnyAge(): void
    {
        $owner = $this->createUser();
        $twoDays = 2 * 86_400;
        $closedLong = $this->open($owner, Uuid::v7());
        $this->store()->close($closedLong->id, $owner, $closedLong->clientId);
        $failedLong = $this->open($owner, Uuid::v7());
        $this->store()->finish($this->claim($failedLong->id), DiscMenuStatus::Failed, new DiscMenuState(error: 'runtime stopped'));
        $closedRecently = $this->open($owner, Uuid::v7());
        $this->store()->close($closedRecently->id, $owner, $closedRecently->clientId);
        $endedAfterALongRun = $this->open($owner, Uuid::v7());
        $this->store()->close($endedAfterALongRun->id, $owner, $endedAfterALongRun->clientId);
        $preparing = $this->open($owner, Uuid::v7());
        $menu = $this->open($owner, Uuid::v7());
        $this->menu($menu->id);
        $content = $this->open($owner, Uuid::v7());
        self::assertTrue($this->store()->publish($this->claim($content->id), DiscMenuStatus::Content, $this->menuState(), 0));
        foreach ([$closedLong, $failedLong, $preparing, $menu, $content] as $session) {
            $this->age($session->id, 'created_at', $twoDays + 60);
            $this->age($session->id, 'updated_at', $twoDays);
        }
        $this->age($closedRecently->id, 'created_at', 3_660);
        $this->age($closedRecently->id, 'updated_at', 3_600);
        $this->age($endedAfterALongRun->id, 'created_at', $twoDays);
        $this->age($endedAfterALongRun->id, 'updated_at', 3_600);

        self::assertSame(0, $this->store()->failLapsedSessions(100));
        self::assertSame(2, $this->store()->deleteFinal(100));

        self::assertSame([], $this->stored([$closedLong->id, $failedLong->id]));
        self::assertEqualsCanonicalizing(
            [$closedRecently->id->toString(), $endedAfterALongRun->id->toString(), $preparing->id->toString(), $menu->id->toString(), $content->id->toString()],
            $this->stored([$closedRecently->id, $endedAfterALongRun->id, $preparing->id, $menu->id, $content->id]),
        );
    }

    public function testThePurgeDeletesAtMostItsLimitOldestFirst(): void
    {
        $owner = $this->createUser();
        $sessions = [];
        foreach ([4, 3, 2] as $days) {
            $session = $this->open($owner, Uuid::v7());
            $this->store()->close($session->id, $owner, $session->clientId);
            $this->age($session->id, 'created_at', $days * 86_400);
            $this->age($session->id, 'updated_at', $days * 86_400);
            $sessions[] = $session->id;
        }

        self::assertSame(2, $this->store()->deleteFinal(2));
        self::assertSame([$sessions[2]->toString()], $this->stored($sessions));
        self::assertSame(1, $this->store()->deleteFinal(2));
        self::assertSame([], $this->stored($sessions));
    }

    public function testAPlayerHasOneOpenSessionAtATime(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $this->open($owner, $player);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->manager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO disc_menu_sessions (
                    id, owner_user_id, client_id, video_id, video_public_id, status, revision, state, inputs,
                    last_input_sequence, forwarded_input_sequence, client_read_at, idle_since, created_at, updated_at
                )
                SELECT :id, :owner, :client, v.id, v.public_id, 'content', 0, '{}', '[]', 0, 0, now(), now(), now(), now()
                FROM videos v WHERE v.public_id = :video
                SQL,
            ['id' => Uuid::v7()->toString(), 'owner' => $owner->toString(), 'client' => $player->toString(), 'video' => $this->video()->toString()],
        );
    }

    public function testOpeningASessionForAnUnknownVideoChangesNothing(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $open = $this->open($owner, $player);

        try {
            $this->store()->open(Uuid::v7(), $owner, $player, new PublicId());
            self::fail('An unknown video opened a session.');
        } catch (NotFoundException) {
        }

        self::assertSame(DiscMenuStatus::Preparing, $this->store()->read($open->id, $owner, $player)?->status);
    }

    public function testOnlyThePlayerReadsASessionAndAReadIsRecordedAtMostEveryFiveSeconds(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);

        self::assertNull($this->store()->read($session->id, $this->createUser(), $player));
        self::assertNull($this->store()->read($session->id, $owner, Uuid::v7()), 'Another player of the same member.');
        self::assertNull($this->store()->read(Uuid::v7(), $owner, $player));

        $this->age($session->id, 'client_read_at', 3);
        $recent = $this->column($session->id, 'client_read_at');
        self::assertNotNull($this->store()->read($session->id, $owner, $player));
        self::assertSame($recent, $this->column($session->id, 'client_read_at'));

        $this->age($session->id, 'client_read_at', 10);
        $stale = $this->column($session->id, 'client_read_at');
        self::assertNotNull($this->store()->read($session->id, $owner, $player));
        self::assertNotSame($stale, $this->column($session->id, 'client_read_at'));
        self::assertSame($this->now(), $this->column($session->id, 'client_read_at'));
    }

    public function testAWatchReturnsOnlyNewerSessionsOfTheWatchingPlayerAndKeepsThemAlive(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        $other = $this->open($owner, Uuid::v7());
        $claim = $this->claim($session->id);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $this->menuState(), 0));
        $watch = fn (DiscMenuSessionView $view, Uuid $client, int $revision): array => [
            $view->id->toString() => ['owner' => $owner, 'client' => $client, 'revision' => $revision],
        ];

        $current = $watch($session, $player, 1);
        $byAnotherPlayer = $watch($session, Uuid::v7(), 0);
        $ofAnotherPlayer = $watch($other, $player, -1);

        self::assertSame([], $this->store()->changedSince([]));
        self::assertSame([], $this->store()->changedSince($current), 'The player already shows revision 1.');
        self::assertSame([], $this->store()->changedSince($byAnotherPlayer), 'Another player cannot watch the session.');
        self::assertSame([], $this->store()->changedSince($ofAnotherPlayer), 'Nor can the player watch another player\'s session.');

        $this->age($session->id, 'client_read_at', 10);
        $changed = $this->store()->changedSince([...$watch($session, $player, 0), ...$watch($other, $other->clientId, 0)]);

        self::assertCount(1, $changed);
        self::assertTrue($changed[0]->id->equals($session->id));
        self::assertSame(1, $changed[0]->revision);
        self::assertSame(DiscMenuStatus::Menu, $changed[0]->status);
        self::assertEquals($this->menuState(), $changed[0]->state);
        self::assertSame($this->now(), $this->column($session->id, 'client_read_at'), 'A watched session counts as read.');
    }

    public function testInputIsNumberedBoundedAndOnlyAcceptedWhileAMenuShows(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);

        try {
            $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::key('down'));
            self::fail('A preparing session accepted input.');
        } catch (ConflictException $refused) {
            self::assertSame('disc_menu_not_in_menu', $refused->details['reason'] ?? null);
        }
        self::assertNull($this->store()->queueInput($session->id, $this->createUser(), $player, DiscMenuControl::key('down')));
        self::assertNull($this->store()->queueInput($session->id, $owner, Uuid::v7(), DiscMenuControl::key('down')));

        $claim = $this->claim($session->id);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, new DiscMenuState(), 0));
        for ($index = 1; $index <= 40; ++$index) {
            $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::pointer($index, 7));
        }

        $inputs = $this->store()->inputsAfter($claim, 0);
        self::assertCount(32, $inputs);
        self::assertEquals(new DiscMenuInput(9, 'pointer 9 7'), $inputs[0]);
        self::assertEquals(new DiscMenuInput(40, 'pointer 40 7'), $inputs[31]);
        self::assertEquals(
            [new DiscMenuInput(39, 'pointer 39 7'), new DiscMenuInput(40, 'pointer 40 7')],
            $this->store()->inputsAfter($claim, 38),
        );
        self::assertSame([], $this->store()->inputsAfter(new DiscMenuSessionClaim($session->id, 'lost', $owner, $this->video()), 0));
        self::assertSame(40, (int) $this->column($session->id, 'last_input_sequence'));

        try {
            $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::ended(1));
            self::fail('A menu accepted the end of a title.');
        } catch (ConflictException $refused) {
            self::assertSame('disc_menu_not_in_title', $refused->details['reason'] ?? null);
        }

        $this->store()->finish($claim, DiscMenuStatus::Closed, new DiscMenuState());
        $this->expectException(ConflictException::class);
        $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::menu('root'));
    }

    public function testATitleKeepsTheSessionOpenForAMenuCallAndTheTitlesEnd(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        $claim = $this->claim($session->id);
        $title = new DiscMenuState(title: new DiscMenuTitle($this->video(), 3, 412.0, null, 'en', 1, 1, 0, 2));

        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Content, $title, 0));
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE), 'Content keeps its runtime.');
        try {
            $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::key('enter'));
            self::fail('Title playback accepted a menu key.');
        } catch (ConflictException $refused) {
            self::assertSame('disc_menu_not_in_menu', $refused->details['reason'] ?? null);
        }
        $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::menu('root', 1, 3825.2));
        $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::ended(1));

        self::assertEquals(
            [new DiscMenuInput(1, 'menu root 1 3825.200'), new DiscMenuInput(2, 'ended 1')],
            $this->store()->inputsAfter($claim, 0),
        );
        $view = $this->store()->read($session->id, $owner, $player);
        self::assertSame(DiscMenuStatus::Content, $view?->status);
        self::assertEquals($title, $view->state);

        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $this->menuState(), 2), 'The disc returned to its menu.');
        $this->store()->close($session->id, $owner, $player);
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));
    }

    public function testAClaimHoldsTheSessionUntilItsLeaseExpires(): void
    {
        $owner = $this->createUser();
        $older = $this->open($this->createUser(), Uuid::v7());
        $session = $this->open($owner, Uuid::v7());
        $this->age($older->id, 'created_at', 5);

        self::assertEquals([$older->id, $session->id], $this->store()->pending(10));
        self::assertEquals([$older->id], $this->store()->pending(1));

        $claim = $this->store()->claim($session->id, 'first-worker', self::LEASE);
        self::assertNotNull($claim);
        self::assertSame('first-worker', $claim->token);
        self::assertTrue($claim->ownerId->equals($owner));
        self::assertTrue($claim->videoPublicId->equals($this->video()));
        self::assertNull($this->store()->claim($session->id, 'second-worker', self::LEASE));
        self::assertEquals([$older->id], $this->store()->pending(10));
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE));

        $this->expire($session->id);
        self::assertEquals([$older->id, $session->id], $this->store()->pending(10));
        $next = $this->store()->claim($session->id, 'second-worker', self::LEASE);
        self::assertNotNull($next);
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));
        self::assertFalse($this->store()->publish($claim, DiscMenuStatus::Menu, new DiscMenuState(), 0));
        self::assertTrue($this->store()->renew($next, self::LEASE, self::SILENCE));
    }

    public function testAMenuWhoseWorkerStoppedFailsInsteadOfStartingOver(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        $claim = $this->claim($session->id);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $this->menuState(), 0));
        $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::key('down'));
        $this->expire($session->id);

        self::assertSame([], $this->store()->pending(10), 'A menu whose worker stopped is not waiting for a first runtime.');
        self::assertNull($this->store()->claim($session->id, 'second-worker', self::LEASE));
        $view = $this->store()->read($session->id, $owner, $player);

        self::assertSame(DiscMenuStatus::Failed, $view?->status);
        self::assertSame(2, $view->revision);
        self::assertNotNull($view->state->error);
    }

    public function testOnlyASessionAWorkerMayStillRunRetainsItsFiles(): void
    {
        $waiting = $this->open($this->createUser(), Uuid::v7());
        $reclaimable = $this->open($this->createUser(), Uuid::v7());
        $this->claim($reclaimable->id);
        $this->expire($reclaimable->id);
        $running = $this->open($this->createUser(), Uuid::v7());
        $this->menu($running->id);
        $lapsed = $this->open($this->createUser(), Uuid::v7());
        $this->menu($lapsed->id);
        $this->expire($lapsed->id);
        $finished = $this->open($this->createUser(), Uuid::v7());
        $this->store()->finish($this->claim($finished->id), DiscMenuStatus::Closed, new DiscMenuState());
        $owner = $this->createUser();
        $player = Uuid::v7();
        $closing = $this->open($owner, $player);
        $this->claim($closing->id);
        $this->store()->close($closing->id, $owner, $player);

        $retaining = $this->store()->retainingFiles(
            [$waiting->id, $reclaimable->id, $running->id, $lapsed->id, $finished->id, $closing->id, Uuid::v7()],
        );

        self::assertEqualsCanonicalizing(
            [$waiting->id->toString(), $reclaimable->id->toString(), $running->id->toString(), $closing->id->toString()],
            array_map(static fn (Uuid $id): string => $id->toString(), $retaining),
            'A preparing session may be claimed at any moment and a live claim may still write; a lapsed menu, a released claim and an unknown session have no worker.',
        );
        self::assertSame([], $this->store()->retainingFiles([]));
    }

    public function testAnOpenPopUpTakesMenuInputDuringItsTitle(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        $claim = $this->claim($session->id);
        $title = new DiscMenuTitle($this->video(), 1, 60.5, 'eng', null, 800, 1, 0, null);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Content, new DiscMenuState(title: $title), 0));

        try {
            $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::key('down'));
            self::fail('A title without a pop-up took a menu key.');
        } catch (ConflictException $refused) {
            self::assertSame('disc_menu_not_in_menu', $refused->details['reason'] ?? null);
        }
        $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::popup(800, 60.5));
        $popup = new DiscMenuOverlay(1, 0, 0, [], false, 1920, 1080, true);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Content, new DiscMenuState(overlay: $popup, title: $title), 1));
        $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::key('down'));
        $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::activate(960, 540));

        self::assertEquals(
            [new DiscMenuInput(1, 'popup 800 60.500'), new DiscMenuInput(2, 'key down'), new DiscMenuInput(3, 'activate 960 540')],
            $this->store()->inputsAfter($claim, 0),
        );
        self::assertEquals($popup, $this->store()->read($session->id, $owner, $player)?->state->overlay);
        $this->expectException(ConflictException::class);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $this->menuState(), 3));
        $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::popup(800, 61.0));
    }

    public function testASilentClientFailsTheSessionOnRenewal(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        $claim = $this->claim($session->id);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $this->menuState(), 0));

        $this->age($session->id, 'client_read_at', self::SILENCE - 1);
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE));
        $this->age($session->id, 'client_read_at', self::SILENCE + 1);
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));

        $view = $this->store()->read($session->id, $owner, $player);
        self::assertSame(DiscMenuStatus::Failed, $view?->status);
        self::assertSame(2, $view->revision);
        self::assertNotNull($view->state->error);
        self::assertEquals($this->menuState()->presentations, $view->state->presentations);
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));
    }

    public function testAMenuWithoutInputForTenMinutesFailsOnRenewal(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        $claim = $this->claim($session->id);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $this->menuState(), 0));

        $this->age($session->id, 'idle_since', DiscMenuSessionStore::MENU_IDLE_SECONDS);
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE), 'Exactly ten minutes is not yet idle.');
        $this->age($session->id, 'idle_since', DiscMenuSessionStore::MENU_IDLE_SECONDS + 1);
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));

        $view = $this->store()->read($session->id, $owner, $player);
        self::assertSame(DiscMenuStatus::Failed, $view?->status);
        self::assertSame(2, $view->revision);
        self::assertSame('The disc menu stopped after ten minutes without input. Open it again to continue.', $view->state->error);
        self::assertEquals($this->menuState()->presentations, $view->state->presentations);
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));
    }

    public function testAnOpenPopUpWithoutInputForTenMinutesFailsOnRenewal(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        $claim = $this->claim($session->id);
        $title = new DiscMenuTitle($this->video(), 1, 60.5, 'eng', null, 800, 1, 0, null);
        $popup = new DiscMenuOverlay(1, 0, 0, [], false, 1920, 1080, true);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Content, new DiscMenuState(overlay: $popup, title: $title), 0));

        $this->age($session->id, 'idle_since', DiscMenuSessionStore::MENU_IDLE_SECONDS + 1);
        $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::key('down'));
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE), 'An input in the pop-up starts the wait again.');
        $this->age($session->id, 'idle_since', DiscMenuSessionStore::MENU_IDLE_SECONDS);
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE), 'Exactly ten minutes is not yet idle.');
        $this->age($session->id, 'idle_since', DiscMenuSessionStore::MENU_IDLE_SECONDS + 1);
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));

        $view = $this->store()->read($session->id, $owner, $player);
        self::assertSame(DiscMenuStatus::Failed, $view?->status);
        self::assertSame('The disc menu stopped after ten minutes without input. Open it again to continue.', $view->state->error);
        self::assertEquals($popup, $view->state->overlay);
        self::assertEquals($title, $view->state->title);
    }

    public function testTheIdleWaitStartsWhenTheFirstMenuShowsAndAgainAtEachInput(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        self::assertSame($this->now(), $this->column($session->id, 'idle_since'));
        $this->age($session->id, 'idle_since', 3600);
        $claim = $this->claim($session->id);
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE), 'A preparing session takes no input, so it is never idle.');

        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $this->menuState(), 0));
        self::assertSame($this->now(), $this->column($session->id, 'idle_since'), 'The member could give no input while the menu prepared.');
        $this->age($session->id, 'idle_since', 3600);
        $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::key('down'));
        self::assertSame($this->now(), $this->column($session->id, 'idle_since'));
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE));

        $this->age($session->id, 'idle_since', 3600);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $this->menuState(), 1), 'A later menu is no input.');
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));
    }

    public function testATitleWithoutInputForSixHoursFailsOnRenewal(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        $claim = $this->claim($session->id);
        $title = new DiscMenuTitle($this->video(), 1, 0.0, null, null, 1, 1, null, null);
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Content, new DiscMenuState(title: $title), 0));

        $this->age($session->id, 'idle_since', 7200);
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE), 'The member watches the title the menu started.');
        $this->age($session->id, 'idle_since', DiscMenuSessionStore::TITLE_IDLE_SECONDS);
        self::assertTrue($this->store()->renew($claim, self::LEASE, self::SILENCE), 'Exactly six hours is not yet idle.');
        $this->age($session->id, 'idle_since', DiscMenuSessionStore::TITLE_IDLE_SECONDS + 1);
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));

        $view = $this->store()->read($session->id, $owner, $player);
        self::assertSame(DiscMenuStatus::Failed, $view?->status);
        self::assertSame('The disc menu stopped after six hours without input. Open it again to continue.', $view->state->error);
        self::assertEquals($title, $view->state->title);
    }

    public function testPublishingIsFencedByTheClaimAndAdvancesTheRevision(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        $claim = $this->claim($session->id);
        $state = $this->menuState();

        self::assertFalse($this->store()->publish(new DiscMenuSessionClaim($session->id, 'forged', $owner, $this->video()), DiscMenuStatus::Menu, $state, 0));
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $state, 0));
        $this->store()->queueInput($session->id, $owner, $player, DiscMenuControl::key('down'));
        self::assertTrue($this->store()->publish($claim, DiscMenuStatus::Menu, $state, 1));

        $view = $this->store()->read($session->id, $owner, $player);
        self::assertSame(DiscMenuStatus::Menu, $view?->status);
        self::assertSame(2, $view->revision);
        self::assertEquals($state, $view->state);
        self::assertSame(1, (int) $this->column($session->id, 'forwarded_input_sequence'));

        $this->store()->close($session->id, $owner, $player);
        self::assertFalse($this->store()->publish($claim, DiscMenuStatus::Menu, $state, 1));
        self::assertFalse($this->store()->renew($claim, self::LEASE, self::SILENCE));
    }

    public function testFinishingStoresTheFinalStateAndReleasesTheClaim(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        $claim = $this->claim($session->id);
        $title = new DiscMenuState(title: new DiscMenuTitle($this->video(), 17, 2950.5, 'en', null, 1, 1, 0, null));

        $this->store()->finish($claim, DiscMenuStatus::Closed, $title);

        $view = $this->store()->read($session->id, $owner, $player);
        self::assertSame(DiscMenuStatus::Closed, $view?->status);
        self::assertEquals($title, $view->state);
        self::assertSame(1, $view->revision);
        self::assertNull($this->column($session->id, 'claim_token'));
        self::assertNull($this->column($session->id, 'lease_expires_at'));
        self::assertNull($this->store()->claim($session->id, 'second-worker', self::LEASE));
    }

    public function testFinishingAfterTheOwnerClosedKeepsTheCloseAndReleasesTheClaim(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);
        $claim = $this->claim($session->id);

        $this->store()->close($session->id, $owner, $player);
        $this->store()->close($session->id, $owner, $player);
        $this->store()->close(Uuid::v7(), $owner, $player);
        $this->store()->finish($claim, DiscMenuStatus::Failed, new DiscMenuState(error: 'runtime stopped'));

        $view = $this->store()->read($session->id, $owner, $player);
        self::assertSame(DiscMenuStatus::Closed, $view?->status);
        self::assertSame(1, $view->revision, 'A repeated close changes nothing.');
        self::assertNull($view->state->error);
        self::assertNull($this->column($session->id, 'claim_token'));
    }

    public function testARuntimeErrorWithANulFinishesAsTheFixedMessageWhileTheRawTextCannotBeStored(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);

        $this->store()->finish($this->claim($session->id), DiscMenuStatus::Failed, new DiscMenuState(error: DiscMenuRuntimeProcess::failureMessage("\u{0}")));

        $view = $this->store()->read($session->id, $owner, $player);
        self::assertSame(DiscMenuStatus::Failed, $view?->status);
        self::assertSame('The disc menu failed.', $view->state->error);

        $raw = $this->open($this->createUser(), Uuid::v7());
        $this->expectException(DriverException::class);
        $this->store()->finish($this->claim($raw->id), DiscMenuStatus::Failed, new DiscMenuState(error: "The disc menu failed: \u{0}"));
    }

    public function testClosingIsLimitedToThePlayer(): void
    {
        $owner = $this->createUser();
        $player = Uuid::v7();
        $session = $this->open($owner, $player);

        $this->store()->close($session->id, $this->createUser(), $player);
        $this->store()->close($session->id, $owner, Uuid::v7());

        self::assertSame(DiscMenuStatus::Preparing, $this->store()->read($session->id, $owner, $player)?->status);
    }

    private function open(Uuid $owner, Uuid $client): DiscMenuSessionView
    {
        return $this->store()->open(Uuid::v7(), $owner, $client, $this->video());
    }

    private function claim(Uuid $sessionId): DiscMenuSessionClaim
    {
        return $this->store()->claim($sessionId, 'first-worker', self::LEASE) ?? throw new \LogicException('The session could not be claimed.');
    }

    private function menu(Uuid $sessionId): void
    {
        self::assertTrue($this->store()->publish($this->claim($sessionId), DiscMenuStatus::Menu, $this->menuState(), 0));
    }

    /** A menu whose worker stopped renewing its lease. */
    private function lapsedMenu(Uuid $owner, Uuid $client): DiscMenuSessionView
    {
        $session = $this->open($owner, $client);
        $this->menu($session->id);
        $this->expire($session->id);

        return $session;
    }

    /** @return array{string, int} */
    private function statusAndRevision(Uuid $sessionId): array
    {
        return [(string) $this->column($sessionId, 'status'), (int) $this->column($sessionId, 'revision')];
    }

    private function menuState(): DiscMenuState
    {
        return new DiscMenuState(
            [new DiscMenuPresentation(1, 'loop', '4:3', 720, 480, true), new DiscMenuPresentation(2, 'still', '4:3', 720, 480, false, 4.5)],
            new DiscMenuOverlay(2, 1, 1, [], true),
        );
    }

    private function age(Uuid $sessionId, string $column, int $seconds): void
    {
        $this->manager->getConnection()->executeStatement(
            sprintf('UPDATE disc_menu_sessions SET %s = CURRENT_TIMESTAMP - make_interval(secs => :seconds) WHERE id = :id', $column),
            ['seconds' => $seconds, 'id' => $sessionId->toString()],
        );
    }

    private function expire(Uuid $sessionId): void
    {
        $this->age($sessionId, 'lease_expires_at', 1);
    }

    private function column(Uuid $sessionId, string $column): mixed
    {
        return $this->manager->getConnection()->fetchOne(
            sprintf('SELECT %s FROM disc_menu_sessions WHERE id = :id', $column),
            ['id' => $sessionId->toString()],
        );
    }

    /**
     * @param list<Uuid> $sessionIds
     *
     * @return list<string> the given sessions still stored, in ID order
     */
    private function stored(array $sessionIds): array
    {
        return $this->manager->getConnection()->fetchFirstColumn(
            'SELECT id FROM disc_menu_sessions WHERE id IN (?) ORDER BY id',
            [array_map(static fn (Uuid $id): string => $id->toString(), $sessionIds)],
            [ArrayParameterType::STRING],
        );
    }

    private function now(): string
    {
        return (string) $this->manager->getConnection()->fetchOne('SELECT CURRENT_TIMESTAMP');
    }
}

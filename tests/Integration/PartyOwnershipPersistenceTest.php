<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Party\Application\DTO\PartyInvitationView;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Domain\Model\PartyBar;
use App\Party\Domain\Model\PartyInvitation;
use App\Party\Domain\Model\PartyInvitationState;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyJoinRequest;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\BarSource;
use App\Party\Domain\ValueObject\DeadlineKind;
use App\Party\Domain\ValueObject\InvitationStanding;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MemberState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Party\Domain\ValueObject\SyncHealth;
use App\Party\Infrastructure\Doctrine\Entity\PartyBarEntity;
use App\Party\Infrastructure\Doctrine\Entity\PartyInvitationEntity;
use App\Party\Infrastructure\Doctrine\Entity\PartyItemEntity;
use App\Party\Infrastructure\Doctrine\Entity\PartyJoinRequestEntity;
use App\Party\Infrastructure\Doctrine\Entity\PartyParticipantEntity;
use App\Party\Infrastructure\Doctrine\Entity\PartyRoomEntity;
use App\Party\Infrastructure\Doctrine\Entity\PartyRoomMemberEntity;
use App\Party\Infrastructure\Doctrine\Entity\SyncedPartySessionEntity;
use App\Party\Infrastructure\Doctrine\Repository\PartyBarRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyInvitationRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyItemRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyJoinRequestRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\PartyCommandReceipts;
use App\Party\Infrastructure\Doctrine\PartyMembershipReads;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Party\Infrastructure\PartyInvitationService;
use App\Party\Infrastructure\PartyMemberService;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PartyOwnershipPersistenceTest extends TestCase
{
    use OwnershipPersistenceHarness;

    private const TABLES = ['party_bars', 'party_command_receipts', 'party_events', 'party_invitations', 'party_items', 'party_join_requests', 'party_participants', 'party_room_members', 'party_rooms', 'party_sessions'];

    /** Every foreign key of the party tables: name => [table, column, referenced table, ON DELETE]. */
    private const FOREIGN_KEYS = [
        'fk_party_bars_session_id' => ['party_bars', 'session_id', 'party_sessions', 'CASCADE'],
        'fk_party_bars_user_id' => ['party_bars', 'user_id', 'users', 'CASCADE'],
        'fk_party_command_receipts_session_id' => ['party_command_receipts', 'session_id', 'party_sessions', 'CASCADE'],
        'fk_party_events_session_id' => ['party_events', 'session_id', 'party_sessions', 'CASCADE'],
        'fk_party_events_user_id' => ['party_events', 'user_id', 'users', 'CASCADE'],
        'fk_party_invitations_session_id' => ['party_invitations', 'session_id', 'party_sessions', 'CASCADE'],
        'fk_party_invitations_user_id' => ['party_invitations', 'user_id', 'users', 'CASCADE'],
        'fk_party_items_added_by' => ['party_items', 'added_by', 'users', 'SET NULL'],
        'fk_party_items_session_id' => ['party_items', 'session_id', 'party_sessions', 'CASCADE'],
        'fk_party_items_song_id' => ['party_items', 'song_id', 'songs', 'SET NULL'],
        'fk_party_items_video_id' => ['party_items', 'video_id', 'videos', 'SET NULL'],
        'fk_party_join_requests_session_id' => ['party_join_requests', 'session_id', 'party_sessions', 'CASCADE'],
        'fk_party_join_requests_user_id' => ['party_join_requests', 'user_id', 'users', 'CASCADE'],
        'fk_party_participants_session_id' => ['party_participants', 'session_id', 'party_sessions', 'CASCADE'],
        'fk_party_participants_user_id' => ['party_participants', 'user_id', 'users', 'CASCADE'],
        'fk_party_room_members_room_id' => ['party_room_members', 'room_id', 'party_rooms', 'CASCADE'],
        'fk_party_room_members_user_id' => ['party_room_members', 'user_id', 'users', 'CASCADE'],
        'fk_party_rooms_owner_user_id' => ['party_rooms', 'owner_user_id', 'users', 'CASCADE'],
        'fk_party_sessions_current_item_id' => ['party_sessions', 'current_item_id', 'party_items', 'SET NULL'],
        'fk_party_sessions_host_user_id' => ['party_sessions', 'host_user_id', 'users', 'SET NULL'],
        'fk_party_sessions_room_id' => ['party_sessions', 'room_id', 'party_rooms', 'SET NULL'],
    ];

    public function testOwnersAreScalarUuidFields(): void
    {
        $this->assertScalarUuidOwners([
            PartyInvitationEntity::class => ['userId', 'user_id'],
            PartyParticipantEntity::class => ['userId', 'user_id'],
            PartyBarEntity::class => ['userId', 'user_id'],
            PartyJoinRequestEntity::class => ['userId', 'user_id'],
            SyncedPartySessionEntity::class => ['hostUserId', 'host_user_id'],
            PartyItemEntity::class => ['addedBy', 'added_by'],
            PartyRoomEntity::class => ['ownerUserId', 'owner_user_id'],
            PartyRoomMemberEntity::class => ['userId', 'user_id'],
        ]);
        // A child that changes holds its party as a scalar too, so a party removed under it never
        // reaches a later flush through an association.
        $this->assertScalarUuidOwners([
            PartyParticipantEntity::class => ['sessionId', 'session_id'],
            PartyItemEntity::class => ['sessionId', 'session_id'],
            PartyBarEntity::class => ['sessionId', 'session_id'],
            PartyJoinRequestEntity::class => ['sessionId', 'session_id'],
        ]);
    }

    public function testInsertOrDeleteOnlyChildrenAreMappedReadOnly(): void
    {
        foreach ([PartyInvitationEntity::class, PartyBarEntity::class, PartyJoinRequestEntity::class, PartyRoomMemberEntity::class] as $entity) {
            self::assertTrue($this->manager->getClassMetadata($entity)->isReadOnly, $entity);
        }
    }

    public function testDeclaredForeignKeysMatchTheCatalog(): void
    {
        $mapped = (new SchemaTool($this->manager))->getSchemaFromMetadata($this->manager->getMetadataFactory()->getAllMetadata());
        $catalog = $this->manager->getConnection()->createSchemaManager();

        $declared = [];
        $introspected = [];
        foreach (self::TABLES as $table) {
            // The ORM names an association's key itself, so the mapped keys compare by definition.
            foreach ($mapped->getTable($table)->getForeignKeys() as $key) {
                $declared[] = [$table, ...$key->getLocalColumns(), $key->getForeignTableName(), $key->onDelete()];
            }
            foreach ($catalog->introspectTable($table)->getForeignKeys() as $key) {
                $introspected[$key->getName()] = [$table, ...$key->getLocalColumns(), $key->getForeignTableName(), $key->onDelete()];
            }
        }
        ksort($introspected);
        $expected = array_values(self::FOREIGN_KEYS);
        sort($expected);
        sort($declared);

        self::assertSame(self::FOREIGN_KEYS, $introspected);
        self::assertSame($expected, $declared);
    }

    public function testSchemaComparisonIsCleanForPartyTables(): void
    {
        $this->assertSchemaComparisonIsClean(self::TABLES);
    }

    public function testInvitationTableHasItsColumnsNamedKeysAndIndexes(): void
    {
        $connection = $this->manager->getConnection();

        self::assertSame([
            ['id', 'uuid', 'NO', null],
            ['session_id', 'uuid', 'NO', null],
            ['user_id', 'uuid', 'NO', null],
            ['created_at', 'timestamp with time zone', 'NO', null],
            ['declined_at', 'timestamp with time zone', 'YES', null],
        ], $connection->fetchAllNumeric(<<<'SQL'
            SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = 'party_invitations'
             ORDER BY ordinal_position
            SQL));
        self::assertSame([
            'idx_party_invitations_session_id' => 'CREATE INDEX idx_party_invitations_session_id ON public.party_invitations USING btree (session_id)',
            'party_invitations_pkey' => 'CREATE UNIQUE INDEX party_invitations_pkey ON public.party_invitations USING btree (id)',
            'uniq_party_invitations_user_id_session_id' => 'CREATE UNIQUE INDEX uniq_party_invitations_user_id_session_id ON public.party_invitations USING btree (user_id, session_id)',
        ], $this->indexes('party_invitations'));
    }

    public function testParticipantsAllowOneLiveParticipationPerUserAcrossParties(): void
    {
        self::assertSame([
            'idx_party_participants_session_id' => 'CREATE INDEX idx_party_participants_session_id ON public.party_participants USING btree (session_id)',
            'party_participants_pkey' => 'CREATE UNIQUE INDEX party_participants_pkey ON public.party_participants USING btree (id)',
            'uniq_party_participants_live' => 'CREATE UNIQUE INDEX uniq_party_participants_live ON public.party_participants USING btree (user_id) WHERE (left_at IS NULL)',
            'uniq_party_participants_public_id' => 'CREATE UNIQUE INDEX uniq_party_participants_public_id ON public.party_participants USING btree (public_id)',
            'uniq_party_participants_user_id_session_id' => 'CREATE UNIQUE INDEX uniq_party_participants_user_id_session_id ON public.party_participants USING btree (user_id, session_id)',
        ], $this->indexes('party_participants'));
    }

    public function testTheQueueIsReadInPositionOrderThroughItsPartyIndex(): void
    {
        self::assertSame([
            'idx_party_items_added_by' => 'CREATE INDEX idx_party_items_added_by ON public.party_items USING btree (added_by)',
            'idx_party_items_session_id_position' => 'CREATE INDEX idx_party_items_session_id_position ON public.party_items USING btree (session_id, "position")',
            'idx_party_items_song_id' => 'CREATE INDEX idx_party_items_song_id ON public.party_items USING btree (song_id)',
            'idx_party_items_video_id' => 'CREATE INDEX idx_party_items_video_id ON public.party_items USING btree (video_id)',
            'party_items_pkey' => 'CREATE UNIQUE INDEX party_items_pkey ON public.party_items USING btree (id)',
            'uniq_party_items_public_id' => 'CREATE UNIQUE INDEX uniq_party_items_public_id ON public.party_items USING btree (public_id)',
        ], $this->indexes('party_items'));
    }

    public function testAPartysKindAndTimelineRoundTrip(): void
    {
        $host = $this->createUser();
        $sessions = new SyncedPartySessionRepository($this->manager);
        $session = SyncedPartySession::create($host, PartyKind::WatchParty, 4);
        $sessions->save($session);
        $item = PartyItem::queue($session, MediaKind::Video, $this->createVideo(), $host, 0);
        (new PartyItemRepository($this->manager))->save($item);
        $at = new \DateTimeImmutable('2026-12-12T12:00:00.123456+00:00');
        $session->cue($item, $at);
        $session->play($at->modify('+1 second'), 42.25);
        $session->advanceRevision();
        $session->advanceRevision();
        $session->shareControl(true);
        $session->setWaitForEveryone(true);
        $session->scheduleStateDeadline(DeadlineKind::Hold, $at->modify('+31 seconds'));
        $session->scheduleDeadline($at->modify('+30 seconds'));
        $sessions->save($session);
        $this->manager->clear();

        $loaded = $sessions->findByUuid($session->getId());

        self::assertNotNull($loaded);
        self::assertSame(PartyKind::WatchParty, $loaded->getKind());
        self::assertTrue($loaded->isHostedBy($host));
        self::assertSame(4, $loaded->getMaxMembers());
        self::assertTrue($item->getId()->equals($loaded->getCurrentItemId()));
        self::assertSame(PlaybackState::Playing, $loaded->getPlaybackState());
        self::assertSame(42.25, $loaded->getAnchorPosition());
        self::assertSame('2026-12-12T12:00:01.123456+00:00', self::utc($loaded->getAnchorAt()), 'The anchor instant keeps its microseconds.');
        self::assertSame(2, $loaded->getRevision());
        self::assertTrue($loaded->isControlShared());
        self::assertTrue($loaded->waitsForEveryone());
        self::assertSame(DeadlineKind::Hold, $loaded->getStateDeadlineKind());
        self::assertSame('2026-12-12T12:00:31.123456+00:00', self::utc($loaded->getStateDeadlineAt()));
        self::assertSame('2026-12-12T12:00:30.123456+00:00', self::utc($loaded->getDeadlineAt()));
        self::assertTrue($loaded->isActive());
    }

    public function testAParticipationsFollowingAndSyncStateRoundTrip(): void
    {
        $guest = $this->createUser();
        $session = $this->savedSession($this->createUser())->getId();
        $participants = new PartyParticipantRepository($this->manager);
        $at = new \DateTimeImmutable('2026-12-12T12:00:00.250000+00:00');
        $participant = PartyParticipant::join($guest, $session, $at);
        $participant->followOn('living-room-tv', $at->modify('+2 seconds'));
        $participant->recordSync(SyncHealth::CatchingUp, 42.5, -0.75);
        $participant->markItemLoaded();
        $participant->spendHold();
        $participant->stepOut();
        $participants->save($participant);
        $this->manager->clear();

        $loaded = $participants->findByUserAndSession($guest, $session);

        self::assertNotNull($loaded);
        self::assertSame('living-room-tv', $loaded->getFollowDevice());
        self::assertSame('2026-12-12T12:01:02.250000+00:00', self::utc($loaded->getLeaseExpiresAt()), 'The lease runs a minute from the follow.');
        self::assertSame(MemberState::SteppedOut, $loaded->getMemberState());
        self::assertSame(SyncHealth::CatchingUp, $loaded->getSyncHealth());
        self::assertSame(42.5, $loaded->getReportedPosition());
        self::assertSame(-0.75, $loaded->getReportedDrift());
        self::assertTrue($loaded->hasLoadedItem());
        self::assertTrue($loaded->hasSpentHold());
    }

    public function testAnItemKeepsItsPublicIdAndTwoItemsCannotShareOne(): void
    {
        $host = $this->createUser();
        $session = $this->savedSession($host);
        $items = new PartyItemRepository($this->manager);
        $item = PartyItem::queue($session, MediaKind::Video, $this->createVideo(), $host, 0);
        $other = PartyItem::queue($session, MediaKind::Video, $this->createVideo(), $host, 1);
        $items->save($item);
        $items->save($other);
        $this->manager->clear();

        self::assertSame(
            [$item->getPublicId()->toString(), $other->getPublicId()->toString()],
            array_map(static fn (PartyItem $stored): string => $stored->getPublicId()->toString(), $items->findBySession($session->getId())),
        );

        $this->expectException(UniqueConstraintViolationException::class);
        $this->manager->getConnection()->executeStatement(
            'UPDATE party_items SET public_id = :publicId WHERE id = :id',
            ['publicId' => $item->getPublicId()->toString(), 'id' => $other->getId()->toString()],
        );
    }

    public function testACommandReceiptIsReadBackAndGoesWithItsParty(): void
    {
        $host = $this->createUser();
        $session = $this->savedSession($host);
        $receipts = new PartyCommandReceipts($this->manager);
        $request = Uuid::v4();

        self::assertNull($receipts->revisionOf($session->getId(), $request));
        $receipts->record($session->getId(), $request, 7, new \DateTimeImmutable('2026-12-12T12:00:00+00:00'));
        $this->manager->clear();

        self::assertSame(7, $receipts->revisionOf($session->getId(), $request));
        self::assertNull($receipts->revisionOf($session->getId(), Uuid::v4()), 'A receipt answers for its own request ID only.');
        self::assertNull($receipts->revisionOf($this->savedSession($host)->getId(), $request), 'A receipt answers for its own party only.');

        $this->manager->getConnection()->executeStatement('DELETE FROM party_sessions WHERE id = :id', ['id' => $session->getId()->toString()]);
        self::assertSame(0, (int) $this->manager->getConnection()->fetchOne('SELECT count(*) FROM party_command_receipts WHERE session_id = :id', ['id' => $session->getId()->toString()]));
    }

    public function testAQueuedItemRoundTripsAndTheQueueIsListedInPositionOrder(): void
    {
        $host = $this->createUser();
        $session = $this->savedSession($host);
        $items = new PartyItemRepository($this->manager);
        $second = PartyItem::queue($session, MediaKind::Video, $this->createVideo(), $host, 2);
        $video = $this->createVideo();
        $first = PartyItem::queue($session, MediaKind::Video, $video, $host, 1);
        $items->save($second);
        $items->save($first);
        $this->manager->clear();

        $queue = $items->findBySession($session->getId());

        self::assertSame(
            [$first->getId()->toString(), $second->getId()->toString()],
            array_map(static fn (PartyItem $item): string => $item->getId()->toString(), $queue),
        );
        self::assertSame(MediaKind::Video, $queue[0]->getMediaKind());
        self::assertTrue($video->equals($queue[0]->getMediaId()));
        self::assertTrue($host->equals($queue[0]->getAddedBy()));
    }

    public function testAnItemMayReferOnlyToMediaOfItsOwnKind(): void
    {
        $host = $this->createUser();
        $session = $this->savedSession($host);

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('chk_party_items_media');

        $this->manager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO party_items (id, public_id, session_id, position, media_kind, video_id, song_id, state, added_by, added_at, title)
                VALUES (:id, :publicId, :session, 0, 'song', :video, NULL, 'queued', :host, now(), 'Mismatched')
                SQL,
            ['id' => Uuid::generate()->toString(), 'publicId' => (new PublicId())->toString(), 'session' => $session->getId()->toString(), 'video' => $this->createVideo()->toString(), 'host' => $host->toString()],
        );
    }

    public function testLeavingKeepsTheParticipationAndJoiningAgainResumesTheSameRow(): void
    {
        $guest = $this->createUser();
        $session = $this->savedSession($this->createUser())->getId();
        $members = $this->memberPort();
        $joined = $members->join($guest, $session);
        $this->manager->clear();

        self::assertTrue($members->leave($guest, $session, LeaveReason::Left));
        $this->manager->clear();

        $left = $members->findByUserAndSession($guest, $session);
        self::assertNotNull($left);
        self::assertTrue($joined->getId()->equals($left->getId()));
        self::assertNotNull($left->getLeftAt());
        self::assertSame(LeaveReason::Left, $left->getLeaveReason());
        self::assertFalse($members->isMember($guest, $session));
        self::assertSame(0, $members->countLiveBySession($session));
        self::assertFalse($members->leave($guest, $session, LeaveReason::Left), 'A participation that has ended cannot end again.');

        $rejoined = $members->join($guest, $session);
        $this->manager->clear();

        self::assertTrue($joined->getId()->equals($rejoined->getId()));
        self::assertSame(1, $this->countOwnedRows('party_participants', 'user_id', $guest));
        $stored = $members->findByUserAndSession($guest, $session);
        self::assertNotNull($stored);
        self::assertNull($stored->getLeftAt());
        self::assertNull($stored->getLeaveReason());
        self::assertTrue($members->isMember($guest, $session));
    }

    public function testAUserWhoLeftOnePartyMayTakePartInAnother(): void
    {
        $guest = $this->createUser();
        $first = $this->savedSession($this->createUser())->getId();
        $second = $this->savedSession($this->createUser())->getId();
        $members = $this->memberPort();
        $members->join($guest, $first);
        $members->leave($guest, $first, LeaveReason::Left);

        $members->join($guest, $second);

        self::assertTrue($members->isMember($guest, $second));
        self::assertSame(2, $this->countOwnedRows('party_participants', 'user_id', $guest));
    }

    public function testMembersOfAnEndedPartyStillBelongToItAndMayTakePartElsewhere(): void
    {
        $host = $this->createUser();
        $guest = $this->createUser();
        $leaver = $this->createUser();
        $session = $this->savedSession($host)->getId();
        $members = $this->memberPort();
        foreach ([$host, $guest, $leaver] as $user) {
            $members->join($user, $session);
        }
        $members->leave($leaver, $session, LeaveReason::Left);

        $members->leaveAll($session, LeaveReason::PartyEnded);
        $this->manager->clear();

        self::assertSame(0, $members->countLiveBySession($session));
        self::assertTrue($members->isMember($guest, $session));
        self::assertFalse($members->isMember($leaver, $session));
        self::assertSame(LeaveReason::Left, $members->findByUserAndSession($leaver, $session)?->getLeaveReason(), 'Ending the party leaves an earlier leave as it was.');
        self::assertEqualsCanonicalizing(
            [$host->toString(), $guest->toString()],
            array_map(static fn (PartyParticipant $member): string => $member->getUserId()->toString(), $members->findMembersBySession($session)),
        );

        $members->join($guest, $this->savedSession($this->createUser())->getId());

        self::assertTrue($members->leave($guest, $session, LeaveReason::Left));
        self::assertFalse($members->isMember($guest, $session));
    }

    public function testMembersAreListedInJoiningOrder(): void
    {
        [$host, $second, $first] = [$this->createUser(), $this->createUser(), $this->createUser()];
        $session = $this->savedSession($host)->getId();
        $members = $this->memberPort();
        foreach ([$host, $second, $first] as $user) {
            $members->join($user, $session);
        }
        // Neither the order of the rows nor that of their ids.
        $this->manager->getConnection()->executeStatement(
            "UPDATE party_participants SET joined_at = joined_at - INTERVAL '1 hour' WHERE user_id = :user",
            ['user' => $first->toString()],
        );
        $this->manager->clear();

        self::assertSame(
            [$first->toString(), $host->toString(), $second->toString()],
            array_map(static fn (PartyParticipant $member): string => $member->getUserId()->toString(), $members->findMembersBySession($session)),
        );
    }

    /** @return iterable<string, array{bool}> */
    public static function secondLiveParticipation(): iterable
    {
        yield 'in the same party' => [true];
        yield 'in another party' => [false];
    }

    #[DataProvider('secondLiveParticipation')]
    public function testASecondLiveParticipationOfAUserIsRefused(bool $sameParty): void
    {
        $guest = $this->createUser();
        $first = $this->savedSession($this->createUser())->getId();
        $second = $sameParty ? $first : $this->savedSession($this->createUser())->getId();
        $participants = new PartyParticipantRepository($this->manager);
        $participants->save(PartyParticipant::join($guest, $first));

        $this->expectException(UniqueConstraintViolationException::class);
        if (!$sameParty) {
            $this->expectExceptionMessage('uniq_party_participants_live');
        }

        $participants->save(PartyParticipant::join($guest, $second));
    }

    public function testDeletingAQueuedVideoLeavesTheItemUnavailableAndThePartyInPlace(): void
    {
        $host = $this->createUser();
        $session = $this->savedSession($host);
        $video = $this->createVideo();
        $items = new PartyItemRepository($this->manager);
        $item = PartyItem::queue($session, MediaKind::Video, $video, $host, 0);
        $items->save($item);
        $session->cue($item);
        (new SyncedPartySessionRepository($this->manager))->save($session);
        $this->manager->clear();

        $this->manager->getConnection()->executeStatement('DELETE FROM videos WHERE id = :id', ['id' => $video->toString()]);

        $queue = $items->findBySession($session->getId());
        self::assertCount(1, $queue);
        self::assertTrue($item->getId()->equals($queue[0]->getId()));
        self::assertNull($queue[0]->getMediaId());
        self::assertTrue($queue[0]->isUnavailable());
        $party = (new SyncedPartySessionRepository($this->manager))->findByUuid($session->getId());
        self::assertNotNull($party);
        self::assertTrue($item->getId()->equals($party->getCurrentItemId()));
    }

    public function testDeletingTheHostsAccountLeavesThePartyWithoutAHost(): void
    {
        $host = $this->createUser();
        $guest = $this->createUser();
        $session = $this->savedSession($host);
        $items = new PartyItemRepository($this->manager);
        $items->save(PartyItem::queue($session, MediaKind::Video, $this->createVideo(), $host, 0));
        $members = $this->memberPort();
        $members->join($host, $session->getId());
        $members->join($guest, $session->getId());
        $this->manager->clear();

        $this->deleteUser($host);

        $party = (new SyncedPartySessionRepository($this->manager))->findByUuid($session->getId());
        self::assertNotNull($party);
        self::assertNull($party->getHostUserId());
        self::assertNull($items->findBySession($session->getId())[0]->getAddedBy());
        self::assertSame(0, $this->countOwnedRows('party_participants', 'user_id', $host));
        self::assertTrue($members->isMember($guest, $session->getId()));
    }

    public function testDeletingAUserRemovesTheirOwnRowsAndKeepsTheParty(): void
    {
        $deleted = $this->createUser();
        $kept = $this->createUser();
        $session = $this->savedSession($this->createUser())->getId();
        $invitations = $this->invitationPort();
        $members = $this->memberPort();
        foreach ([$deleted, $kept] as $user) {
            $invitations->invite($user, $session);
            $members->join($user, $session);
        }
        (new PartyBarRepository($this->manager))->save(PartyBar::impose($deleted, $session, BarSource::RemovedByHost));
        (new PartyJoinRequestRepository($this->manager))->save(PartyJoinRequest::ask($deleted, $session, new \DateTimeImmutable()));
        $this->manager->clear();

        $this->deleteUser($deleted);

        foreach (['party_invitations', 'party_participants', 'party_bars', 'party_join_requests'] as $table) {
            self::assertSame(0, $this->countOwnedRows($table, 'user_id', $deleted), $table);
        }
        self::assertSame(1, $this->countOwnedRows('party_invitations', 'user_id', $kept));
        self::assertSame(1, $this->countOwnedRows('party_participants', 'user_id', $kept));
        self::assertSame(1, $this->countOwnedRows('party_sessions', 'id', $session));
    }

    public function testRemovingTwoPartiesWithLoadedChildrenLeavesLaterFlushesWorking(): void
    {
        $host = $this->createUser();
        $other = $this->createUser();
        $guests = [$this->createUser(), $this->createUser()];
        $sessions = new SyncedPartySessionRepository($this->manager);
        $items = new PartyItemRepository($this->manager);
        $members = $this->memberPort();
        $invitations = $this->invitationPort();
        $removed = [];
        foreach ([$host, $other] as $index => $owner) {
            $party = $this->savedSession($owner);
            $items->save(PartyItem::queue($party, MediaKind::Video, $this->createVideo(), $owner, 0));
            $members->join($guests[$index], $party->getId());
            $invitations->invite($guests[$index], $party->getId());
            $removed[] = $party;
        }
        // Every child stays managed while the database deletes its row with the party.
        foreach ($removed as $index => $party) {
            self::assertCount(1, $items->findBySession($party->getId()));
            self::assertCount(1, $members->findMembersBySession($party->getId()));
            self::assertNotNull($invitations->standing($guests[$index], $party->getId()));
        }

        foreach ($removed as $party) {
            $sessions->delete($party);
        }
        $this->createUser();

        foreach ($removed as $party) {
            foreach (['party_items', 'party_participants', 'party_invitations'] as $table) {
                self::assertSame(0, $this->countOwnedRows($table, 'session_id', $party->getId()), $table);
            }
        }
    }

    public function testABarAndAJoinRequestRoundTripAndAreDeleted(): void
    {
        $guest = $this->createUser();
        $session = $this->savedSession($this->createUser())->getId();
        $bars = new PartyBarRepository($this->manager);
        $requests = new PartyJoinRequestRepository($this->manager);
        $bar = PartyBar::impose($guest, $session, BarSource::DeclinedByHost);
        $request = PartyJoinRequest::ask($guest, $session, new \DateTimeImmutable());
        $bars->save($bar);
        $requests->save($request);
        $this->manager->clear();

        $storedBar = $bars->findByUserAndSession($guest, $session);
        $storedRequest = $requests->findByUserAndSession($guest, $session);
        self::assertNotNull($storedBar);
        self::assertNotNull($storedRequest);
        self::assertTrue($bar->getId()->equals($storedBar->getId()));
        self::assertSame(BarSource::DeclinedByHost, $storedBar->getSource());
        self::assertTrue($request->getId()->equals($storedRequest->getId()));

        $bars->delete($storedBar);
        $requests->delete($storedRequest);
        $this->manager->clear();

        self::assertNull($bars->findByUserAndSession($guest, $session));
        self::assertNull($requests->findByUserAndSession($guest, $session));
    }

    public function testAUserHasOnePendingJoinRequestPerParty(): void
    {
        $guest = $this->createUser();
        $session = $this->savedSession($this->createUser())->getId();
        $requests = new PartyJoinRequestRepository($this->manager);
        $requests->save(PartyJoinRequest::ask($guest, $session, new \DateTimeImmutable()));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('uniq_party_join_requests_user_id_session_id');

        $requests->save(PartyJoinRequest::ask($guest, $session, new \DateTimeImmutable()));
    }

    public function testAnInvitationIsFoundAfterAReloadAndDeleted(): void
    {
        $host = $this->createUser();
        $guest = $this->createUser();
        $invitations = new PartyInvitationRepository($this->manager);
        $session = $this->savedSession($host);
        $other = $this->savedSession($this->createUser());
        $issued = PartyInvitation::issue($guest, $session->getId());
        $invitations->save($issued);
        $this->manager->clear();

        $found = $invitations->findByUserAndSession($guest, $session->getId());
        self::assertNotNull($found);
        self::assertTrue($found->getId()->equals($issued->getId()));
        self::assertTrue($found->getUserId()->equals($guest));
        self::assertTrue($found->getSessionId()->equals($session->getId()));
        self::assertSame($issued->getCreatedAt()->format('U.u'), $found->getCreatedAt()->format('U.u'));
        self::assertNull($invitations->findByUserAndSession($host, $session->getId()));
        self::assertNull($invitations->findByUserAndSession($guest, $other->getId()));

        // An invitation never changes, so saving a stored one writes nothing.
        $invitations->save($found);
        self::assertSame(1, $this->countOwnedRows('party_invitations', 'session_id', $session->getId()));

        $invitations->delete($found);
        $this->manager->clear();

        self::assertNull($invitations->findByUserAndSession($guest, $session->getId()));
        self::assertSame(0, $this->countOwnedRows('party_invitations', 'session_id', $session->getId()));
    }

    public function testInvitingTwiceKeepsTheFirstInvitationAndItsCreationTime(): void
    {
        $guest = $this->createUser();
        $session = $this->savedSession($this->createUser())->getId();
        $port = $this->invitationPort();

        $port->invite($guest, $session);
        $this->manager->getConnection()->executeStatement(
            "UPDATE party_invitations SET created_at = TIMESTAMPTZ '2026-01-01 00:00:00.250000+00' WHERE session_id = :session",
            ['session' => $session->toString()],
        );
        $invitations = new PartyInvitationRepository($this->manager);
        $first = $invitations->findByUserAndSession($guest, $session);
        $this->manager->clear();

        self::assertFalse($port->invite($guest, $session));
        $this->manager->clear();

        $stored = $invitations->findByUserAndSession($guest, $session);
        self::assertNotNull($first);
        self::assertNotNull($stored);
        self::assertSame(1, $port->countBySession($session));
        self::assertTrue($stored->getId()->equals($first->getId()));
        self::assertTrue($stored->getUserId()->equals($guest));
        self::assertSame('2026-01-01T00:00:00.250000+00:00', self::utc($stored->getCreatedAt()));
    }

    public function testADeclineIsStoredOnceTakenBackAndGoneFromANewInvitation(): void
    {
        $guest = $this->createUser();
        $session = $this->savedSession($this->createUser())->getId();
        $port = $this->invitationPort();
        $invitations = new PartyInvitationRepository($this->manager);
        $port->invite($guest, $session);
        $issued = $invitations->findByUserAndSession($guest, $session);

        // The entity manager stays open throughout, so each read must see what the statement before it stored.
        $port->decline($guest, $session, new \DateTimeImmutable('2026-12-25T18:00:00.250000+00:00'));
        $port->decline($guest, $session, new \DateTimeImmutable('2026-12-25T19:00:00+00:00'));
        self::assertSame(InvitationStanding::Declined, $port->standing($guest, $session));
        self::assertSame('2026-12-25T18:00:00.250000+00:00', self::utc($invitations->findByUserAndSession($guest, $session)?->getDeclinedAt()));

        $port->reopen($guest, $session);
        self::assertSame(InvitationStanding::Open, $port->standing($guest, $session));
        self::assertTrue($invitations->findByUserAndSession($guest, $session)?->getId()->equals($issued?->getId()));

        $port->decline($guest, $session, new \DateTimeImmutable('2026-12-25T20:00:00+00:00'));
        self::assertTrue($port->invite($guest, $session));
        self::assertSame(InvitationStanding::Open, $port->standing($guest, $session));
        self::assertFalse($invitations->findByUserAndSession($guest, $session)?->getId()->equals($issued?->getId()));
        self::assertSame(1, $port->countBySession($session));
    }

    public function testDecliningWithoutAnInvitationStoresNothing(): void
    {
        $guest = $this->createUser();
        $session = $this->savedSession($this->createUser())->getId();
        $port = $this->invitationPort();

        $port->decline($guest, $session, new \DateTimeImmutable());
        $port->reopen($guest, $session);

        self::assertNull($port->standing($guest, $session));
        self::assertSame(0, $port->countBySession($session));
    }

    public function testRevokingDeletesTheInvitationAndReportsWhetherOneExisted(): void
    {
        $guest = $this->createUser();
        $bystander = $this->createUser();
        $session = $this->savedSession($this->createUser())->getId();
        $port = $this->invitationPort();
        $port->invite($guest, $session);
        $port->invite($bystander, $session);
        $this->manager->clear();

        self::assertSame(InvitationStanding::Open, $port->standing($guest, $session));
        self::assertTrue($port->revoke($guest, $session));
        self::assertNull($port->standing($guest, $session));
        self::assertFalse($port->revoke($guest, $session));
        self::assertSame(InvitationStanding::Open, $port->standing($bystander, $session));
        self::assertSame(0, $this->countOwnedRows('party_invitations', 'user_id', $guest));

        // A revoked user can be invited again.
        $port->invite($guest, $session);
        self::assertSame(InvitationStanding::Open, $port->standing($guest, $session));
    }

    public function testWhetherAUserIsInvitedIsReadFromTheStoredRow(): void
    {
        $guest = $this->createUser();
        $session = $this->savedSession($this->createUser())->getId();
        $port = $this->invitationPort();
        $port->invite($guest, $session);
        // The invitation stays loaded while its row is deleted behind it, as a cascade or another request would.
        self::assertSame(InvitationStanding::Open, $port->standing($guest, $session));
        $this->manager->getConnection()->executeStatement(
            'DELETE FROM party_invitations WHERE user_id = :user',
            ['user' => $guest->toString()],
        );

        self::assertNull($port->standing($guest, $session));
    }

    public function testInvitationsOfAPartyAreListedOldestFirstThenByIdentity(): void
    {
        $session = $this->savedSession($this->createUser())->getId();
        $elsewhere = $this->savedSession($this->createUser())->getId();
        $invitations = new PartyInvitationRepository($this->manager);
        $guests = [];
        // Saved newest first. The oldest has the highest identity, and of the two that share
        // a creation time the higher identity is saved first.
        foreach ([
            ['0199bf3c-8a00-7000-8000-000000000001', $session, '12:00:02.000000'],
            ['0199bf3c-8a00-7000-8000-000000000003', $session, '12:00:01.500000'],
            ['0199bf3c-8a00-7000-8000-000000000002', $session, '12:00:01.500000'],
            ['0199bf3c-8a00-7000-8000-000000000009', $session, '12:00:01.499999'],
            ['0199bf3c-8a00-7000-8000-000000000000', $elsewhere, '12:00:00.000000'],
        ] as [$id, $party, $time]) {
            $guest = $this->createUser();
            $guests[substr($id, -1)] = $this->publicIdOf($guest);
            $invitations->save(PartyInvitation::reconstitute(new PartyInvitationState(
                id: Uuid::fromString($id),
                userId: $guest,
                sessionId: $party,
                createdAt: new \DateTimeImmutable('2026-11-17 ' . $time . '+00:00'),
            )));
        }

        self::assertSame([$guests['9'], $guests['2'], $guests['3'], $guests['1']], array_map(
            static fn (PartyInvitationView $invitation): string => $invitation->userId->toString(),
            new PartyMembershipReads($this->manager->getConnection())->invitations($session),
        ));
    }

    public function testHostTransferRoundTrips(): void
    {
        $host = $this->createUser();
        $guest = $this->createUser();
        $sessions = new SyncedPartySessionRepository($this->manager);
        $session = $this->savedSession($host);
        $this->manager->clear();

        $loaded = $sessions->findByUuid($session->getId());
        self::assertNotNull($loaded);
        $loaded->transferHost($guest);
        $sessions->save($loaded);
        $this->manager->clear();

        $transferred = $sessions->findByUuid($session->getId());
        self::assertNotNull($transferred);
        self::assertTrue($transferred->isHostedBy($guest));
        self::assertFalse($transferred->isHostedBy($host));
    }

    public function testSavingAPartySessionAdvancesUpdatedAt(): void
    {
        $sessions = new SyncedPartySessionRepository($this->manager);
        $session = $this->savedSession($this->createUser());
        $connection = $this->manager->getConnection();
        $connection->executeStatement(
            "UPDATE party_sessions SET updated_at = TIMESTAMPTZ '2026-01-01 00:00:00+00' WHERE id = :id",
            ['id' => $session->getId()->toString()],
        );
        $this->manager->clear();

        $loaded = $sessions->findByUuid($session->getId());
        self::assertNotNull($loaded);
        self::assertSame('2026-01-01T00:00:00+00:00', $loaded->getUpdatedAt()->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));
        $before = new \DateTimeImmutable('-1 second');

        // An unchanged aggregate still records the save.
        $sessions->save($loaded);
        $this->manager->clear();

        $saved = $sessions->findByUuid($session->getId());
        self::assertNotNull($saved);
        self::assertGreaterThanOrEqual($before->getTimestamp(), $saved->getUpdatedAt()->getTimestamp());
    }

    /** @return iterable<string, array{string}> */
    public static function tables(): iterable
    {
        yield 'party_participants' => ['party_participants'];
        yield 'party_invitations' => ['party_invitations'];
        yield 'party_bars' => ['party_bars'];
        yield 'party_join_requests' => ['party_join_requests'];
        yield 'party_items' => ['party_items'];
    }

    /** @param 'party_participants'|'party_invitations'|'party_bars'|'party_join_requests'|'party_items' $table */
    #[DataProvider('tables')]
    public function testForeignKeyRejectsAnUnknownReference(string $table): void
    {
        $host = $this->createUser();
        $session = $this->savedSession($host);
        $unknown = Uuid::generate();

        $this->expectException(ForeignKeyConstraintViolationException::class);

        match ($table) {
            'party_participants' => (new PartyParticipantRepository($this->manager))->save(PartyParticipant::join($unknown, $session->getId())),
            'party_invitations' => (new PartyInvitationRepository($this->manager))->save(PartyInvitation::issue($unknown, $session->getId())),
            'party_bars' => (new PartyBarRepository($this->manager))->save(PartyBar::impose($unknown, $session->getId(), BarSource::RemovedByHost)),
            'party_join_requests' => (new PartyJoinRequestRepository($this->manager))->save(PartyJoinRequest::ask($unknown, $session->getId(), new \DateTimeImmutable())),
            'party_items' => (new PartyItemRepository($this->manager))->save(PartyItem::queue($session, MediaKind::Video, $unknown, $host, 0)),
        };
    }

    public function testAPartyNeedsAnExistingHost(): void
    {
        $this->expectException(ForeignKeyConstraintViolationException::class);

        (new SyncedPartySessionRepository($this->manager))->save(SyncedPartySession::create(Uuid::generate(), PartyKind::Jam));
    }

    private function savedSession(Uuid $host): SyncedPartySession
    {
        $session = SyncedPartySession::create($host, PartyKind::WatchParty);
        (new SyncedPartySessionRepository($this->manager))->save($session);

        return $session;
    }

    private function publicIdOf(Uuid $user): string
    {
        return (string) $this->manager->getConnection()->fetchOne('SELECT public_id FROM users WHERE id = :user', ['user' => $user->toString()]);
    }

    private function invitationPort(): PartyInvitationPortInterface
    {
        return new PartyInvitationService(new PartyInvitationRepository($this->manager));
    }

    private function memberPort(): PartyMemberPortInterface
    {
        return new PartyMemberService(new PartyParticipantRepository($this->manager));
    }

    private static function utc(?\DateTimeImmutable $instant): ?string
    {
        return $instant?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }

    /** @return array<string, string> index name => definition, as PostgreSQL reports it */
    private function indexes(string $table): array
    {
        return $this->manager->getConnection()->fetchAllKeyValue(
            <<<'SQL'
                SELECT indexname, indexdef FROM pg_indexes
                 WHERE schemaname = current_schema() AND tablename = :table
                 ORDER BY indexname COLLATE "C"
                SQL,
            ['table' => $table],
        );
    }
}

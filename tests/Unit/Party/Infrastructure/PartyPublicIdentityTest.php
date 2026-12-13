<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Infrastructure;

use App\Auth\Domain\Model\User;
use App\Catalog\Domain\Model\Video;
use App\Party\Application\Port\PartyMediaDurationPortInterface;
use App\Party\Domain\Model\PartyInvitation;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Model\SyncedPartySessionState;
use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\PartyPublicIdentity;
use App\Party\Interface\Resource\PartyInvitationResource;
use App\Party\Interface\Resource\PartyMemberResource;
use App\Party\Interface\Resource\PartySessionResource;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class PartyPublicIdentityTest extends TestCase
{
    private const string CURRENT_ITEM_FROM = 'FROM party_items item';

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-12T12:00:00.250000+00:00');
    }

    /**
     * Answers the one-statement users read with a public ID and a name for every asked ID.
     *
     * @return \Closure(string, array{ids: list<string>}): array<string, array{public_id: string, name: string}>
     */
    private static function anyUsers(): \Closure
    {
        return static fn (string $sql, array $parameters): array => array_fill_keys(
            $parameters['ids'],
            ['public_id' => (new PublicId())->toString(), 'name' => 'Member'],
        );
    }

    /** @param array<string, float> $durations catalogue lengths in seconds, by media ID */
    private static function identities(Connection $connection, array $durations = []): PartyPublicIdentity
    {
        return new PartyPublicIdentity(
            $connection,
            new class ($durations) implements PartyMediaDurationPortInterface {
                /** @param array<string, float> $durations */
                public function __construct(private readonly array $durations)
                {
                }

                public function duration(MediaKind $kind, Uuid $mediaId): ?float
                {
                    return $this->durations[$mediaId->toString()] ?? null;
                }
            },
        );
    }

    public function testPublicReferencesResolveToInternalCommandsAndNestedOutputContainsNoInternalIds(): void
    {
        $user = User::register(Email::fromString('host@baander.app'), 'hash', 'Host');
        $video = Video::create('/media/party.mp4', 'video-hash');
        $session = SyncedPartySession::create($user->getId(), PartyKind::WatchParty);
        $item = PartyItem::queue($session, MediaKind::Video, $video->getId(), $user->getId(), position: 0);
        $session->cue($item, $this->now->modify('-30 seconds'));
        $session->seek(40.0, $this->now->modify('-20 seconds'));
        $member = PartyParticipant::join($user->getId(), $session->getId());
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchAssociative')->willReturnCallback(static function (string $sql, array $parameters) use ($item, $video): array {
            self::assertStringContainsString(self::CURRENT_ITEM_FROM, $sql);
            self::assertSame(['item' => $item->getId()->toString()], $parameters);

            return [
                'public_id' => $item->getPublicId()->toString(),
                'media_kind' => 'video',
                'state' => 'queued',
                'media_id' => $video->getId()->toString(),
                'media_public_id' => $video->getPublicId()->toString(),
            ];
        });
        $rows = [
            'users' => [$user->getId()->toString(), $user->getPublicId()->toString()],
        ];
        $connection->expects($this->once())->method('fetchAllAssociativeIndexed')->willReturnCallback(static function (string $sql, array $parameters) use ($user): array {
            self::assertStringContainsString(' FROM users WHERE ', $sql);
            self::assertSame(['ids' => [$user->getId()->toString()]], $parameters);

            return [$user->getId()->toString() => ['public_id' => $user->getPublicId()->toString(), 'name' => 'Host']];
        });
        $connection->expects($this->exactly(2))->method('fetchOne')->willReturnCallback(static function (string $sql, array $parameters) use ($rows): string {
            foreach ($rows as $table => [$internalId, $publicId]) {
                if (str_contains($sql, ' FROM ' . $table . ' WHERE ')) {
                    if (str_starts_with($sql, 'SELECT public_id')) {
                        self::assertSame(['id' => $internalId], $parameters);

                        return $publicId;
                    }
                    self::assertSame(['publicId' => $publicId], $parameters);

                    return $internalId;
                }
            }
            throw new \LogicException('Unexpected identity query.');
        });
        $identities = self::identities($connection, durations: [$video->getId()->toString() => 5400.0]);

        self::assertEquals($user->getId(), $identities->userId($user->getPublicId()));
        $output = PartySessionResource::from($identities->session($session, $this->now));
        $output['members'] = [PartyMemberResource::from($identities->member($member, $session))];

        self::assertSame($session->getPublicId()->toString(), $output['publicId']);
        self::assertSame($user->getPublicId()->toString(), $output['hostUserId']);
        self::assertSame($video->getPublicId()->toString(), $output['videoId']);
        self::assertSame(40.0, $output['anchorPosition']);
        self::assertSame('2026-12-12T11:59:40.250+00:00', $output['anchorAt']);
        self::assertSame('2026-12-12T12:00:00.250+00:00', $output['serverTime']);
        self::assertSame([
            'publicId' => $item->getPublicId()->toString(),
            'mediaKind' => 'video',
            'mediaId' => $video->getPublicId()->toString(),
            'state' => 'queued',
            'duration' => 5400.0,
        ], $output['currentItem']);
        self::assertSame('following', $output['members'][0]['state']);
        self::assertArrayNotHasKey('transcodeJobId', $output);
        self::assertArrayNotHasKey('wallClockPosition', $output);
        self::assertSame($member->getPublicId()->toString(), $output['members'][0]['publicId']);
        self::assertSame($session->getPublicId()->toString(), $output['members'][0]['sessionId']);
        self::assertSame($user->getPublicId()->toString(), $output['members'][0]['userId']);
        self::assertSame('host', $output['members'][0]['role']);
        self::assertSame('Host', $output['members'][0]['displayName']);
        $json = json_encode($output, JSON_THROW_ON_ERROR);
        foreach ([$user->getId(), $video->getId(), $session->getId(), $item->getId(), $member->getId()] as $id) {
            self::assertStringNotContainsString($id->toString(), $json);
        }
    }

    public function testAMembersRoleIsTheRoleTheyHoldInTheParty(): void
    {
        $host = Uuid::generate();
        $guest = Uuid::generate();
        $session = SyncedPartySession::create($host, PartyKind::WatchParty);
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociativeIndexed')->willReturnCallback(self::anyUsers());
        $identities = self::identities($connection);
        $hostMember = PartyParticipant::join($host, $session->getId());
        $guestMember = PartyParticipant::join($guest, $session->getId());

        self::assertSame(MemberRole::Host, $identities->member($hostMember, $session)->role);
        self::assertSame(MemberRole::Member, $identities->member($guestMember, $session)->role);

        $session->transferHost($guest);

        self::assertSame(MemberRole::Member, $identities->member($hostMember, $session)->role);
        self::assertSame(MemberRole::Host, $identities->member($guestMember, $session)->role);
    }

    public function testAPartyWithoutACurrentItemHasNoVideoAndReadsNoQueue(): void
    {
        $user = User::register(Email::fromString('host@baander.app'), 'hash', 'Host');
        $session = SyncedPartySession::create($user->getId(), PartyKind::WatchParty);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchOne')
            ->with('SELECT public_id FROM users WHERE id = :id', ['id' => $user->getId()->toString()])
            ->willReturn($user->getPublicId()->toString());
        $connection->expects($this->never())->method('fetchAssociative');
        $identities = self::identities($connection);

        $output = PartySessionResource::from($identities->session($session, $this->now));

        self::assertSame($user->getPublicId()->toString(), $output['hostUserId']);
        self::assertNull($output['videoId']);
        self::assertNull($output['currentItem']);
    }

    public function testACurrentItemWhoseVideoIsGoneHasNoVideo(): void
    {
        $user = User::register(Email::fromString('host@baander.app'), 'hash', 'Host');
        $session = SyncedPartySession::create($user->getId(), PartyKind::WatchParty);
        $item = PartyItem::queue($session, MediaKind::Video, Uuid::generate(), $user->getId(), position: 0);
        $session->cue($item, $this->now);
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($user->getPublicId()->toString());
        // The item's foreign key cleared its video reference when the video went.
        $connection->method('fetchAssociative')->willReturn([
            'public_id' => $item->getPublicId()->toString(),
            'media_kind' => 'video',
            'state' => 'queued',
            'media_id' => null,
            'media_public_id' => null,
        ]);
        $identities = self::identities($connection);

        $output = PartySessionResource::from($identities->session($session, $this->now));

        self::assertNull($output['videoId']);
        self::assertIsArray($output['currentItem'], 'The item stays in the queue without its media.');
        self::assertNull($output['currentItem']['mediaId']);
        self::assertNull($output['currentItem']['duration']);
    }

    public function testAPartyWhoseHostIsGoneHasNoHostAndLooksUpNoUser(): void
    {
        $session = SyncedPartySession::reconstitute(new SyncedPartySessionState(
            id: Uuid::generate(),
            publicId: new PublicId(),
            kind: PartyKind::WatchParty,
            hostUserId: null,
            maxMembers: 10,
        ));
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $identities = self::identities($connection);

        $output = PartySessionResource::from($identities->session($session, $this->now));

        self::assertNull($output['hostUserId']);
        self::assertNull($output['videoId']);
    }

    public function testInvitationsResolveTheirUsersInOneLookupAndProjectNoInternalIds(): void
    {
        $sessionId = new Uuid();
        $invitations = [
            PartyInvitation::issue(new Uuid(), $sessionId),
            PartyInvitation::issue(new Uuid(), $sessionId),
            PartyInvitation::issue(new Uuid(), $sessionId),
        ];
        $userIds = array_map(static fn (PartyInvitation $invitation): string => $invitation->getUserId()->toString(), $invitations);
        $publicIds = array_combine($userIds, [(new PublicId())->toString(), (new PublicId())->toString(), (new PublicId())->toString()]);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->once())->method('fetchAllAssociativeIndexed')->willReturnCallback(
            static function (string $sql, array $parameters) use ($userIds, $publicIds): array {
                self::assertStringContainsString(' FROM users WHERE ', $sql);
                self::assertSame(['ids' => $userIds], $parameters);

                // The database returns the rows in no particular order.
                return array_reverse(array_map(static fn (string $publicId): array => ['public_id' => $publicId, 'name' => 'Invitee'], $publicIds), true);
            },
        );
        $identities = self::identities($connection);

        $output = PartyInvitationResource::collection($identities->invitations($invitations));

        self::assertSame(
            array_map(
                static fn (PartyInvitation $invitation): array => [
                    'userId' => $publicIds[$invitation->getUserId()->toString()],
                    'invitedAt' => $invitation->getCreatedAt()->format(\DateTimeInterface::ATOM),
                ],
                $invitations,
            ),
            $output,
        );
        $json = json_encode($output, JSON_THROW_ON_ERROR);
        foreach ($invitations as $invitation) {
            self::assertStringNotContainsString($invitation->getUserId()->toString(), $json);
            self::assertStringNotContainsString($invitation->getId()->toString(), $json);
        }
        self::assertStringNotContainsString($sessionId->toString(), $json);
    }

    public function testMembersResolveTheirUsersAndNamesInOneLookupWithTheirRolesInTheParty(): void
    {
        $host = new Uuid();
        $session = SyncedPartySession::create($host, PartyKind::WatchParty);
        $participants = [
            PartyParticipant::join(new Uuid(), $session->getId()),
            PartyParticipant::join($host, $session->getId()),
        ];
        $participants[0]->followOn('guest-phone', $this->now);
        $participants[1]->followOn('host-tv', $this->now);
        $userIds = array_map(static fn (PartyParticipant $participant): string => $participant->getUserId()->toString(), $participants);
        $users = array_combine($userIds, [
            ['public_id' => (new PublicId())->toString(), 'name' => 'Åse Lindqvist'],
            ['public_id' => (new PublicId())->toString(), 'name' => 'Signe Holm'],
        ]);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->once())->method('fetchAllAssociativeIndexed')->willReturnCallback(
            static function (string $sql, array $parameters) use ($userIds, $users): array {
                self::assertStringContainsString(' FROM users WHERE ', $sql);
                self::assertSame(['ids' => $userIds], $parameters);

                // The database returns the rows in no particular order.
                return array_reverse($users, true);
            },
        );
        $identities = self::identities($connection);

        $views = $identities->members($participants, $session, viewer: $host);

        self::assertSame([MemberRole::Member, MemberRole::Host], array_column($views, 'role'));
        self::assertSame(['Åse Lindqvist', 'Signe Holm'], array_column($views, 'displayName'));
        self::assertSame([null, 'host-tv'], array_map(static fn ($view): ?string => $view->followDevice(), $views), 'A member sees the device that plays the party for them and no other member\'s.');
        self::assertSame(
            array_column($users, 'public_id'),
            array_map(static fn ($view): string => $view->userId->toString(), $views),
        );
        self::assertSame(
            [$session->getPublicId()->toString(), $session->getPublicId()->toString()],
            array_map(static fn ($view): string => $view->sessionId->toString(), $views),
        );
    }

    public function testTheWholePartyReadsItsQueueInOneStatementInQueueOrder(): void
    {
        $host = new Uuid();
        $session = SyncedPartySession::create($host, PartyKind::WatchParty);
        $adder = new PublicId();
        $rows = [
            ['public_id' => (new PublicId())->toString(), 'media_kind' => 'video', 'state' => 'played', 'title' => 'First', 'subtitle' => null, 'added_by_name' => 'Host', 'media_public_id' => (new PublicId())->toString(), 'added_by_public_id' => $adder->toString()],
            ['public_id' => (new PublicId())->toString(), 'media_kind' => 'video', 'state' => 'skipped', 'title' => 'Gone', 'subtitle' => 'Show', 'added_by_name' => 'Left', 'media_public_id' => null, 'added_by_public_id' => null],
        ];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociativeIndexed')->willReturnCallback(self::anyUsers());
        $connection->method('fetchOne')->willReturn((new PublicId())->toString());
        $connection->expects($this->once())->method('fetchAllAssociative')->willReturnCallback(static function (string $sql, array $parameters) use ($rows, $session): array {
            self::assertStringContainsString('FROM party_items item', $sql);
            self::assertStringContainsString('ORDER BY item.position, item.id', $sql);
            self::assertSame(['session' => $session->getId()->toString()], $parameters);

            return $rows;
        });

        $output = PartySessionResource::from(self::identities($connection)->session($session, $this->now, [PartyParticipant::join($host, $session->getId())]));

        self::assertSame([
            ['publicId' => $rows[0]['public_id'], 'mediaKind' => 'video', 'mediaId' => $rows[0]['media_public_id'], 'state' => 'played', 'title' => 'First', 'subtitle' => null, 'addedBy' => $adder->toString(), 'addedByName' => 'Host'],
            ['publicId' => $rows[1]['public_id'], 'mediaKind' => 'video', 'mediaId' => null, 'state' => 'skipped', 'title' => 'Gone', 'subtitle' => 'Show', 'addedBy' => null, 'addedByName' => 'Left'],
        ], $output['queue']);
    }

    public function testARecapHoldsThePlayedAndSkippedItemsInQueueOrder(): void
    {
        $session = SyncedPartySession::create(new Uuid(), PartyKind::Jam);
        $row = static fn (string $state, string $title): array => ['public_id' => (new PublicId())->toString(), 'media_kind' => 'song', 'state' => $state, 'title' => $title, 'subtitle' => null, 'added_by_name' => 'Host', 'media_public_id' => (new PublicId())->toString(), 'added_by_public_id' => null];
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchAllAssociative')->willReturn([
            $row('played', 'First'),
            $row('skipped', 'Second'),
            $row('queued', 'Current'),
            $row('queued', 'Waiting'),
        ]);

        $items = self::identities($connection)->recapItems($session);

        self::assertSame(['First', 'Second'], array_column($items, 'title'));
        self::assertSame([ItemState::Played, ItemState::Skipped], array_column($items, 'state'));
    }

    public function testAListedPartyReadsNoQueue(): void
    {
        $session = SyncedPartySession::create(new Uuid(), PartyKind::WatchParty);
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn((new PublicId())->toString());
        $connection->expects($this->never())->method('fetchAllAssociative');

        self::assertArrayNotHasKey('queue', PartySessionResource::from(self::identities($connection)->session($session, $this->now)));
    }

    public function testNoInvitationsNeedNoLookup(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method($this->anything());
        $identities = self::identities($connection);

        self::assertSame([], $identities->invitations([]));
    }
}

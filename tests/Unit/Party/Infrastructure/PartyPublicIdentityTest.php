<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Infrastructure;

use App\Auth\Domain\Model\User;
use App\Catalog\Domain\Model\Video;
use App\Party\Application\Exception\PartyMediaNotFoundException;
use App\Party\Application\Port\PartyMediaAccessPortInterface;
use App\Party\Domain\Model\PartyInvitation;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Model\SyncedPartySessionState;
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
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class PartyPublicIdentityTest extends TestCase
{
    private const string CURRENT_VIDEO_SQL = 'SELECT video.public_id FROM party_items item JOIN videos video ON video.id = item.video_id WHERE item.id = :item';

    public function testPublicReferencesResolveToInternalCommandsAndNestedOutputContainsNoInternalIds(): void
    {
        $user = User::register(Email::fromString('host@baander.app'), 'hash', 'Host');
        $video = Video::create('/media/party.mp4', 'video-hash');
        $session = SyncedPartySession::create($user->getId(), PartyKind::WatchParty);
        $item = PartyItem::queue($session, MediaKind::Video, $video->getId(), $user->getId(), position: 0);
        $session->cue($item);
        $session->seekTo(40.0);
        $member = PartyParticipant::join($user->getId(), $session->getId());
        $connection = $this->createMock(Connection::class);
        $rows = [
            'users' => [$user->getId()->toString(), $user->getPublicId()->toString()],
            'videos' => [$video->getId()->toString(), $video->getPublicId()->toString()],
        ];
        $connection->expects($this->exactly(5))->method('fetchOne')->willReturnCallback(static function (string $sql, array $parameters) use ($rows, $item, $video): string {
            if ($sql === self::CURRENT_VIDEO_SQL) {
                self::assertSame(['item' => $item->getId()->toString()], $parameters);

                return $video->getPublicId()->toString();
            }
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
        $identities = new PartyPublicIdentity($connection, $this->createStub(PartyMediaAccessPortInterface::class));

        self::assertEquals($video->getId(), $identities->videoId($video->getPublicId()));
        self::assertEquals($user->getId(), $identities->userId($user->getPublicId()));
        $output = PartySessionResource::from($identities->session($session));
        $output['members'] = [PartyMemberResource::from($identities->member($member, $session))];

        self::assertSame($session->getPublicId()->toString(), $output['publicId']);
        self::assertSame($user->getPublicId()->toString(), $output['hostUserId']);
        self::assertSame($video->getPublicId()->toString(), $output['videoId']);
        self::assertSame(40.0, $output['anchorPosition']);
        self::assertArrayNotHasKey('transcodeJobId', $output);
        self::assertArrayNotHasKey('wallClockPosition', $output);
        self::assertSame($member->getPublicId()->toString(), $output['members'][0]['publicId']);
        self::assertSame($session->getPublicId()->toString(), $output['members'][0]['sessionId']);
        self::assertSame($user->getPublicId()->toString(), $output['members'][0]['userId']);
        self::assertSame('host', $output['members'][0]['role']);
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
        $connection->method('fetchOne')->willReturn((new PublicId())->toString());
        $identities = new PartyPublicIdentity($connection, $this->createStub(PartyMediaAccessPortInterface::class));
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
        $identities = new PartyPublicIdentity($connection, $this->createStub(PartyMediaAccessPortInterface::class));

        $output = PartySessionResource::from($identities->session($session));

        self::assertSame($user->getPublicId()->toString(), $output['hostUserId']);
        self::assertNull($output['videoId']);
    }

    public function testACurrentItemWhoseVideoIsGoneHasNoVideo(): void
    {
        $user = User::register(Email::fromString('host@baander.app'), 'hash', 'Host');
        $session = SyncedPartySession::create($user->getId(), PartyKind::WatchParty);
        $item = PartyItem::queue($session, MediaKind::Video, Uuid::generate(), $user->getId(), position: 0);
        $session->cue($item);
        $connection = $this->createStub(Connection::class);
        // The join finds no video row once the item's reference was cleared by its foreign key.
        $connection->method('fetchOne')->willReturnCallback(
            static fn (string $sql): string|false => $sql === self::CURRENT_VIDEO_SQL ? false : $user->getPublicId()->toString(),
        );
        $identities = new PartyPublicIdentity($connection, $this->createStub(PartyMediaAccessPortInterface::class));

        self::assertNull(PartySessionResource::from($identities->session($session))['videoId']);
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
        $identities = new PartyPublicIdentity($connection, $this->createStub(PartyMediaAccessPortInterface::class));

        $output = PartySessionResource::from($identities->session($session));

        self::assertNull($output['hostUserId']);
        self::assertNull($output['videoId']);
    }

    public function testPublicVideoResolutionChecksPlaybackScope(): void
    {
        $video = Video::create('/media/party.mp4', 'video-hash');
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchOne')
            ->with('SELECT id FROM videos WHERE public_id = :publicId', ['publicId' => $video->getPublicId()->toString()])
            ->willReturn($video->getId()->toString());
        $access = $this->createMock(PartyMediaAccessPortInterface::class);
        $access->expects($this->once())->method('assertCanPlay')->with($video->getId())
            ->willThrowException(PartyMediaNotFoundException::video());
        $this->expectException(PartyMediaNotFoundException::class);

        (new PartyPublicIdentity($connection, $access))->videoId($video->getPublicId());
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
        $connection->expects($this->once())->method('fetchAllKeyValue')->willReturnCallback(
            static function (string $sql, array $parameters) use ($userIds, $publicIds): array {
                self::assertStringContainsString(' FROM users WHERE ', $sql);
                self::assertSame(['ids' => $userIds], $parameters);

                // The database returns the rows in no particular order.
                return array_reverse($publicIds, true);
            },
        );
        $identities = new PartyPublicIdentity($connection, $this->createStub(PartyMediaAccessPortInterface::class));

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

    public function testMembersResolveTheirUsersInOneLookupWithTheirRolesInTheParty(): void
    {
        $host = new Uuid();
        $session = SyncedPartySession::create($host, PartyKind::WatchParty);
        $participants = [
            PartyParticipant::join(new Uuid(), $session->getId()),
            PartyParticipant::join($host, $session->getId()),
        ];
        $userIds = array_map(static fn (PartyParticipant $participant): string => $participant->getUserId()->toString(), $participants);
        $publicIds = array_combine($userIds, [(new PublicId())->toString(), (new PublicId())->toString()]);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->once())->method('fetchAllKeyValue')->willReturnCallback(
            static function (string $sql, array $parameters) use ($userIds, $publicIds): array {
                self::assertStringContainsString(' FROM users WHERE ', $sql);
                self::assertSame(['ids' => $userIds], $parameters);

                // The database returns the rows in no particular order.
                return array_reverse($publicIds, true);
            },
        );
        $identities = new PartyPublicIdentity($connection, $this->createStub(PartyMediaAccessPortInterface::class));

        $views = $identities->members($participants, $session);

        self::assertSame([MemberRole::Member, MemberRole::Host], array_column($views, 'role'));
        self::assertSame(
            [$publicIds[$userIds[0]], $publicIds[$userIds[1]]],
            array_map(static fn ($view): string => $view->userId->toString(), $views),
        );
        self::assertSame(
            [$session->getPublicId()->toString(), $session->getPublicId()->toString()],
            array_map(static fn ($view): string => $view->sessionId->toString(), $views),
        );
    }

    public function testNoInvitationsNeedNoLookup(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method($this->anything());
        $identities = new PartyPublicIdentity($connection, $this->createStub(PartyMediaAccessPortInterface::class));

        self::assertSame([], $identities->invitations([]));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\DTO\PartyMediaType;
use App\Party\Application\DTO\PartyMemberView;
use App\Party\Application\DTO\PartyMembership;
use App\Party\Application\DTO\PartySessionView;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Port\PartyClockPortInterface;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyMembershipReadPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Port\PartyUserLockPortInterface;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyLinkPreviews;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Repository\PartyBarRepositoryInterface;
use App\Party\Domain\Repository\PartyJoinRequestRepositoryInterface;
use App\Party\Domain\Repository\PartyRoomMemberRepositoryInterface;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Interface\Controller\PartySessionController;
use App\Party\Interface\Request\CreatePartySessionRequest;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Application\PartySettings;
use App\Tests\Unit\Party\Application\PartyTurns;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Controller\UserValueResolver;
use Symfony\Component\Translation\Translator;

final class PartySessionControllerTest extends TestCase
{
    private MessageBusInterface&MockObject $commandBus;
    private PartySessionPortInterface&Stub $sessionPort;
    private PartyMemberPortInterface&Stub $memberPort;
    private PartySessionController $controller;
    private PartyPublicIdentityPortInterface&Stub $identities;
    private PublicId $hostPublicId;
    private PublicId $videoPublicId;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->commandBus = $this->createMock(MessageBusInterface::class);
        $this->sessionPort = $this->createStub(PartySessionPortInterface::class);
        $this->memberPort = $this->createStub(PartyMemberPortInterface::class);

        $this->hostPublicId = new PublicId();
        $this->videoPublicId = new PublicId();
        $this->identities = $this->createStub(PartyPublicIdentityPortInterface::class);
        $view = fn (PartyParticipant $participant, SyncedPartySession $session): PartyMemberView => new PartyMemberView(
            $participant,
            $session->roleOf($participant->getUserId()),
            $this->hostPublicId,
            $session->getPublicId(),
            'Test User',
        );
        $this->identities->method('session')->willReturnCallback(fn (SyncedPartySession $session, DateTimeImmutable $observedAt, ?array $participants = null): PartySessionView => new PartySessionView(
            $session,
            $this->hostPublicId,
            $this->videoPublicId,
            $observedAt,
            null,
            $participants === null ? null : array_map(static fn (PartyParticipant $participant): PartyMemberView => $view($participant, $session), $participants),
        ));
        $this->identities->method('member')->willReturnCallback($view);
        $this->identities->method('members')->willReturnCallback(
            static fn (array $participants, SyncedPartySession $session): array => array_map(
                static fn (PartyParticipant $participant): PartyMemberView => $view($participant, $session),
                $participants,
            ),
        );

        $this->now = new DateTimeImmutable('2026-12-12T12:00:00.250000+00:00');
        $clock = $this->createStub(PartyClockPortInterface::class);
        $clock->method('now')->willReturnCallback(fn (): DateTimeImmutable => $this->now);
        $this->controller = new PartySessionController(
            $this->commandBus,
            $this->sessionPort,
            $this->identities,
            $this->memberPort,
            $clock,
            new PartyLinkPreviews(
                $this->memberPort,
                new PartyGuestList(
                    $this->createStub(PartyInvitationPortInterface::class),
                    $this->createStub(PartyBarRepositoryInterface::class),
                    $this->createStub(PartyJoinRequestRepositoryInterface::class),
                    $this->createStub(PartyUserLockPortInterface::class),
                    $this->identities,
                    $this->createStub(EventDispatcherInterface::class),
                    $this->createStub(PartyRoomMemberRepositoryInterface::class),
                ),
                $this->createStub(PartyBarRepositoryInterface::class),
                $this->createStub(PartyJoinRequestRepositoryInterface::class),
                $this->identities,
            ),
            $this->createStub(PartyMembershipReadPortInterface::class),
            new PartyTurns($this->now)->timelines(
                $this->sessionPort,
                $this->memberPort,
                $this->createStub(TransactionPortInterface::class),
                $this->createStub(EventDispatcherInterface::class),
                new PartySettings()->hosting(),
            ),
        );
        $this->controller->setTranslator(new Translator('en'));
    }

    public function testCreateUnwrapsEnvelopeBeforeMappingResource(): void
    {
        $user = $this->principal();
        $hostId = Uuid::fromString($user->getId());
        $session = SyncedPartySession::create(hostUserId: $hostId, kind: PartyKind::WatchParty, maxMembers: 5);
        $this->memberPort->method('findMembersBySession')->willReturn([PartyParticipant::join($hostId, $session->getId())]);

        $this->commandBus
            ->expects($this->once())
            ->method('dispatch')
            ->with($this->callback(fn (CreatePartySessionCommand $command): bool => $command->hostUserId->equals($hostId)
                && $command->kind === PartyKind::WatchParty
                && $command->item->type === PartyMediaType::Video
                && $command->item->id->equals($this->videoPublicId)
                && $command->queue === []
                && $command->position === null
                && $command->maxMembers === 5))
            ->willReturn(new Envelope(new \stdClass(), [new HandledStamp($session, 'handler')]));

        $payload = new CreatePartySessionRequest(
            kind: 'watch_party',
            item: ['type' => 'video', 'id' => $this->videoPublicId->toString()],
            maxMembers: 5,
        );

        $response = $this->controller->create($payload, $user);
        $data = json_decode((string) $response->getContent(), true);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame($session->getPublicId()->toString(), $data['data']['publicId']);
        $this->assertArrayNotHasKey('uuid', $data['data']);
        $this->assertSame($this->hostPublicId->toString(), $data['data']['hostUserId']);
        $this->assertSame($this->videoPublicId->toString(), $data['data']['videoId']);
        $this->assertSame(['host'], array_column($data['data']['members'], 'role'), 'A create answers with the whole party.');
    }

    public function testCreateFromCurrentPlaybackPassesItsItemPositionAndQueue(): void
    {
        $user = $this->principal();
        $hostId = Uuid::fromString($user->getId());
        $session = SyncedPartySession::create(hostUserId: $hostId, kind: PartyKind::Jam);
        $song = new PublicId();
        $album = new PublicId();
        $this->memberPort->method('findMembersBySession')->willReturn([]);

        $this->commandBus
            ->expects($this->once())
            ->method('dispatch')
            ->with($this->callback(static fn (CreatePartySessionCommand $command): bool => $command->kind === PartyKind::Jam
                && $command->item->type === PartyMediaType::Song
                && $command->item->id->equals($song)
                && count($command->queue) === 1
                && $command->queue[0]->type === PartyMediaType::Album
                && $command->queue[0]->id->equals($album)
                && $command->position === 42.0
                && $command->startsPlaying()))
            ->willReturn(new Envelope(new \stdClass(), [new HandledStamp($session, 'handler')]));

        $response = $this->controller->create(new CreatePartySessionRequest(kind: 'jam', playback: [
            'current' => ['type' => 'song', 'id' => $song->toString()],
            'position' => 42,
            'queue' => [['type' => 'album', 'id' => $album->toString()]],
        ]), $user);

        $this->assertSame(201, $response->getStatusCode());
    }

    public function testJoinUnwrapsEnvelopeBeforeMappingResource(): void
    {
        $user = $this->principal();
        $session = SyncedPartySession::create(new Uuid(), PartyKind::WatchParty);
        $this->sessionPort->method('findByPublicIdentifier')->willReturn($session);
        $participant = PartyParticipant::join(Uuid::fromString($user->getId()), $session->getId());

        $this->commandBus
            ->expects($this->once())
            ->method('dispatch')
            ->with($this->isInstanceOf(JoinPartySessionCommand::class))
            ->willReturn(new Envelope(new \stdClass(), [new HandledStamp(new PartyMembership($participant, MemberRole::Member), 'handler')]));

        $response = $this->controller->join($session->getPublicId()->toString(), $user);
        $data = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($participant->getPublicId()->toString(), $data['data']['publicId']);
        $this->assertSame($session->getPublicId()->toString(), $data['data']['sessionId']);
        $this->assertArrayNotHasKey('uuid', $data['data']);
        $this->assertSame($this->hostPublicId->toString(), $data['data']['userId']);
    }

    public function testEveryPartyActionResolvesThePublicIdentityContract(): void
    {
        $this->commandBus->expects($this->never())->method('dispatch');
        $user = $this->principal();
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken($user, 'api', $user->getRoles()));
        $resolver = new UserValueResolver($storage);
        $metadata = new ArgumentMetadataFactory();

        foreach (['index', 'show', 'create', 'join', 'leave', 'end'] as $method) {
            $arguments = $metadata->createArgumentMetadata([$this->controller, $method]);
            $userArgument = array_values(array_filter($arguments, static fn ($argument): bool => $argument->getName() === 'user'))[0];

            self::assertSame(AuthenticatedUserIdentityInterface::class, $userArgument->getType());
            self::assertSame([$user], $resolver->resolve(Request::create('/api/party/sessions'), $userArgument));
        }
    }

    public function testPartyMutationStillRequiresAnAuthenticatedPrincipal(): void
    {
        $this->commandBus->expects($this->never())->method('dispatch');
        $arguments = (new ArgumentMetadataFactory())->createArgumentMetadata([$this->controller, 'join']);
        $userArgument = array_values(array_filter($arguments, static fn ($argument): bool => $argument->getName() === 'user'))[0];
        $this->expectException(AccessDeniedException::class);

        (new UserValueResolver(new TokenStorage()))->resolve(Request::create('/api/party/sessions'), $userArgument);
    }

    public function testInternalSessionUuidCannotAddressAnyPublicPartyAction(): void
    {
        $this->commandBus->expects($this->never())->method('dispatch');
        $user = $this->principal();
        $id = (new Uuid())->toString();
        self::assertSame(404, $this->controller->show($id, $user)->getStatusCode());
        self::assertSame(404, $this->controller->join($id, $user)->getStatusCode());
        self::assertSame(404, $this->controller->leave($id, $user)->getStatusCode());
        self::assertSame(404, $this->controller->end($id, $user)->getStatusCode());
    }

    public function testShowSettlesThePartyAndServesItsTimelineAndMembersToAMember(): void
    {
        $user = $this->principal();
        $userId = Uuid::fromString($user->getId());
        $hostId = new Uuid();
        $session = SyncedPartySession::create($hostId, PartyKind::WatchParty);
        $host = PartyParticipant::join($hostId, $session->getId());
        $member = PartyParticipant::join($userId, $session->getId());
        $this->sessionPort->method('findByPublicIdentifier')->willReturn($session);
        $this->memberPort->method('isMember')->willReturnCallback(
            static fn (Uuid $caller, Uuid $sessionId): bool => $caller->equals($userId) && $sessionId->equals($session->getId()),
        );
        $settledAt = $this->now->modify('+2 seconds');
        $this->commandBus->expects($this->once())->method('dispatch')
            ->with($this->callback(static fn (SettlePartyCommand $command): bool => $command->sessionId->equals($session->getId())))
            ->willReturnCallback(static fn (SettlePartyCommand $command): Envelope => new Envelope($command, [
                new HandledStamp(new PartyTurnResult($session, [$host, $member], $settledAt), 'handler'),
            ]));

        $response = $this->controller->show($session->getPublicId()->toString(), $user);
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($session->getPublicId()->toString(), $data['publicId']);
        self::assertSame('2026-12-12T12:00:02.250+00:00', $data['serverTime'], 'The party is shown as the settling turn read it.');
        self::assertSame(
            [$host->getPublicId()->toString(), $member->getPublicId()->toString()],
            array_column($data['members'], 'publicId'),
        );
    }

    public function testShowHidesTheSessionFromACallerWhoIsNotAMember(): void
    {
        $this->commandBus->expects($this->never())->method('dispatch');
        $user = $this->principal();
        $session = SyncedPartySession::create(new Uuid(), PartyKind::WatchParty);
        $this->sessionPort->method('findByPublicIdentifier')->willReturnCallback(
            static fn (string $publicId): ?SyncedPartySession => $publicId === $session->getPublicId()->toString() ? $session : null,
        );
        $this->memberPort->method('isMember')->willReturn(false);

        $hidden = $this->controller->show($session->getPublicId()->toString(), $user);
        $missing = $this->controller->show((new PublicId())->toString(), $user);

        self::assertSame(404, $hidden->getStatusCode());
        // The answer does not reveal that the session exists.
        self::assertSame($missing->getContent(), $hidden->getContent());
    }

    public function testShowHidesTheSessionFromAHostWhoIsNoLongerALiveParticipant(): void
    {
        $this->commandBus->expects($this->never())->method('dispatch');
        $user = $this->principal();
        $session = SyncedPartySession::create(Uuid::fromString($user->getId()), PartyKind::WatchParty);
        $this->sessionPort->method('findByPublicIdentifier')->willReturn($session);
        $this->memberPort->method('isMember')->willReturn(false);

        self::assertSame(404, $this->controller->show($session->getPublicId()->toString(), $user)->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function actionsOnOneParty(): iterable
    {
        yield 'leave' => ['leave'];
        yield 'end' => ['end'];
    }

    #[DataProvider('actionsOnOneParty')]
    public function testLeaveAndEndAnswerACallerWhoIsNotAMemberAsForAPartyThatDoesNotExist(string $action): void
    {
        $this->commandBus->expects($this->never())->method('dispatch');
        $user = $this->principal();
        $session = SyncedPartySession::create(new Uuid(), PartyKind::WatchParty);
        $this->sessionPort->method('findByPublicIdentifier')->willReturnCallback(
            static fn (string $publicId): ?SyncedPartySession => $publicId === $session->getPublicId()->toString() ? $session : null,
        );
        $this->memberPort->method('isMember')->willReturn(false);
        $act = [
            'leave' => fn (string $party): JsonResponse => $this->controller->leave($party, $user),
            'end' => fn (string $party): JsonResponse => $this->controller->end($party, $user),
        ][$action];

        $hidden = $act($session->getPublicId()->toString());
        $missing = $act((new PublicId())->toString());

        self::assertSame(404, $hidden->getStatusCode());
        // The answer does not reveal that the session exists.
        self::assertSame($missing->getContent(), $hidden->getContent());
    }

    public function testIndexListsTheSessionsTheCallerBelongsTo(): void
    {
        $this->commandBus->expects($this->never())->method('dispatch');
        $user = $this->principal();
        $userId = Uuid::fromString($user->getId());
        $own = SyncedPartySession::create($userId, PartyKind::WatchParty);
        $joined = SyncedPartySession::create(new Uuid(), PartyKind::WatchParty);
        $this->sessionPort->method('findActiveSessionsForMember')->willReturnCallback(
            static fn (Uuid $member): array => $member->equals($userId) ? [$own, $joined] : [],
        );

        $response = $this->controller->index($user);
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [$own->getPublicId()->toString(), $joined->getPublicId()->toString()],
            array_column($data, 'publicId'),
        );
        self::assertSame(['2026-12-12T12:00:00.250+00:00', '2026-12-12T12:00:00.250+00:00'], array_column($data, 'serverTime'));
        self::assertSame([false, false], array_map(static fn (array $party): bool => array_key_exists('members', $party), $data), 'A listing carries no members.');
    }

    private function principal(): AuthenticatedUserIdentityInterface&UserInterface
    {
        $user = $this->createStubForIntersectionOfInterfaces([AuthenticatedUserIdentityInterface::class, UserInterface::class]);
        $user->method('getId')->willReturn((new Uuid())->toString());
        $user->method('getRoles')->willReturn(['ROLE_USER']);
        $user->method('getUserIdentifier')->willReturn('member@baander.app');

        self::assertInstanceOf(UserInterface::class, $user);
        self::assertInstanceOf(AuthenticatedUserIdentityInterface::class, $user);

        return $user;
    }

}

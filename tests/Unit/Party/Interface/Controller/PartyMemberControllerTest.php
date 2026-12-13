<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Interface\Controller;

use App\Auth\Infrastructure\Security\SecurityUser;
use App\Party\Application\Command\TransferHostCommand;
use App\Party\Application\DTO\PartyMemberView;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Interface\Controller\PartyMemberController;
use App\Party\Interface\Request\TransferHostRequest;
use App\Party\Interface\Request\UpdatePartyMemberRequest;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Translation\Translator;

final class PartyMemberControllerTest extends TestCase
{
    public function testMemberListServesAMemberTheLiveParticipants(): void
    {
        $userId = new Uuid();
        $hostId = new Uuid();
        $session = SyncedPartySession::create($hostId, PartyKind::WatchParty);
        $host = PartyParticipant::join($hostId, $session->getId());
        $member = PartyParticipant::join($userId, $session->getId());
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('findByPublicIdentifier')->willReturn($session);
        $members = $this->createStub(PartyMemberPortInterface::class);
        $members->method('isMember')->willReturnCallback(
            static fn (Uuid $caller, Uuid $sessionId): bool => $caller->equals($userId) && $sessionId->equals($session->getId()),
        );
        $members->method('findMembersBySession')->willReturnCallback(
            static fn (Uuid $sessionId): array => $sessionId->equals($session->getId()) ? [$host, $member] : [],
        );
        $controller = new PartyMemberController(
            $this->security(new SecurityUser($userId->toString(), 'member@baander.app', '')),
            $this->createStub(MessageBusInterface::class),
            $sessions,
            $this->identities(),
            $members,
        );

        $response = $controller->index($session->getPublicId()->toString());
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [$host->getPublicId()->toString(), $member->getPublicId()->toString()],
            array_column($data, 'publicId'),
        );
    }

    public function testMemberListIsHiddenFromACallerWhoIsNotAMember(): void
    {
        $session = SyncedPartySession::create(new Uuid(), PartyKind::WatchParty);
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('findByPublicIdentifier')->willReturnCallback(
            static fn (string $publicId): ?SyncedPartySession => $publicId === $session->getPublicId()->toString() ? $session : null,
        );
        $members = $this->createMock(PartyMemberPortInterface::class);
        $members->method('isMember')->willReturn(false);
        $members->expects($this->never())->method('findMembersBySession');
        $controller = new PartyMemberController(
            $this->security(new SecurityUser((new Uuid())->toString(), 'outsider@baander.app', '')),
            $this->createStub(MessageBusInterface::class),
            $sessions,
            $this->identities(),
            $members,
        );
        $controller->setTranslator(new Translator('en'));

        $hidden = $controller->index($session->getPublicId()->toString());
        $missing = $controller->index((new PublicId())->toString());

        self::assertSame(404, $hidden->getStatusCode());
        // The answer does not reveal that the session exists.
        self::assertSame($missing->getContent(), $hidden->getContent());
    }

    public function testUpdateUsesTheResolvedPrincipalForMemberOwnership(): void
    {
        $userId = new Uuid();
        $session = SyncedPartySession::create($userId, PartyKind::WatchParty);
        $sessionId = $session->getId();
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('findByPublicIdentifier')->willReturn($session);
        $user = new SecurityUser($userId->toString(), 'member@baander.app', '');
        $member = PartyParticipant::join($userId, $sessionId);
        $members = $this->createMock(PartyMemberPortInterface::class);
        $members->expects($this->once())->method('findByUserAndSession')
            ->with(
                $this->callback(static fn (Uuid $id): bool => $id->equals($userId)),
                $this->callback(static fn (Uuid $id): bool => $id->equals($sessionId)),
            )
            ->willReturn($member);
        $members->expects($this->once())->method('save')->with($member);
        $controller = new PartyMemberController(
            $this->security($user),
            $this->createStub(MessageBusInterface::class),
            $sessions,
            $this->identities(),
            $members,
        );

        $response = $controller->updateMe($session->getPublicId()->toString(), new UpdatePartyMemberRequest('stereo', 'eng'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('stereo', $member->getAudioProfileId());
        self::assertSame('eng', $member->getSubtitleTrackId());
    }

    public function testUpdateAnswersAParticipantWhoHasLeftAsForAPartyThatDoesNotExist(): void
    {
        $userId = new Uuid();
        $session = SyncedPartySession::create(new Uuid(), PartyKind::WatchParty);
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('findByPublicIdentifier')->willReturnCallback(
            static fn (string $publicId): ?SyncedPartySession => $publicId === $session->getPublicId()->toString() ? $session : null,
        );
        $left = PartyParticipant::join($userId, $session->getId());
        $left->leave(LeaveReason::Left);
        $members = $this->createMock(PartyMemberPortInterface::class);
        $members->method('findByUserAndSession')->willReturn($left);
        $members->expects($this->never())->method('save');
        $controller = new PartyMemberController(
            $this->security(new SecurityUser($userId->toString(), 'member@baander.app', '')),
            $this->createStub(MessageBusInterface::class),
            $sessions,
            $this->identities(),
            $members,
        );
        $controller->setTranslator(new Translator('en'));

        $refused = $controller->updateMe($session->getPublicId()->toString(), new UpdatePartyMemberRequest('stereo', 'eng'));
        $missing = $controller->updateMe((new PublicId())->toString(), new UpdatePartyMemberRequest('stereo', 'eng'));

        self::assertSame(404, $refused->getStatusCode());
        self::assertSame($missing->getContent(), $refused->getContent());
        self::assertNull($left->getAudioProfileId());
        self::assertNull($left->getSubtitleTrackId());
    }

    public function testTransferDispatchesTheCallerAndTheNamedTargetWithoutLookingTheTargetUp(): void
    {
        $userId = new Uuid();
        $session = SyncedPartySession::create($userId, PartyKind::WatchParty);
        $sessionId = $session->getId();
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('findByPublicIdentifier')->willReturn($session);
        $target = new PublicId();
        $user = new SecurityUser($userId->toString(), 'member@baander.app', '');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')
            ->with($this->callback(static fn (TransferHostCommand $command): bool =>
                $command->getSessionId()->equals($sessionId)
                && $command->getCurrentHostUserId()->equals($userId)
                && $command->getNewHostPublicId()->equals($target)
            ))
            ->willReturnCallback(static fn (object $command): Envelope => new Envelope($command));
        // Nobody has the target's public ID. The handler says so, and only to the host, so the
        // route dispatches without asking.
        $identities = $this->identities();
        $identities->method('userId')->willThrowException(new NotFoundException('User not found.'));
        $members = $this->createStub(PartyMemberPortInterface::class);
        $members->method('isMember')->willReturnCallback(
            static fn (Uuid $caller, Uuid $party): bool => $caller->equals($userId) && $party->equals($sessionId),
        );
        $controller = new PartyMemberController(
            $this->security($user),
            $bus,
            $sessions,
            $identities,
            $members,
        );

        $response = $controller->transferHost($session->getPublicId()->toString(), new TransferHostRequest($target->toString()));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testTransferAnswersACallerWhoIsNotAMemberAsForAPartyThatDoesNotExistWhoeverTheyName(): void
    {
        $session = SyncedPartySession::create(new Uuid(), PartyKind::WatchParty);
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('findByPublicIdentifier')->willReturnCallback(
            static fn (string $publicId): ?SyncedPartySession => $publicId === $session->getPublicId()->toString() ? $session : null,
        );
        $members = $this->createStub(PartyMemberPortInterface::class);
        $members->method('isMember')->willReturn(false);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        // Nobody has the named public ID, which the caller must not learn.
        $identities = $this->identities();
        $identities->method('userId')->willThrowException(new NotFoundException('User not found.'));
        $controller = new PartyMemberController(
            $this->security(new SecurityUser((new Uuid())->toString(), 'outsider@baander.app', '')),
            $bus,
            $sessions,
            $identities,
            $members,
        );
        $controller->setTranslator(new Translator('en'));
        $request = new TransferHostRequest((new PublicId())->toString());

        $hidden = $controller->transferHost($session->getPublicId()->toString(), $request);
        $missing = $controller->transferHost((new PublicId())->toString(), $request);

        self::assertSame(404, $hidden->getStatusCode());
        // The answer does not reveal that the session exists.
        self::assertSame($missing->getContent(), $hidden->getContent());
    }

    public function testAnonymousActionsPreserveUnauthorizedResponseWithoutSideEffects(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        $members = $this->createMock(PartyMemberPortInterface::class);
        $members->expects($this->never())->method('isMember');
        $members->expects($this->never())->method('findByUserAndSession');
        $members->expects($this->never())->method('save');
        $controller = new PartyMemberController($this->security(null), $bus, $this->createStub(PartySessionPortInterface::class), $this->identities(), $members);
        $controller->setTranslator(new Translator('en'));
        $sessionId = (new Uuid())->toString();

        $list = $controller->index($sessionId);
        $update = $controller->updateMe($sessionId, new UpdatePartyMemberRequest());
        $transfer = $controller->transferHost($sessionId, new TransferHostRequest());

        self::assertSame(401, $list->getStatusCode());
        self::assertSame(401, $update->getStatusCode());
        self::assertSame(401, $transfer->getStatusCode());
    }

    public function testPrincipalWithoutTheApplicationIdentityCannotMutateMembership(): void
    {
        $user = $this->createStub(UserInterface::class);
        $user->method('getRoles')->willReturn([]);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        $members = $this->createMock(PartyMemberPortInterface::class);
        $members->expects($this->never())->method('isMember');
        $members->expects($this->never())->method('findByUserAndSession');
        $members->expects($this->never())->method('save');
        $controller = new PartyMemberController(
            $this->security($user),
            $bus,
            $this->createStub(PartySessionPortInterface::class),
            $this->identities(),
            $members,
        );
        $controller->setTranslator(new Translator('en'));
        $sessionId = (new Uuid())->toString();

        $list = $controller->index($sessionId);
        $update = $controller->updateMe($sessionId, new UpdatePartyMemberRequest());
        $transfer = $controller->transferHost($sessionId, new TransferHostRequest());

        self::assertSame(401, $list->getStatusCode());
        self::assertSame(401, $update->getStatusCode());
        self::assertSame(401, $transfer->getStatusCode());
    }

    private function security(?UserInterface $user): Security
    {
        $storage = new TokenStorage();
        if ($user !== null) {
            $storage->setToken(new UsernamePasswordToken($user, 'api', $user->getRoles()));
        }
        $container = new Container();
        $container->set('security.token_storage', $storage);

        return new Security($container);
    }
    private function identities(): PartyPublicIdentityPortInterface&Stub
    {
        $identities = $this->createStub(PartyPublicIdentityPortInterface::class);
        $view = static fn (PartyParticipant $participant, SyncedPartySession $session): PartyMemberView => new PartyMemberView(
            $participant,
            $session->roleOf($participant->getUserId()),
            new PublicId(),
            $session->getPublicId(),
            'Test User',
        );
        $identities->method('member')->willReturnCallback($view);
        $identities->method('members')->willReturnCallback(
            static fn (array $participants, SyncedPartySession $session): array => array_map(
                static fn (PartyParticipant $participant): PartyMemberView => $view($participant, $session),
                $participants,
            ),
        );

        return $identities;
    }

}

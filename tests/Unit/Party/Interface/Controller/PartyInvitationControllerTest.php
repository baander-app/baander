<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Interface\Controller;

use App\Auth\Infrastructure\Security\SecurityUser;
use App\Party\Application\Command\InvitePartyMemberCommand;
use App\Party\Application\Command\RevokePartyInvitationCommand;
use App\Party\Application\DTO\PartyInvitationView;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyMembershipReadPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Interface\Controller\PartyInvitationController;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Translation\Translator;

/**
 * The party in these tests has a host and one member who is not the host. Its ports answer for
 * that party only, so any other public ID is a party that does not exist.
 */
final class PartyInvitationControllerTest extends TestCase
{
    private SyncedPartySession $session;
    private Uuid $host;
    private Uuid $member;
    private PartySessionPortInterface&Stub $sessions;
    private PartyMemberPortInterface&Stub $members;

    protected function setUp(): void
    {
        $this->host = new Uuid();
        $this->member = new Uuid();
        $this->session = SyncedPartySession::create($this->host, PartyKind::WatchParty);

        $this->sessions = $this->createStub(PartySessionPortInterface::class);
        $this->sessions->method('findByPublicIdentifier')->willReturnCallback(
            fn (string $publicId): ?SyncedPartySession => $publicId === $this->party() ? $this->session : null,
        );
        $this->members = $this->createStub(PartyMemberPortInterface::class);
        $this->members->method('isMember')->willReturnCallback(
            fn (Uuid $caller, Uuid $sessionId): bool => $sessionId->equals($this->session->getId())
                && ($caller->equals($this->host) || $caller->equals($this->member)),
        );
    }

    public function testACallerWhoIsNotSignedInIsUnauthorizedAndNothingIsDispatched(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        $reads = $this->createMock(PartyMembershipReadPortInterface::class);
        $reads->expects($this->never())->method('invitations');
        $controller = $this->controller(null, $bus, $reads);

        foreach ($this->answers($controller, $this->party()) as $route => $answer) {
            self::assertSame(401, $answer->getStatusCode(), $route);
        }
    }

    public function testACallerWhoIsNotAMemberIsAnsweredAsForAPartyThatDoesNotExist(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        $reads = $this->createMock(PartyMembershipReadPortInterface::class);
        $reads->expects($this->never())->method('invitations');
        $controller = $this->controller(new Uuid(), $bus, $reads);

        $hidden = $this->answers($controller, $this->party());
        $missing = $this->answers($controller, (new PublicId())->toString());

        foreach ($hidden as $route => $answer) {
            self::assertSame(404, $answer->getStatusCode(), $route);
            // The answer does not reveal that the party exists.
            self::assertSame($missing[$route]->getContent(), $answer->getContent(), $route);
        }
    }

    public function testAnInviteDispatchesTheCallerAndTheNamedUserWithoutLookingTheUserUp(): void
    {
        $target = new PublicId();
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')
            ->with($this->callback(fn (InvitePartyMemberCommand $command): bool => $command->getSessionId()->equals($this->session->getId())
                && $command->getHostUserId()->equals($this->member)
                && $command->getUserPublicId()->equals($target)))
            ->willReturnCallback(static fn (object $command): Envelope => new Envelope($command));

        // The caller is a member who is not the host and nobody has the target's public ID. The
        // handler decides both under the party's lock, so the route dispatches without asking.
        $response = $this->controller($this->member, $bus)
            ->invite($this->party(), $target->toString());

        self::assertSame(204, $response->getStatusCode());
    }

    public function testARevokeDispatchesTheCallerAndTheNamedUserWithoutLookingTheUserUp(): void
    {
        $target = new PublicId();
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')
            ->with($this->callback(fn (RevokePartyInvitationCommand $command): bool => $command->getSessionId()->equals($this->session->getId())
                && $command->getHostUserId()->equals($this->member)
                && $command->isUnlessJoined()
                && $command->getUserPublicId()->equals($target)))
            ->willReturnCallback(static fn (object $command): Envelope => new Envelope($command));

        $response = $this->controller($this->member, $bus)
            ->revoke($this->party(), $target->toString(), new Request(['unlessJoined' => '1']));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testTheListIsForbiddenToAMemberWhoIsNotTheHost(): void
    {
        $reads = $this->createMock(PartyMembershipReadPortInterface::class);
        $reads->expects($this->never())->method('invitations');
        $controller = $this->controller($this->member, reads: $reads);

        $this->expectException(AccessDeniedException::class);

        $controller->index($this->party());
    }

    public function testTheHostListsTheInvitationsWithTheirUsersAndAnswers(): void
    {
        $views = [
            new PartyInvitationView(new PublicId(), 'Anna', new DateTimeImmutable('2026-12-25T18:00:00+00:00'), null, inParty: true),
            new PartyInvitationView(
                new PublicId(),
                'Ben',
                new DateTimeImmutable('2026-12-25T18:01:00+00:00'),
                new DateTimeImmutable('2026-12-25T18:05:00+00:00'),
                inParty: false,
            ),
        ];
        $reads = $this->createStub(PartyMembershipReadPortInterface::class);
        $reads->method('invitations')->willReturnCallback(
            fn (Uuid $sessionId): array => $sessionId->equals($this->session->getId()) ? $views : [],
        );

        $response = $this->controller($this->host, reads: $reads)->index($this->party());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['data' => [
                [
                    'userId' => $views[0]->userId->toString(),
                    'displayName' => 'Anna',
                    'invitedAt' => '2026-12-25T18:00:00+00:00',
                    'declinedAt' => null,
                    'inParty' => true,
                ],
                [
                    'userId' => $views[1]->userId->toString(),
                    'displayName' => 'Ben',
                    'invitedAt' => '2026-12-25T18:01:00+00:00',
                    'declinedAt' => '2026-12-25T18:05:00+00:00',
                    'inParty' => false,
                ],
            ]],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    /** @return array<string, JsonResponse> the answer of each invitation route, by route */
    private function answers(PartyInvitationController $controller, string $party): array
    {
        $user = (new PublicId())->toString();

        return [
            'list' => $controller->index($party),
            'invite' => $controller->invite($party, $user),
            'revoke' => $controller->revoke($party, $user, new Request()),
        ];
    }

    private function controller(
        ?Uuid $caller,
        ?MessageBusInterface $bus = null,
        ?PartyMembershipReadPortInterface $reads = null,
    ): PartyInvitationController {
        $controller = new PartyInvitationController(
            $this->security($caller === null ? null : new SecurityUser($caller->toString(), 'caller@baander.app', '')),
            $bus ?? $this->createStub(MessageBusInterface::class),
            $this->sessions,
            $this->members,
            $reads ?? $this->createStub(PartyMembershipReadPortInterface::class),
        );
        $controller->setTranslator(new Translator('en'));

        return $controller;
    }

    private function party(): string
    {
        return $this->session->getPublicId()->toString();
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
}

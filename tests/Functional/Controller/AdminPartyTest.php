<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Infrastructure\Swoole\PartyRoomReconciler;
use App\Shared\Application\Port\LivePartyRoomsPortInterface;
use App\Shared\Application\Port\PartySocketInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\Control\ServerWorkers;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use App\Shared\Infrastructure\Swoole\WebSocketPusher;
use App\Shared\Infrastructure\Swoole\WebSocketRooms;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\Party\PartyPlayableMedia;
use App\Tests\Functional\ReadsAdministratorActions;
use App\Tests\Functional\TestCase;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\QualityTier;
use Psr\Log\NullLogger;
use Swoole\WebSocket\Server;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Super admins oversee every party through /api/admin/parties and the app:party:* commands. They
 * read a party without taking part in it, and end it or remove a member as an administrator: the
 * party hears that an administrator acted, and no frame, preview or overview names which one.
 * Ordinary administrators get 403. The console prints what the API returns and asks before it ends
 * a party or removes a member; it runs outside the web server, whose party room reconciler then
 * tells the members.
 */
final class AdminPartyTest extends TestCase
{
    use PartyFixtures;
    use PartyPlayableMedia;
    use ReadsAdministratorActions;

    private const string ADMIN_PARTIES = '/api/admin/parties';

    /** @var list<array{fd: int, payload: mixed}> what the server pushed to its sockets */
    private array $pushed = [];
    /** Whether this process stands for a console process rather than HTTP worker 0 of the web server. */
    private bool $atTheConsole = false;

    protected function tearDown(): void
    {
        $this->removePlayableMedia();
        parent::tearDown();
    }

    public function testASuperAdminReadsAPartyWithoutTakingPartAndTheConsolePrintsWhatTheApiReturns(): void
    {
        [$party, $host, $guest] = $this->partyOfAnnaAndBen();
        $before = $this->memberView($party, $guest);
        $superAdmin = $this->createSuperAdminUser();

        $listed = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ADMIN_PARTIES, $superAdmin), 200, 'data')['data'];
        $shown = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ADMIN_PARTIES . '/' . $party, $superAdmin), 200, 'data')['data'];

        self::assertSame(
            ['watch_party', $host->getPublicId()->toString(), 'Anna', 'stopped', null, false, 0],
            [$shown['kind'], $shown['hostUserId'], $shown['hostName'], $shown['playbackState'], $shown['endedAt'], $shown['endedByAdministrator'], $shown['transcodeSlotsInUse']],
        );
        self::assertSame(['Party test movie', 'video'], [$shown['currentItem']['title'], $shown['currentItem']['mediaKind']]);
        self::assertSame(
            [[$host->getPublicId()->toString(), 'Anna', 'host'], [$guest->getPublicId()->toString(), 'Ben', 'member']],
            array_map(static fn (array $member): array => [$member['userId'], $member['name'], $member['role']], $shown['members']),
        );
        self::assertGreaterThanOrEqual(0, $shown['runningSeconds']);
        self::assertSame(self::withoutRunningTime($shown), self::withoutRunningTime(self::named($listed, $party)));

        $after = $this->memberView($party, $guest);
        self::assertSame([$before['revision'], $before['members']], [$after['revision'], $after['members']], 'The members see no change.');
        self::assertSame(404, $this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $party, $superAdmin)->getStatusCode(), 'The super admin is no member.');
        self::assertSame(0, $this->participations($superAdmin));

        $list = $this->atConsole('app:party:list', ['--json' => true]);
        self::assertSame(self::withoutRunningTime($shown), self::withoutRunningTime(self::named($this->decoded($list), $party)));
        $show = $this->atConsole('app:party:show', ['party' => $party, '--json' => true]);
        self::assertSame(self::withoutRunningTime($shown), self::withoutRunningTime($this->decoded($show)));
        self::assertStringContainsString($party, $this->atConsole('app:party:list', [])->getDisplay());
        self::assertStringContainsString('Ben', $this->atConsole('app:party:show', ['party' => $party])->getDisplay());
        self::assertSame(0, $this->participations($superAdmin));
    }

    public function testAnOrdinaryAdministratorAndAUserAreForbiddenEveryRouteAndChangeNothing(): void
    {
        [$party, , $guest] = $this->partyOfAnnaAndBen();
        $routes = [
            ['GET', self::ADMIN_PARTIES],
            ['GET', self::ADMIN_PARTIES . '/' . $party],
            ['DELETE', self::ADMIN_PARTIES . '/' . $party . '/members/' . $guest->getPublicId()->toString()],
            ['DELETE', self::ADMIN_PARTIES . '/' . $party],
        ];

        foreach ([$this->createAdminUser(), $this->createTestUser()] as $caller) {
            foreach ($routes as [$method, $uri]) {
                self::assertSame(403, $this->authenticatedRequest($method, $uri, $caller)->getStatusCode(), $method . ' ' . $uri);
            }
        }

        $view = $this->memberView($party, $guest);
        self::assertTrue($view['isActive']);
        self::assertCount(2, $view['members']);
    }

    public function testASuperAdminsRemovalTellsTheMemberAnAdministratorRemovedThemAndNamesNoAdministrator(): void
    {
        $registry = $this->liveSockets();
        [$party, $host, $guest] = $this->partyOfAnnaAndBen();
        $room = $this->openSockets($registry, $party, [1 => $host, 2 => $guest]);
        $superAdmin = $this->createSuperAdminUser();

        $response = $this->authenticatedRequest('DELETE', self::ADMIN_PARTIES . '/' . $party . '/members/' . $guest->getPublicId()->toString(), $superAdmin);

        self::assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(
            [['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'removed_by_administrator']],
            self::payloadsTo($this->pushed, 2),
        );
        self::assertSame([1], $registry->getRoomMembers($room));
        self::assertContains(self::leftByAdministrator($party, $guest), self::payloadsTo($this->pushed, 1), 'The others hear that an administrator removed Ben.');
        $preview = $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $party . '/preview', $guest), 200, 'data')['data'];
        self::assertNamesNoAdministrator($superAdmin, $this->pushed, $preview);
        self::assertSame(
            [[$host->getPublicId()->toString(), 'host']],
            array_map(static fn (array $member): array => [$member['userId'], $member['role']], $this->shown($party, $superAdmin)['members']),
        );
        self::assertSame(
            [['action' => 'party_member_removed', 'actor' => $superAdmin->getPublicId()->toString(), 'affected' => $guest->getPublicId()->toString(), 'subject' => $party, 'details' => ['member' => true]]],
            $this->administratorActions(),
        );
    }

    public function testTheConsoleRemovesAMemberWhenTheOperatorConfirmsAndTheReconcilerTellsThemAnAdministratorDid(): void
    {
        $registry = $this->liveSockets();
        [$party, $host, $guest] = $this->partyOfAnnaAndBen();
        $room = $this->openSockets($registry, $party, [1 => $host, 2 => $guest]);
        $reconciler = $this->reconciler();
        $reconciler->tick();
        $this->pushed = [];
        $arguments = ['party' => $party, 'user' => $guest->getPublicId()->toString()];

        self::assertSame(Command::INVALID, $this->atConsole('app:party:member:remove', $arguments)->getStatusCode());
        self::assertCount(2, $this->memberView($party, $host)['members'], 'Without a terminal and --force nothing changes.');
        $removed = $this->atConsole('app:party:member:remove', $arguments + ['--force' => true, '--json' => true]);

        self::assertSame(Command::SUCCESS, $removed->getStatusCode(), $removed->getDisplay());
        self::assertSame('', $removed->getDisplay(), 'The API answers 204, so --json prints nothing.');
        self::assertSame([], $this->pushed, 'A console process has no sockets to push through.');
        $reconciler->tick();
        self::assertSame(
            [['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'removed_by_administrator']],
            self::payloadsTo($this->pushed, 2),
        );
        self::assertSame([1], $registry->getRoomMembers($room));
        self::assertContains(self::leftByAdministrator($party, $guest), self::payloadsTo($this->pushed, 1), 'The others hear that an administrator removed Ben.');

        self::assertSame(['removed_by_administrator'], $this->leaveReasons($guest));
        $preview = $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $party . '/preview', $guest), 200, 'data')['data'];
        self::assertSame(['barred', 'removed_by_administrator'], [$preview['status'], $preview['barSource']]);
        foreach (['/join', '/requests/'] as $path) {
            $refused = $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . $path, $guest), 409, 'error')['error'];
            self::assertSame(['reason' => 'party_removed_by_administrator'], $refused['details'], $path);
        }
        $invite = $this->assertJsonResponse($this->authenticatedRequest('PUT', $this->invitationUri($guest, $party), $host), 409, 'error')['error'];
        self::assertSame(['reason' => 'party_invitee_removed_by_administrator'], $invite['details'], 'No host can let them back in.');
        self::assertSame(
            [['action' => 'party_member_removed', 'actor' => 'console', 'affected' => $guest->getPublicId()->toString(), 'subject' => $party, 'details' => ['member' => true]]],
            $this->administratorActions(),
        );
    }

    public function testEndingAPartyFromTheApiTellsEveryMemberAnAdministratorEndedItAndLeavesThemTheRecap(): void
    {
        $registry = $this->liveSockets();
        [$party, $host, $guest] = $this->partyOfAnnaAndBen();
        $room = $this->openSockets($registry, $party, [1 => $host, 2 => $guest]);
        $superAdmin = $this->createSuperAdminUser();

        self::assertSame(204, $this->authenticatedRequest('DELETE', self::ADMIN_PARTIES . '/' . $party, $superAdmin)->getStatusCode());

        foreach ([1, 2] as $fd) {
            self::assertContains(['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'party_ended_by_administrator'], self::payloadsTo($this->pushed, $fd), 'Socket ' . $fd);
        }
        self::assertSame([], $registry->getRoomMembers($room));
        foreach ([$host, $guest] as $member) {
            $preview = $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $party . '/preview', $member), 200, 'data')['data'];
            self::assertSame(['ended', true, true], [$preview['status'], $preview['recap'], $preview['endedByAdministrator']]);
            self::assertNamesNoAdministrator($superAdmin, $this->pushed, $preview);
        }
        $shown = $this->shown($party, $superAdmin);
        self::assertNotNull($shown['endedAt']);
        self::assertTrue($shown['endedByAdministrator']);
        self::assertNamesNoAdministrator($superAdmin, [], $shown);
        $listed = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ADMIN_PARTIES, $superAdmin), 200, 'data')['data'];
        self::assertNotContains($party, array_column($listed, 'publicId'));

        $this->pushed = [];
        self::assertSame(204, $this->authenticatedRequest('DELETE', self::ADMIN_PARTIES . '/' . $party, $superAdmin)->getStatusCode(), 'Ending an ended party changes nothing.');
        self::assertSame([], $this->pushed);
        self::assertSame(
            [['action' => 'party_ended', 'actor' => $superAdmin->getPublicId()->toString(), 'affected' => $host->getPublicId()->toString(), 'subject' => $party, 'details' => []]],
            $this->administratorActions(),
        );
    }

    public function testTheConsoleEndsAPartyWhenTheOperatorConfirmsAndTheReconcilerTellsEveryMember(): void
    {
        $registry = $this->liveSockets();
        [$party, $host, $guest] = $this->partyOfAnnaAndBen();
        $room = $this->openSockets($registry, $party, [1 => $host, 2 => $guest]);
        $reconciler = $this->reconciler();
        $reconciler->tick();
        $this->pushed = [];

        self::assertSame(Command::INVALID, $this->atConsole('app:party:end', ['party' => $party])->getStatusCode());
        self::assertTrue($this->memberView($party, $host)['isActive'], 'Without a terminal and --force nothing changes.');
        $ended = $this->atConsole('app:party:end', ['party' => $party, '--force' => true]);

        self::assertSame(Command::SUCCESS, $ended->getStatusCode(), $ended->getDisplay());
        self::assertSame([], $this->pushed);
        $reconciler->tick();
        foreach ([1, 2] as $fd) {
            self::assertSame([['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'party_ended_by_administrator']], self::payloadsTo($this->pushed, $fd), 'Socket ' . $fd);
        }
        self::assertSame([], $registry->getRoomMembers($room));
        self::assertSame([['party_ended'], ['party_ended']], [$this->leaveReasons($host), $this->leaveReasons($guest)]);
        self::assertTrue($this->decoded($this->atConsole('app:party:show', ['party' => $party, '--json' => true]))['endedByAdministrator']);
        self::assertStringContainsString('by an administrator', $this->atConsole('app:party:show', ['party' => $party])->getDisplay());
        $preview = $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $party . '/preview', $guest), 200, 'data')['data'];
        self::assertSame(['ended', true], [$preview['status'], $preview['endedByAdministrator']]);
    }

    public function testAnUnknownPartyIsNotFoundAndAMalformedIdIsInvalidInput(): void
    {
        $unknown = new PublicId()->toString();
        $superAdmin = $this->createSuperAdminUser();
        foreach ([['GET', ''], ['DELETE', ''], ['DELETE', '/members/' . $superAdmin->getPublicId()->toString()]] as [$method, $path]) {
            self::assertSame(404, $this->authenticatedRequest($method, self::ADMIN_PARTIES . '/' . $unknown . $path, $superAdmin)->getStatusCode(), $method . ' ' . $path);
        }

        $commands = [
            'app:party:show' => ['party' => $unknown],
            'app:party:end' => ['party' => $unknown, '--force' => true],
            'app:party:member:remove' => ['party' => $unknown, 'user' => $superAdmin->getPublicId()->toString(), '--force' => true],
        ];
        foreach ($commands as $name => $arguments) {
            self::assertSame(Command::FAILURE, $this->atConsole($name, $arguments)->getStatusCode(), $name);
            self::assertSame(Command::INVALID, $this->atConsole($name, ['party' => 'not a public id'] + $arguments)->getStatusCode(), $name);
        }
        [$party] = $this->partyOfAnnaAndBen();
        $remove = $this->atConsole('app:party:member:remove', ['party' => $party, 'user' => $unknown, '--force' => true]);
        self::assertSame(Command::FAILURE, $remove->getStatusCode(), 'No user has the ID.');
    }

    public function testSlotsInUseCountEachMemberPlaybackOnceAndFreeWhenAnAdministratorRemovesTheMember(): void
    {
        $this->setServerSettings(['party.max_transcode_slots' => 3]);
        $movies = $this->mediaLibrary('movie');
        $video = $this->playableVideo($movies, 1080);
        $host = $this->viewer($movies);
        $party = $this->createParty($host, $video);
        [$first, $second] = [$this->createTestUser(), $this->createTestUser()];
        foreach ([$first, $second] as $member) {
            $this->invite($host, $member, $party);
            $this->join($member, $party);
        }
        $request = Uuid::generate()->toString();
        foreach ([QualityTier::p360(), QualityTier::p720(), QualityTier::p1080()] as $tier) {
            $this->startUnderParty($first, $video, $party, $tier, $request);
        }
        $removed = $this->startUnderParty($second, $video, $party);
        $superAdmin = $this->createSuperAdminUser();

        self::assertSame(2, $this->shown($party, $superAdmin)['transcodeSlotsInUse'], 'Three tiers of one playback and another member\'s playback.');

        $remove = self::ADMIN_PARTIES . '/' . $party . '/members/' . $second->getPublicId()->toString();
        self::assertSame(204, $this->authenticatedRequest('DELETE', $remove, $superAdmin)->getStatusCode());

        self::assertSame('cancelled', $this->sessionState($removed));
        self::assertSame(1, $this->shown($party, $superAdmin)['transcodeSlotsInUse']);
        self::assertSame(1, $this->decoded($this->atConsole('app:party:show', ['party' => $party, '--json' => true]))['transcodeSlotsInUse']);
    }

    /**
     * A watch party that Anna hosts and Ben has joined, of a movie video in a library only Anna sees.
     *
     * @return array{string, User, User} the party, Anna and Ben
     */
    private function partyOfAnnaAndBen(): array
    {
        $library = $this->library();
        $video = $this->video($library);
        $host = $this->namedViewer($library, 'Anna');
        $guest = $this->createTestUser(name: 'Ben');
        $party = $this->createParty($host, $video);
        $this->invite($host, $guest, $party);
        $this->join($guest, $party);

        return [$party, $host, $guest];
    }

    private function namedViewer(LibraryEntity $library, string $name): User
    {
        $user = $this->createTestUser(name: $name);
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($user->getId(), $library->getId());

        return $user;
    }

    /** @return array<string, mixed> the party as its member reads it */
    private function memberView(string $party, User $member): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $party, $member), 200, 'data')['data'];
    }

    /** @return array<string, mixed> the party as the admin API shows it */
    private function shown(string $party, User $superAdmin): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::ADMIN_PARTIES . '/' . $party, $superAdmin), 200, 'data')['data'];
    }

    /**
     * @param list<array<string, mixed>> $parties
     *
     * @return array<string, mixed>
     */
    private static function named(array $parties, string $party): array
    {
        $named = array_values(array_filter($parties, static fn (array $listed): bool => $listed['publicId'] === $party));
        self::assertCount(1, $named, 'The party is listed once.');

        return $named[0];
    }

    /**
     * The party without its running time, which grows between two reads.
     *
     * @param array<string, mixed> $party
     *
     * @return array<string, mixed>
     */
    private static function withoutRunningTime(array $party): array
    {
        unset($party['runningSeconds']);

        return $party;
    }

    private function participations(User $user): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM party_participants WHERE user_id = :user',
            ['user' => $user->getId()->toString()],
        );
    }

    /** @return list<string> the leave reasons of the user's participations */
    private function leaveReasons(User $user): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT left_reason FROM party_participants WHERE user_id = :user',
            ['user' => $user->getId()->toString()],
        );
    }

    /** @return array<string, string> the leave the sockets left in the room hear after an administrator removed the user */
    private static function leftByAdministrator(string $party, User $user): array
    {
        return [
            'type' => 'party.member_event',
            'sessionId' => $party,
            'action' => 'leave',
            'userId' => $user->getPublicId()->toString(),
            'reason' => 'removed_by_administrator',
        ];
    }

    /**
     * @param list<array{fd: int, payload: mixed}> $frames
     * @param array<string, mixed>                 $read   a preview or an overview as its reader receives it
     */
    private static function assertNamesNoAdministrator(User $superAdmin, array $frames, array $read): void
    {
        $told = json_encode([$frames, $read], JSON_THROW_ON_ERROR);
        foreach ([$superAdmin->getPublicId()->toString(), $superAdmin->getId()->toString(), $superAdmin->getName()] as $administrator) {
            self::assertStringNotContainsString($administrator, $told, 'A frame, preview or overview named the administrator.');
        }
    }

    /**
     * Opens a socket for each user, by socket number, in the party's room.
     *
     * @param array<int, User> $users
     *
     * @return string the room
     */
    private function openSockets(WebSocketConnectionRegistry $registry, string $party, array $users): string
    {
        $room = $this->room($party);
        foreach ($users as $fd => $user) {
            $registry->addConnection($fd, $user->getId()->toString(), 0, 'token-' . $fd);
            $registry->joinRoom($room, $fd);
        }

        return $room;
    }

    private function room(string $party): string
    {
        $id = $this->entityManager->getConnection()->fetchOne('SELECT id FROM party_sessions WHERE public_id = :party', ['party' => $party]);

        return WebSocketRooms::party((string) $id);
    }

    /**
     * Puts this process in the place of HTTP worker 0 of the web server with open sockets, before
     * the first request, so the live rooms are built on these. While a command runs through
     * atConsole() the process is outside the server again.
     */
    private function liveSockets(): WebSocketConnectionRegistry
    {
        $workers = $this->createStub(ServerWorkers::class);
        $workers->method('currentHttpWorkerId')->willReturnCallback(fn (): ?int => $this->atTheConsole ? null : 0);
        self::getContainer()->set(ServerWorkers::class, $workers);
        $server = $this->createStub(Server::class);
        $server->method('isEstablished')->willReturn(true);
        $server->method('push')->willReturnCallback(function (int $fd, string $data): bool {
            $this->pushed[] = ['fd' => $fd, 'payload' => json_decode($data, true)];

            return true;
        });
        $pusher = self::getContainer()->get(WebSocketPusher::class);
        self::assertInstanceOf(WebSocketPusher::class, $pusher);
        $pusher->setServer($server);
        $registry = self::getContainer()->get(WebSocketConnectionRegistry::class);
        self::assertInstanceOf(WebSocketConnectionRegistry::class, $registry);

        return $registry;
    }

    /**
     * @param list<array{fd: int, payload: mixed}> $frames
     *
     * @return list<mixed> what was pushed to the socket, in pushing order
     */
    private static function payloadsTo(array $frames, int $fd): array
    {
        return array_filter($frames, static fn (array $frame): bool => $frame['fd'] === $fd)
            |> (static fn (array $sent): array => array_column($sent, 'payload'));
    }

    /** The party room reconciler of HTTP worker 0, on this process's sockets. */
    private function reconciler(): PartyRoomReconciler
    {
        $container = self::getContainer();

        return new PartyRoomReconciler(
            self::service($container->get(PartySessionPortInterface::class), PartySessionPortInterface::class),
            self::service($container->get(PartyMemberPortInterface::class), PartyMemberPortInterface::class),
            self::service($container->get(PartyPublicIdentityPortInterface::class), PartyPublicIdentityPortInterface::class),
            self::service($container->get(LivePartyRoomsPortInterface::class), LivePartyRoomsPortInterface::class),
            self::service($container->get(PartySocketInterface::class), PartySocketInterface::class),
            self::service($container->get(MessageBusInterface::class), MessageBusInterface::class),
            new NullLogger(),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function service(mixed $service, string $class): object
    {
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /**
     * Runs the command as a console process would, outside the web server and without a terminal.
     *
     * @param array<string, mixed> $arguments
     */
    private function atConsole(string $name, array $arguments): CommandTester
    {
        $command = new CommandTester(new Application($this->client->getKernel())->find($name));
        $this->atTheConsole = true;
        try {
            $command->execute($arguments, ['interactive' => false]);
        } finally {
            $this->atTheConsole = false;
        }

        return $command;
    }

    /** @return array<array-key, mixed> what the command printed with --json */
    private function decoded(CommandTester $command): array
    {
        self::assertSame(Command::SUCCESS, $command->getStatusCode(), $command->getDisplay());
        $decoded = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @param array<string, scalar> $settings */
    private function setServerSettings(array $settings): void
    {
        $response = $this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => $settings]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Swoole;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\Control\ServerWorkers;
use App\Shared\Infrastructure\Swoole\SwooleLivePartyRooms;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use App\Shared\Infrastructure\Swoole\WebSocketPusher;
use App\Shared\Infrastructure\Swoole\WebSocketRooms;
use PHPUnit\Framework\TestCase;
use Swoole\WebSocket\Server;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class SwooleLivePartyRoomsTest extends TestCase
{
    private const string SESSION = '01900000-0000-7000-8000-00000000000a';
    private const string OTHER_SESSION = '01900000-0000-7000-8000-00000000000b';
    private const string EMPTY_SESSION = '01900000-0000-7000-8000-00000000000c';
    private const string LEAVER = '01900000-0000-7000-8000-000000000001';
    private const string MEMBER = '01900000-0000-7000-8000-000000000002';

    private WebSocketConnectionRegistry $registry;
    private WebSocketPusher $pusher;

    /** @var list<array{fd: int, payload: mixed}> */
    private array $pushed = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('swoole')) {
            self::markTestSkipped('Swoole extension is not loaded.');
        }

        $this->registry = WebSocketConnectionRegistry::create(16, 64);
        $this->pushed = [];
        $server = $this->createStub(Server::class);
        $server->method('isEstablished')->willReturn(true);
        $server->method('push')->willReturnCallback(function (int $fd, string $data): bool {
            $this->pushed[] = ['fd' => $fd, 'payload' => json_decode($data, true)];

            return true;
        });
        $this->pusher = new WebSocketPusher($this->registry, new JsonEncoder());
        $this->pusher->setServer($server);

        // The leaver has two sockets in the party and one outside it; another member
        // has one; a socket in another party must not be touched.
        $this->registry->addConnection(1, self::LEAVER, 0, 'token-1');
        $this->registry->addConnection(2, self::LEAVER, 1, 'token-2');
        $this->registry->addConnection(3, self::MEMBER, 0, 'token-3');
        $this->registry->addConnection(4, self::LEAVER, 0, 'token-4');
        $this->registry->addConnection(5, self::MEMBER, 1, 'token-5');
        // party.join builds the room from the client's string, which may be upper case.
        $upperCaseSession = strtoupper(self::SESSION);
        $this->registry->joinRoom(WebSocketRooms::party($upperCaseSession), 1);
        $this->registry->joinRoom(WebSocketRooms::party(self::SESSION), 2);
        $this->registry->joinRoom(WebSocketRooms::party(self::SESSION), 3);
        $this->registry->joinRoom(WebSocketRooms::party(self::OTHER_SESSION), 5);
    }

    public function testRemovesEverySocketOfTheLeaverAndTellsTheRemainingMembersOnce(): void
    {
        $this->rooms(inHttpWorker: true)->removeMember(Uuid::fromString(self::SESSION), Uuid::fromString(self::LEAVER), new PublicId(str_repeat('s', 21)), new PublicId(str_repeat('u', 21)), 'removed_by_administrator');

        self::assertSame([3], $this->registry->getRoomMembers(WebSocketRooms::party(self::SESSION)));
        self::assertSame([5], $this->registry->getRoomMembers(WebSocketRooms::party(self::OTHER_SESSION)));
        self::assertSame([[
            'fd' => 3,
            'payload' => [
                'type' => 'party.member_event',
                'sessionId' => str_repeat('s', 21),
                'action' => 'leave',
                'userId' => str_repeat('u', 21),
                'reason' => 'removed_by_administrator',
            ],
        ]], $this->pushed);
    }

    public function testClosingEmptiesTheRoomOnly(): void
    {
        $this->rooms(inHttpWorker: true)->close(Uuid::fromString(self::SESSION));

        self::assertSame([], $this->registry->getRoomMembers(WebSocketRooms::party(self::SESSION)));
        self::assertSame([5], $this->registry->getRoomMembers(WebSocketRooms::party(self::OTHER_SESSION)));
        self::assertSame([], $this->pushed);
    }

    public function testSendsEverySocketInTheRoomTheStateAsItsUserReadsItReadingThePartyOnceAndChangesNoMembership(): void
    {
        $reads = 0;
        $state = static function () use (&$reads): \Closure {
            ++$reads;

            return static fn (Uuid $recipient): array => ['type' => 'party.state', 'sessionId' => str_repeat('s', 21), 'party' => ['revision' => 7, 'readBy' => $recipient->toString()]];
        };

        $this->rooms(inHttpWorker: true)->broadcastState(Uuid::fromString(self::SESSION), $state);

        self::assertSame(1, $reads);
        self::assertCount(3, $this->pushed);
        $readers = [];
        foreach ($this->pushed as $push) {
            $readers[$push['fd']] = $push['payload']['party']['readBy'];
        }
        ksort($readers);
        self::assertSame([1 => self::LEAVER, 2 => self::LEAVER, 3 => self::MEMBER], $readers);
        $members = $this->registry->getRoomMembers(WebSocketRooms::party(self::SESSION));
        sort($members);
        self::assertSame([1, 2, 3], $members);
    }

    public function testBuildsNoStateForARoomWithoutSockets(): void
    {
        $this->rooms(inHttpWorker: true)->broadcastState(Uuid::fromString(self::EMPTY_SESSION), static function (): never {
            self::fail('The state of a party nobody follows live was built.');
        });

        self::assertSame([], $this->pushed);
    }

    public function testANoticeReachesEverySocketOfTheUserInTheRoomOrNotAndChangesNoMembership(): void
    {
        $this->rooms(inHttpWorker: true)->notify(Uuid::fromString(self::LEAVER), new PublicId(str_repeat('s', 21)), 'removed');

        $fds = array_column($this->pushed, 'fd');
        sort($fds);
        self::assertSame([1, 2, 4], $fds);
        foreach ($this->pushed as $push) {
            self::assertSame(['type' => 'party.notice', 'sessionId' => str_repeat('s', 21), 'notice' => 'removed'], $push['payload']);
        }
        $members = $this->registry->getRoomMembers(WebSocketRooms::party(self::SESSION));
        sort($members);
        self::assertSame([1, 2, 3], $members);
    }

    public function testANoticeOutsideTheRoomReachesOnlyTheUsersSocketsThatAreNotInThePartysRoom(): void
    {
        $this->rooms(inHttpWorker: true)->notifyOutsideRoom(Uuid::fromString(self::SESSION), Uuid::fromString(self::LEAVER), new PublicId(str_repeat('s', 21)), 'joined');

        self::assertSame([[
            'fd' => 4,
            'payload' => ['type' => 'party.notice', 'sessionId' => str_repeat('s', 21), 'notice' => 'joined'],
        ]], $this->pushed);
        $members = $this->registry->getRoomMembers(WebSocketRooms::party(self::SESSION));
        sort($members);
        self::assertSame([1, 2, 3], $members);
    }

    public function testListsEachUserWithASocketInAPartysRoomOnceByParty(): void
    {
        $this->registry->addConnection(6, self::MEMBER, 0, 'token-6');
        $this->registry->joinRoom('room:elsewhere', 6);

        $occupants = $this->rooms(inHttpWorker: true)->occupants();

        ksort($occupants);
        self::assertSame([self::SESSION, self::OTHER_SESSION], array_keys($occupants));
        self::assertEqualsCanonicalizing([self::LEAVER, self::MEMBER], self::userIds($occupants[self::SESSION]));
        self::assertSame([self::MEMBER], self::userIds($occupants[self::OTHER_SESSION]));
    }

    public function testDoesNothingOutsideAnHttpWorkerOfTheRunningServer(): void
    {
        $rooms = $this->rooms(inHttpWorker: false);

        $rooms->removeMember(Uuid::fromString(self::SESSION), Uuid::fromString(self::LEAVER), new PublicId(str_repeat('s', 21)), new PublicId(str_repeat('u', 21)), 'left');
        $rooms->close(Uuid::fromString(self::SESSION));
        $rooms->broadcastState(Uuid::fromString(self::SESSION), static function (): never {
            self::fail('A state was built outside the server.');
        });
        $rooms->notify(Uuid::fromString(self::LEAVER), new PublicId(str_repeat('s', 21)), 'removed');
        $rooms->notifyOutsideRoom(Uuid::fromString(self::SESSION), Uuid::fromString(self::LEAVER), new PublicId(str_repeat('s', 21)), 'joined');

        $members = $this->registry->getRoomMembers(WebSocketRooms::party(self::SESSION));
        sort($members);
        self::assertSame([1, 2, 3], $members);
        self::assertSame([], $this->pushed);
        self::assertSame([], $rooms->occupants());
    }

    /**
     * @param list<Uuid> $users
     *
     * @return list<string>
     */
    private static function userIds(array $users): array
    {
        return array_map(static fn (Uuid $user): string => $user->toString(), $users);
    }

    private function rooms(bool $inHttpWorker): SwooleLivePartyRooms
    {
        $workers = $this->createStub(ServerWorkers::class);
        $workers->method('currentHttpWorkerId')->willReturn($inHttpWorker ? 0 : null);

        return new SwooleLivePartyRooms($workers, $this->registry, $this->pusher);
    }
}

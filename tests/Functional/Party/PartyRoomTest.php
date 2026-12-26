<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\ReadsAdministratorActions;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A party room is a named room with a permanent link, in which its owner starts parties one after
 * another. Everyone who held an invitation to one of its parties is remembered and joins later
 * ones straight from the room link; anyone else asks to join. A host's or an administrator's
 * removal forgets the person, a decline does not. The room keeps the recaps of its parties while
 * it exists, past the 30 days after which the purge deletes other parties, and deleting the room,
 * or its owner's account, deletes them while a running party plays on without the room.
 */
final class PartyRoomTest extends TestCase
{
    use PartyFixtures;
    use ReadsAdministratorActions;

    private const string ROOMS_URI = '/api/party/rooms';
    private const string ADMIN_ROOMS_URI = '/api/admin/party-rooms';

    public function testARememberedInviteeJoinsALaterPartyFromTheRoomLinkWhileOthersAsk(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $ben = $this->person('Ben', $library);
        $cleo = $this->person('Cleo', $library);
        $room = $this->createRoom($anna, 'Friday films');
        $first = $this->startInRoom($anna, $room, $video);
        $this->invite($anna, $ben, $first);
        $this->join($ben, $first);
        $this->end($anna, $first);

        self::assertSame([[$ben->getPublicId()->toString(), 'Ben']], $this->remembered($anna, $room), 'The owner is not on their own list.');

        $second = $this->startInRoom($anna, $room, $video);
        $seenByBen = $this->roomPreview($ben, $room);
        self::assertSame(['running', $second, 'invited'], [$seenByBen['status'], $seenByBen['party']['publicId'], $seenByBen['party']['status']]);
        self::assertNull($seenByBen['party']['invitation'], 'The room remembers him, so there is no invitation to decline.');
        $this->join($ben, $second);
        self::assertSame(0, $this->invitationsOf($ben, $second), 'Ben joined through the room, without an invitation to this party.');

        $seenByCleo = $this->roomPreview($cleo, $room);
        self::assertSame(['running', $second, 'can_ask'], [$seenByCleo['status'], $seenByCleo['party']['publicId'], $seenByCleo['party']['status']]);
        $this->assertRefused('party_not_invited', $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $second . '/join', $cleo));
        $asked = $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $second . '/requests/', $cleo), 200, 'data')['data'];
        self::assertSame('requested', $asked['status']);
    }

    public function testTheRoomLinkShowsTheOwnerAndTheRoomAndThatItWaitsWhileNoPartyRuns(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $cleo = $this->person('Cleo', $library);
        $room = $this->createRoom($anna, 'Friday films');

        $waiting = ['publicId' => $room, 'name' => 'Friday films', 'ownerName' => 'Anna', 'status' => 'waiting', 'party' => null];
        self::assertSame($waiting, $this->roomPreview($cleo, $room), 'A waiting room has no party to ask to join.');

        $this->end($anna, $this->startInRoom($anna, $room, $video));
        self::assertSame($waiting, $this->roomPreview($cleo, $room), 'Once its party ends, the room waits again.');

        $unknown = $this->authenticatedRequest('GET', self::ROOMS_URI . '/' . new PublicId()->toString() . '/preview', $cleo);
        self::assertSame(404, $unknown->getStatusCode());
    }

    public function testTheRoomLinkShowsTheRoomWaitingOnceItsPartysEndFellDueAndLeavesStoringTheEndToATurn(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $cleo = $this->person('Cleo', $library);
        $room = $this->createRoom($anna, 'Friday films');
        $party = $this->startInRoom($anna, $room, $video);
        // Anna's player has not reported for eleven minutes, so the party was abandoned a minute ago.
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(
            "UPDATE party_participants SET lease_expires_at = clock_timestamp() - interval '11 minutes'"
            . ' WHERE session_id = (SELECT id FROM party_sessions WHERE public_id = ?)',
            [$party],
        );
        $stored = $connection->fetchAssociative('SELECT ended_at, revision, updated_at FROM party_sessions WHERE public_id = ?', [$party]);

        self::assertSame('waiting', $this->roomPreview($cleo, $room)['status']);
        self::assertSame($stored, $connection->fetchAssociative('SELECT ended_at, revision, updated_at FROM party_sessions WHERE public_id = ?', [$party]), 'The preview stores nothing.');
        self::assertSame(1, $this->partiesIn($room));

        $this->session($anna, $party);
        self::assertSame(0, $this->partiesIn($room), 'The host\'s read takes a turn, which stores the end.');
    }

    public function testOnlyTheOwnerStartsAPartyInTheRoomAndOnlyOneAtATime(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $ben = $this->person('Ben', $library);
        $cleo = $this->person('Cleo', $library);
        $room = $this->createRoom($anna, 'Friday films');
        $first = $this->startInRoom($anna, $room, $video);
        $this->invite($anna, $ben, $first);
        $this->join($ben, $first);
        // Anna leaves, Ben takes the host role, and the party plays on in the room.
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $first . '/leave', $anna), 200);

        $this->assertRefused('party_room_busy', $this->start($anna, $room, $video));
        self::assertSame(403, $this->start($cleo, $room, $video)->getStatusCode(), 'Only the owner starts parties in the room.');
        self::assertSame(1, $this->partiesIn($room));
        self::assertSame($first, $this->roomPreview($cleo, $room)['party']['publicId']);
    }

    public function testAUserWhoLosesTheHostingPermissionOpensNoRoomAndStartsNoPartyInTheirRoom(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $room = $this->createRoom($anna, 'Friday films');
        $permission = '/api/admin/users/' . $anna->getPublicId()->toString() . '/settings/party.may_host';

        $this->assertJsonResponse($this->authenticatedRequest('PUT', $permission, $this->createSuperAdminUser(), ['value' => false]), 200);

        $this->assertRefused('party_may_not_host', $this->start($anna, $room, $video));
        $this->assertRefused('party_may_not_host', $this->authenticatedRequest('POST', self::ROOMS_URI, $anna, ['name' => 'Sunday jams']));
        self::assertSame(0, $this->partiesIn($room));
        self::assertSame(['Friday films'], array_column($this->rooms($anna), 'name'), 'The room stays its owner\'s.');
    }

    public function testAHostsRemovalForgetsThePersonAndADeclineDoesNot(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $ben = $this->person('Ben', $library);
        $cleo = $this->person('Cleo', $library);
        $dan = $this->person('Dan', $library);
        $room = $this->createRoom($anna, 'Friday films');
        $first = $this->startInRoom($anna, $room, $video);
        foreach ([$ben, $dan] as $guest) {
            $this->invite($anna, $guest, $first);
            $this->join($guest, $first);
        }
        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', self::PARTY_SESSIONS_URI . $first . '/members/' . $dan->getPublicId()->toString(), $anna));
        self::assertSame(['Ben'], array_column($this->remembered($anna, $room), 1));
        $this->end($anna, $first);

        // Cleo asks to join the second party before an invitation to the first, which the host
        // still manages after its end, puts her on the room's list.
        $second = $this->startInRoom($anna, $room, $video);
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $second . '/requests/', $cleo), 200);
        $this->invite($anna, $cleo, $first);
        $this->assertNoContentResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $second . '/requests/' . $cleo->getPublicId()->toString() . '/decline', $anna));

        self::assertSame(['Ben', 'Cleo'], array_column($this->remembered($anna, $room), 1));
        $this->assertRefused('party_join_declined', $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $second . '/join', $cleo));
        $this->assertRefused('party_not_invited', $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $second . '/join', $dan));
        $this->end($anna, $second);

        $third = $this->startInRoom($anna, $room, $video);
        $this->join($cleo, $third);
        $this->join($ben, $third);
    }

    public function testTheOwnerListsRenamesAndDeletesTheirRoomsAndForgetsARememberedPerson(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $ben = $this->person('Ben', $library);
        $cleo = $this->person('Cleo', $library);
        $room = $this->createRoom($anna, 'Friday films');
        $this->createRoom($anna, 'Sunday jams');
        $first = $this->startInRoom($anna, $room, $video);
        $this->invite($anna, $ben, $first);
        $this->join($ben, $first);
        $this->end($anna, $first);
        $second = $this->startInRoom($anna, $room, $video);

        $listed = $this->rooms($anna);
        self::assertSame(['Friday films', 'Sunday jams'], array_column($listed, 'name'));
        self::assertSame([$second, null], array_column($listed, 'runningPartyId'));
        self::assertSame([$anna->getPublicId()->toString(), 'Anna'], [$listed[0]['ownerUserId'], $listed[0]['ownerName']]);
        self::assertSame([], $this->rooms($cleo), 'A user lists only the rooms they own.');

        self::assertSame(403, $this->authenticatedRequest('PATCH', self::ROOMS_URI . '/' . $room, $cleo, ['name' => 'Mine now'])->getStatusCode());
        self::assertSame(422, $this->authenticatedRequest('PATCH', self::ROOMS_URI . '/' . $room, $anna, ['name' => ' '])->getStatusCode());
        $renamed = $this->assertJsonResponse($this->authenticatedRequest('PATCH', self::ROOMS_URI . '/' . $room, $anna, ['name' => 'Film club']), 200, 'data')['data'];
        self::assertSame(['Film club', $room], [$renamed['name'], $renamed['publicId']]);
        self::assertSame('Film club', $this->roomPreview($cleo, $room)['name']);

        $benPath = self::ROOMS_URI . '/' . $room . '/members/' . $ben->getPublicId()->toString();
        self::assertSame(403, $this->authenticatedRequest('GET', self::ROOMS_URI . '/' . $room . '/members', $cleo)->getStatusCode());
        self::assertSame(403, $this->authenticatedRequest('DELETE', $benPath, $cleo)->getStatusCode());
        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', $benPath, $anna));
        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', $benPath, $anna));
        self::assertSame([], $this->remembered($anna, $room));
        $this->assertRefused('party_not_invited', $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $second . '/join', $ben));

        self::assertSame(403, $this->authenticatedRequest('DELETE', self::ROOMS_URI . '/' . $room, $cleo)->getStatusCode());
        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', self::ROOMS_URI . '/' . $room, $anna));

        self::assertSame(404, $this->authenticatedRequest('GET', self::ROOMS_URI . '/' . $room . '/preview', $cleo)->getStatusCode());
        self::assertSame(0, $this->sessionRows($first), 'The room\'s recaps go with it.');
        self::assertNull($this->roomOf($second), 'The running party plays on without the room.');
        self::assertTrue($this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $second, $anna), 200, 'data')['data']['isActive']);
        self::assertSame(['Sunday jams'], array_column($this->rooms($anna), 'name'));
        self::assertSame([], $this->administratorActions(), 'The owner is no administrator.');
    }

    public function testRoomRecapsOutliveTheirThirtyDaysAndTheRoomListsItsPastParties(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $ben = $this->person('Ben', $library);
        $cleo = $this->person('Cleo', $library);
        $room = $this->createRoom($anna, 'Friday films');
        $first = $this->startInRoom($anna, $room, $video);
        $this->invite($anna, $ben, $first);
        $this->join($ben, $first);
        $this->end($anna, $first);
        $elsewhere = $this->createParty($cleo, $video);
        $this->end($cleo, $elsewhere);
        foreach ([$first, $elsewhere] as $party) {
            $this->entityManager->getConnection()->executeStatement(
                "UPDATE party_sessions SET ended_at = clock_timestamp() - INTERVAL '31 days' WHERE public_id = :party",
                ['party' => $party],
            );
        }

        $purge = new CommandTester(new Application($this->client->getKernel())->find('app:party:purge'));
        self::assertSame(Command::SUCCESS, $purge->execute([]), $purge->getDisplay());

        self::assertStringContainsString('Deleted 1 party that ended 30 or more days ago.', $purge->getDisplay());
        self::assertSame([0, 1], [$this->sessionRows($elsewhere), $this->sessionRows($first)]);
        $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $first . '/recap', $ben), 200, 'data');
        $preview = $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $first . '/preview', $ben), 200, 'data')['data'];
        self::assertSame(['ended', true], [$preview['status'], $preview['recap']]);

        $past = $this->pastParties($ben, $room);
        self::assertSame([[$first, 'watch_party', false]], array_map(static fn (array $party): array => [$party['publicId'], $party['kind'], $party['endedByAdministrator']], $past));
        self::assertNotNull($past[0]['startedAt']);
        self::assertNotNull($past[0]['endedAt']);
        self::assertSame($past, $this->pastParties($anna, $room));
        self::assertSame([], $this->pastParties($cleo, $room), 'A user who took no part lists no recap.');

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE party_sessions SET ended_by_administrator = true WHERE public_id = :party',
            ['party' => $first],
        );
        self::assertTrue($this->pastParties($ben, $room)[0]['endedByAdministrator'], 'The recap heading says a super admin ended it.');
    }

    public function testDeletingTheOwnersAccountDeletesTheRoomAndItsRecapsWhileItsPartyRunsOnWithoutIt(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $ben = $this->person('Ben', $library);
        $room = $this->createRoom($anna, 'Friday films');
        $first = $this->startInRoom($anna, $room, $video);
        $this->invite($anna, $ben, $first);
        $this->join($ben, $first);
        $this->end($anna, $first);
        $second = $this->startInRoom($anna, $room, $video);
        $this->join($ben, $second);

        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch(new DeleteUserCommand($anna->getPublicId()->toString()));

        self::assertSame(404, $this->authenticatedRequest('GET', self::ROOMS_URI . '/' . $room . '/preview', $ben)->getStatusCode());
        self::assertSame(0, $this->sessionRows($first));
        self::assertSame(404, $this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $first . '/recap', $ben)->getStatusCode());
        self::assertNull($this->roomOf($second));
        $party = $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $second, $ben), 200, 'data')['data'];
        self::assertSame([true, $ben->getPublicId()->toString()], [$party['isActive'], $party['hostUserId']], 'Ben took the host role from the departed owner.');
    }

    public function testASuperAdminSeesEachPartysRoomAndDeletesAnyRoom(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $ben = $this->person('Ben', $library);
        $cleo = $this->person('Cleo', $library);
        $room = $this->createRoom($anna, 'Friday films');
        $first = $this->startInRoom($anna, $room, $video);
        $this->invite($anna, $ben, $first);
        $this->join($ben, $first);
        $this->end($anna, $first);
        $second = $this->startInRoom($anna, $room, $video);
        $this->join($ben, $second);
        $elsewhere = $this->createParty($cleo, $video);
        $superAdmin = $this->createSuperAdminUser();
        $admin = $this->createAdminUser();

        $parties = array_column($this->assertJsonResponse($this->authenticatedRequest('GET', '/api/admin/parties', $superAdmin), 200, 'data')['data'], null, 'publicId');
        self::assertSame([$room, 'Friday films'], [$parties[$second]['roomId'], $parties[$second]['roomName']]);
        self::assertSame([null, null], [$parties[$elsewhere]['roomId'], $parties[$elsewhere]['roomName']]);
        $shown = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/admin/parties/' . $first, $superAdmin), 200, 'data')['data'];
        self::assertSame('Friday films', $shown['roomName']);

        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', '/api/admin/parties/' . $second . '/members/' . $ben->getPublicId()->toString(), $superAdmin));
        self::assertSame([], $this->remembered($anna, $room), 'An administrator\'s removal forgets Ben too.');

        self::assertSame(403, $this->authenticatedRequest('GET', self::ADMIN_ROOMS_URI, $admin)->getStatusCode());
        self::assertSame(403, $this->authenticatedRequest('DELETE', self::ADMIN_ROOMS_URI . '/' . $room, $admin)->getStatusCode());
        $rooms = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ADMIN_ROOMS_URI, $superAdmin), 200, 'data')['data'];
        self::assertSame(
            [[$room, 'Friday films', $anna->getPublicId()->toString(), 'Anna', $second]],
            array_map(static fn (array $listed): array => [$listed['publicId'], $listed['name'], $listed['ownerUserId'], $listed['ownerName'], $listed['runningPartyId']], $rooms),
        );

        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', self::ADMIN_ROOMS_URI . '/' . $room, $superAdmin));

        self::assertSame(404, $this->authenticatedRequest('DELETE', self::ADMIN_ROOMS_URI . '/' . $room, $superAdmin)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', self::ROOMS_URI . '/' . $room . '/preview', $anna)->getStatusCode());
        self::assertSame(0, $this->sessionRows($first));
        $running = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/admin/parties/' . $second, $superAdmin), 200, 'data')['data'];
        self::assertSame([null, null, null], [$running['endedAt'], $running['roomId'], $running['roomName']]);
        self::assertSame([], $this->rooms($anna));
        self::assertSame(
            ['action' => 'party_room_deleted', 'actor' => $superAdmin->getPublicId()->toString(), 'affected' => $anna->getPublicId()->toString(), 'subject' => $room, 'details' => []],
            $this->administratorActions()[0],
        );
    }

    public function testThePartyNamesItsRoomToItsMembersWhileTheRoomExists(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $ben = $this->person('Ben', $library);
        $cleo = $this->person('Cleo', $library);
        $room = $this->createRoom($anna, 'Friday films');
        $started = $this->assertJsonResponse($this->start($anna, $room, $video), 201, 'data')['data'];
        $party = $started['publicId'];
        $this->invite($anna, $ben, $party);
        $this->join($ben, $party);
        $elsewhere = $this->createParty($cleo, $video);

        self::assertSame([$room, 'Friday films'], [$started['roomId'], $started['roomName']]);
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', self::ROOMS_URI . '/' . $room, $anna, ['name' => 'Film club']), 200, 'data');
        $shown = $this->session($ben, $party);
        self::assertSame([$room, 'Film club'], [$shown['roomId'], $shown['roomName']], 'The party names the room as it is called now.');
        $listed = array_column($this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI, $ben), 200, 'data')['data'], null, 'publicId');
        self::assertSame([$room, 'Film club'], [$listed[$party]['roomId'], $listed[$party]['roomName']]);
        $outside = $this->session($cleo, $elsewhere);
        self::assertSame([null, null], [$outside['roomId'], $outside['roomName']], 'A party started outside a room names none.');

        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', self::ROOMS_URI . '/' . $room, $anna));

        $withoutRoom = $this->session($ben, $party);
        self::assertSame([true, null, null], [$withoutRoom['isActive'], $withoutRoom['roomId'], $withoutRoom['roomName']]);
    }

    public function testTheConsoleListsRoomsAsTheApiDoesAndDeletesOneWhenForced(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $anna = $this->person('Anna', $library);
        $room = $this->createRoom($anna, 'Friday films');
        $superAdmin = $this->createSuperAdminUser();

        $table = $this->atConsole('app:party:room:list', []);
        self::assertSame(Command::SUCCESS, $table->getStatusCode(), $table->getDisplay());
        self::assertStringContainsString('Friday films', $table->getDisplay());
        self::assertStringContainsString($room, $table->getDisplay());
        $json = $this->atConsole('app:party:room:list', ['--json' => true]);
        self::assertSame(
            $this->assertJsonResponse($this->authenticatedRequest('GET', self::ADMIN_ROOMS_URI, $superAdmin), 200, 'data')['data'],
            json_decode($json->getDisplay(), true, flags: JSON_THROW_ON_ERROR),
        );

        self::assertSame(Command::INVALID, $this->atConsole('app:party:room:delete', ['room' => $room])->getStatusCode());
        self::assertCount(1, $this->rooms($anna), 'Without a terminal and --force nothing changes.');
        $deleted = $this->atConsole('app:party:room:delete', ['room' => $room, '--force' => true, '--json' => true]);
        self::assertSame(Command::SUCCESS, $deleted->getStatusCode(), $deleted->getDisplay());
        self::assertSame('', $deleted->getDisplay(), 'The API answers 204, so --json prints nothing.');
        self::assertSame([], $this->rooms($anna));
        self::assertSame(Command::FAILURE, $this->atConsole('app:party:room:delete', ['room' => $room, '--force' => true])->getStatusCode());
    }

    private function person(string $name, LibraryEntity $library): User
    {
        $user = $this->createTestUser(name: $name);
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($user->getId(), $library->getId());

        return $user;
    }

    /** @return string the room's public ID */
    private function createRoom(User $owner, string $name): string
    {
        $room = $this->assertJsonResponse($this->authenticatedRequest('POST', self::ROOMS_URI, $owner, ['name' => $name]), 201, 'data')['data'];
        self::assertSame($name, $room['name']);

        return $room['publicId'];
    }

    private function start(User $owner, string $room, VideoEntity $video): Response
    {
        return $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI, $owner, [
            'kind' => 'watch_party',
            'item' => ['type' => 'video', 'id' => $video->getPublicId()->toString()],
            'roomId' => $room,
        ]);
    }

    /** @return string the public ID of the party the owner starts in the room */
    private function startInRoom(User $owner, string $room, VideoEntity $video): string
    {
        return $this->assertJsonResponse($this->start($owner, $room, $video), 201, 'data')['data']['publicId'];
    }

    private function end(User $host, string $party): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::PARTY_SESSIONS_URI . $party, $host), 200);
    }

    private function assertRefused(string $reason, Response $response): void
    {
        $body = $this->assertJsonResponse($response, 409, 'error');
        self::assertSame($reason, $body['error']['details']['reason'] ?? null, (string) $response->getContent());
    }

    /** @return array<string, mixed> */
    private function roomPreview(User $user, string $room): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROOMS_URI . '/' . $room . '/preview', $user), 200, 'data')['data'];
    }

    /** @return array<string, mixed> the whole party as the member reads it */
    private function session(User $user, string $party): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $party, $user), 200, 'data')['data'];
    }

    /** @return list<array<string, mixed>> */
    private function rooms(User $user): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROOMS_URI, $user), 200, 'data')['data'];
    }

    /** @return list<array{string, string}> each remembered person's public ID and display name */
    private function remembered(User $owner, string $room): array
    {
        $members = $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROOMS_URI . '/' . $room . '/members', $owner), 200, 'data')['data'];

        return array_map(static fn (array $member): array => [$member['userId'], $member['displayName']], $members);
    }

    /** @return list<array<string, mixed>> */
    private function pastParties(User $user, string $room): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::ROOMS_URI . '/' . $room . '/recaps', $user), 200, 'data')['data'];
    }

    private function invitationsOf(User $user, string $party): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM party_invitations i JOIN party_sessions s ON s.id = i.session_id WHERE s.public_id = :party AND i.user_id = :user',
            ['party' => $party, 'user' => $user->getId()->toString()],
        );
    }

    private function partiesIn(string $room): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM party_sessions s JOIN party_rooms r ON r.id = s.room_id WHERE r.public_id = :room AND s.ended_at IS NULL',
            ['room' => $room],
        );
    }

    private function sessionRows(string $party): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT count(*) FROM party_sessions WHERE public_id = :party', ['party' => $party]);
    }

    private function roomOf(string $party): ?string
    {
        $room = $this->entityManager->getConnection()->fetchOne('SELECT room_id FROM party_sessions WHERE public_id = :party', ['party' => $party]);
        self::assertNotFalse($room, 'The party is gone.');

        return $room === null ? null : (string) $room;
    }

    /**
     * Runs the command as a console process would, without a terminal.
     *
     * @param array<string, mixed> $arguments
     */
    private function atConsole(string $name, array $arguments): CommandTester
    {
        $command = new CommandTester(new Application($this->client->getKernel())->find($name));
        $command->execute($arguments, ['interactive' => false]);

        return $command;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\Party\PartyCatalogFixtures;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every member adds to the party's queue what they can see in their own libraries; the host
 * moves and removes waiting items and skips the current one. Each change answers with the party,
 * whose queue lists every item in queue order.
 */
final class PartyQueueTest extends TestCase
{
    use PartyCatalogFixtures;
    use PartyFixtures;

    private LibraryEntity $movies;
    private User $host;
    private User $member;
    private VideoEntity $first;
    private string $party;

    protected function setUp(): void
    {
        parent::setUp();

        $this->movies = $this->library();
        $this->host = $this->viewer($this->movies);
        $this->member = $this->viewer($this->movies);
        $this->first = $this->video($this->movies);
        $this->party = $this->createParty($this->host, $this->first);
        $this->invite($this->host, $this->member, $this->party);
        $this->join($this->member, $this->party);
    }

    public function testAMemberAddsAVideoTheyCanSeeAndTheItemRecordsThemAsItsAdder(): void
    {
        $video = $this->video($this->movies);

        $answer = $this->add($this->member, $video);

        $added = array_last($answer['party']['queue']);
        self::assertSame($video->getPublicId()->toString(), $added['mediaId']);
        self::assertSame('queued', $added['state']);
        self::assertSame('Party test movie', $added['title']);
        self::assertSame($this->member->getPublicId()->toString(), $added['addedBy']);
        self::assertSame($this->member->getName(), $added['addedByName']);
        self::assertSame(
            [$this->host->getPublicId()->toString(), $this->member->getPublicId()->toString()],
            array_column($answer['party']['queue'], 'addedBy'),
        );
    }

    public function testAMemberAddsASongTheyCanSeeToAJamAndAnAlbumAsItsSongsInTrackOrder(): void
    {
        [$music, $album, $songs] = $this->album(['Second', 'Third', 'First']);
        [$openers, , [$opener]] = $this->album(['Opener']);
        $dj = $this->viewer($openers);
        $listener = $this->viewer($music);
        $jam = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI, $dj, ['kind' => 'jam', 'item' => self::reference($opener)]),
            201,
            'data',
        )['data']['publicId'];
        $this->invite($dj, $listener, $jam);
        $this->join($listener, $jam);

        $this->addTo($jam, $listener, $songs[2]);
        $queue = $this->addTo($jam, $listener, $album)['party']['queue'];

        self::assertSame(['Opener', 'Third', 'First', 'Second', 'Third'], array_column($queue, 'title'));
        self::assertSame(
            [$dj->getPublicId()->toString(), ...array_fill(0, 4, $listener->getPublicId()->toString())],
            array_column($queue, 'addedBy'),
        );
        self::assertSame($songs[0]->getPublicId()->toString(), $queue[2]['mediaId']);
    }

    public function testAddingAnItemTheAdderCannotSeeIsNotFound(): void
    {
        $elsewhere = $this->library();
        $this->grantLibrary($this->host, $elsewhere);
        $hidden = $this->video($elsewhere);

        $response = $this->authenticatedRequest('POST', $this->uri('/queue'), $this->member, $this->body(self::reference($hidden)));
        $missing = $this->authenticatedRequest('POST', $this->uri('/queue'), $this->member, $this->body(['type' => 'video', 'id' => (new PublicId())->toString()]));

        // The host's libraries do not count for the member's add, and the answer reveals nothing.
        self::assertSame($this->assertJsonResponse($missing, 404), $this->assertJsonResponse($response, 404));
        self::assertCount(1, $this->party($this->host)['queue']);
    }

    public function testASongAddedToAWatchPartyIsAValidationError(): void
    {
        [$music, , [$song]] = $this->album(['Song']);
        $this->grantLibrary($this->member, $music);

        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri('/queue'), $this->member, $this->body(self::reference($song))), 422);
        self::assertCount(1, $this->party($this->host)['queue']);
    }

    public function testARepeatedAddWithTheSameRequestIdAddsOnce(): void
    {
        $video = $this->video($this->movies);
        $requestId = Uuid::v4()->toString();

        $first = $this->add($this->member, $video, $requestId);
        $again = $this->add($this->member, $video, $requestId);

        self::assertSame($first['revision'], $again['revision']);
        self::assertCount(2, $again['party']['queue']);
        self::assertSame(2, $this->itemCount());
    }

    public function testAnAddSentAgainAfterTheAdderLostTheMediaAnswersItsFirstRevisionAndANewAddIsNotFound(): void
    {
        $video = $this->video($this->movies);
        $requestId = Uuid::v4()->toString();
        $first = $this->add($this->member, $video, $requestId);
        self::getContainer()->get(LibraryAccessPortInterface::class)->revoke($this->member->getId(), $this->movies->getId());

        $again = $this->add($this->member, $video, $requestId);
        $new = $this->authenticatedRequest('POST', $this->uri('/queue'), $this->member, $this->body(self::reference($video)));

        self::assertSame($first['revision'], $again['revision']);
        $this->assertJsonResponse($new, 404);
        self::assertSame(2, $this->itemCount());
    }

    public function testAnAddSentAgainAfterPartiesWereSwitchedOffAnswersItsFirstRevision(): void
    {
        $requestId = Uuid::v4()->toString();
        $first = $this->add($this->member, $this->first, $requestId);
        $this->setServerSettings(['party.enabled' => false]);

        $again = $this->add($this->member, $this->first, $requestId);

        self::assertSame($first['revision'], $again['revision']);
        self::assertSame(2, $this->itemCount());
    }

    public function testAnAddFromSomeoneOutsideThePartyIsNotFound(): void
    {
        $outsider = $this->viewer($this->movies);

        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri('/queue'), $outsider, $this->body(self::reference($this->first))), 404);
        self::assertSame(1, $this->itemCount());
    }

    public function testAnAddSentAgainByAMemberTheHostRemovedIsNotFoundAndCarriesNoParty(): void
    {
        $video = $this->video($this->movies);
        $requestId = Uuid::v4()->toString();
        $this->add($this->member, $video, $requestId);
        $removal = $this->authenticatedRequest('DELETE', $this->uri('/members/' . $this->member->getPublicId()->toString()), $this->host);
        self::assertSame(204, $removal->getStatusCode(), (string) $removal->getContent());

        $again = $this->authenticatedRequest('POST', $this->uri('/queue'), $this->member, $this->body(self::reference($video), $requestId));

        self::assertArrayNotHasKey('data', $this->assertJsonResponse($again, 404, 'error'));
        self::assertSame(2, $this->itemCount());
    }

    public function testAMembersRequestIdSentBySomeoneOutsideThePartyIsNotFoundAndCarriesNoParty(): void
    {
        $requestId = Uuid::v4()->toString();
        $this->add($this->member, $this->video($this->movies), $requestId);
        $outsider = $this->viewer($this->movies);

        $again = $this->authenticatedRequest('POST', $this->uri('/queue'), $outsider, $this->body(self::reference($this->first), $requestId));

        self::assertArrayNotHasKey('data', $this->assertJsonResponse($again, 404, 'error'));
        self::assertSame(2, $this->itemCount());
    }

    /**
     * A receipt names the party and the request ID, not the member who sent it, so another member
     * who sends the same request ID is answered as a replay. This pins the behaviour as it stands;
     * the member learns only a revision of a party they take part in.
     */
    public function testAnotherMemberSendingAMembersRequestIdIsAnsweredWithItsRevisionAndAddsNothing(): void
    {
        $other = $this->viewer($this->movies);
        $this->invite($this->host, $other, $this->party);
        $this->join($other, $this->party);
        $requestId = Uuid::v4()->toString();
        $first = $this->add($this->member, $this->video($this->movies), $requestId);

        $again = $this->add($other, $this->video($this->movies), $requestId);

        self::assertSame($first['revision'], $again['revision']);
        self::assertCount(2, $again['party']['queue']);
        self::assertSame(2, $this->itemCount());
    }

    public function testTheSameRequestIdInAnotherPartyIsANewAddThere(): void
    {
        $requestId = Uuid::v4()->toString();
        $this->add($this->member, $this->video($this->movies), $requestId);
        $otherHost = $this->viewer($this->movies);
        $otherParty = $this->createParty($otherHost, $this->first);

        $response = $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $otherParty . '/queue', $otherHost, $this->body(self::reference($this->video($this->movies)), $requestId));
        $there = $this->assertJsonResponse($response, 200, 'data')['data'];

        self::assertSame($otherParty, $there['party']['publicId']);
        self::assertSame($this->revisionOf($otherParty), $there['revision'], 'The answer is the other party\'s own revision.');
        self::assertSame([2, 2], [$this->itemCount(), $this->itemCount($otherParty)]);
    }

    public function testAnEndedPartyTakesNoMoreItems(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $this->uri(''), $this->host), 200);

        $this->assertRefused('party_ended', $this->authenticatedRequest('POST', $this->uri('/queue'), $this->member, $this->body(self::reference($this->first))));
    }

    public function testWithPartiesSwitchedOffNoItemIsAdded(): void
    {
        $this->setServerSettings(['party.enabled' => false]);

        $this->assertRefused('parties_switched_off', $this->authenticatedRequest('POST', $this->uri('/queue'), $this->member, $this->body(self::reference($this->first))));
        self::assertSame(1, $this->itemCount());
    }

    public function testAFullQueueRefusesMoreItems(): void
    {
        $this->fillQueueTo(500);

        $this->assertRefused('party_queue_full', $this->authenticatedRequest('POST', $this->uri('/queue'), $this->member, $this->body(self::reference($this->first))));
        self::assertSame(500, $this->itemCount());
    }

    public function testAMemberCannotMoveOrRemoveAWaitingItem(): void
    {
        $waiting = array_last($this->add($this->member, $this->video($this->movies))['party']['queue'])['publicId'];
        $this->add($this->member, $this->video($this->movies));

        $moved = $this->authenticatedRequest('POST', $this->uri('/queue/' . $waiting . '/move'), $this->member, ['requestId' => Uuid::v4()->toString(), 'index' => 1]);
        $removed = $this->authenticatedRequest('POST', $this->uri('/queue/' . $waiting . '/remove'), $this->member, ['requestId' => Uuid::v4()->toString()]);

        $this->assertJsonResponse($moved, 403);
        $this->assertJsonResponse($removed, 403);
        self::assertSame($waiting, $this->party($this->host)['queue'][1]['publicId']);
        self::assertSame(3, $this->itemCount());
    }

    public function testTheHostMovesRemovesAndSkips(): void
    {
        $this->add($this->member, $this->video($this->movies));
        $this->add($this->member, $this->video($this->movies));
        $queue = $this->add($this->member, $this->video($this->movies))['party']['queue'];
        [$current, $second, $third, $fourth] = array_column($queue, 'publicId');

        $moved = $this->curate($fourth, 'move', ['index' => 0])['party']['queue'];
        self::assertSame([$current, $fourth, $second, $third], array_column($moved, 'publicId'));

        $moved = $this->curate($fourth, 'move', ['index' => 9])['party']['queue'];
        self::assertSame([$current, $second, $third, $fourth], array_column($moved, 'publicId'), 'An index past the last puts the item last.');

        $removed = $this->curate($second, 'remove')['party']['queue'];
        self::assertSame([$current, $third, $fourth], array_column($removed, 'publicId'));
        self::assertSame(3, $this->itemCount(), 'A removed item is gone, not kept for the recap.');

        $skipped = $this->command($this->host, 'skip');
        self::assertSame($third, $skipped['currentItem']['publicId']);
        self::assertSame(['skipped', 'queued', 'queued'], array_column($skipped['queue'], 'state'));
    }

    public function testOnlyAWaitingItemOfThePartyMovesOrIsRemoved(): void
    {
        $current = $this->party($this->host)['currentItem']['publicId'];

        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri('/queue/' . $current . '/move'), $this->host, ['requestId' => Uuid::v4()->toString(), 'index' => 0]), 409);
        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri('/queue/' . $current . '/remove'), $this->host, ['requestId' => Uuid::v4()->toString()]), 409);
        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri('/queue/' . new PublicId() . '/remove'), $this->host, ['requestId' => Uuid::v4()->toString()]), 404);
        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri('/queue/' . $current . '/move'), $this->host, ['requestId' => Uuid::v4()->toString(), 'index' => -1]), 422);
        self::assertSame(1, $this->itemCount());
    }

    public function testAnUnavailableQueuedItemIsSkippedWhenItsTurnComesAndStaysUnavailable(): void
    {
        $gone = $this->video($this->movies);
        $this->add($this->member, $gone);
        $last = $this->video($this->movies);
        $this->add($this->member, $last);
        $this->entityManager->getConnection()->executeStatement('DELETE FROM videos WHERE id = :video', ['video' => $gone->getId()->toString()]);

        $party = $this->command($this->host, 'skip');

        self::assertSame($last->getPublicId()->toString(), $party['currentItem']['mediaId']);
        self::assertSame(['skipped', 'skipped', 'queued'], array_column($party['queue'], 'state'));
        self::assertNull($party['queue'][1]['mediaId'], 'The item whose media is gone stays in the queue as unavailable.');
        self::assertSame('Party test movie', $party['queue'][1]['title']);
    }

    public function testWhenTheLastItemEndsThePartyStaysOpenAndIdle(): void
    {
        $solo = $this->viewer($this->movies);
        $party = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI, $solo, ['kind' => 'watch_party', 'playback' => ['current' => self::reference($this->first), 'position' => 5]]),
            201,
            'data',
        )['data'];
        $item = $party['currentItem']['publicId'];

        $ended = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party['publicId'] . '/reports', $solo, [
                'deviceId' => 'solo-tv',
                'itemId' => $item,
                'health' => 'in_sync',
                'loaded' => true,
                'ended' => true,
            ]),
            200,
            'data',
        )['data'];

        self::assertTrue($ended['isActive']);
        self::assertSame('stopped', $ended['playbackState']);
        self::assertNull($ended['stateDeadlineKind']);
        self::assertSame($item, $ended['currentItem']['publicId']);
        self::assertSame(['played'], array_column($ended['queue'], 'state'));
    }

    /**
     * @param array<string, string> $reference
     *
     * @return array<string, mixed>
     */
    private function body(array $reference, ?string $requestId = null): array
    {
        return ['requestId' => $requestId ?? Uuid::v4()->toString(), 'item' => $reference];
    }

    /** @return array<string, mixed> the add's answer: its request ID, the revision it produced, and the party */
    private function add(User $user, VideoEntity $video, ?string $requestId = null): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri('/queue'), $user, $this->body(self::reference($video), $requestId)), 200, 'data')['data'];
    }

    /** @return array<string, mixed> */
    private function addTo(string $party, User $user, SongEntity|AlbumEntity $media): array
    {
        $response = $this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/queue', $user, $this->body(self::reference($media)));

        return $this->assertJsonResponse($response, 200, 'data')['data'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed> the host's change's answer
     */
    private function curate(string $item, string $change, array $body = []): array
    {
        $response = $this->authenticatedRequest('POST', $this->uri('/queue/' . $item . '/' . $change), $this->host, ['requestId' => Uuid::v4()->toString(), ...$body]);

        return $this->assertJsonResponse($response, 200, 'data')['data'];
    }

    /** @return array<string, mixed> the party after the user's playback command */
    private function command(User $user, string $action): array
    {
        $response = $this->authenticatedRequest('POST', $this->uri('/commands'), $user, ['requestId' => Uuid::v4()->toString(), 'action' => $action]);

        return $this->assertJsonResponse($response, 200, 'data')['data']['party'];
    }

    /** @return array<string, mixed> */
    private function party(User $user): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $this->uri(''), $user), 200, 'data')['data'];
    }

    /** Copies the party's first item until its queue holds the count. */
    private function fillQueueTo(int $count): void
    {
        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO party_items (id, public_id, session_id, position, media_kind, video_id, song_id, state, added_by, added_at, title)
                SELECT gen_random_uuid(), substr(md5(random()::text), 1, 21), item.session_id, n, item.media_kind, item.video_id, item.song_id,
                       item.state, item.added_by, item.added_at, item.title
                FROM party_items item
                JOIN party_sessions session ON session.id = item.session_id
                CROSS JOIN generate_series(1, :more) AS n
                WHERE session.public_id = :party
                SQL,
            ['more' => $count - 1, 'party' => $this->party],
        );
    }

    private function itemCount(?string $party = null): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM party_items item JOIN party_sessions session ON session.id = item.session_id WHERE session.public_id = :party',
            ['party' => $party ?? $this->party],
        );
    }

    private function revisionOf(string $party): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT revision FROM party_sessions WHERE public_id = :party', ['party' => $party]);
    }

    private function grantLibrary(User $user, LibraryEntity $library): void
    {
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($user->getId(), $library->getId());
    }

    private function assertRefused(string $reason, Response $response): void
    {
        $body = $this->assertJsonResponse($response, 409, 'error');

        self::assertSame($reason, $body['error']['details']['reason'] ?? null, (string) $response->getContent());
    }

    /** @param array<string, bool|int> $settings */
    private function setServerSettings(array $settings): void
    {
        $response = $this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => $settings]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    private function uri(string $path): string
    {
        return self::PARTY_SESSIONS_URI . $this->party . $path;
    }
}

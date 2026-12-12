<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\Party\PartyCatalogFixtures;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;

/**
 * A party starts from an item its creator can see in their own libraries, or from their current
 * playback, and its creator hosts it and takes part in it. Parties must be switched on, the
 * creator allowed to host, and the server below its limit of parties at once; a refusal names
 * its reason in `details.reason`.
 */
final class PartySessionCreationTest extends TestCase
{
    use PartyCatalogFixtures;
    use PartyFixtures;

    private const URI = '/api/party/sessions/';

    private User $host;
    private LibraryEntity $hostLibrary;
    private VideoEntity $video;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hostLibrary = $this->library();
        $this->host = $this->viewer($this->hostLibrary);
        $this->video = $this->video($this->hostLibrary);
    }

    public function testCreatesAPartyForAVideoTheHostCanSee(): void
    {
        $data = $this->assertJsonResponse($this->create($this->startFrom($this->video)), 201, 'data')['data'];

        self::assertSame($this->video->getPublicId()->toString(), $data['videoId']);
        self::assertSame($this->host->getPublicId()->toString(), $data['hostUserId']);
        self::assertSame('watch_party', $data['kind']);
        self::assertSame('stopped', $data['playbackState']);
        self::assertEquals(0, $data['anchorPosition']);
        self::assertTrue($data['isActive']);
        self::assertArrayNotHasKey('transcodeJobId', $data);
        self::assertSame(1, $this->countParties($this->video));
        self::assertArrayNotHasKey('uuid', $data);
        self::assertStringNotContainsString($this->video->getId()->toString(), json_encode($data, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($this->host->getId()->toString(), json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testTheQueueBeginsWithTheItemCuedAsTheCurrentItemAndKeepsWhatItShows(): void
    {
        $party = $this->assertJsonResponse($this->create($this->startFrom($this->video)), 201, 'data')['data']['publicId'];
        $connection = $this->entityManager->getConnection();

        $session = $connection->fetchAssociative(
            'SELECT id, kind, host_user_id, current_item_id, play_state, ended_at FROM party_sessions WHERE public_id = :party',
            ['party' => $party],
        );
        self::assertIsArray($session);
        $items = $connection->fetchAllAssociative(
            'SELECT id, position, media_kind, video_id, song_id, state, added_by, title, subtitle, added_by_name FROM party_items WHERE session_id = :session',
            ['session' => $session['id']],
        );

        self::assertSame('watch_party', $session['kind']);
        self::assertSame($this->host->getId()->toString(), $session['host_user_id']);
        self::assertSame('stopped', $session['play_state']);
        self::assertNull($session['ended_at']);
        self::assertCount(1, $items);
        self::assertSame($items[0]['id'], $session['current_item_id']);
        self::assertSame([
            'position' => 0,
            'media_kind' => 'video',
            'video_id' => $this->video->getId()->toString(),
            'song_id' => null,
            'state' => 'queued',
            'added_by' => $this->host->getId()->toString(),
            'title' => 'Party test movie',
            'subtitle' => null,
            'added_by_name' => $this->host->getName(),
        ], array_diff_key($items[0], ['id' => true]));
        self::assertSame(
            [[$this->host->getId()->toString(), null]],
            $connection->fetchAllNumeric(
                'SELECT user_id, left_at FROM party_participants WHERE session_id = :session',
                ['session' => $session['id']],
            ),
            'The host takes part in the party they created.',
        );
    }

    public function testStartingFromAnEpisodeQueuesTheFollowingEpisodesOnceInOrder(): void
    {
        [$shows, $season] = $this->season(episodes: 6);
        $this->grantLibrary($this->host, $shows);

        $party = $this->assertJsonResponse(
            $this->create(['kind' => 'watch_party', 'item' => self::reference($season[2]['episode'])]),
            201,
            'data',
        )['data'];

        self::assertSame(['Episode 3', 'Episode 4', 'Episode 5', 'Episode 6'], array_column($party['queue'], 'title'));
        self::assertSame(array_fill(0, 4, 'Party show'), array_column($party['queue'], 'subtitle'));
        self::assertSame(
            array_map(static fn (array $file): string => $file['video']->getPublicId()->toString(), array_slice($season, 2)),
            array_column($party['queue'], 'mediaId'),
        );

        // Playing the queue adds no more episodes: they were queued once, at creation.
        foreach ($party['queue'] as $ignored) {
            $party = $this->steer($party['publicId'], 'skip');
        }
        self::assertCount(4, $party['queue']);
        self::assertSame(array_fill(0, 4, 'skipped'), array_column($party['queue'], 'state'));
    }

    public function testEpisodesTheHostHasWatchedAreStillQueuedInSeriesOrder(): void
    {
        [$shows, $season] = $this->season(episodes: 6);
        $this->grantLibrary($this->host, $shows);
        foreach ([$season[3]['episode'], $season[4]['episode']] as $watched) {
            $this->assertJsonResponse(
                $this->authenticatedRequest('PUT', '/api/activity/watched/episode/' . $watched->publicId->toString(), $this->host, ['watched' => true]),
                200,
            );
        }

        $party = $this->assertJsonResponse(
            $this->create(['kind' => 'watch_party', 'item' => self::reference($season[2]['episode'])]),
            201,
            'data',
        )['data'];

        self::assertSame(['Episode 3', 'Episode 4', 'Episode 5', 'Episode 6'], array_column($party['queue'], 'title'));
    }

    public function testAnAlbumQueuesItsSongsByTrackNumberInAJam(): void
    {
        [$music, $album, $songs] = $this->album(['Second', 'Third', 'First']);
        $this->grantLibrary($this->host, $music);

        $party = $this->assertJsonResponse($this->create(['kind' => 'jam', 'item' => self::reference($album)]), 201, 'data')['data'];

        self::assertSame('jam', $party['kind']);
        self::assertSame(['First', 'Second', 'Third'], array_column($party['queue'], 'title'));
        self::assertSame(['song', 'song', 'song'], array_column($party['queue'], 'mediaKind'));
        self::assertSame($songs[0]->getPublicId()->toString(), $party['currentItem']['mediaId']);
    }

    public function testStartingFromCurrentPlaybackKeepsTheItemPositionAndQueueAndPlaysAtOnce(): void
    {
        $next = $this->video($this->hostLibrary);
        $last = $this->video($this->hostLibrary);

        $party = $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'playback' => [
            'current' => self::reference($this->video),
            'position' => 754.5,
            'queue' => [self::reference($next), self::reference($last)],
        ]]), 201, 'data')['data'];

        self::assertSame('playing', $party['playbackState']);
        self::assertNull($party['stateDeadlineKind'], 'No ready check precedes an item that already plays.');
        self::assertSame($this->video->getPublicId()->toString(), $party['currentItem']['mediaId']);
        self::assertGreaterThanOrEqual(754.5, $party['anchorPosition']);
        self::assertSame(
            [$this->video->getPublicId()->toString(), $next->getPublicId()->toString(), $last->getPublicId()->toString()],
            array_column($party['queue'], 'mediaId'),
        );
    }

    public function testWhatTheCreatorCannotSeeOfTheirCurrentQueueStaysOut(): void
    {
        $hidden = $this->video($this->library());
        $visible = $this->video($this->hostLibrary);

        $party = $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'playback' => [
            'current' => self::reference($this->video),
            'position' => 10,
            'queue' => [self::reference($hidden), self::reference($visible)],
        ]]), 201, 'data')['data'];

        self::assertSame(
            [$this->video->getPublicId()->toString(), $visible->getPublicId()->toString()],
            array_column($party['queue'], 'mediaId'),
        );
        self::assertSame(0, $this->countParties($hidden));
    }

    public function testACurrentPlaybackSongTheCreatorCannotSeeIsNotQueued(): void
    {
        [$music, , [$song]] = $this->album(['Seen']);
        [, , [$hidden]] = $this->album(['Hidden']);
        $this->grantLibrary($this->host, $music);

        $party = $this->assertJsonResponse($this->create(['kind' => 'jam', 'playback' => [
            'current' => self::reference($song),
            'position' => 0,
            'queue' => [self::reference($hidden)],
        ]]), 201, 'data')['data'];

        self::assertSame(['Seen'], array_column($party['queue'], 'title'));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM party_items WHERE song_id = :song',
            ['song' => $hidden->getId()->toString()],
        ));
    }

    public function testAnItemOfAnotherKindThanThePartysIsAValidationError(): void
    {
        [$music, $album] = $this->album(['Song']);
        $this->grantLibrary($this->host, $music);

        $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'item' => self::reference($album)]), 422);
        $this->assertJsonResponse($this->create(['kind' => 'jam', 'item' => self::reference($this->video)]), 422);
        $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'playback' => [
            'current' => self::reference($this->video),
            'position' => 0,
            'queue' => [self::reference($album)],
        ]]), 422);
        self::assertSame(0, $this->countHostedParties());
    }

    public function testABodyNamesEitherAnItemOrTheCurrentPlayback(): void
    {
        $item = self::reference($this->video);

        $this->assertJsonResponse($this->create(['kind' => 'watch_party']), 422);
        $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'item' => $item, 'playback' => ['current' => $item, 'position' => 0]]), 422);
        $this->assertJsonResponse($this->create(['item' => $item]), 422);
        $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'playback' => ['current' => $item, 'position' => -1]]), 422);
        $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'item' => ['type' => 'video', 'id' => $item['id'], 'videoId' => $item['id']]]), 422);
        self::assertSame(0, $this->countHostedParties());
    }

    public function testANonexistentItemIsNotFound(): void
    {
        $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'item' => ['type' => 'video', 'id' => (new PublicId())->toString()]]), 404);
        self::assertSame(0, $this->countHostedParties());
    }

    public function testAVideoOutsideTheHostsLibrariesIsNotFound(): void
    {
        $hidden = $this->video($this->library());

        $response = $this->assertJsonResponse($this->create($this->startFrom($hidden)), 404);
        $missing = $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'item' => ['type' => 'video', 'id' => (new PublicId())->toString()]]), 404);

        // The response does not reveal that the inaccessible video exists.
        self::assertSame($missing, $response);
        self::assertSame(0, $this->countParties($hidden));
        self::assertSame(0, $this->countHostedParties());
    }

    public function testACurrentPlaybackItemTheCreatorCannotSeeIsNotFound(): void
    {
        $hidden = $this->video($this->library());

        $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'playback' => ['current' => self::reference($hidden), 'position' => 0]]), 404);
        self::assertSame(0, $this->countHostedParties());
    }

    public function testAMalformedIdentifierIsAValidationError(): void
    {
        $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'item' => ['type' => 'video', 'id' => 'not-a-public-id']]), 422);
        self::assertSame(0, $this->countHostedParties());
    }

    public function testAKnownInternalVideoUuidIsRejectedWithoutCreatingAParty(): void
    {
        $this->assertJsonResponse($this->create(['kind' => 'watch_party', 'item' => ['type' => 'video', 'id' => $this->video->getId()->toString()]]), 422);

        self::assertSame(0, $this->countParties($this->video));
        self::assertSame(0, $this->countHostedParties());
    }

    public function testWithPartiesSwitchedOffNoPartyIsCreated(): void
    {
        $this->setServerSettings(['party.enabled' => false]);

        $this->assertRefused('parties_switched_off', $this->create($this->startFrom($this->video)));
        self::assertSame(0, $this->countHostedParties());
    }

    public function testAHostWhosePermissionASuperAdminWithdrewIsRefusedUntilItIsRestored(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        $permission = '/api/admin/users/' . $this->host->getPublicId()->toString() . '/settings/party.may_host';

        $this->assertJsonResponse($this->authenticatedRequest('PUT', $permission, $superAdmin, ['value' => false]), 200);
        $this->assertRefused('party_may_not_host', $this->create($this->startFrom($this->video)));
        self::assertSame(0, $this->countHostedParties());

        $this->assertJsonResponse($this->authenticatedRequest('PUT', $permission, $superAdmin, ['value' => true]), 200);
        $this->assertJsonResponse($this->create($this->startFrom($this->video)), 201);
        self::assertSame(1, $this->countHostedParties());
    }

    public function testTheConsoleWithdrawsTheHostingPermission(): void
    {
        $command = new CommandTester((new Application($this->client->getKernel()))->find('app:user:setting'));

        $exitCode = $command->execute([
            'action' => 'set',
            'identifier' => $this->host->getEmail(),
            'key' => 'party.may_host',
            'value' => 'false',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode, $command->getDisplay());
        $this->assertRefused('party_may_not_host', $this->create($this->startFrom($this->video)));
        self::assertSame(0, $this->countHostedParties());
    }

    public function testAtTheConcurrentLimitANewPartyIsRefusedUntilARunningOneEnds(): void
    {
        $this->setServerSettings(['party.max_concurrent' => 1]);
        $otherLibrary = $this->library();
        $other = $this->viewer($otherLibrary);
        $running = $this->assertJsonResponse($this->create($this->startFrom($this->video)), 201, 'data')['data']['publicId'];
        $otherVideo = $this->startFrom($this->video($otherLibrary));

        $this->assertRefused('party_concurrent_limit', $this->authenticatedRequest('POST', self::URI, $other, $otherVideo));

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $running, $this->host), 200);
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $other, $otherVideo), 201);
    }

    /** @return array<string, mixed> a create body for a watch party that starts from the video */
    private function startFrom(VideoEntity $video): array
    {
        return ['kind' => 'watch_party', 'item' => self::reference($video)];
    }

    private function grantLibrary(User $user, LibraryEntity $library): void
    {
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($user->getId(), $library->getId());
    }

    /** @return array<string, mixed> the party after the host's playback command */
    private function steer(string $party, string $action): array
    {
        $response = $this->authenticatedRequest('POST', self::URI . $party . '/commands', $this->host, [
            'requestId' => Uuid::v4()->toString(),
            'action' => $action,
        ]);

        return $this->assertJsonResponse($response, 200, 'data')['data']['party'];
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

    /** @param array<string, mixed> $body */
    private function create(array $body): Response
    {
        return $this->authenticatedRequest('POST', self::URI, $this->host, $body);
    }

    /** The parties whose queue holds the video. */
    private function countParties(VideoEntity $video): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(DISTINCT session_id) FROM party_items WHERE video_id = :video',
            ['video' => $video->getId()->toString()],
        );
    }

    private function countHostedParties(): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM party_sessions WHERE host_user_id = :host',
            ['host' => $this->host->getId()->toString()],
        );
    }
}

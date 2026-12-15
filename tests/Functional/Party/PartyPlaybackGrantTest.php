<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\Auth\SetsUpGuests;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Domain\ValueObject\AudioProfile;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A party lets its members play what it plays from libraries they cannot see, only through the
 * party and only while they take part in it.
 */
final class PartyPlaybackGrantTest extends TestCase
{
    use PartyFixtures;
    use PartyPlayableMedia;
    use SetsUpGuests;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = self::getContainer()->get(Connection::class);
    }

    protected function tearDown(): void
    {
        $this->removePlayableMedia();
        parent::tearDown();
    }

    public function testAMemberWithoutLibraryAccessSignsTheCurrentItemThroughThePartyAndIsRefusedWithoutIt(): void
    {
        $library = $this->library();
        $video = $this->video($library);
        $host = $this->viewer($library);
        $party = $this->createParty($host, $video);
        $guest = $this->createTestUser();
        $this->invite($host, $guest, $party);
        $this->join($guest, $party);
        $playback = $this->acceptedPlayback($guest, $video);

        $granted = $this->authenticatedRequest('POST', '/api/stream/sign', $guest, $playback + ['party' => $party]);
        $refused = $this->authenticatedRequest('POST', '/api/stream/sign', $guest, $playback);

        $this->assertJsonResponse($granted, 200, 'preparationStage');
        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());
    }

    public function testAQueuedItemIsSignedAndAnItemThatIsNeitherCurrentNorQueuedIsRefusedWithThePartyNamed(): void
    {
        $library = $this->library();
        $host = $this->viewer($library);
        $first = $this->video($library);
        $party = $this->createParty($host, $first);
        $queued = $this->video($library);
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/queue', $host, [
            'requestId' => Uuid::generate()->toString(),
            'item' => ['type' => 'video', 'id' => $queued->getPublicId()->toString()],
        ]), 200);
        $outside = $this->video($library);
        $guest = $this->createTestUser();
        $this->invite($host, $guest, $party);
        $this->join($guest, $party);

        $granted = $this->authenticatedRequest('POST', '/api/stream/sign', $guest, $this->acceptedPlayback($guest, $queued) + ['party' => $party]);
        $refused = $this->authenticatedRequest('POST', '/api/stream/sign', $guest, $this->acceptedPlayback($guest, $outside) + ['party' => $party]);

        $this->assertJsonResponse($granted, 200, 'preparationStage');
        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());

        $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/commands', $host, [
            'requestId' => Uuid::generate()->toString(),
            'action' => 'skip',
        ]), 200);
        $skipped = $this->authenticatedRequest('POST', '/api/stream/sign', $guest, $this->acceptedPlayback($guest, $first) + ['party' => $party]);

        self::assertSame(403, $skipped->getStatusCode(), 'The item the party skipped is no longer granted.');
    }

    public function testAGuestWithoutLibrariesStreamsAJamSongAndSeesTheArtworkAnotherMemberAdded(): void
    {
        $music = $this->mediaLibrary('music');
        [, [$song], $cover] = $this->playableAlbum($music, ['Opening']);
        $host = $this->viewer($music);
        $party = $this->createJam($host, $song);
        $guest = $this->createGuest(GuestAccountExpiry::Week)->user;
        $this->invite($host, $guest, $party);
        $this->join($guest, $party);
        $delivery = ['kind' => 'track', 'id' => $song->getPublicId()->toString(), 'containers' => ['flac'], 'audioCodecs' => ['flac']];

        $refused = $this->authenticatedRequest('POST', '/api/stream/delivery', $guest, $delivery);
        $decision = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/stream/delivery', $guest, $delivery + ['party' => $party]), 200, 'url');
        $this->client->request('GET', $decision['url'], [], [], ['HTTP_RANGE' => 'bytes=0-3']);
        $stream = $this->client->getResponse();
        $item = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $party . '/items/' . $this->partyAs($guest, $party)['currentItem']['publicId'], $guest),
            200,
            'data',
        )['data'];
        $artwork = $this->authenticatedRequest('GET', $item['artworkUrl'], $guest);

        self::assertSame(409, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertSame('original', $decision['kind']);
        self::assertSame($party, $this->queryOf($decision['url'])['party'] ?? null, 'The signed URL names the party.');
        self::assertSame(206, $stream->getStatusCode());
        self::assertSame(['Opening', 'song', 'queued', true], [$item['title'], $item['mediaKind'], $item['state'], $item['current']]);
        self::assertSame(200, $artwork->getStatusCode(), (string) $artwork->getContent());
        self::assertSame('image/webp', $artwork->headers->get('Content-Type'));
        self::assertSame($cover, $this->bodyOf($artwork));
    }

    public function testAPartyItemIsShownOnlyToItsMembersAndItsAlbumCoverOnlyThroughTheParty(): void
    {
        $music = $this->mediaLibrary('music');
        [, [$song]] = $this->playableAlbum($music, ['Opening']);
        $host = $this->viewer($music);
        $party = $this->createJam($host, $song);
        $item = $this->partyAs($host, $party)['currentItem']['publicId'];
        $outsider = $this->viewer($music);
        $uri = self::PARTY_SESSIONS_URI . $party . '/items/' . $item;

        self::assertSame(404, $this->authenticatedRequest('GET', $uri, $outsider)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', $uri . '/artwork', $outsider)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', self::PARTY_SESSIONS_URI . $party . '/items/' . new PublicId()->toString(), $host)->getStatusCode());
        self::assertSame($uri . '/artwork', $this->assertJsonResponse($this->authenticatedRequest('GET', $uri, $host), 200, 'data')['data']['artworkUrl']);
    }

    public function testAfterLeavingTheNextSegmentCompletedVideoAndOriginalRangeFetchesFail(): void
    {
        [$guest, $video, $party] = $this->memberWithoutLibraryAccess();
        $session = $this->startUnderParty($guest, $video, $party);
        $fetches = $this->fetches($guest, $video, $party, $this->jobPublicId($session));
        $before = array_map($this->fetchStatus(...), $fetches);

        $this->assertJsonResponse($this->authenticatedRequest('POST', self::PARTY_SESSIONS_URI . $party . '/leave', $guest), 200);

        self::assertSame(['segment' => 404, 'completed' => 404, 'original' => 206], $before, 'The grant admits every fetch while the member takes part.');
        self::assertSame(['segment' => 409, 'completed' => 409, 'original' => 403], array_map($this->fetchStatus(...), $fetches));
        self::assertSame('cancelled', $this->sessionState($session), 'The leave ends the member\'s playback.');
    }

    public function testDisablingAMembersAccountEndsTheirPartyPlaybackAndTheNextSegmentIsRefused(): void
    {
        [$member, $video, $party] = $this->memberWithoutLibraryAccess();
        $session = $this->startUnderParty($member, $video, $party);
        $segment = $this->fetches($member, $video, $party, $this->jobPublicId($session))['segment'];
        self::assertSame(404, $this->fetchStatus($segment));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DisableUserCommand($member->getPublicId()->toString()));

        self::assertSame(409, $this->fetchStatus($segment));
        self::assertSame('cancelled', $this->sessionState($session), 'The disable ends the member\'s playback once it commits.');
    }

    public function testTheGuestExpiryEndsTheExpiredGuestsPartyPlayback(): void
    {
        // Created first: creating a guest clears the entity manager, which would detach the library.
        $guest = $this->createGuest(GuestAccountExpiry::Day)->user;
        $movies = $this->mediaLibrary('movie');
        $video = $this->playableVideo($movies);
        $host = $this->viewer($movies);
        $party = $this->createParty($host, $video);
        $this->invite($host, $guest, $party);
        $this->join($guest, $party);
        $session = $this->startUnderParty($guest, $video, $party);
        $this->connection->executeStatement(
            "UPDATE users SET guest_expires_at = now() - interval '1 minute' WHERE id = :user",
            ['user' => $guest->getId()->toString()],
        );

        $expiry = new CommandTester(new Application($this->client->getKernel())->find('app:user:guest:expire'));

        self::assertSame(Command::SUCCESS, $expiry->execute([]), $expiry->getDisplay());
        self::assertStringContainsString('Disabled 1 expired guest account', $expiry->getDisplay());
        self::assertSame('cancelled', $this->sessionState($session), 'The expiry ends the guest\'s playback as a disable does.');
    }

    public function testARemovedOrBarredMembersTrackStreamThroughThePartyFails(): void
    {
        $music = $this->mediaLibrary('music');
        [, [$song]] = $this->playableAlbum($music, ['Opening']);
        $host = $this->viewer($music);
        $party = $this->createJam($host, $song);
        [$removed, $barred] = [$this->createTestUser(), $this->createTestUser()];
        foreach ([$removed, $barred] as $member) {
            $this->invite($host, $member, $party);
            $this->join($member, $party);
        }
        $stream = '/api/stream/track?' . http_build_query(['id' => $song->getPublicId()->toString(), 'party' => $party]);
        self::assertSame([200, 200], [
            $this->authenticatedRequest('GET', $stream, $removed)->getStatusCode(),
            $this->authenticatedRequest('GET', $stream, $barred)->getStatusCode(),
        ]);

        self::assertSame(204, $this->authenticatedRequest('DELETE', $this->invitationUri($removed, $party), $host)->getStatusCode());
        $this->connection->executeStatement(
            "INSERT INTO party_bars (id, session_id, user_id, source, created_at) SELECT :id, id, :user, 'removed_by_host', clock_timestamp() FROM party_sessions WHERE public_id = :party",
            ['id' => Uuid::generate()->toString(), 'user' => $barred->getId()->toString(), 'party' => $party],
        );

        self::assertSame(403, $this->authenticatedRequest('GET', $stream, $removed)->getStatusCode());
        self::assertSame(403, $this->authenticatedRequest('GET', $stream, $barred)->getStatusCode(), 'A bar ends the grant whatever the participation row says.');
    }

    public function testAMemberWithoutLibraryAccessGetsTheDeliveryDecisionTrackListsAndSelectedSubtitleOfAPartyVideo(): void
    {
        [$guest, $video, $party, $host] = $this->memberWithoutLibraryAccess();
        $information = '/api/videos/' . $video->getPublicId()->toString() . '/playback-information';
        $subtitle = '/api/videos/' . $video->getPublicId()->toString() . '/subtitle-assets/s2/sign';
        $delivery = [
            'kind' => 'video',
            'id' => $video->getPublicId()->toString(),
            'requestId' => Uuid::generate()->toString(),
            'containers' => ['matroska'],
            'videoCodecs' => ['h264'],
            'audioCodecs' => ['aac'],
            'selectedSubtitleKey' => 's2',
        ];

        $tracks = $this->assertJsonResponse($this->authenticatedRequest('GET', $information . '?party=' . $party, $guest), 200, 'data')['data'];
        $decision = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/stream/delivery', $guest, $delivery + ['party' => $party]), 200, 'kind');
        $readers = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/stream/delivery', $host, ['requestId' => Uuid::generate()->toString()] + $delivery), 200, 'kind');
        $signed = $this->assertJsonResponse($this->authenticatedRequest('POST', $subtitle . '?party=' . $party, $guest), 200, 'url');

        self::assertSame([['aac', 'eng']], array_map(static fn (array $track): array => [$track['codec'], $track['language']], $tracks['audioTracks']));
        self::assertSame(['s2'], array_column($tracks['subtitleTracks'], 'key'));
        self::assertSame('s2', $decision['selectedSubtitleKey']);
        self::assertSame(
            [$readers['kind'], $readers['reason'], $readers['subtitleDelivery']],
            [$decision['kind'], $decision['reason'], $decision['subtitleDelivery']],
            'The member gets the decision a reader of the library gets.',
        );
        self::assertSame($party, $this->queryOf($signed['url'])['party'] ?? null, 'The subtitle URL names the party inside its signature.');
        self::assertSame(404, $this->authenticatedRequest('GET', $information, $guest)->getStatusCode());
        self::assertSame(409, $this->authenticatedRequest('POST', '/api/stream/delivery', $guest, $delivery)->getStatusCode());
    }

    public function testSegmentFetchLatencyWithTheGrantCheckStaysWithinTheBaselineOfTheUnchangedPath(): void
    {
        [$guest, $video, $party, $host] = $this->memberWithoutLibraryAccess();
        $granted = $this->fetches($guest, $video, $party, $this->jobPublicId($this->startUnderParty($guest, $video, $party)))['segment'];
        $own = $this->fetches($host, $video, $party, $this->jobPublicId($this->startUnderParty($host, $video, $party, requestId: Uuid::generate()->toString())))['segment'];
        $this->connection->executeStatement('UPDATE transcode_jobs SET party_id = NULL, party_item_id = NULL WHERE public_id = :job', ['job' => $this->segmentJob($own)]);
        $timings = ['unchanged' => [], 'grant' => []];
        for ($round = 0; $round < 65; ++$round) {
            foreach (['unchanged' => $own, 'grant' => $granted] as $path => $fetch) {
                $started = hrtime(true);
                self::assertSame(404, $this->fetchStatus($fetch));
                if ($round >= 5) {
                    $timings[$path][] = (hrtime(true) - $started) / 1e6;
                }
            }
        }
        $median = array_map(static fn (array $samples): float => self::percentile($samples, 0.5), $timings);
        $baselineP90 = self::percentile($timings['unchanged'], 0.9);
        fwrite(STDERR, sprintf("Segment fetch over 60 requests each: unchanged median %.3f ms (p90 %.3f ms), grant median %.3f ms (p90 %.3f ms)\n", $median['unchanged'], $baselineP90, $median['grant'], self::percentile($timings['grant'], 0.9)));

        self::assertLessThanOrEqual($baselineP90, $median['grant'], 'The grant path\'s median fetch stays within the unchanged path\'s measured spread.');
    }

    /**
     * A member without library access in a watch party of a video whose file exists.
     *
     * @return array{User, VideoEntity, string, User} the member, the video, the party and its host
     */
    private function memberWithoutLibraryAccess(): array
    {
        $movies = $this->mediaLibrary('movie');
        $video = $this->playableVideo($movies);
        $host = $this->viewer($movies);
        $party = $this->createParty($host, $video);
        $guest = $this->createTestUser();
        $this->invite($host, $guest, $party);
        $this->join($guest, $party);

        return [$guest, $video, $party, $host];
    }

    /**
     * The next fetch of each delivery path for the member's playback, signed as the player gets them.
     *
     * @return array{segment: string, completed: string, original: string}
     */
    private function fetches(User $member, VideoEntity $video, string $party, string $job): array
    {
        return [
            'segment' => $this->signed('/api/transcode/' . $job . '/tracks/video/segment.m4s', ['index' => 0, 'generation' => 1]),
            'completed' => $this->signed('/api/transcode/artifacts/' . $job . '/1/master.m3u8', ['party' => $party]),
            'original' => $this->signed('/api/stream/video', ['id' => $video->getPublicId()->toString(), 'owner' => $member->getId()->toString(), 'party' => $party]),
        ];
    }

    private function fetchStatus(string $url): int
    {
        $this->client->request('GET', $url, [], [], ['HTTP_RANGE' => 'bytes=0-99']);

        return $this->client->getResponse()->getStatusCode();
    }

    private function segmentJob(string $url): string
    {
        return explode('/', (string) parse_url($url, PHP_URL_PATH))[3];
    }

    /** @return array<string, mixed> */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    private function bodyOf(Response $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    /** @param list<float> $samples */
    private static function percentile(array $samples, float $rank): float
    {
        sort($samples);

        return $samples[(int) floor($rank * (count($samples) - 1))];
    }

    /**
     * A playback the user started of the video, whose execution a media worker has claimed and
     * accepted, as the refresh of a signing names it.
     *
     * @return array{path: string, requestId: string, refresh: true, jobIds: list<string>}
     */
    private function acceptedPlayback(User $user, VideoEntity $video): array
    {
        $ownership = self::getContainer()->get(TranscodeExecutionOwnershipPort::class);
        [$job, $session, $request] = [Uuid::generate(), Uuid::generate(), Uuid::generate()->toString()];
        $jobPublicId = new PublicId();
        $this->connection->executeStatement(
            'INSERT INTO transcode_jobs (id, public_id, video_id, quality_tier_name, status, reference_count, output_directory, owner_user_id, request_id, created_at, updated_at)'
            . " VALUES (:job, :public, :video, '720p', 'in_progress', 1, '/fixture/party-grant', :user, :request, clock_timestamp(), clock_timestamp())",
            ['job' => $job->toString(), 'public' => $jobPublicId->toString(), 'video' => $video->getId()->toString(), 'user' => $user->getId()->toString(), 'request' => $request],
        );
        $this->connection->executeStatement(
            'INSERT INTO transcode_sessions (id, public_id, user_id, job_id, video_id, state, created_at, updated_at)'
            . " VALUES (:session, :public, :user, :job, :video, 'active', clock_timestamp(), clock_timestamp())",
            ['session' => $session->toString(), 'public' => new PublicId()->toString(), 'user' => $user->getId()->toString(), 'job' => $job->toString(), 'video' => $video->getId()->toString()],
        );
        $this->connection->transactional(static fn (): mixed => $ownership->admit($job, $session, $request, new DesiredTranscodeState(AudioProfile::streamingStereo())));
        $claim = $ownership->claim($job, new MediaWorkerIdentity('baander.app:party-grant', str_repeat('d', 32), 'media', 1));
        self::assertNotNull($claim);
        self::assertTrue($ownership->observe($claim, 'accepted'));

        return [
            'path' => '/api/transcode/' . $video->getPublicId()->toString() . '/master.m3u8',
            'requestId' => $request,
            'refresh' => true,
            'jobIds' => [$jobPublicId->toString()],
        ];
    }
}

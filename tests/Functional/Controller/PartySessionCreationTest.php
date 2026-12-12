<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Creating a party checks its video against the playback authority. The party is a watch party
 * whose queue begins with the video, cued as its current item, and its creator hosts it and
 * takes part in it.
 */
final class PartySessionCreationTest extends TestCase
{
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

    public function testCreatesAPartyForAPlayableVideo(): void
    {
        $data = $this->assertJsonResponse($this->create(['videoId' => $this->video->getPublicId()->toString()]), 201, 'data')['data'];

        self::assertSame($this->video->getPublicId()->toString(), $data['videoId']);
        self::assertSame($this->host->getPublicId()->toString(), $data['hostUserId']);
        self::assertSame('stopped', $data['playbackState']);
        self::assertEquals(0, $data['anchorPosition']);
        self::assertTrue($data['isActive']);
        self::assertArrayNotHasKey('transcodeJobId', $data);
        self::assertSame(1, $this->countParties($this->video));
        self::assertArrayNotHasKey('uuid', $data);
        self::assertStringNotContainsString($this->video->getId()->toString(), json_encode($data, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($this->host->getId()->toString(), json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testThePartyIsAWatchPartyWhoseQueueBeginsWithTheVideoCuedAsItsCurrentItem(): void
    {
        $party = $this->assertJsonResponse($this->create(['videoId' => $this->video->getPublicId()->toString()]), 201, 'data')['data']['publicId'];
        $connection = $this->entityManager->getConnection();

        $session = $connection->fetchAssociative(
            'SELECT id, kind, host_user_id, current_item_id, play_state, ended_at FROM party_sessions WHERE public_id = :party',
            ['party' => $party],
        );
        self::assertIsArray($session);
        $items = $connection->fetchAllAssociative(
            'SELECT id, position, media_kind, video_id, song_id, state, added_by FROM party_items WHERE session_id = :session',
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

    public function testANonexistentVideoIsNotFound(): void
    {
        $this->assertJsonResponse($this->create(['videoId' => (new PublicId())->toString()]), 404);
        self::assertSame(0, $this->countHostedParties());
    }

    public function testAVideoOutsideTheHostsLibrariesIsNotFound(): void
    {
        $hidden = $this->video($this->library());

        $response = $this->assertJsonResponse($this->create(['videoId' => $hidden->getPublicId()->toString()]), 404);
        $missing = $this->assertJsonResponse($this->create(['videoId' => (new PublicId())->toString()]), 404);

        // The response does not reveal that the inaccessible video exists.
        self::assertSame($missing, $response);
        self::assertSame(0, $this->countParties($hidden));
        self::assertSame(0, $this->countHostedParties());
    }

    public function testAMalformedIdentifierIsAValidationError(): void
    {
        $this->assertJsonResponse($this->create(['videoId' => 'not-a-public-id']), 422);
        self::assertSame(0, $this->countHostedParties());
    }

    public function testAKnownInternalVideoUuidIsRejectedWithoutCreatingAParty(): void
    {
        $this->assertJsonResponse($this->create(['videoId' => $this->video->getId()->toString()]), 422);

        self::assertSame(0, $this->countParties($this->video));
        self::assertSame(0, $this->countHostedParties());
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

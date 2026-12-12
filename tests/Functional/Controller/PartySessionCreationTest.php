<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;

/**
 * Creating a party checks its video against the playback authority. The party is a watch party
 * whose queue begins with the video, cued as its current item, and its creator hosts it and
 * takes part in it. Parties must be switched on, the creator allowed to host, and the server
 * below its limit of parties at once; a refusal names its reason in `details.reason`.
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

    public function testWithPartiesSwitchedOffNoPartyIsCreated(): void
    {
        $this->setServerSettings(['party.enabled' => false]);

        $this->assertRefused('parties_switched_off', $this->create(['videoId' => $this->video->getPublicId()->toString()]));
        self::assertSame(0, $this->countHostedParties());
    }

    public function testAHostWhosePermissionASuperAdminWithdrewIsRefusedUntilItIsRestored(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        $permission = '/api/admin/users/' . $this->host->getPublicId()->toString() . '/settings/party.may_host';

        $this->assertJsonResponse($this->authenticatedRequest('PUT', $permission, $superAdmin, ['value' => false]), 200);
        $this->assertRefused('party_may_not_host', $this->create(['videoId' => $this->video->getPublicId()->toString()]));
        self::assertSame(0, $this->countHostedParties());

        $this->assertJsonResponse($this->authenticatedRequest('PUT', $permission, $superAdmin, ['value' => true]), 200);
        $this->assertJsonResponse($this->create(['videoId' => $this->video->getPublicId()->toString()]), 201);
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
        $this->assertRefused('party_may_not_host', $this->create(['videoId' => $this->video->getPublicId()->toString()]));
        self::assertSame(0, $this->countHostedParties());
    }

    public function testAtTheConcurrentLimitANewPartyIsRefusedUntilARunningOneEnds(): void
    {
        $this->setServerSettings(['party.max_concurrent' => 1]);
        $otherLibrary = $this->library();
        $other = $this->viewer($otherLibrary);
        $running = $this->assertJsonResponse($this->create(['videoId' => $this->video->getPublicId()->toString()]), 201, 'data')['data']['publicId'];
        $otherVideo = ['videoId' => $this->video($otherLibrary)->getPublicId()->toString()];

        $this->assertRefused('party_concurrent_limit', $this->authenticatedRequest('POST', self::URI, $other, $otherVideo));

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $running, $this->host), 200);
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $other, $otherVideo), 201);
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

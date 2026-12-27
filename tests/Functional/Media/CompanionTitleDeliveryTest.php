<?php

declare(strict_types=1);

namespace App\Tests\Functional\Media;

use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieVideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryFileIndexEntity;
use App\Session\Application\Port\CompanionAssociationInterface;
use App\Session\Application\Port\PlaybackCoordinationInterface;
use App\Session\Application\Port\PlaybackOperation;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A member starts a title on a companion's receiver. The companion asks for a grant for `prepare` and
 * again for `start`, before the session holds the title, and the receiver fetches the file with it.
 */
final class CompanionTitleDeliveryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/baander-companion-title-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->directory, 0700));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    #[TestWith(['song', '/api/receiver/track'])]
    #[TestWith(['video', '/api/receiver/video'])]
    public function testTheReceiverFetchesTheTitleFromItsPreparationOn(string $kind, string $route): void
    {
        $member = $this->createTestUser();
        $owner = $member->getId();
        $file = $this->directory . '/title.' . ($kind === 'song' ? 'mp3' : 'mp4');
        $bytes = random_bytes(4096);
        file_put_contents($file, $bytes);
        $title = $this->title($owner, $kind, $file);
        $companions = self::getContainer()->get(CompanionAssociationInterface::class);
        $companion = $companions->register($companions->createPairingCode($owner)['code'], 'Living room');
        $sessions = self::getContainer()->get(PlaybackCoordinationInterface::class);
        $registration = ['deviceId' => $companion['deviceId'], 'endpointId' => Uuid::generate()->toString(), 'kind' => 'dlna'];
        $registered = $sessions->execute($owner, PlaybackOperation::Endpoint, $companions->endpointInput($companion['id'], $registration));
        $receiver = $registered['endpoint'];
        $media = ['kind' => $kind, 'publicId' => $title];
        $sessions->execute($owner, PlaybackOperation::Transfer, ['requestId' => Uuid::generate()->toString(), 'expectedRevision' => $registered['revision'],
            'targetIncarnationId' => $receiver['incarnationId'], 'media' => $media]);

        foreach (['prepare' => 'prepared', 'start' => 'started'] as $type => $outcome) {
            $command = $sessions->execute($owner, PlaybackOperation::Snapshot, ['incarnationId' => $receiver['incarnationId']], $receiver['capability'])['commands'][0];
            self::assertSame([$type, $media], [$command['type'], $command['payload']['media']]);
            $grant = $this->asCompanion($companion, '', ['destinationId' => $receiver['destinationId'], 'mediaKind' => $kind, 'mediaPublicId' => $title]);
            self::assertSame($route . '?token=' . $grant['token'], $grant['url']);
            self::assertSame($bytes, $this->fetched($grant['url']));
            $session = $sessions->execute($owner, PlaybackOperation::Acknowledge, ['commandId' => $command['id'], 'attemptId' => $command['attemptId'],
                'revision' => $command['revision'], 'incarnationId' => $receiver['incarnationId'], 'epoch' => $command['epoch'], 'outcome' => $outcome, 'position' => 0.0], $receiver['capability']);
        }

        self::assertSame([$media, $receiver['incarnationId']], [$session['media'], $session['activeIncarnationId']]);
        self::assertSame($grant['id'], $this->asCompanion($companion, '/' . $grant['id'] . '/renew', [])['id']);
        self::assertSame($bytes, $this->fetched($grant['url']));
        // A browser that casts asks for its grant as the member.
        $own = $this->authenticatedRequest('POST', '/api/receiver-grants', $member, ['destinationId' => $receiver['destinationId'], 'mediaKind' => $kind, 'mediaPublicId' => $title]);
        self::assertSame($bytes, $this->fetched($this->assertJsonResponse($own, 200, 'data')['data']['url']));
    }

    /**
     * @param array<string,mixed> $companion
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function asCompanion(array $companion, string $action, array $body): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_BAANDER_COMPANION_CREDENTIAL' => $companion['credential']];
        $this->client->request('POST', '/api/companions/' . $companion['id'] . '/receiver-grants' . $action, [], [], $headers, json_encode($body, JSON_THROW_ON_ERROR));

        return $this->assertJsonResponse($this->client->getResponse(), 200, 'data')['data'];
    }

    private function fetched(string $url): string
    {
        $this->client->request('GET', $url);
        $response = $this->client->getInternalResponse();
        self::assertSame(200, $response->getStatusCode(), $response->getContent());

        return $response->getContent();
    }

    /** @return string the public ID of the song or video that the file holds, in a library the member sees */
    private function title(Uuid $owner, string $kind, string $file): string
    {
        $library = new LibraryEntity('Titles', 'titles-' . bin2hex(random_bytes(8)), $this->directory, $kind === 'song' ? 'music' : 'movie', 'local');
        $this->entityManager->persist($library);
        $title = $kind === 'song' ? $this->song($library, $file) : $this->film($library, $file);
        $this->entityManager->flush();
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($owner, $library->getId());

        return $title->getPublicId()->toString();
    }

    private function song(LibraryEntity $library, string $file): SongEntity
    {
        $album = new AlbumEntity(new PublicId(), $library, 'Arrival', 'album');
        $song = new SongEntity(new PublicId(), $album, 'Tiger', $file, 4096, 'audio/mpeg');
        $this->entityManager->persist($album);
        $this->entityManager->persist($song);

        return $song;
    }

    private function film(LibraryEntity $library, string $file): VideoEntity
    {
        $hash = bin2hex(random_bytes(8));
        $video = new VideoEntity(new PublicId(), $file, $hash);
        $movie = new MovieEntity(new PublicId(), $library, 'Heat');
        $placement = VideoPlacement::create($library->getId(), $video->getId(), basename($file), [], movieId: $movie->getId());
        $entity = new VideoPlacementEntity($library, $video, $placement->getState());
        $entity->movie = $movie;
        $index = new LibraryFileIndexEntity(Uuid::v7(), $library->getId(), $file, $hash, 4096, 'mp4', time(), new DateTimeImmutable());
        foreach ([$video, $movie, new MovieVideoEntity($movie, $video), $entity, $index] as $persisted) {
            $this->entityManager->persist($persisted);
        }

        return $video;
    }
}

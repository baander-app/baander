<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Domain\Model\User;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieVideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryFileIndexEntity;
use App\Media\Application\Port\StoragePortInterface;
use App\Media\Infrastructure\Doctrine\Entity\ImageEntity;
use App\Party\Application\Port\PartyPlaybackGrantPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Media a party test plays: libraries in directories of their own whose files exist on disk, a
 * video the library index holds at its placement, and songs of an album with a stored cover.
 * Call removePlayableMedia() from tearDown().
 *
 * @phpstan-require-extends TestCase
 */
trait PartyPlayableMedia
{
    /** @var list<string> */
    private array $mediaDirectories = [];

    /** @var list<string> */
    private array $storedImages = [];

    private function removePlayableMedia(): void
    {
        new Filesystem()->remove($this->mediaDirectories);
        $storage = self::getContainer()->get(StoragePortInterface::class);
        foreach ($this->storedImages as $path) {
            $storage->delete($path);
        }
    }

    private function mediaLibrary(string $type): LibraryEntity
    {
        $directory = sys_get_temp_dir() . '/baander-party-media-' . (random_bytes(6) |> bin2hex(...));
        mkdir($directory, 0700, true);
        $this->mediaDirectories[] = $directory;
        $library = new LibraryEntity('Party ' . $type, 'party-' . $type . '-' . (random_bytes(8) |> bin2hex(...)), $directory, $type, 'local');
        $this->entityManager->persist($library);
        $this->entityManager->flush();

        return $library;
    }

    /**
     * A film of the movie library whose file exists and is indexed, with an AAC audio stream and an
     * embedded SubRip subtitle in its probe.
     */
    private function playableVideo(LibraryEntity $library, int $height = 720): VideoEntity
    {
        $relativePath = 'film-' . (random_bytes(4) |> bin2hex(...)) . '.mkv';
        $path = $library->getPath() . '/' . $relativePath;
        file_put_contents($path, random_bytes(4096));
        $hash = random_bytes(8) |> bin2hex(...);
        $video = new VideoEntity(new PublicId(), $path, $hash);
        $video->setDuration(1500);
        $video->setWidth(intdiv($height * 16, 9));
        $video->setHeight($height);
        $video->setProbe([
            'containerFormat' => 'matroska',
            'videoCodec' => 'h264',
            'videoStreamIndex' => 0,
            'width' => intdiv($height * 16, 9),
            'height' => $height,
            'duration' => 1500.0,
            'pixFmt' => 'yuv420p',
            'audioStreams' => [['streamIndex' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'eng', 'title' => 'Stereo', 'isDefault' => true]],
            'subtitleStreams' => [['index' => 2, 'language' => 'eng', 'codec' => 'subrip']],
        ]);
        $movie = new MovieEntity(new PublicId(), $library, 'Party film');
        $placement = VideoPlacement::create($library->getId(), $video->getId(), $relativePath, [], movieId: $movie->getId());
        $entity = new VideoPlacementEntity($library, $video, $placement->getState());
        $entity->movie = $movie;
        $index = new LibraryFileIndexEntity(Uuid::v7(), $library->getId(), $path, $hash, 4096, 'mkv', time(), new DateTimeImmutable());
        foreach ([$video, $movie, new MovieVideoEntity($movie, $video), $entity, $index] as $persisted) {
            $this->entityManager->persist($persisted);
        }
        $this->entityManager->flush();

        return $video;
    }

    /**
     * Songs of an album in the music library, each a FLAC file on disk; the album's cover is a
     * stored WebP image.
     *
     * @param non-empty-list<string> $titles
     *
     * @return array{AlbumEntity, list<SongEntity>, string} the album, its songs and the cover's bytes
     */
    private function playableAlbum(LibraryEntity $library, array $titles): array
    {
        $bytes = 'RIFF' . pack('V', 26) . 'WEBPVP8 ' . random_bytes(18);
        $coverPath = 'images/test/party-' . (random_bytes(8) |> bin2hex(...)) . '.webp';
        self::getContainer()->get(StoragePortInterface::class)->storeFromBytes($bytes, $coverPath);
        $this->storedImages[] = $coverPath;
        $cover = new ImageEntity($coverPath, 'webp', 'image/webp', new PublicId(), strlen($bytes), 2, 2, 'album');
        $album = new AlbumEntity(new PublicId(), $library, 'Party album', 'album');
        $album->setCoverImage($cover);
        $songs = [];
        foreach ($titles as $index => $title) {
            $path = $library->getPath() . '/' . $title . '.flac';
            file_put_contents($path, 'fLaC' . random_bytes(2048));
            $song = new SongEntity(new PublicId(), $album, $title, $path, 2052, 'audio/flac');
            $song->setTrack($index + 1);
            $song->setDisc(1);
            $song->setCodec('flac');
            $song->setContainerFormat('flac');
            $song->setStreamIndex(0);
            $song->setChannels(2);
            $songs[] = $song;
        }
        foreach ([$cover, $album, ...$songs] as $persisted) {
            $this->entityManager->persist($persisted);
        }
        $this->entityManager->flush();

        return [$album, $songs, $bytes];
    }

    /** @return string the public ID of the jam the host creates from the song */
    private function createJam(User $host, SongEntity $song): string
    {
        $response = $this->authenticatedRequest('POST', '/api/party/sessions/', $host, [
            'kind' => 'jam',
            'item' => ['type' => 'song', 'id' => $song->getPublicId()->toString()],
        ]);

        return $this->assertJsonResponse($response, 201, 'data')['data']['publicId'];
    }

    /** @return array<string, mixed> the party as the user sees it */
    private function partyAs(User $user, string $party): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/party/sessions/' . $party, $user), 200, 'data')['data'];
    }

    /** @param array<string, scalar|null> $query */
    private function signed(string $path, array $query): string
    {
        return self::getContainer()->get(StreamAuthPortInterface::class)->signUrl($path . '?' . http_build_query($query))['url'];
    }

    /**
     * Starts the member's encode of the video under the party's grant, as a start that names the
     * party admits each quality tier: presentation chosen, without waiting for a media worker, which
     * the functional kernel has none of.
     */
    private function startUnderParty(User $user, VideoEntity $video, string $party, ?QualityTier $tier = null, ?string $requestId = null): TranscodeSession
    {
        $grant = self::getContainer()->get(PartyPlaybackGrantPortInterface::class)->grant($user->getId(), PublicId::fromString($party), $video->getId());
        self::assertNotNull($grant, 'The party\'s grant covers the member and the video.');
        $session = self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateTranscodeSessionCommand(
            userId: $user->getId(),
            videoId: $video->getId(),
            qualityTier: $tier ?? QualityTier::p720(),
            audioProfile: AudioProfile::streamingStereo(),
            requestId: $requestId,
            presentation: new PresentationSelection('encode', $video->getHash(), 0, 1, 'mp4', 'configuration'),
            awaitAcceptance: false,
            party: $grant,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(TranscodeSession::class, $session);

        return $session;
    }

    /** The public ID of the job the session plays. */
    private function jobPublicId(TranscodeSession $session): string
    {
        return (string) self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT public_id FROM transcode_jobs WHERE id = :job',
            ['job' => $session->getJobId()->toString()],
        );
    }

    /** The session's state as stored now. */
    private function sessionState(TranscodeSession $session): string
    {
        return (string) self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT state FROM transcode_sessions WHERE id = :session',
            ['session' => $session->getId()->toString()],
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Functional\Media;

use App\Auth\Domain\Model\User;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieVideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryFileIndexEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The capabilities a destination declares on `POST /api/stream/delivery` decide whether it gets the
 * original file: a player that selects tracks inside the file gets it for any of the file's audio
 * tracks, one that declares HDR and ten bits gets an HDR10 file, and the web app's request, which
 * declares neither, gets what it always got.
 */
final class VideoDeliveryCapabilitiesTest extends TestCase
{
    private const string DELIVERY = '/api/stream/delivery';

    private string $directory;
    private User $viewer;
    private string $hdrMovie;
    private string $sdrMovie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/baander-delivery-capabilities-' . (random_bytes(6) |> bin2hex(...));
        mkdir($this->directory, 0700, true);
        $library = new LibraryEntity('Films', 'films-' . (random_bytes(8) |> bin2hex(...)), $this->directory, 'movie', 'local');
        $this->entityManager->persist($library);
        $this->entityManager->flush();
        $this->hdrMovie = $this->movie($library, 'Heat (1995).mkv', [
            'containerFormat' => 'matroska,webm', 'videoCodec' => 'hevc', 'pixFmt' => 'yuv420p10le',
            'colorSpace' => ['transfer' => 'smpte2084', 'primaries' => 'bt2020', 'matrix' => 'bt2020nc'],
            'audioStreams' => [
                ['streamIndex' => 1, 'codec' => 'truehd', 'channels' => 8, 'language' => 'eng', 'isDefault' => true],
                ['streamIndex' => 2, 'codec' => 'ac3', 'channels' => 6, 'language' => 'eng', 'isDefault' => false],
            ],
        ]);
        $this->sdrMovie = $this->movie($library, 'Ronin (1998).mp4', [
            'containerFormat' => 'mov,mp4,m4a,3gp,3g2,mj2', 'videoCodec' => 'h264', 'pixFmt' => 'yuv420p',
            'colorSpace' => ['transfer' => 'bt709', 'primaries' => 'bt709', 'matrix' => 'bt709'],
            'audioStreams' => [
                ['streamIndex' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'eng', 'isDefault' => true],
                ['streamIndex' => 2, 'codec' => 'aac', 'channels' => 2, 'language' => 'fra', 'isDefault' => false],
            ],
        ]);
        $this->viewer = $this->createTestUser();
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($this->viewer->getId(), $library->getId());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testAPlayerThatSelectsTracksInTheFileGetsTheOriginalForTheAlternateAudioTrack(): void
    {
        $selecting = $this->decide($this->hdrMovie, $this->tvPlayer() + ['audioStreamIndex' => 2, 'selectsTracksInFile' => true]);
        $remuxed = $this->decide($this->hdrMovie, $this->tvPlayer() + ['audioStreamIndex' => 2]);

        self::assertSame('original', $selecting['kind'], json_encode($selecting, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('/api/stream/video?', $selecting['url']);
        self::assertSame(['encoded', 'container_unsupported', 2], [$remuxed['kind'], $remuxed['reason'] ?? null, $remuxed['selection']['audioStreamIndex'] ?? null]);
    }

    public function testAPlayerThatDeclaresHdrAndTenBitsGetsTheHdr10Original(): void
    {
        $hdr = $this->decide($this->hdrMovie, $this->tvPlayer());
        $sdr = $this->decide($this->hdrMovie, ['maxBitDepth' => 8, 'supportsHdr' => false] + $this->tvPlayer());

        self::assertSame('original', $hdr['kind'], json_encode($hdr, JSON_THROW_ON_ERROR));
        self::assertSame(['encoded', 'video_bit_depth_unsupported'], [$sdr['kind'], $sdr['reason'] ?? null]);
    }

    /**
     * The web app's request names neither capability: the original file plays with the file's default
     * audio track, and another track is still encoded, and refused the HDR10 film's original.
     */
    public function testTheWebAppsRequestDecidesAsBefore(): void
    {
        $web = [
            'containers' => ['mp4', 'webm'],
            'videoCodecs' => ['h264', 'hevc', 'av1', 'vp8', 'vp9'],
            'audioCodecs' => ['mp3', 'flac', 'opus', 'vorbis', 'aac', 'pcm_s16le'],
            'transports' => ['file'],
            'maxBitDepth' => 8,
            'supportsHdr' => false,
            'pixelFormats' => ['yuv420p', 'yuvj420p', 'nv12'],
        ];

        $default = $this->decide($this->sdrMovie, $web + ['audioStreamIndex' => 1]);
        $alternate = $this->decide($this->sdrMovie, $web + ['audioStreamIndex' => 2]);
        $hdr = $this->decide($this->hdrMovie, $web);

        self::assertSame('original', $default['kind'], json_encode($default, JSON_THROW_ON_ERROR));
        self::assertSame(['encoded', 'container_unsupported', 2], [$alternate['kind'], $alternate['reason'] ?? null, $alternate['selection']['audioStreamIndex'] ?? null]);
        self::assertSame(['encoded', 'video_pixel_format_unsupported'], [$hdr['kind'], $hdr['reason'] ?? null]);
    }

    /**
     * What a TV box declares: Matroska and MP4 with HEVC at ten bits in HDR, and the surround codecs it
     * decodes, over the original file.
     *
     * @return array<string, mixed>
     */
    private function tvPlayer(): array
    {
        return [
            'containers' => ['matroska', 'mp4'],
            'videoCodecs' => ['h264', 'hevc', 'av1'],
            'audioCodecs' => ['aac', 'ac3', 'eac3', 'dts', 'truehd'],
            'transports' => ['file'],
            'maxBitDepth' => 10,
            'supportsHdr' => true,
            'pixelFormats' => ['yuv420p', 'yuv420p10le'],
            'passthroughAudioCodecs' => ['ac3', 'eac3', 'dts', 'truehd'],
        ];
    }

    /**
     * @param array<string, mixed> $destination
     * @return array<string, mixed>
     */
    private function decide(string $video, array $destination): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('POST', self::DELIVERY, $this->viewer, [
            'kind' => 'video',
            'id' => $video,
            'requestId' => Uuid::generate()->toString(),
            ...$destination,
        ]), 200, 'kind');
    }

    /**
     * A 4K film of the library whose file exists and is indexed, probed as the given streams.
     *
     * @param array<string, mixed> $streams
     * @return string the film's public ID
     */
    private function movie(LibraryEntity $library, string $relativePath, array $streams): string
    {
        $path = $library->getPath() . '/' . $relativePath;
        file_put_contents($path, random_bytes(4096));
        $hash = random_bytes(8) |> bin2hex(...);
        $video = new VideoEntity(new PublicId(), $path, $hash);
        $video->setDuration(7260);
        $video->setWidth(3840);
        $video->setHeight(2160);
        $video->setProbe([
            'videoStreamIndex' => 0,
            'width' => 3840,
            'height' => 2160,
            'duration' => 7260.0,
            ...$streams,
            'subtitleStreams' => [],
        ]);
        $movie = new MovieEntity(new PublicId(), $library, pathinfo($relativePath, PATHINFO_FILENAME));
        $placement = VideoPlacement::create($library->getId(), $video->getId(), $relativePath, [], movieId: $movie->getId());
        $entity = new VideoPlacementEntity($library, $video, $placement->getState());
        $entity->movie = $movie;
        $index = new LibraryFileIndexEntity(Uuid::v7(), $library->getId(), $path, $hash, 4096, pathinfo($path, PATHINFO_EXTENSION), time(), new DateTimeImmutable());
        foreach ([$video, $movie, new MovieVideoEntity($movie, $video), $entity, $index] as $persisted) {
            $this->entityManager->persist($persisted);
        }
        $this->entityManager->flush();

        return $video->getPublicId()->toString();
    }
}

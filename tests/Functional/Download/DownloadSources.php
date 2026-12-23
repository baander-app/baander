<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\User;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieVideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEntity;
use App\Download\Application\Port\DownloadWorkItem;
use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryFileIndexEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Download\KeptDownloadSlot;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\After;
use Symfony\Component\Filesystem\Filesystem;

trait DownloadSources
{
    /** @var list<string> */
    private array $directories = [];

    #[After]
    protected function removeLibraries(): void
    {
        new Filesystem()->remove($this->directories);
    }

    private function library(): LibraryEntity
    {
        $directory = sys_get_temp_dir() . '/baander-download-choices-' . (random_bytes(6) |> bin2hex(...));
        mkdir($directory, 0700, true);
        $this->directories[] = $directory;
        $library = new LibraryEntity('Downloads', 'downloads-' . (random_bytes(8) |> bin2hex(...)), $directory, 'movie', 'local');
        $this->entityManager->persist($library);
        $this->entityManager->flush();

        return $library;
    }

    private function viewer(LibraryEntity $library): User
    {
        $user = $this->createTestUser();
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($user->getId(), $library->getId());

        return $user;
    }

    /**
     * @param list<array<string, mixed>> $audio
     * @param list<array<string, mixed>> $subtitles
     */
    private function video(
        LibraryEntity $library,
        string $filename = 'film.mkv',
        string $containerFormat = 'matroska,webm',
        int $width = 1920,
        int $height = 1080,
        string $videoCodec = 'h264',
        string $pixFmt = 'yuv420p',
        string $transfer = 'bt709',
        array $audio = [['streamIndex' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'eng', 'title' => 'Stereo', 'isDefault' => true]],
        array $subtitles = [],
        ?int $dolbyVisionProfile = null,
        ?float $duration = 1500.0,
    ): VideoEntity {
        $relativePath = (random_bytes(4) |> bin2hex(...)) . '-' . $filename;
        $path = $library->getPath() . '/' . $relativePath;
        file_put_contents($path, random_bytes(4096));
        $hash = random_bytes(8) |> bin2hex(...);
        $video = new VideoEntity(new PublicId(), $path, $hash);
        $video->setDuration($duration === null ? null : (int) $duration);
        $video->setWidth($width);
        $video->setHeight($height);
        $video->setProbe([
            'containerFormat' => $containerFormat,
            'videoCodec' => $videoCodec,
            'videoStreamIndex' => 0,
            'width' => $width,
            'height' => $height,
            'duration' => $duration,
            'pixFmt' => $pixFmt,
            'colorSpace' => ['primaries' => $transfer === 'bt709' ? 'bt709' : 'bt2020', 'transfer' => $transfer, 'matrix' => $transfer === 'bt709' ? 'bt709' : 'bt2020nc'],
            'audioStreams' => $audio,
            'subtitleStreams' => $subtitles,
            'dolbyVisionProfile' => $dolbyVisionProfile,
        ]);
        $movie = new MovieEntity(new PublicId(), $library, 'Download test film');
        $placement = VideoPlacement::create($library->getId(), $video->getId(), $relativePath, [], movieId: $movie->getId());
        $entity = new VideoPlacementEntity($library, $video, $placement->getState());
        $entity->movie = $movie;
        $index = new LibraryFileIndexEntity(Uuid::v7(), $library->getId(), $path, $hash, 4096, pathinfo($filename, PATHINFO_EXTENSION), time(), new DateTimeImmutable());
        foreach ([$video, $movie, new MovieVideoEntity($movie, $video), $entity, $index] as $persisted) {
            $this->entityManager->persist($persisted);
        }
        $this->entityManager->flush();

        return $video;
    }

    private function device(User $member): PublicId
    {
        $device = new PublicId();
        $this->entityManager->getConnection()->insert('devices', [
            'id' => Uuid::v7()->toString(),
            'public_id' => $device->toString(),
            'user_id' => $member->getId()->toString(),
            'device_id' => Uuid::v4()->toString(),
            'created_at' => '2026-12-17 12:00:00+00',
        ]);

        return $device;
    }

    /** @return array<string, mixed> what a device that plays H.264 with AAC in MP4 declares */
    private static function capabilities(): array
    {
        return ['containers' => ['mp4'], 'videoCodecs' => ['h264'], 'audioCodecs' => ['aac'], 'screenClass' => 'desktop'];
    }

    /**
     * A download request: a conversion at 4 Mbit/s unless the selection says otherwise.
     *
     * @param array<string, mixed> $selection
     * @return array<string, mixed>
     */
    private function requestBody(VideoEntity $video, PublicId $device, array $selection = []): array
    {
        return [
            'requestId' => Uuid::v4()->toString(),
            'video' => $video->getPublicId()->toString(),
            'deviceId' => $device->toString(),
            'device' => self::capabilities(),
            'selection' => ($selection['original'] ?? false) === true
                ? $selection
                : ['resolution' => 'source', 'videoCodec' => 'h264', 'audioStreams' => [1], 'rateMode' => 'bitrate', 'rateValue' => 4_000_000, ...$selection],
        ];
    }

    /**
     * @param array<string, mixed> $selection
     * @return array<string, mixed>
     */
    private function create(User $member, VideoEntity $video, PublicId $device, array $selection = []): array
    {
        $download = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads', $member, $this->requestBody($video, $device, $selection)), 201, 'data')['data'];
        $this->directories[] = $_SERVER['CONVERT_STORAGE_PATH'] . '/downloads/' . $download['id'];

        return $download;
    }

    /** @return array<string, mixed> */
    private function show(User $member, string $download): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/downloads/' . $download, $member), 200, 'data')['data'];
    }

    /** Stores a queued conversion at 4 Mbit/s without a request. */
    private function download(User $member, VideoEntity $video, PublicId $device): PublicId
    {
        $download = OfflineDownload::request(
            $member->getId(),
            $device,
            $video->getId(),
            DownloadSelection::converted('source', 'h264', RateMode::Bitrate, 4_000_000, [1]),
            new SourcePin($video->getHash(), 4096, 1_765_000_000),
            Uuid::v4()->toString(),
        );
        self::getContainer()->get(OfflineDownloadRepositoryInterface::class)->add($download);

        return $download->getPublicId();
    }

    private function assign(PublicId|string $download, string $assignments): void
    {
        $this->entityManager->getConnection()->executeStatement('UPDATE offline_downloads SET ' . $assignments . ' WHERE public_id = ?', [(string) $download]);
    }

    private function setUserSetting(User $member, string $key, mixed $value): void
    {
        $uri = '/api/admin/users/' . $member->getPublicId()->toString() . '/settings/' . $key;
        $this->assertJsonResponse($this->authenticatedRequest('PUT', $uri, $this->createSuperAdminUser(), ['value' => $value]), 200);
    }

    /** @return list<string> the keys of every claimable estimate and download */
    private function claimable(): array
    {
        return array_map(static fn (DownloadWorkItem $item): string => $item->key, self::getContainer()->get(DownloadWorkSourceInterface::class)->claimable(20));
    }

    /** Runs every claimable estimate and download as a media child would, with its slot kept throughout. */
    private function work(): void
    {
        $source = self::getContainer()->get(DownloadWorkSourceInterface::class);
        foreach ($this->claimable() as $key) {
            $source->run($key, 'media-child-' . $key, new KeptDownloadSlot(), static fn (): bool => false);
        }
    }
}

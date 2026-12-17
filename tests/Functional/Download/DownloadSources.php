<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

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
    ): VideoEntity {
        $relativePath = (random_bytes(4) |> bin2hex(...)) . '-' . $filename;
        $path = $library->getPath() . '/' . $relativePath;
        file_put_contents($path, random_bytes(4096));
        $hash = random_bytes(8) |> bin2hex(...);
        $video = new VideoEntity(new PublicId(), $path, $hash);
        $video->setDuration(1500);
        $video->setWidth($width);
        $video->setHeight($height);
        $video->setProbe([
            'containerFormat' => $containerFormat,
            'videoCodec' => $videoCodec,
            'videoStreamIndex' => 0,
            'width' => $width,
            'height' => $height,
            'duration' => 1500.0,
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
}

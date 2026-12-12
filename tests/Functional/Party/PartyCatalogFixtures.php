<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Catalog\Domain\Model\TvEpisode;
use App\Catalog\Domain\Model\TvSeason;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\TvEpisodeEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\TvSeasonEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\TvSeriesEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEpisodeEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryFileIndexEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;

/**
 * Series and albums a party test queues from. An episode's file is available while the
 * library index holds its hash at the placement's path; no file exists on disk.
 *
 * @phpstan-require-extends TestCase
 */
trait PartyCatalogFixtures
{
    /**
     * A series in a new TV library whose second season holds the episodes, each in its own file.
     *
     * @return array{LibraryEntity, list<array{episode: TvEpisodeEntity, video: VideoEntity}>}
     */
    private function season(int $episodes): array
    {
        $library = new LibraryEntity('Party shows', 'party-shows-' . bin2hex(random_bytes(8)), '/media/party-shows-' . bin2hex(random_bytes(8)), 'tv_show', 'local');
        $series = new TvSeriesEntity($library, TvSeries::create($library->getId(), 'Party show', 'Party show')->getState());
        $season = new TvSeasonEntity($series, TvSeason::create($series->id, 2)->getState());
        foreach ([$library, $series, $season] as $entity) {
            $this->entityManager->persist($entity);
        }

        $files = [];
        for ($number = 1; $number <= $episodes; ++$number) {
            $episode = new TvEpisodeEntity($series, $season, TvEpisode::create($series->id, $season->id, $number, 'Episode ' . $number)->getState());
            $this->entityManager->persist($episode);
            $files[] = ['episode' => $episode, 'video' => $this->episodeFile($library, $series, $episode)];
        }
        $this->entityManager->flush();

        return [$library, $files];
    }

    private function episodeFile(LibraryEntity $library, TvSeriesEntity $series, TvEpisodeEntity $episode): VideoEntity
    {
        $relativePath = 'S02E' . sprintf('%02d', $episode->episodeNumber) . '.mkv';
        $path = $library->getPath() . '/' . $relativePath;
        $hash = bin2hex(random_bytes(8));
        $video = new VideoEntity(new PublicId(), $path, $hash);
        $video->setDuration(1500);
        $placement = VideoPlacement::create($library->getId(), $video->getId(), $relativePath, [], seriesId: $series->id);
        $placement->assignEpisodes([$episode->id]);
        $entity = new VideoPlacementEntity($library, $video, $placement->getState());
        $entity->series = $series;
        $entity->episodes->add(new VideoPlacementEpisodeEntity($entity, $episode, 0));
        $index = new LibraryFileIndexEntity(Uuid::v7(), $library->getId(), $path, $hash, 1024, 'mkv', time(), new DateTimeImmutable());
        foreach ([$video, $entity, $index] as $persisted) {
            $this->entityManager->persist($persisted);
        }

        return $video;
    }

    /**
     * An album in a new music library with the song titles on one disc, listed in an order other
     * than their track order: the last title is track 1.
     *
     * @param non-empty-list<string> $titles
     *
     * @return array{LibraryEntity, AlbumEntity, list<SongEntity>} the songs by track number
     */
    private function album(array $titles): array
    {
        $library = new LibraryEntity('Party music', 'party-music-' . bin2hex(random_bytes(8)), '/media/party-music-' . bin2hex(random_bytes(8)), 'music', 'local');
        $album = new AlbumEntity(new PublicId(), $library, 'Party album', 'album');
        $this->entityManager->persist($library);
        $this->entityManager->persist($album);

        $count = count($titles);
        $songs = [];
        foreach ($titles as $index => $title) {
            $song = new SongEntity(new PublicId(), $album, $title, $library->getPath() . '/' . $title . '.flac', 1024, 'audio/flac');
            $track = $index === $count - 1 ? 1 : $index + 2;
            $song->setTrack($track);
            $song->setDisc(1);
            $this->entityManager->persist($song);
            $songs[$track] = $song;
        }
        $this->entityManager->flush();
        ksort($songs);

        return [$library, $album, array_values($songs)];
    }

    /** @return array{type: string, id: string, videoId?: string} */
    private static function reference(VideoEntity|TvEpisodeEntity|SongEntity|AlbumEntity $media): array
    {
        return match (true) {
            $media instanceof VideoEntity => ['type' => 'video', 'id' => $media->getPublicId()->toString()],
            $media instanceof TvEpisodeEntity => ['type' => 'episode', 'id' => $media->publicId->toString()],
            $media instanceof SongEntity => ['type' => 'song', 'id' => $media->getPublicId()->toString()],
            $media instanceof AlbumEntity => ['type' => 'album', 'id' => $media->getPublicId()->toString()],
        };
    }
}

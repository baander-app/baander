<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\User;
use App\Catalog\Domain\Model\TvEpisode;
use App\Catalog\Domain\Model\TvSeason;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Repository\TvCatalogRepositoryInterface;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Download\Application\Port\DownloadStorageSpaceInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Media\Application\Port\StoragePortInterface;
use App\Media\Infrastructure\Doctrine\Entity\ImageEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Download\StubDownloadStorageSpace;
use App\Tests\Fixtures\Download\StubOfflineEncode;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\DTO\OfflineFileMetadata;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

/**
 * The title and the file name a download is listed with, and what its file says about its title.
 */
final class DownloadTitleTest extends TestCase
{
    use DownloadSources;

    private StubOfflineEncode $encode;
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->entityManager->getConnection();
        $this->encode = new StubOfflineEncode();
        self::getContainer()->set(OfflineEncodeInterface::class, $this->encode);
        self::getContainer()->set(DownloadStorageSpaceInterface::class, new StubDownloadStorageSpace());
    }

    public function testEachDownloadIsListedWithItsMovieEpisodeOrExtraAndTheNameItsFileIsSavedUnder(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $device = $this->device($member);
        [$movie, $movieId] = $this->movie($library, 'Amélie', 2001);
        [$episode, $episodeId] = $this->episode($library);
        [$trailer] = $this->movie($library, 'Metropolis', 1927);
        $this->connection->executeStatement("UPDATE video_placements SET extra_kind = 'trailer' WHERE video_id = ?", [$trailer->getId()->toString()]);
        $this->connection->executeStatement('DELETE FROM movie_video WHERE video_id = ?', [$trailer->getId()->toString()]);
        $placementId = (string) $this->connection->fetchOne('SELECT public_id FROM video_placements WHERE video_id = ?', [$trailer->getId()->toString()]);
        [$original] = $this->movie($library, 'Nosferatu', 1922);

        foreach ([$movie, $episode, $trailer] as $video) {
            $this->create($member, $video, $device);
        }
        $this->assign($this->create($member, $original, $device)['id'], "selection = '{\"original\": true}'");
        $rows = array_reverse($this->assertJsonResponse($this->authenticatedRequest('GET', '/api/downloads', $member), 200, 'data')['data']);

        self::assertSame(['name' => 'Amélie', 'kind' => 'movie', 'id' => $movieId, 'year' => 2001, 'series' => null, 'seasonNumber' => null, 'episodeNumber' => null], $rows[0]['title']);
        self::assertSame(['name' => 'Launch', 'kind' => 'episode', 'id' => $episodeId, 'year' => 2024, 'series' => 'Orbit', 'seasonNumber' => 1, 'episodeNumber' => 2], $rows[1]['title']);
        self::assertSame(['name' => 'Metropolis - Trailer', 'kind' => 'extra', 'id' => $placementId, 'year' => 1927, 'series' => null, 'seasonNumber' => null, 'episodeNumber' => null], $rows[2]['title']);
        self::assertSame(
            ['Amélie (2001).mp4', 'Orbit - S01E02 - Launch.mp4', 'Metropolis - Trailer (1927).mp4', 'Nosferatu (1922).mkv'],
            array_column($rows, 'fileName'),
        );
    }

    public function testATitleTheMemberMayNoLongerReadIsNotShown(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        [$video] = $this->movie($library, 'Amélie', 2001);
        $download = $this->create($member, $video, $this->device($member))['id'];
        self::getContainer()->get(LibraryAccessPortInterface::class)->revoke($member->getId(), $library->getId());

        $shown = $this->show($member, $download);

        self::assertSame([null, null], [$shown['title'], $shown['fileName']]);
        self::assertSame($video->getPublicId()->toString(), $shown['video']);
    }

    public function testAConvertedFileIsTaggedWithItsTitleAndTheStoredPoster(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $device = $this->device($member);
        [$movie] = $this->movie($library, 'Amélie', 2001);
        $poster = $this->poster('image/jpeg');
        $this->connection->executeStatement('UPDATE movies SET poster_url = ? WHERE title = ?', [$poster['url'], 'Amélie']);
        [$episode] = $this->episode($library);
        $this->create($member, $movie, $device);
        $this->create($member, $episode, $device);

        $this->work();

        self::assertEquals(
            [new OfflineFileMetadata('Amélie', '2001', cover: $poster['path']), new OfflineFileMetadata('Launch', '2024-05-06', 'Orbit', 1, 2)],
            array_map(static fn ($request): OfflineFileMetadata => $request->metadata, $this->encode->encoded),
            'The series\' poster is a provider\'s, which this server does not store.',
        );
    }

    public function testAPosterThatIsNoCoverOrWhoseFileIsGoneIsLeftOut(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $device = $this->device($member);
        $gone = $this->poster('image/jpeg');
        unlink($gone['path']);
        foreach (['Drawn' => $this->poster('image/svg+xml'), 'Gone' => $gone, 'Unknown' => ['url' => '/api/images/' . new PublicId()->toString() . '/file']] as $title => $poster) {
            [$video] = $this->movie($library, $title, null);
            $this->connection->executeStatement('UPDATE movies SET poster_url = ? WHERE title = ?', [$poster['url'], $title]);
            $this->create($member, $video, $device);
        }

        $this->work();

        self::assertEquals(
            [new OfflineFileMetadata('Drawn'), new OfflineFileMetadata('Gone'), new OfflineFileMetadata('Unknown')],
            array_map(static fn ($request): OfflineFileMetadata => $request->metadata, $this->encode->encoded),
        );
    }

    /** @return array{VideoEntity, string} the video and the movie's public ID */
    private function movie(LibraryEntity $library, string $title, ?int $year): array
    {
        $video = $this->video($library);
        $id = $this->connection->fetchOne(
            'UPDATE movies SET title = ?, year = ? WHERE id IN (SELECT movie_id FROM movie_video WHERE video_id = ?) RETURNING public_id',
            [$title, $year, $video->getId()->toString()],
        );

        return [$video, (string) $id];
    }

    /** @return array{VideoEntity, string} the video and the episode's public ID */
    private function episode(LibraryEntity $library): array
    {
        $catalog = self::getContainer()->get(TvCatalogRepositoryInterface::class);
        $series = TvSeries::create($library->getId(), 'Orbit', 'Orbit');
        $series->updateMetadata('Orbit', null, 'https://images.baander.app/orbit.jpg');
        $catalog->saveSeries($series);
        $season = TvSeason::create($series->getId(), 1);
        $catalog->saveSeason($season);
        $episode = TvEpisode::create($series->getId(), $season->getId(), 2, 'Launch', null, new DateTimeImmutable('2024-05-06'));
        $catalog->saveEpisode($episode);
        $catalog->flush();
        $video = $this->video($library);
        $id = $video->getId()->toString();
        $this->connection->executeStatement('DELETE FROM movie_video WHERE video_id = ?', [$id]);
        $placement = $this->connection->fetchOne('UPDATE video_placements SET movie_id = NULL, series_id = ? WHERE video_id = ? RETURNING id', [$series->getId()->toString(), $id]);
        $this->connection->executeStatement('INSERT INTO video_placement_episode (id, placement_id, episode_id, sort_order) VALUES (gen_random_uuid(), ?, ?, 0)', [$placement, $episode->getId()->toString()]);

        return [$video, $episode->getPublicId()->toString()];
    }

    /** @return array{url: string, path: string} a stored image's route and its file */
    private function poster(string $type): array
    {
        $id = new PublicId();
        $relative = 'download-posters/' . $id->toString() . '.jpg';
        $storage = self::getContainer()->get(StoragePortInterface::class);
        $storage->storeFromBytes('a poster', $relative);
        $path = $storage->resolve($relative);
        $this->directories[] = $path;
        $this->entityManager->persist(new ImageEntity($relative, 'jpg', $type, $id, 8, 2, 3, 'movie'));
        $this->entityManager->flush();

        return ['url' => '/api/images/' . $id->toString() . '/file', 'path' => $path];
    }
}

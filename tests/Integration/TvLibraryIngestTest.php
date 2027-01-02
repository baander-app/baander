<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Catalog\Domain\Repository\TvCatalogRepositoryInterface;
use App\Catalog\Domain\ValueObject\VideoName\ExtraKind;
use App\Library\Application\Message\DiscoveredFile;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\TvIdentityRace;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[SkipDatabaseRollback]
final class TvLibraryIngestTest extends TestCase
{
    private TvIdentityRace $fixture;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }
        $this->fixture = new TvIdentityRace();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->close();
        }
        parent::tearDown();
    }

    public function testASeasonAndSpecialsImportIntoOneSeries(): void
    {
        $episode = $this->fixture->video('Show (2011)/Season 01/Show.S01E02.mp4');
        $special = $this->fixture->video('Show (2011)/Specials/Show.S00E01.mp4');
        $this->fixture->ingest($episode);
        $this->fixture->ingest($special);

        self::assertSame([['name' => 'Show', 'year' => 2011]], $this->fixture->connection->fetchAllAssociative('SELECT name, year FROM tv_series'));
        self::assertSame([0, 1], $this->fixture->connection->fetchFirstColumn('SELECT season_number FROM tv_seasons ORDER BY season_number'));
        self::assertSame(2, $this->rowCount('tv_episodes'));
        self::assertSame(2, $this->rowCount('video_placements'));
    }

    public function testATwoEpisodeSpanLinksOneVideoToBothEpisodes(): void
    {
        $this->fixture->ingest($this->fixture->video('Show/Season 02/Show.S02E01-E02.mp4'));

        self::assertSame(1, $this->rowCount('videos'));
        self::assertSame(1, $this->rowCount('video_placements'));
        self::assertSame([1, 2], $this->fixture->connection->fetchFirstColumn('SELECT episode_number FROM tv_episodes ORDER BY episode_number'));
        self::assertSame(2, $this->rowCount('video_placement_episode'));
    }

    public function testTwoFilesParsedWithTheSameEpisodeNumberBecomeVersions(): void
    {
        $first = $this->fixture->video('Show/Season 01/Show.S01E05.mp4');
        $second = $this->fixture->video('Show/Season 01/Show.S01E05.1080p.mp4');
        $this->fixture->ingest($first, $second);

        self::assertSame(1, $this->rowCount('tv_episodes'));
        self::assertSame(2, $this->rowCount('videos'));
        self::assertSame(2, $this->rowCount('video_placements'));
        self::assertSame(1, (int) $this->fixture->connection->fetchOne('SELECT count(DISTINCT episode_id) FROM video_placement_episode'));
    }

    public function testANumberedUnmatchedFileIsPlayableAndAnUnnumberedFileNeedsReview(): void
    {
        $numbered = $this->fixture->video('Show/Season 01/Show.S01E03.mp4');
        $unnumbered = $this->fixture->video('Show/Season 01/finale.mp4');
        $this->fixture->ingest($numbered, $unnumbered);

        self::assertSame(1, $this->rowCount('tv_episodes'));
        self::assertSame([3], $this->fixture->connection->fetchFirstColumn('SELECT episode_number FROM tv_episodes'));
        self::assertSame(1, $this->rowCount('video_placement_episode'));
        $row = $this->placement('Show/Season 01/finale.mp4');
        self::assertNotNull($row['review_reason']);
        self::assertSame(0, (int) $this->fixture->connection->fetchOne(
            'SELECT count(*) FROM video_placement_episode WHERE placement_id = ?',
            [$row['id']],
        ));
    }

    public function testAbsoluteAndDateNumberedFilesRemainVisibleBeforeAMatch(): void
    {
        $absolute = $this->fixture->video('Anime/Anime - 137.mp4');
        $daily = $this->fixture->video('Daily Show/Daily Show 2024-03-14.mp4');
        $this->fixture->ingest($absolute);
        $this->fixture->ingest($daily);

        self::assertSame(2, $this->rowCount('tv_series'));
        self::assertSame(2, $this->rowCount('tv_episodes'));
        self::assertSame(2, $this->rowCount('video_placement_episode'));
        self::assertSame(137, (int) $this->fixture->connection->fetchOne('SELECT absolute_number FROM tv_episodes WHERE absolute_number IS NOT NULL'));
        self::assertSame('2024-03-14', $this->fixture->connection->fetchOne("SELECT air_date::text FROM tv_episodes WHERE air_date IS NOT NULL"));
    }

    public function testExtrasAttachToTheSeriesAndSamplesCreateNoCatalogRows(): void
    {
        $extra = $this->fixture->video('Show/Extras/Interview.mp4');
        $sample = $this->fixture->video('Show/Season 01/Show.S01E01.sample.mp4');
        $this->fixture->ingest($extra);
        $this->fixture->ingest($sample);

        self::assertSame(1, $this->rowCount('tv_series'));
        self::assertSame(1, $this->rowCount('videos'));
        self::assertSame(0, $this->rowCount('tv_episodes'));
        self::assertSame(0, $this->rowCount('video_placement_episode'));
        self::assertSame(ExtraKind::Other->value, $this->placement('Show/Extras/Interview.mp4')['extra_kind']);
    }

    public function testARenamedEpisodeKeepsItsPlacementAndEpisodePublicIds(): void
    {
        $original = $this->fixture->video('Show/Season 01/Show.S01E05.mp4');
        $this->fixture->ingest($original);
        $placement = $this->placement($original->relativePath);
        $episodeId = $this->fixture->connection->fetchOne('SELECT public_id FROM tv_episodes');
        $renamed = 'Show/Season 01/Show.S01E05.Remastered.mp4';
        rename($original->absolutePath, $this->fixture->root . '/' . $renamed);

        $this->fixture->ingest($this->fixture->observe($renamed));

        self::assertSame(1, $this->rowCount('video_placements'));
        self::assertSame($placement['public_id'], $this->placement($renamed)['public_id']);
        self::assertSame($episodeId, $this->fixture->connection->fetchOne('SELECT public_id FROM tv_episodes'));
        self::assertFalse($this->fixture->connection->fetchOne(
            'SELECT available FROM library_file_index WHERE path = ?',
            [$original->absolutePath],
        ));
    }

    public function testAFolderRenameKeepsTheMatchAndNewFilesJoinTheSameSeries(): void
    {
        $original = $this->fixture->video('Show/Season 01/Show.S01E05.mp4');
        $this->fixture->ingest($original);
        $repository = $this->repository();
        $series = $repository->findSeriesByFolder($this->fixture->library->getId(), 'Show');
        self::assertNotNull($series);
        $series->match('tvdb', '121361', ['tvdb' => '121361'], true);
        $series->setOrdering('dvd', ['aired', 'dvd']);
        $repository->saveSeries($series);
        $repository->flush();
        (new Filesystem())->rename($this->fixture->root . '/Show', $this->fixture->root . '/Show (2011)');
        $renamed = $this->fixture->observe('Show (2011)/Season 01/Show.S01E05.mp4');
        $this->fixture->ingest($renamed);
        $this->fixture->ingest($this->fixture->video('Show (2011)/Season 01/Show.S01E07.mp4'));

        self::assertSame(1, $this->rowCount('tv_series'));
        $stored = $repository->findSeriesByFolder($this->fixture->library->getId(), 'Show (2011)');
        self::assertNotNull($stored);
        self::assertTrue($stored->getPublicId()->equals($series->getPublicId()));
        self::assertSame('tvdb', $stored->getMatchedProvider());
        self::assertSame('121361', $stored->getProviderId());
        self::assertSame('dvd', $stored->getOrdering());
        self::assertSame(2, $this->rowCount('tv_episodes'));
    }

    /**
     * The scan publishes each folder by itself. The import can be as fast as the scan, which then has not read the other
     * folder yet.
     *
     * @return iterable<string, array{list<int>, bool}> the folders in the order of their messages, and whether the scan has read all of them
     */
    public static function messagesOfTwoFolders(): iterable
    {
        foreach ([true, false] as $isScanned) {
            yield 'forwards, ' . ($isScanned ? 'scanned' : 'scanning') => [[0, 1], $isScanned];
            yield 'backwards, ' . ($isScanned ? 'scanned' : 'scanning') => [[1, 0], $isScanned];
        }
    }

    /** @param list<int> $order */
    #[DataProvider('messagesOfTwoFolders')]
    public function testASeriesTakesTheFolderThatAnotherLeaves(array $order, bool $isScanned): void
    {
        [$alpha, $beta] = $this->twoSeries('Alpha', 'Beta');
        $this->rename(['Beta' => 'Gamma', 'Alpha' => 'Beta']);

        $this->ingestEach(['Beta/S01E01.mp4', 'Gamma/S01E01.mp4'], $order, $isScanned);

        self::assertSame(['Beta' => $alpha, 'Gamma' => $beta], $this->folders());
        $this->assertNewEpisodesJoin(['Beta' => $alpha, 'Gamma' => $beta]);
    }

    /** @param list<int> $order */
    #[DataProvider('messagesOfTwoFolders')]
    public function testTwoSeriesExchangeTheirFolders(array $order, bool $isScanned): void
    {
        [$alpha, $beta] = $this->twoSeries('Alpha', 'Beta');
        $this->rename(['Alpha' => 'Between', 'Beta' => 'Alpha', 'Between' => 'Beta']);

        $this->ingestEach(['Alpha/S01E01.mp4', 'Beta/S01E01.mp4'], $order, $isScanned);

        self::assertSame(['Alpha' => $beta, 'Beta' => $alpha], $this->folders());
        $this->assertEpisodesAreAvailable();
        $this->assertNewEpisodesJoin(['Alpha' => $beta, 'Beta' => $alpha]);
    }

    /** @param list<string> $messages a file of each folder, in the order of the messages */
    #[TestWith([['Office/S01E01.mp4', 'Office (US)/S01E01.mp4']])]
    #[TestWith([['Office (US)/S01E01.mp4', 'Office/S01E01.mp4']])]
    public function testANewShowInTheFormerFolderOfARenamedOneIsAnotherSeries(array $messages): void
    {
        $this->fixture->ingest($this->fixture->video('Office/S01E01.mp4'));
        $american = $this->folders()['Office'];
        $this->rename(['Office' => 'Office (US)']);
        $this->fixture->video('Office/S01E01.mp4', 'white');
        $this->fixture->video('Office/S01E02.mp4', 'white');

        $this->ingestEach($messages, [0, 1], isScanned: true);

        $folders = $this->folders();
        self::assertSame(['Office', 'Office (US)'], array_keys($folders));
        self::assertSame($american, $folders['Office (US)']);
        $this->assertNewEpisodesJoin($folders);
        self::assertSame(2, $this->rowCount('tv_series'));
    }

    /** The first delivery ran before the scan had read the renamed folder, and failed. */
    public function testARepeatedImportSeesWhatTheScanHasReadMeanwhile(): void
    {
        $this->fixture->ingest($this->fixture->video('Office/S01E01.mp4'));
        $american = $this->folders()['Office'];
        $this->rename(['Office' => 'Office (US)']);
        $new = $this->fixture->video('Office/S01E01.mp4', 'white');
        $this->fixture->connection->beginTransaction();
        $this->fixture->ingest($new);
        $this->fixture->connection->rollBack();
        $this->fixture->manager->clear();

        $this->ingestEach(['Office (US)/S01E01.mp4', 'Office/S01E01.mp4'], [1, 0], isScanned: true);

        $folders = $this->folders();
        self::assertSame(['Office', 'Office (US)'], array_keys($folders));
        self::assertSame($american, $folders['Office (US)']);
        $this->assertNewEpisodesJoin($folders);
    }

    /** Without a sign of the renamed folder the new files join the series, which then has files in two folders. */
    public function testAnImportThatComesAgainLeavesARenamedSeriesInItsFolder(): void
    {
        $this->fixture->ingest($this->fixture->video('Office/S01E01.mp4'));
        $american = $this->folders()['Office'];
        $this->rename(['Office' => 'Office (US)']);
        $new = $this->fixture->video('Office/S01E01.mp4', 'white');
        $this->fixture->ingest($new);
        self::assertSame(['Office' => $american], $this->folders());
        $this->fixture->ingest($this->fixture->observe('Office (US)/S01E01.mp4'));

        $this->fixture->ingest($new);

        self::assertSame(['Office (US)' => $american], $this->folders());
        $this->assertNewEpisodesJoin(['Office (US)' => $american]);
        $later = $this->fixture->video('Office/S01E02.mp4', 'green');
        $this->fixture->ingest($later);
        self::assertNotSame($american, $this->placement($later->relativePath)['series_id']);
    }

    /** Nobody finds the files of the other series any more, which loses its folder and nothing else. */
    public function testASeriesWhoseFilesWereDeletedLeavesItsFolderAndComesBackWithThem(): void
    {
        [$alpha, $beta] = $this->twoSeries('Alpha', 'Beta');
        $filesystem = new Filesystem();
        $filesystem->copy($this->fixture->root . '/Beta/S01E01.mp4', $this->fixture->root . '/kept.mp4');
        $filesystem->remove($this->fixture->root . '/Beta');
        $this->rename(['Alpha' => 'Beta']);

        $this->fixture->ingest($this->fixture->observe('Beta/S01E01.mp4'));

        self::assertEqualsCanonicalizing(['Beta' => $alpha, $beta => $beta], $this->folders());
        self::assertSame($beta, $this->fixture->connection->fetchOne('SELECT series_id FROM tv_episodes WHERE series_id = ?', [$beta]));

        $filesystem->copy($this->fixture->root . '/kept.mp4', $this->fixture->root . '/Gamma/S01E01.mp4');
        $this->fixture->ingest($this->fixture->observe('Gamma/S01E01.mp4'));

        self::assertSame(['Beta' => $alpha, 'Gamma' => $beta], $this->folders());
        self::assertSame(2, $this->rowCount('tv_episodes'));
    }

    /** The marks of the members belong to the episodes of the series, which a better version of each file keeps. */
    public function testNewVersionsOfAllFilesStayInTheSeries(): void
    {
        $this->fixture->ingest($this->fixture->video('Show/Show.S01E01.mp4'), $this->fixture->video('Show/Show.S01E02.mp4'));
        $before = $this->folders();
        new Filesystem()->remove([$this->fixture->root . '/Show/Show.S01E01.mp4', $this->fixture->root . '/Show/Show.S01E02.mp4']);

        $this->fixture->ingest($this->fixture->video('Show/Show.S01E01.1080p.mp4', 'white'));
        $this->fixture->ingest($this->fixture->video('Show/Show.S01E02.1080p.mp4', 'white'));

        self::assertSame($before, $this->folders());
        self::assertSame(2, $this->rowCount('tv_episodes'));
    }

    /** A copy in another folder, such as the clip that a release group puts into each, is no sign of a rename. */
    public function testANewVersionStaysInTheSeriesThatHasACopyInAnotherFolder(): void
    {
        $old = $this->fixture->video('Show/Show.S01E01.mp4');
        $this->fixture->ingest($old);
        $before = $this->folders();
        new Filesystem()->copy($old->absolutePath, $this->fixture->root . '/Other/Show.S01E01.mp4');
        $this->fixture->ingest($this->fixture->observe('Other/Show.S01E01.mp4'));
        new Filesystem()->remove($old->absolutePath);

        $better = $this->fixture->video('Show/Show.S01E01.1080p.mp4', 'white');
        $this->fixture->ingest($better);

        self::assertSame($before, $this->folders());
        self::assertSame($before['Show'], $this->placement($better->relativePath)['series_id']);
        self::assertSame(1, $this->rowCount('tv_episodes'));
    }

    /** The name of the old file decides which of the two the scan lists first. */
    #[TestWith(['Show.S01E05.old.mp4'])]
    #[TestWith(['Show.S01E05.bak.mp4'])]
    public function testABetterFileTakesThePlaceThatAnAdministratorGaveToTheOldOne(string $oldName): void
    {
        $original = $this->fixture->video('Show/Show.S01E05.mp4');
        $this->fixture->ingest($original, $this->fixture->video('Show/Show.S01E07.mp4', 'white'));
        $seventh = $this->fixture->connection->fetchOne('SELECT id FROM tv_episodes WHERE episode_number = 7');
        $repository = $this->repository();
        $stored = $repository->findPlacement($this->fixture->library->getId(), Uuid::fromString($this->placement($original->relativePath)['video_id']));
        self::assertNotNull($stored);
        $stored->assignEpisodes([Uuid::fromString($seventh)], true);
        $repository->savePlacement($stored);
        $repository->flush();
        new Filesystem()->rename($original->absolutePath, "{$this->fixture->root}/Show/{$oldName}");
        $better = $this->fixture->video($original->relativePath, 'blue');
        $files = [$better, $this->fixture->observe("Show/{$oldName}")];
        usort($files, static fn (DiscoveredFile $a, DiscoveredFile $b): int => strcmp($a->absolutePath, $b->absolutePath));

        $this->fixture->ingest(...$files);

        self::assertSame(
            [[$seventh, true], [$seventh, true]],
            $this->fixture->connection->fetchAllNumeric(
                'SELECT link.episode_id, placement.assigned FROM video_placements placement JOIN video_placement_episode link ON link.placement_id = placement.id WHERE placement.relative_path IN (?, ?)',
                [$better->relativePath, "Show/{$oldName}"],
            ),
        );
    }

    public function testASeriesThatStaysKeepsItsFolderFromOneThatMovedIntoIt(): void
    {
        $this->fixture->ingest($this->fixture->video('A/A.S01E01.mp4'), $this->fixture->video('B/B.S01E01.mp4', 'white'));
        $before = $this->folders();
        new Filesystem()->rename($this->fixture->root . '/A/A.S01E01.mp4', $this->fixture->root . '/B/A.S01E01.mp4');

        $this->fixture->ingest($this->fixture->observe('B/A.S01E01.mp4'));

        self::assertSame($before, $this->folders());
        self::assertSame('B/A.S01E01.mp4', $this->fixture->connection->fetchOne('SELECT relative_path FROM video_placements WHERE series_id = ?', [$before['A']]));
    }

    public function testAReplacementAtTheSamePathKeepsAnAdminEpisodeAssignment(): void
    {
        $original = $this->fixture->video('Show/Season 01/Show.S01E05.mp4');
        $this->fixture->ingest($original);
        $placement = $this->placement($original->relativePath);
        $repository = $this->repository();
        $stored = $repository->findPlacement($this->fixture->library->getId(), Uuid::fromString($placement['video_id']));
        self::assertNotNull($stored);
        $stored->assignEpisodes($stored->getEpisodeIds(), true);
        $repository->savePlacement($stored);
        $repository->flush();

        $replacement = $this->fixture->video($original->relativePath, 'blue');
        self::assertNotSame($original->hash, $replacement->hash);
        $this->fixture->ingest($replacement);

        $newPlacement = $this->fixture->connection->fetchAssociative(
            'SELECT p.id, p.assigned FROM video_placements p JOIN videos v ON v.id = p.video_id WHERE v.hash = ?',
            [$replacement->hash],
        );
        self::assertIsArray($newPlacement);
        self::assertTrue($newPlacement['assigned']);
        self::assertSame(
            $stored->getEpisodeIds()[0]->toString(),
            $this->fixture->connection->fetchOne('SELECT episode_id FROM video_placement_episode WHERE placement_id = ?', [$newPlacement['id']]),
        );
        self::assertSame(1, $this->rowCount('tv_episodes'));
    }

    public function testADateAndNumberCollisionNeedsReviewInsteadOfCreatingAnotherVersion(): void
    {
        $numbered = $this->fixture->video('Daily Show/Season 01/Daily Show.S01E05.mp4');
        $this->fixture->ingest($numbered);
        $this->fixture->connection->executeStatement("UPDATE tv_episodes SET air_date = '2024-03-14'");
        $this->fixture->manager->clear();
        $daily = $this->fixture->video('Daily Show/Daily Show 2024-03-14.mp4');
        $this->fixture->ingest($daily);

        self::assertSame(1, $this->rowCount('tv_episodes'));
        self::assertSame('episode_collision', $this->placement($daily->relativePath)['review_reason']);
    }

    public function testAnAbsentFileKeepsItsExistingPlacementAndEpisode(): void
    {
        $file = $this->fixture->video('Show/Season 01/Show.S01E05.mp4');
        $this->fixture->ingest($file);
        $placement = $this->placement($file->relativePath);
        unlink($file->absolutePath);
        $this->fixture->connection->executeStatement('UPDATE library_file_index SET available = false WHERE path = ?', [$file->absolutePath]);

        $this->fixture->ingest($file);

        self::assertSame(1, $this->rowCount('tv_episodes'));
        self::assertSame(1, $this->rowCount('video_placements'));
        self::assertSame($placement['public_id'], $this->placement($file->relativePath)['public_id']);
    }

    public function testASecondAvailablePathForOneHashKeepsItsPlacementAndRecordsTheDuplicate(): void
    {
        $file = $this->fixture->video('Show/Season 01/Show.S01E05.mp4');
        $this->fixture->ingest($file);
        $placement = $this->placement($file->relativePath);
        $duplicatePath = 'Show/Season 01/Show.S01E05.copy.mp4';
        self::assertTrue(copy($file->absolutePath, $this->fixture->root . '/' . $duplicatePath));
        $duplicate = $this->fixture->observe($duplicatePath);

        $this->fixture->ingest($duplicate);
        $this->fixture->ingest($duplicate);

        self::assertSame(1, $this->rowCount('videos'));
        self::assertSame(1, $this->rowCount('video_placements'));
        $stored = $this->placement($file->relativePath);
        self::assertSame($placement['public_id'], $stored['public_id']);
        self::assertSame('duplicate_file', $stored['review_reason']);
        $raw = json_decode($stored['raw_parse'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$duplicatePath], $raw['duplicatePaths']);
    }

    /** The next scan finds a copy on a returning drive unchanged, and does not report it again. */
    public function testACopyOnADisconnectedDriveStaysRecorded(): void
    {
        $file = $this->fixture->video('Show/Season 01/Show.S01E05.mp4');
        $drive = $this->fixture->root . '/drive';
        $copyPath = 'drive/Show/Season 01/Show.S01E05.mp4';
        self::assertTrue(mkdir($drive . '/Show/Season 01', 0700, true));
        self::assertTrue(copy($file->absolutePath, $this->fixture->root . '/' . $copyPath));
        $copy = $this->fixture->observe($copyPath);
        $this->fixture->ingest($file);
        $this->fixture->ingest($copy);
        self::assertTrue(rename($drive . '/Show', $this->fixture->root . '/Elsewhere'));

        $this->fixture->ingest($file);

        $stored = $this->placement($file->relativePath);
        self::assertSame('duplicate_file', $stored['review_reason']);
        self::assertSame([$copyPath], json_decode($stored['raw_parse'], true, flags: JSON_THROW_ON_ERROR)['duplicatePaths']);

        self::assertTrue(rmdir($drive));
        $this->fixture->ingest($file);

        self::assertNull($this->placement($file->relativePath)['review_reason']);
    }

    /** @return array<string, string> the series by folder */
    private function folders(): array
    {
        return $this->fixture->connection->fetchAllKeyValue('SELECT folder_path, id FROM tv_series ORDER BY folder_path');
    }

    /** @return array{string, string} the IDs of two series with one file each, which has the same name in both */
    private function twoSeries(string $first, string $second): array
    {
        $this->fixture->ingest($this->fixture->video("{$first}/S01E01.mp4"));
        $this->fixture->ingest($this->fixture->video("{$second}/S01E01.mp4", 'white'));
        $folders = $this->folders();

        return [$folders[$first], $folders[$second]];
    }

    /** @param array<string, string> $folders the new names by the old ones, one after another */
    private function rename(array $folders): void
    {
        foreach ($folders as $from => $to) {
            new Filesystem()->rename("{$this->fixture->root}/{$from}", "{$this->fixture->root}/{$to}");
        }
    }

    /**
     * @param list<string> $paths a file of each folder; the message has all files of its folder
     * @param list<int>    $order
     */
    private function ingestEach(array $paths, array $order, bool $isScanned): void
    {
        $observe = fn (string $path): array => array_map(
            fn (string $file): DiscoveredFile => $this->fixture->observe(substr($file, strlen($this->fixture->root) + 1)),
            glob(dirname("{$this->fixture->root}/{$path}") . '/*.mp4') ?: [],
        );
        if ($isScanned) {
            array_map($observe, $paths);
        }
        foreach ($order as $place) {
            $this->fixture->ingest(...$observe($paths[$place]));
        }
    }

    /** @param array<string, string> $series by folder */
    private function assertNewEpisodesJoin(array $series): void
    {
        foreach ($series as $folder => $id) {
            $file = $this->fixture->video("{$folder}/S01E09.mp4", 'red');
            $this->fixture->ingest($file);
            self::assertSame($id, $this->placement($file->relativePath)['series_id'], "The new episode in {$folder}.");
        }
    }

    /** Each video has to be available at a file with its contents. */
    private function assertEpisodesAreAvailable(): void
    {
        $hashes = $this->fixture->connection->fetchAllKeyValue('SELECT id, hash FROM videos ORDER BY id');
        $paths = $this->fixture->kernel->getContainer()->get('test.service_container')->get(VideoAvailabilityPortInterface::class)
            ->availablePaths(array_map(Uuid::fromString(...), array_keys($hashes)), LibraryReadScope::restricted([$this->fixture->library->getId()]));
        $found = array_map(static fn (array $ofVideo): string|false => hash_file('xxh3', $ofVideo[0]->absolutePath), $paths);
        ksort($found);

        self::assertSame($hashes, $found);
    }

    private function rowCount(string $table): int
    {
        return (int) $this->fixture->connection->fetchOne('SELECT count(*) FROM ' . $table);
    }

    /** @return array<string, mixed> */
    private function placement(string $relativePath): array
    {
        $row = $this->fixture->connection->fetchAssociative('SELECT * FROM video_placements WHERE relative_path = ?', [$relativePath]);
        self::assertIsArray($row);

        return $row;
    }

    private function repository(): TvCatalogRepositoryInterface
    {
        return $this->fixture->kernel->getContainer()->get('test.service_container')->get(TvCatalogRepositoryInterface::class);
    }
}

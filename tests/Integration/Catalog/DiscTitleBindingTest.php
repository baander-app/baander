<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog;

use App\Auth\Infrastructure\Security\SecurityUser;
use App\Catalog\Application\CommandHandler\DiscBackupObservedHandler;
use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\MemberVideoCatalogReadInterface;
use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Catalog\Application\Port\VideoMatchRequestInterface;
use App\Catalog\Application\Port\VideoPlaybackInformationPort;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Service\DiscTitleAvailability;
use App\Catalog\Application\Service\MovieDiscIngest;
use App\Catalog\Domain\Model\DiscTitleBinding;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Domain\Repository\DiscTitleBindingRepositoryInterface;
use App\Catalog\Domain\Repository\MovieRepositoryInterface;
use App\Catalog\Domain\Repository\TvCatalogRepositoryInterface;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Catalog\Domain\Service\VideoName\MovieNameParser;
use App\Catalog\Infrastructure\DiscTitleVideoLookup;
use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Port\LibraryDiscBackupsInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Repository\DiscBackupObservation;
use App\Media\Application\Port\VideoQualityChoicesPortInterface;
use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Integration\OwnershipPersistenceHarness;
use App\Tests\Unit\Transcode\FreeTranscodeSessionShare;
use App\Transcode\Application\Port\EncodePresentationPort;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\VideoProbePortInterface;
use App\Transcode\Application\Service\TranscodeStartupWait;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\Auth\AuthorizedPlayback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Driver\Statement as DriverStatement;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\ContextualProxy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * @phpstan-import-type DiscMetadata from DiscBackupObserved
 */
final class DiscTitleBindingTest extends TestCase
{
    use OwnershipPersistenceHarness {
        setUp as private startTransaction;
        tearDown as private rollBackTransaction;
    }
    use FreeTranscodeSessionShare;

    private const string BACKUP = 'Heat (1995)/Heat.iso';

    private string $root;
    private Uuid $library;
    private DiscBackupObservation $observations;
    private DiscCandidate $candidate;
    /** @var \ArrayObject<int, string> the title keys probed, in order */
    private \ArrayObject $probed;
    /** @var array<string, true> */
    private array $unreadable = [];
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->startTransaction();
        $this->clock = new MockClock('2026-12-02 20:00:00', 'UTC');
        $this->probed = new \ArrayObject();
        $this->root = sys_get_temp_dir() . '/baander-disc-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/Heat (1995)', 0o755, true);
        file_put_contents($this->root . '/' . self::BACKUP, 'disc image');
        $this->library = $this->createLibrary($this->root);
        $this->observations = new DiscBackupObservation($this->manager);
        $this->candidate = new DiscCandidate($this->root . '/' . self::BACKUP, self::BACKUP, DiscCandidateKind::IsoImage);
    }

    protected function tearDown(): void
    {
        $this->rollBackTransaction();
        if (isset($this->root)) {
            foreach (glob($this->root . '/Heat (1995)/*.iso') ?: [] as $image) {
                @unlink($image);
            }
            @rmdir($this->root . '/Heat (1995)');
            @rmdir($this->root);
        }
    }

    public function testEveryTitleIsBoundOnceAndTheLongestLowestNumberedTitleIsTheMoviesVersion(): void
    {
        $backup = $this->observe($this->metadata());

        $this->ingest($backup);
        $videos = $this->boundVideos($backup);

        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3'], array_keys($videos));
        self::assertCount(3, array_unique($videos));
        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3'], $this->probed->getArrayCopy());
        $placements = $this->versions($backup);
        self::assertCount(1, $placements);
        self::assertSame($videos['dvd:title:2'], $placements[0]['video_id']);
        self::assertSame(self::BACKUP, $placements[0]['relative_path']);
        self::assertSame(['Heat'], $this->connection()->fetchFirstColumn(
            'SELECT m.title FROM movie_video mv JOIN movies m ON m.id = mv.movie_id WHERE mv.video_id = ?',
            [$videos['dvd:title:2']],
        ));
        self::assertSame(0, (int) $this->connection()->fetchOne(
            'SELECT count(*) FROM movie_video WHERE video_id IN (?, ?)',
            [$videos['dvd:title:1'], $videos['dvd:title:3']],
        ));
        self::assertSame('disc:' . $backup->toString() . ':dvd:title:2', $this->connection()->fetchOne(
            'SELECT hash FROM videos WHERE id = ?',
            [$videos['dvd:title:2']],
        ));
        $extras = $this->extras($backup);
        self::assertSame(['dvd:title:1', 'dvd:title:3'], array_keys($extras));
        self::assertSame([$placements[0]['movie_id']], array_column($extras, 'movie_id') |> array_unique(...) |> array_values(...));

        $this->ingest($backup);

        self::assertSame($videos, $this->boundVideos($backup));
        self::assertSame($placements, $this->versions($backup));
        self::assertSame($extras, $this->extras($backup));
        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3'], $this->probed->getArrayCopy());
    }

    /**
     * Shaped like a DVD's bonus disc: menu transitions and short featurettes around one longer
     * linear title, galleries and menus that branch, a padding title, and a title FFmpeg cannot open.
     */
    public function testTheOtherTitlesThatPlayFromStartToEndBecomeExtrasOfTheMovie(): void
    {
        $this->unreadable['dvd:title:8'] = true;
        $metadata = $this->bonusDisc();
        $backup = $this->observe($metadata);

        $this->ingest($backup);
        $videos = $this->boundVideos($backup);

        self::assertSame(['dvd:title:1', 'dvd:title:5', 'dvd:title:6', 'dvd:title:7', 'dvd:title:8', 'dvd:title:15', 'dvd:title:19', 'dvd:title:34'], array_keys($videos));
        $versions = $this->versions($backup);
        self::assertSame([$videos['dvd:title:7']], array_column($versions, 'video_id'));
        $extras = $this->extras($backup);
        self::assertSame(['dvd:title:5', 'dvd:title:6'], array_keys($extras));
        foreach ($extras as $extra) {
            self::assertSame('other', $extra['extra_kind']);
            self::assertSame('other', $extra['parsed_kind']);
            self::assertSame($versions[0]['movie_id'], $extra['movie_id']);
            self::assertSame(self::BACKUP, $extra['relative_path']);
        }
        self::assertSame([$videos['dvd:title:7']], $this->connection()->fetchFirstColumn(
            'SELECT video_id FROM movie_video WHERE movie_id = ?',
            [$versions[0]['movie_id']],
        ));
        $probes = count($this->probed);

        $this->ingest($backup);

        self::assertSame($videos, $this->boundVideos($backup));
        self::assertSame($versions, $this->versions($backup));
        self::assertSame($extras, $this->extras($backup));
        // The title that could not be opened waits for a changed disc or a day before it is probed again.
        self::assertCount($probes, $this->probed);

        // The disc drops title 5 and lists title 9; title 8 opens now.
        unset($this->unreadable['dvd:title:8']);
        $metadata['titles'] = array_values(array_filter($metadata['titles'], static fn (array $title): bool => $title['number'] !== 5));
        $metadata['titles'][] = ['key' => 'dvd:title:9', 'number' => 9, 'duration' => 60.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 60.0]], 'linear' => true];
        $this->observe($metadata);
        $this->ingest($backup);

        $rescanned = $this->boundVideos($backup);
        self::assertSame($videos, array_intersect_key($rescanned, $videos));
        self::assertSame([$videos['dvd:title:7']], array_column($this->versions($backup), 'video_id'));
        $after = $this->extras($backup);
        self::assertSame(['dvd:title:6', 'dvd:title:8', 'dvd:title:9'], array_keys($after));
        self::assertSame($extras['dvd:title:6'], $after['dvd:title:6']);
        self::assertSame(0, (int) $this->connection()->fetchOne(
            'SELECT count(*) FROM video_placements WHERE video_id = ?',
            [$videos['dvd:title:5']],
        ));
    }

    /**
     * Every scan ingests every disc again, so an unchanged disc costs a fixed number of statements
     * however many titles it lists.
     */
    public function testARepeatIngestSendsAsManyStatementsForThirtyTitlesAsForSix(): void
    {
        $repeat = [];
        foreach ([6, 30] as $count) {
            $library = $this->createLibrary($this->root);
            $candidate = new DiscCandidate($this->root . '/' . self::BACKUP, self::BACKUP, DiscCandidateKind::IsoImage);
            $this->observations->reconcile($library, [$candidate], [self::BACKUP => $this->titleTable($count)]);
            $backup = Uuid::fromString((string) $this->connection()->fetchOne(
                'SELECT id FROM library_disc_backups WHERE library_id = ?',
                [$library->toString()],
            ));
            $this->ingest($backup);
            self::assertCount($count - 1, $this->extras($backup));

            // A worker handles each message with a cleared entity manager, so nothing is served from an earlier load.
            $this->manager->clear();
            $repeat[$count] = $this->statements(fn () => $this->ingest($backup));
        }

        self::assertSame(count($repeat[6]), count($repeat[30]), implode("\n", $repeat[30]));
    }

    /**
     * A title whose probe fails stores the time of the failure and is probed again a day later, or
     * when the disc changes. Until then a rescan of the unchanged disc writes no row.
     */
    public function testATitleWhoseProbeFailedIsProbedAgainADayLaterAndAnUnchangedRescanWritesNoRow(): void
    {
        $this->unreadable['dvd:title:3'] = true;
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
        $failed = $videos['dvd:title:3'];
        self::assertSame(['probeFailedAt' => '2026-12-02T20:00:00.000000+00:00'], $this->storedProbe($failed));
        $rows = $this->rowVersions($failed);

        $this->clock->modify('+1 day -1 second');
        $this->manager->clear();
        $writes = array_filter($this->statements(fn () => $this->ingest($backup)), self::isWrite(...));

        self::assertSame([], array_values($writes), 'A rescan of the unchanged disc writes no row.');
        self::assertSame($rows, $this->rowVersions($failed));
        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3'], $this->probed->getArrayCopy());

        $this->clock->modify('+1 second');
        $this->ingest($backup);

        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3', 'dvd:title:3'], $this->probed->getArrayCopy());
        self::assertSame(['probeFailedAt' => '2026-12-03T20:00:00.000000+00:00'], $this->storedProbe($failed));
        self::assertSame($rows['binding'], $this->rowVersions($failed)['binding'], 'The binding keeps its revision and is not written.');

        unset($this->unreadable['dvd:title:3']);
        $this->clock->modify('+1 day');
        $this->ingest($backup);

        self::assertArrayHasKey('videoStreamIndex', $this->storedProbe($failed));
        self::assertSame(
            ['dvd:title:1' => true, 'dvd:title:2' => true, 'dvd:title:3' => true],
            $this->availability($videos, LibraryReadScope::restricted([$this->library])),
        );
        self::assertSame(['dvd:title:1', 'dvd:title:3'], array_keys($this->extras($backup)));
    }

    public function testABatchedBindingWriteRefusesAVideoBoundToAnotherTitle(): void
    {
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
        $bindings = $this->service(DiscTitleBindingRepositoryInterface::class);

        try {
            $bindings->saveAll([new DiscTitleBinding(Uuid::fromString($videos['dvd:title:1']), $backup, DiscTitle::fromKey('dvd:title:9'), str_repeat('c', 16))]);
            self::fail('A Video bound to another title was bound again.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame($videos, $this->boundVideos($backup));
        self::assertNotSame(str_repeat('c', 16), $this->connection()->fetchOne(
            'SELECT source_revision FROM video_disc_titles WHERE video_id = ?',
            [$videos['dvd:title:1']],
        ));
    }

    public function testTheStoredSourceRevisionIsA16HexDigestAndTheTableRefusesA64HexOne(): void
    {
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $video = $this->boundVideos($backup)['dvd:title:1'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', (string) $this->connection()->fetchOne(
            'SELECT source_revision FROM video_disc_titles WHERE video_id = ?',
            [$video],
        ));

        try {
            $this->connection()->executeStatement(
                'UPDATE video_disc_titles SET source_revision = ? WHERE video_id = ?',
                [str_repeat('a', 64), $video],
            );
            self::fail('The table stored a 64-hex source revision.');
        } catch (DriverException $error) {
            self::assertSame('23514', $error->getSQLState());
            self::assertStringContainsString('chk_video_disc_titles_source_revision', $error->getMessage());
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function scanOrders(): iterable
    {
        yield 'the movie disc first' => [false];
        yield 'the bonus disc first' => [true];
    }

    /**
     * A disc whose feature is under half the length of the movie's longest version adds only
     * extras, whichever disc a scan reaches first, and rescans keep it so.
     */
    #[DataProvider('scanOrders')]
    public function testABonusDiscAddsItsFeatureAsAnExtraWhicheverDiscIsScannedFirst(bool $bonusFirst): void
    {
        [$movieDisc, $bonusDisc] = $this->observeWithBonusDisc('Heat (1995)/Heat - Disc 2.iso');
        foreach ($bonusFirst ? [$bonusDisc, $movieDisc] : [$movieDisc, $bonusDisc] as $backup) {
            $this->ingest($backup);
        }

        $movieVideos = $this->boundVideos($movieDisc);
        $versions = $this->versions($movieDisc);
        self::assertSame([$movieVideos['dvd:title:2']], array_column($versions, 'video_id'));
        self::assertSame([], $this->versions($bonusDisc));
        $bonusExtras = $this->extras($bonusDisc);
        self::assertSame(['dvd:title:5', 'dvd:title:6', 'dvd:title:7', 'dvd:title:8'], array_keys($bonusExtras));
        self::assertSame(['other', 'true'], [$bonusExtras['dvd:title:7']['parsed_kind'], $bonusExtras['dvd:title:7']['disc_feature']]);
        $movie = $versions[0]['movie_id'];
        self::assertSame([$movie], array_column($bonusExtras, 'movie_id') |> array_unique(...) |> array_values(...));
        self::assertSame([$movieVideos['dvd:title:2']], $this->connection()->fetchFirstColumn(
            'SELECT video_id FROM movie_video WHERE movie_id = ?',
            [$movie],
        ));

        foreach ([$bonusDisc, $movieDisc, $bonusDisc] as $backup) {
            $this->ingest($backup);
        }

        self::assertSame($versions, $this->versions($movieDisc));
        self::assertSame([], $this->versions($bonusDisc));
        self::assertSame($bonusExtras, $this->extras($bonusDisc));
        $detail = $this->service(MemberVideoCatalogReadInterface::class)->movieDetail(
            PublicId::fromString((string) $this->connection()->fetchOne('SELECT public_id FROM movies WHERE id = ?', [$movie])),
            LibraryReadScope::restricted([$this->library]),
            null,
        );
        self::assertNotNull($detail);
        self::assertCount(1, $detail['videos']);
        self::assertSame(
            [['Heat', 1], ['Heat', 3], ['Heat - Disc 2', 5], ['Heat - Disc 2', 6], ['Heat - Disc 2', 7], ['Heat - Disc 2', 8]],
            array_map(static fn (array $extra): array => [$extra['disc']['name'] ?? null, $extra['disc']['title'] ?? null], $detail['extras']),
        );

        // The movie disc now holds a cut under twice the bonus feature's length, so that feature is a version again.
        $shorter = $this->metadata();
        foreach ([1, 2] as $index) {
            $shorter['titles'][$index]['duration'] = 1500.0;
            $shorter['titles'][$index]['chapters'] = [['number' => 1, 'start' => 0.0, 'end' => 1500.0]];
        }
        $this->observeWithBonusDisc('Heat (1995)/Heat - Disc 2.iso', $shorter);
        $this->ingest($movieDisc);

        $bonusVideos = $this->boundVideos($bonusDisc);
        self::assertSame([$bonusVideos['dvd:title:7']], array_column($this->versions($bonusDisc), 'video_id'));
        self::assertSame($bonusExtras['dvd:title:7']['public_id'], $this->versions($bonusDisc)[0]['public_id']);
        self::assertEqualsCanonicalizing([$movieVideos['dvd:title:2'], $bonusVideos['dvd:title:7']], $this->connection()->fetchFirstColumn(
            'SELECT video_id FROM movie_video WHERE movie_id = ?',
            [$movie],
        ));
    }

    /** A file twice the length of a disc's feature makes the disc a bonus disc at its next ingest. */
    public function testALongerFileVersionMakesADiscOnTheMovieABonusDisc(): void
    {
        $backup = $this->observe($this->bonusDisc());
        $this->ingest($backup);
        $movie = Uuid::fromString((string) $this->versions($backup)[0]['movie_id']);
        $file = Video::create(path: $this->root . '/Heat (1995)/Heat.mkv', hash: str_repeat('a', 64), duration: 6000);
        $this->service(VideoRepositoryInterface::class)->save($file);
        $placements = $this->service(TvCatalogRepositoryInterface::class);
        $placements->savePlacement(VideoPlacement::create($this->library, $file->getId(), 'Heat (1995)/Heat.mkv', [], movieId: $movie));
        $this->service(MovieRepositoryInterface::class)->addVideoForImport($movie, $file->getId());
        $placements->flush();

        $this->ingest($backup);

        self::assertSame([], $this->versions($backup));
        self::assertSame(['dvd:title:5', 'dvd:title:6', 'dvd:title:7', 'dvd:title:8'], array_keys($this->extras($backup)));
        self::assertSame([$file->getId()->toString()], $this->connection()->fetchFirstColumn(
            'SELECT video_id FROM movie_video WHERE movie_id = ?',
            [$movie->toString()],
        ));
    }

    public function testADisappearedBackupMakesItsTitlesUnavailableAndItsReturnRestoresTheSameVideos(): void
    {
        $this->unreadable['dvd:title:3'] = true;
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
        $scope = LibraryReadScope::restricted([$this->library]);

        self::assertSame(['dvd:title:1' => true, 'dvd:title:2' => true, 'dvd:title:3' => false], $this->availability($videos, $scope));
        self::assertSame(['dvd:title:1' => false, 'dvd:title:2' => false, 'dvd:title:3' => false], $this->availability($videos, LibraryReadScope::restricted([$this->createLibrary($this->root)])));

        $this->observations->reconcile($this->library, []);
        self::assertSame(['dvd:title:1' => false, 'dvd:title:2' => false, 'dvd:title:3' => false], $this->availability($videos, $scope));
        self::assertNull($this->service(VideoPortInterface::class)->getSourceMetadata($this->publicId($videos['dvd:title:2']), $scope));

        self::assertTrue($backup->equals($this->observe($this->metadata())));
        $this->ingest($backup);

        self::assertSame($videos, $this->boundVideos($backup));
        self::assertSame(['dvd:title:1' => true, 'dvd:title:2' => true, 'dvd:title:3' => false], $this->availability($videos, $scope));
        // The returned disc lists the same titles, so the title that failed waits out its day.
        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3'], $this->probed->getArrayCopy());
    }

    public function testChangedMetadataRefreshesTheProbeAndPresentationIdentityAndMovesTheFeatureWithinTheMovie(): void
    {
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
        $movie = $this->versions($backup)[0]['movie_id'];
        $extra = $this->extras($backup)['dvd:title:1'];
        $sources = $this->service(VideoPortInterface::class);
        $before = $sources->getSourceMetadata($this->publicId($videos['dvd:title:1']), LibraryReadScope::unrestricted());
        self::assertNotNull($before);

        $changed = $this->metadata();
        $changed['titles'][0]['duration'] = 7200.0;
        $changed['titles'][0]['chapters'][] = ['number' => 2, 'start' => 30.0, 'end' => 7200.0];
        $this->observe($changed);

        self::assertSame(['dvd:title:1' => false, 'dvd:title:2' => false, 'dvd:title:3' => false], $this->availability($videos, LibraryReadScope::unrestricted()));

        $this->ingest($backup);

        self::assertSame($videos, $this->boundVideos($backup));
        self::assertSame(['dvd:title:1' => true, 'dvd:title:2' => true, 'dvd:title:3' => true], $this->availability($videos, LibraryReadScope::unrestricted()));
        self::assertCount(6, $this->probed);
        $after = $sources->getSourceMetadata($this->publicId($videos['dvd:title:1']), LibraryReadScope::unrestricted());
        self::assertNotNull($after);
        self::assertNotSame($before->hash, $after->hash);
        self::assertSame(7200.0, $after->duration);
        $placements = $this->versions($backup);
        self::assertCount(1, $placements);
        self::assertSame($videos['dvd:title:1'], $placements[0]['video_id']);
        self::assertSame($movie, $placements[0]['movie_id']);
        // The extra that became the feature keeps its placement; the former feature becomes an extra.
        self::assertSame($extra['public_id'], $placements[0]['public_id']);
        self::assertSame(['dvd:title:2', 'dvd:title:3'], array_keys($this->extras($backup)));
        self::assertSame([$videos['dvd:title:1']], $this->connection()->fetchFirstColumn(
            'SELECT video_id FROM movie_video WHERE movie_id = ?',
            [$movie],
        ));
    }

    public function testAFeatureTheChangedDiscNoLongerListsLeavesTheMovieButKeepsItsVideo(): void
    {
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
        $movie = $this->versions($backup)[0]['movie_id'];
        $changed = $this->metadata();
        unset($changed['titles'][1]);
        $changed['titles'] = array_values($changed['titles']);
        $this->observe($changed);

        $this->ingest($backup);

        self::assertSame($videos, $this->boundVideos($backup));
        $placements = $this->versions($backup);
        self::assertCount(1, $placements);
        self::assertSame($videos['dvd:title:3'], $placements[0]['video_id']);
        self::assertSame($movie, $placements[0]['movie_id']);
        self::assertSame(['dvd:title:1'], array_keys($this->extras($backup)));
        self::assertSame(0, (int) $this->connection()->fetchOne(
            'SELECT count(*) FROM video_placements WHERE video_id = ?',
            [$videos['dvd:title:2']],
        ));
        self::assertSame([$videos['dvd:title:3']], $this->connection()->fetchFirstColumn(
            'SELECT video_id FROM movie_video WHERE movie_id = ?',
            [$movie],
        ));
        self::assertSame(
            ['dvd:title:1' => true, 'dvd:title:2' => false, 'dvd:title:3' => true],
            $this->availability($videos, LibraryReadScope::unrestricted()),
        );
    }

    public function testADiscTitleOpensThroughItsBackupWithTheDiscTimelineAndChapters(): void
    {
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
        $scope = LibraryReadScope::restricted([$this->library]);

        $source = $this->service(VideoPortInterface::class)->getSourceMetadata($this->publicId($videos['dvd:title:1']), $scope);

        self::assertNotNull($source);
        self::assertEquals(new DiscTitle(DiscFormat::Dvd, 1), $source->discTitle);
        self::assertSame(realpath($this->root . '/' . self::BACKUP), $source->filePath);
        self::assertSame('Heat.iso', $source->filename);
        self::assertSame('application/octet-stream', $source->mimeType);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $source->hash);
        self::assertSame(600.0, $source->duration);
        self::assertSame([0.0, 120.5], $source->chapterStarts);
        self::assertSame([['search' => 0.0, 'start' => 0.1], ['search' => 118.0, 'start' => 120.5]], $source->entryPoints);
        self::assertSame(0, $source->videoStreamIndex);
        self::assertNull($this->service(VideoPortInterface::class)->getSourceMetadata(
            $this->publicId($videos['dvd:title:1']),
            LibraryReadScope::restricted([$this->createLibrary($this->root)]),
        ));

        $information = $this->service(VideoPlaybackInformationPort::class)->information($this->publicId($videos['dvd:title:1']), $scope);

        self::assertNotNull($information);
        self::assertSame([
            ['start' => 0.0, 'end' => 120.5, 'title' => ''],
            ['start' => 120.5, 'end' => 600.0, 'title' => ''],
        ], $information['chapters']);
        self::assertSame(['s2', 's3'], array_column($information['subtitleTracks'], 'key'));
        self::assertSame(['en', 'es'], array_column($information['subtitleTracks'], 'language'));
        self::assertSame([false, false], array_column($information['subtitleTracks'], 'isText'));
    }

    /**
     * A title table scanned before the reader listed Blu-ray entry points has none; the next scan adds
     * the playlist's entry points and keyframe gap to the source the worker opens without changing the
     * title's identity.
     */
    public function testABlurayTitleCarriesItsEntryPointsAndKeyframeGapToItsSource(): void
    {
        $entryPoints = [['offset' => 768, 'start' => 0.0], ['offset' => 13403712, 'start' => 4.000711111]];
        $title = ['key' => 'bluray:playlist:00800', 'number' => 800, 'duration' => 6000.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 6000.0]]];
        $scope = LibraryReadScope::restricted([$this->library]);
        /** @param DiscMetadata $metadata */
        $source = function (array $metadata) use ($scope): ?VideoSourceMetadata {
            $backup = $this->observe($metadata);
            $this->ingest($backup);

            return $this->service(VideoPortInterface::class)->getSourceMetadata($this->publicId($this->boundVideos($backup)['bluray:playlist:00800']), $scope);
        };

        $unlisted = $source(['format' => 'bluray', 'titles' => [$title]]);
        $listed = $source(['format' => 'bluray', 'titles' => [[...$title, 'entryPoints' => $entryPoints, 'keyframeGap' => 1.006933333]]]);

        self::assertNotNull($listed);
        self::assertNotNull($unlisted);
        self::assertEquals(new DiscTitle(DiscFormat::Bluray, 800), $listed->discTitle);
        self::assertSame([$entryPoints, 1.006933333], [$listed->entryPoints, $listed->keyframeGap]);
        self::assertSame([[], null], [$unlisted->entryPoints, $unlisted->keyframeGap]);
        self::assertSame($listed->hash, $unlisted->hash);
    }

    /**
     * A non-linear title plays only part of its chapter table, so the longest linear title becomes
     * the feature; the non-linear one stays bound, and a rescan that marks it moves the feature.
     */
    public function testTheFeatureIsTheLongestLinearTitle(): void
    {
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
        self::assertSame([$videos['dvd:title:2']], array_column($this->versions($backup), 'video_id'));

        $metadata = $this->metadata();
        $metadata['titles'][1]['linear'] = false;
        $metadata['titles'][2]['linear'] = true;
        $this->observe($metadata);
        $this->ingest($backup);

        self::assertSame($videos, $this->boundVideos($backup));
        self::assertSame([$videos['dvd:title:3']], array_column($this->versions($backup), 'video_id'));
        self::assertSame(['dvd:title:1'], array_keys($this->extras($backup)));
        self::assertSame(1, (int) $this->connection()->fetchOne(
            'SELECT count(*) FROM movie_video WHERE video_id IN (?, ?)',
            [$videos['dvd:title:2'], $videos['dvd:title:3']],
        ));
        self::assertSame(
            ['dvd:title:2' => true],
            $this->availability(['dvd:title:2' => $videos['dvd:title:2']], LibraryReadScope::restricted([$this->library])),
        );
        $source = fn (string $key) => $this->service(VideoPortInterface::class)
            ->getSourceMetadata($this->publicId($videos[$key]), LibraryReadScope::restricted([$this->library]));
        self::assertFalse($source('dvd:title:2')?->playsWhole);
        self::assertTrue($source('dvd:title:3')?->playsWhole);
    }

    /** FFmpeg's DVD demuxer refuses a title whose cells all last under a second as padding. */
    public function testASubSecondDvdTitleIsBoundAsUnplayableWithoutAProbe(): void
    {
        $metadata = $this->metadata();
        $metadata['titles'][] = ['key' => 'dvd:title:4', 'number' => 4, 'duration' => 0.5, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 0.5]]];
        $backup = $this->observe($metadata);

        $this->ingest($backup);
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);

        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3', 'dvd:title:4'], array_keys($videos));
        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3'], $this->probed->getArrayCopy());
        self::assertSame('[]', $this->connection()->fetchOne('SELECT probe FROM videos WHERE id = ?', [$videos['dvd:title:4']]));
        self::assertSame(
            ['dvd:title:1' => true, 'dvd:title:2' => true, 'dvd:title:3' => true, 'dvd:title:4' => false],
            $this->availability($videos, LibraryReadScope::restricted([$this->library])),
        );
    }

    public function testTheLookupResolvesBothDirectionsOnlyForAPlayableTitle(): void
    {
        $this->unreadable['dvd:title:3'] = true;
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
        $lookup = new DiscTitleVideoLookup(
            $this->service(VideoRepositoryInterface::class),
            $this->service(DiscTitleAvailability::class),
            $this->service(LibraryDiscBackupsInterface::class),
        );

        $source = $lookup->videoForTitle($backup, 'dvd:title:1');

        self::assertNotNull($source);
        self::assertSame($this->publicId($videos['dvd:title:1'])->toString(), $source->videoPublicId->toString());
        self::assertSame($backup->toString(), $source->backupId->toString());
        self::assertSame($this->library->toString(), $source->libraryId->toString());
        self::assertSame([realpath($this->root), self::BACKUP], [$source->libraryRoot, $source->backupRelativePath]);
        self::assertSame(DiscFormat::Dvd, $source->format);
        self::assertSame('dvd:title:1', $source->titleKey);
        self::assertSame(1, $source->titleNumber);
        self::assertSame([0.0, 120.5], $source->chapterStarts);
        self::assertEquals($source, $lookup->discSourceForVideo($source->videoPublicId));
        self::assertNull($lookup->videoForTitle($backup, 'dvd:title:3'));
        self::assertNull($lookup->videoForTitle($backup, 'dvd:title:9'));

        $this->observations->reconcile($this->library, []);
        self::assertNull($lookup->discSourceForVideo($source->videoPublicId));
    }

    /** A title only the disc's menu reaches has no placement, so its access follows the backup's presence. */
    public function testPlaybackAccessCoversEveryTitleOfAPresentBackupInAnAccessibleLibraryOnly(): void
    {
        $metadata = $this->metadata();
        $metadata['titles'][] = ['key' => 'dvd:title:4', 'number' => 4, 'duration' => 90.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 90.0]], 'linear' => false];
        $backup = $this->observe($metadata);
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
        self::assertArrayNotHasKey('dvd:title:4', $this->extras($backup));
        $member = $this->createUser();
        $stranger = $this->createUser();
        $this->connection()->insert('user_library_access', [
            'user_id' => $member->toString(),
            'library_id' => $this->library->toString(),
        ]);

        foreach ($videos as $video) {
            $this->playback($member)->assertAccess(Uuid::fromString($video));
        }
        $this->assertDenied($stranger, $videos['dvd:title:1']);
        self::assertTrue($this->service(VideoPortInterface::class)->isVisibleByPublicId(
            $this->publicId($videos['dvd:title:1']),
            LibraryReadScope::restricted([$this->library]),
        ));

        $this->observations->reconcile($this->library, []);
        $this->assertDenied($member, $videos['dvd:title:4']);
        $this->playback($member)->assertAccess(Uuid::fromString($videos['dvd:title:2']));
        $this->playback($member)->assertAccess(Uuid::fromString($videos['dvd:title:1']));
    }

    public function testMovieDetailsListTheFeatureAsOneDiscSourceWithAMenuAndTheOtherTitlesAsExtras(): void
    {
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $movie = $this->connection()->fetchOne(
            'SELECT m.public_id FROM movies m JOIN video_placements p ON p.movie_id = m.id WHERE p.relative_path = ? AND p.library_id = ?',
            [self::BACKUP, $this->library->toString()],
        );
        self::assertIsString($movie);

        $detail = $this->service(MemberVideoCatalogReadInterface::class)->movieDetail(
            PublicId::fromString($movie),
            LibraryReadScope::restricted([$this->library]),
            null,
        );

        self::assertNotNull($detail);
        self::assertCount(1, $detail['videos']);
        self::assertSame($this->publicId($this->boundVideos($backup)['dvd:title:2'])->toString(), $detail['videos'][0]['publicId']);
        self::assertSame(['kind' => 'disc', 'format' => 'dvd', 'name' => 'Heat', 'menu' => true, 'playable' => true, 'unavailableReason' => null], $detail['videos'][0]['source']);
        $extras = $this->extras($backup);
        self::assertSame([
            [
                'duration' => 600,
                'placementPublicId' => $extras['dvd:title:1']['public_id'],
                'videoPublicId' => $this->publicId($extras['dvd:title:1']['video_id'])->toString(),
                'kind' => 'other',
                'disc' => ['name' => 'Heat', 'format' => 'dvd', 'title' => 1],
            ],
            [
                'duration' => 6000,
                'placementPublicId' => $extras['dvd:title:3']['public_id'],
                'videoPublicId' => $this->publicId($extras['dvd:title:3']['video_id'])->toString(),
                'kind' => 'other',
                'disc' => ['name' => 'Heat', 'format' => 'dvd', 'title' => 3],
            ],
        ], array_map(
            static fn (array $extra): array => array_intersect_key($extra, array_flip(['placementPublicId', 'videoPublicId', 'duration', 'kind', 'disc'])),
            $detail['extras'],
        ));

        $this->observations->reconcile($this->library, []);
        $gone = $this->service(MemberVideoCatalogReadInterface::class)->movieDetail(
            PublicId::fromString($movie),
            LibraryReadScope::restricted([$this->library]),
            null,
        );
        self::assertSame([], $gone['videos'] ?? []);
        self::assertSame([], $gone['extras'] ?? []);
    }

    public function testAnUnconfirmedObservationBindsNothingAndTheMappingMatchesTheMigratedTable(): void
    {
        $this->observations->reconcile($this->library, [$this->candidate]);
        $backup = Uuid::fromString((string) $this->connection()->fetchOne('SELECT id FROM library_disc_backups WHERE library_id = ?', [$this->library->toString()]));

        $this->handler()(new DiscBackupObserved($backup, $this->library, self::BACKUP, DiscCandidateKind::IsoImage, true, null));
        $this->ingest($backup);

        self::assertSame([], $this->boundVideos($backup));
        self::assertCount(0, $this->probed);
        $this->assertSchemaComparisonIsClean(['video_disc_titles']);
    }

    /** @param DiscMetadata $metadata */
    private function observe(array $metadata): Uuid
    {
        $this->observations->reconcile($this->library, [$this->candidate], [self::BACKUP => $metadata]);

        return $this->backupAt(self::BACKUP);
    }

    /**
     * @param DiscMetadata|null $movieDisc the title table of {@see self::BACKUP}, by default {@see metadata()}
     * @return array{Uuid, Uuid} the backup of {@see self::BACKUP} and a bonus disc beside it
     */
    private function observeWithBonusDisc(string $bonusPath, ?array $movieDisc = null): array
    {
        file_put_contents($this->root . '/' . $bonusPath, 'disc image');
        $bonus = new DiscCandidate($this->root . '/' . $bonusPath, $bonusPath, DiscCandidateKind::IsoImage);
        $this->observations->reconcile(
            $this->library,
            [$this->candidate, $bonus],
            [self::BACKUP => $movieDisc ?? $this->metadata(), $bonusPath => $this->bonusDisc()],
        );

        return [$this->backupAt(self::BACKUP), $this->backupAt($bonusPath)];
    }

    private function backupAt(string $relativePath): Uuid
    {
        return Uuid::fromString((string) $this->connection()->fetchOne(
            'SELECT id FROM library_disc_backups WHERE library_id = ? AND relative_path = ?',
            [$this->library->toString(), $relativePath],
        ));
    }

    private function ingest(Uuid $backup): void
    {
        $observed = $this->service(LibraryDiscBackupsInterface::class)->findConfirmed([$backup])[$backup->toString()] ?? null;
        if ($observed === null) {
            $this->ingester()->ingest($backup);

            return;
        }
        $this->handler()($observed);
    }

    private function handler(): DiscBackupObservedHandler
    {
        return new DiscBackupObservedHandler(
            $this->ingester(),
            $this->createStub(VideoMatchRequestInterface::class),
            new NullLogger(),
        );
    }

    private function ingester(): MovieDiscIngest
    {
        $probe = new class($this->probed, $this->unreadable) implements VideoProbePortInterface {
            /**
             * @param \ArrayObject<int, string> $probed
             * @param array<string, true>       $unreadable
             */
            public function __construct(private readonly \ArrayObject $probed, private readonly array $unreadable)
            {
            }

            public function probeVideo(string $sourcePath): VideoProbeResult
            {
                throw new RuntimeException('A disc title is never probed as a file.');
            }

            public function probeDiscTitle(string $sourcePath, DiscTitle $title): VideoProbeResult
            {
                $this->probed[] = $title->key();
                if (isset($this->unreadable[$title->key()])) {
                    throw new RuntimeException('Title cannot be opened.');
                }

                return VideoProbeResult::fromSerialized([
                    'duration' => 1.0,
                    'containerFormat' => 'dvdvideo',
                    'videoStreamIndex' => 0,
                    'width' => 720,
                    'height' => 480,
                    'framerate' => 29.97,
                    'videoCodec' => 'mpeg2video',
                    'pixFmt' => 'yuv420p',
                    'audioStreams' => [['streamIndex' => 1, 'codec' => 'ac3', 'channels' => 6, 'language' => 'eng', 'isDefault' => true]],
                    'subtitleStreams' => [
                        ['index' => 2, 'codec' => 'dvd_subtitle', 'language' => 'eng'],
                        ['index' => 3, 'codec' => 'dvd_subtitle', 'language' => 'spa'],
                    ],
                    'chapters' => [['start' => 0.0, 'end' => 1.0, 'title' => 'probe chapter']],
                ]);
            }
        };

        return new MovieDiscIngest(
            $this->service(LibraryDiscBackupsInterface::class),
            $this->service(DiscTitleBindingRepositoryInterface::class),
            $this->service(VideoRepositoryInterface::class),
            $this->service(MovieRepositoryInterface::class),
            $this->service(TvCatalogRepositoryInterface::class),
            new MovieNameParser(),
            $probe,
            $this->service(LibraryMediaFilesInterface::class),
            $this->service(TransactionPortInterface::class),
            new NullLogger(),
            $this->clock,
        );
    }

    /** @return DiscMetadata */
    private function metadata(): array
    {
        return [
            'format' => 'dvd',
            'titles' => [
                [
                    'key' => 'dvd:title:1',
                    'number' => 1,
                    'duration' => 600.0,
                    'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 120.5], ['number' => 2, 'start' => 120.5, 'end' => 600.0]],
                    'entryPoints' => [['search' => 0.0, 'start' => 0.1], ['search' => 118.0, 'start' => 120.5]],
                ],
                ['key' => 'dvd:title:2', 'number' => 2, 'duration' => 6000.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 6000.0]]],
                ['key' => 'dvd:title:3', 'number' => 3, 'duration' => 6000.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 6000.0]]],
            ],
        ];
    }

    /** @return DiscMetadata */
    private function bonusDisc(): array
    {
        $title = static fn (int $number, float $duration, bool $linear = true): array => [
            'key' => 'dvd:title:' . $number,
            'number' => $number,
            'duration' => $duration,
            'chapters' => [['number' => 1, 'start' => 0.0, 'end' => $duration]],
            'linear' => $linear,
        ];

        return [
            'format' => 'dvd',
            'titles' => [
                $title(1, 2.0),
                $title(5, 30.0),
                $title(6, 64.0),
                $title(7, 980.0),
                $title(8, 45.0),
                $title(15, 115.0, linear: false),
                $title(19, 0.5),
                $title(34, 1200.0, linear: false),
            ],
        ];
    }

    /** @return DiscMetadata a feature and the given count less one featurettes */
    private function titleTable(int $count): array
    {
        $titles = [];
        foreach (range(1, $count) as $number) {
            $duration = $number === 1 ? 6000.0 : 60.0;
            $titles[] = ['key' => 'dvd:title:' . $number, 'number' => $number, 'duration' => $duration, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => $duration]], 'linear' => true];
        }

        return ['format' => 'dvd', 'titles' => $titles];
    }

    /**
     * The statements an operation sends: each execution of a prepared statement and each direct
     * query. The kernel's connection is already open inside the test's transaction, so the driver
     * connection of the instance behind its Swoole service proxy is wrapped for the operation's
     * duration.
     *
     * @return list<string>
     */
    private function statements(callable $operation): array
    {
        /** @var \ArrayObject<int, string> $sent */
        $sent = new \ArrayObject();
        $connection = $this->connection();
        $connection = $connection instanceof ContextualProxy ? $connection->getServicePool()->get() : $connection;
        self::assertInstanceOf(Connection::class, $connection);
        $driver = \Closure::bind(
            static fn (Connection $connection): ?DriverConnection => $connection->_conn,
            null,
            Connection::class,
        );
        $replace = \Closure::bind(
            static function (Connection $connection, ?DriverConnection $replacement): void {
                $connection->_conn = $replacement;
            },
            null,
            Connection::class,
        );
        $wrapped = $driver($connection) ?? throw new RuntimeException('The test connection is open.');
        $replace($connection, new class($wrapped, $sent) extends AbstractConnectionMiddleware {
            /** @param \ArrayObject<int, string> $sent */
            public function __construct(DriverConnection $connection, private readonly \ArrayObject $sent)
            {
                parent::__construct($connection);
            }

            public function prepare(string $sql): DriverStatement
            {
                return new class(parent::prepare($sql), $this->sent, $sql) extends AbstractStatementMiddleware {
                    /** @param \ArrayObject<int, string> $sent */
                    public function __construct(DriverStatement $statement, private readonly \ArrayObject $sent, private readonly string $sql)
                    {
                        parent::__construct($statement);
                    }

                    public function execute(): DriverResult
                    {
                        $this->sent[] = $this->sql;

                        return parent::execute();
                    }
                };
            }

            public function query(string $sql): DriverResult
            {
                $this->sent[] = $sql;

                return parent::query($sql);
            }

            public function exec(string $sql): int|string
            {
                $this->sent[] = $sql;

                return parent::exec($sql);
            }
        });
        try {
            $operation();
        } finally {
            $replace($connection, $wrapped);
        }

        return array_values($sent->getArrayCopy());
    }

    private static function isWrite(string $sql): bool
    {
        return preg_match('/^\s*(INSERT|UPDATE|DELETE|MERGE)\b/i', $sql) === 1;
    }

    /**
     * The physical row versions of a title's Video and binding; a write of either moves its row.
     *
     * @return array{video: string, binding: string}
     */
    private function rowVersions(string $video): array
    {
        return [
            'video' => (string) $this->connection()->fetchOne('SELECT ctid::text FROM videos WHERE id = ?', [$video]),
            'binding' => (string) $this->connection()->fetchOne('SELECT ctid::text FROM video_disc_titles WHERE video_id = ?', [$video]),
        ];
    }

    /** @return array<string, mixed> */
    private function storedProbe(string $video): array
    {
        $probe = json_decode((string) $this->connection()->fetchOne('SELECT probe FROM videos WHERE id = ?', [$video]), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($probe);

        return $probe;
    }

    /** @return array<string, string> video UUIDs by title key, in title order */
    private function boundVideos(Uuid $backup): array
    {
        $videos = $this->connection()->fetchAllKeyValue(
            'SELECT title_key, video_id FROM video_disc_titles WHERE disc_backup_id = ?',
            [$backup->toString()],
        );
        ksort($videos, SORT_NATURAL);

        return $videos;
    }

    /** @return list<array<string, mixed>> the placements of the backup's titles that are versions of a movie */
    private function versions(Uuid $backup): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT p.public_id, p.video_id, p.movie_id, p.relative_path FROM video_placements p JOIN video_disc_titles t ON t.video_id = p.video_id WHERE t.disc_backup_id = ? AND p.extra_kind IS NULL ORDER BY p.video_id',
            [$backup->toString()],
        );
    }

    /** @return array<string, array<string, mixed>> the placements of the backup's titles that are extras, by title key in title order */
    private function extras(Uuid $backup): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            <<<'SQL'
                SELECT t.title_key, p.public_id, p.video_id, p.movie_id, p.relative_path, p.extra_kind,
                       p.raw_parse->>'extraKind' AS parsed_kind, p.raw_parse->>'discFeature' AS disc_feature
                FROM video_placements p JOIN video_disc_titles t ON t.video_id = p.video_id
                WHERE t.disc_backup_id = ? AND p.extra_kind IS NOT NULL
                SQL,
            [$backup->toString()],
        );
        $extras = array_column($rows, null, 'title_key');
        ksort($extras, SORT_NATURAL);

        return $extras;
    }

    /**
     * @param array<string, string> $videos
     * @return array<string, bool>
     */
    private function availability(array $videos, LibraryReadScope $scope): array
    {
        $available = $this->service(VideoAvailabilityPortInterface::class)->forVideos(
            array_map(Uuid::fromString(...), $videos) |> array_values(...),
            $scope,
        );

        return array_map(static fn (string $video): bool => $available[$video], $videos);
    }

    private function publicId(string $video): PublicId
    {
        return PublicId::fromString((string) $this->connection()->fetchOne('SELECT public_id FROM videos WHERE id = ?', [$video]));
    }

    private function playback(Uuid $user): AuthorizedPlayback
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($user->toString(), 'viewer@baander.app', ''));
        $security->method('isGranted')->willReturn(false);

        return new AuthorizedPlayback(
            $security,
            $this->connection(),
            $this->createStub(MessageBusInterface::class),
            new NativeClock(),
            $this->createStub(AllowedQualityTiersPortInterface::class),
            $this->freeSessionShare(),
            $this->createStub(EncodePresentationPort::class),
            $this->createStub(MediaExecutionPolicyInterface::class),
            $this->createStub(VideoQualityChoicesPortInterface::class),
            new TranscodeStartupWait($this->createStub(TranscodeExecutionOwnershipPort::class), $this->createStub(SleeperInterface::class), $this->freeSessionShare()),
        );
    }

    private function assertDenied(Uuid $user, string $video): void
    {
        try {
            $this->playback($user)->assertAccess(Uuid::fromString($video));
            self::fail('Playback access was granted.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
    }

    private function createLibrary(string $root): Uuid
    {
        $library = new LibraryEntity('Movies', 'movies-' . new Uuid(), $root, 'movie', 'local');
        $this->manager->persist($library);
        $this->manager->flush();

        return $library->getId();
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function service(string $id): object
    {
        $service = $this->kernel->getContainer()->get('test.service_container')->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }
}

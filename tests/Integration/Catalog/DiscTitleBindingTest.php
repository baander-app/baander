<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog;

use App\Auth\Infrastructure\Security\SecurityUser;
use App\Catalog\Application\CommandHandler\DiscBackupObservedHandler;
use App\Catalog\Application\Port\MemberVideoCatalogReadInterface;
use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Catalog\Application\Port\VideoMatchRequestInterface;
use App\Catalog\Application\Port\VideoPlaybackInformationPort;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Service\DiscTitleAvailability;
use App\Catalog\Application\Service\MovieDiscIngest;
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
use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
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
use App\Transcode\Application\Port\VideoProbePortInterface;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\Auth\AuthorizedPlayback;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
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

    protected function setUp(): void
    {
        $this->startTransaction();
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
            @unlink($this->root . '/' . self::BACKUP);
            @rmdir($this->root . '/Heat (1995)');
            @rmdir($this->root);
        }
    }

    public function testEveryTitleIsBoundOnceAndOnlyTheLongestLowestNumberedTitleIsPlacedOnTheMovie(): void
    {
        $backup = $this->observe($this->metadata());

        $this->ingest($backup);
        $videos = $this->boundVideos($backup);

        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3'], array_keys($videos));
        self::assertCount(3, array_unique($videos));
        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3'], $this->probed->getArrayCopy());
        $placements = $this->placements($backup);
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

        $this->ingest($backup);

        self::assertSame($videos, $this->boundVideos($backup));
        self::assertSame($placements, $this->placements($backup));
        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3'], $this->probed->getArrayCopy());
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
        self::assertSame(['dvd:title:1', 'dvd:title:2', 'dvd:title:3', 'dvd:title:3'], $this->probed->getArrayCopy());
    }

    public function testChangedMetadataRefreshesTheProbeAndPresentationIdentityAndMovesTheFeatureWithinTheMovie(): void
    {
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
        $movie = $this->placements($backup)[0]['movie_id'];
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
        $placements = $this->placements($backup);
        self::assertCount(1, $placements);
        self::assertSame($videos['dvd:title:1'], $placements[0]['video_id']);
        self::assertSame($movie, $placements[0]['movie_id']);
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
        $movie = $this->placements($backup)[0]['movie_id'];
        $changed = $this->metadata();
        unset($changed['titles'][1]);
        $changed['titles'] = array_values($changed['titles']);
        $this->observe($changed);

        $this->ingest($backup);

        self::assertSame($videos, $this->boundVideos($backup));
        $placements = $this->placements($backup);
        self::assertCount(1, $placements);
        self::assertSame($videos['dvd:title:3'], $placements[0]['video_id']);
        self::assertSame($movie, $placements[0]['movie_id']);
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
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $source->hash);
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
     * A non-linear title plays only part of its chapter table, so the longest linear title becomes
     * the feature; the non-linear one stays bound, and a rescan that marks it moves the feature.
     */
    public function testTheFeatureIsTheLongestLinearTitle(): void
    {
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
        self::assertSame([$videos['dvd:title:2']], array_column($this->placements($backup), 'video_id'));

        $metadata = $this->metadata();
        $metadata['titles'][1]['linear'] = false;
        $metadata['titles'][2]['linear'] = true;
        $this->observe($metadata);
        $this->ingest($backup);

        self::assertSame($videos, $this->boundVideos($backup));
        self::assertSame([$videos['dvd:title:3']], array_column($this->placements($backup), 'video_id'));
        self::assertSame(1, (int) $this->connection()->fetchOne(
            'SELECT count(*) FROM movie_video WHERE video_id IN (?, ?)',
            [$videos['dvd:title:2'], $videos['dvd:title:3']],
        ));
        self::assertSame(
            ['dvd:title:2' => true],
            $this->availability(['dvd:title:2' => $videos['dvd:title:2']], LibraryReadScope::restricted([$this->library])),
        );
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
        self::assertSame(self::BACKUP, $source->backupRelativePath);
        self::assertSame(realpath($this->root . '/' . self::BACKUP), $source->backupPath);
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

    public function testPlaybackAccessCoversEveryTitleOfAPresentBackupInAnAccessibleLibraryOnly(): void
    {
        $backup = $this->observe($this->metadata());
        $this->ingest($backup);
        $videos = $this->boundVideos($backup);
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
        $this->assertDenied($member, $videos['dvd:title:1']);
        $this->playback($member)->assertAccess(Uuid::fromString($videos['dvd:title:2']));
    }

    public function testMovieDetailsListTheFeatureAsOneDiscSourceWithAMenu(): void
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
        self::assertSame(['kind' => 'disc', 'format' => 'dvd', 'menu' => true, 'playable' => true, 'unavailableReason' => null], $detail['videos'][0]['source']);
        self::assertSame([], $detail['extras']);

        $this->observations->reconcile($this->library, []);
        $gone = $this->service(MemberVideoCatalogReadInterface::class)->movieDetail(
            PublicId::fromString($movie),
            LibraryReadScope::restricted([$this->library]),
            null,
        );
        self::assertSame([], $gone['videos'] ?? []);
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

        return Uuid::fromString((string) $this->connection()->fetchOne(
            'SELECT id FROM library_disc_backups WHERE library_id = ? AND relative_path = ?',
            [$this->library->toString(), self::BACKUP],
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

    /** @return array<string, string> video UUIDs by title key */
    private function boundVideos(Uuid $backup): array
    {
        return $this->connection()->fetchAllKeyValue(
            'SELECT title_key, video_id FROM video_disc_titles WHERE disc_backup_id = ? ORDER BY title_key',
            [$backup->toString()],
        );
    }

    /** @return list<array<string, mixed>> */
    private function placements(Uuid $backup): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT p.video_id, p.movie_id, p.relative_path FROM video_placements p JOIN video_disc_titles t ON t.video_id = p.video_id WHERE t.disc_backup_id = ? ORDER BY p.video_id',
            [$backup->toString()],
        );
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

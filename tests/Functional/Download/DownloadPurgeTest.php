<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\User;
use App\Download\Application\Command\PurgeDownloadsCommand;
use App\Download\Application\CommandHandler\PurgeDownloadsHandler;
use App\Download\Application\Message\ComputeOriginalChecksum;
use App\Download\Application\Port\DownloadFilesInterface;
use App\Download\Application\Service\DownloadEligibility;
use App\Download\Application\Service\OriginalChecksums;
use App\Download\Application\Service\StorageAdmission;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\EstimateRequest;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The scheduled purge against the database and the download storage the test kernel names. Each
 * test reads only the rows and directories it made, since other tests share the storage root.
 */
final class DownloadPurgeTest extends TestCase
{
    use DownloadSources;

    private const int GB = 1024 ** 3;

    private Connection $connection;
    private OfflineDownloadRepositoryInterface $downloads;
    private string $root;

    /** @var list<string> */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->entityManager->getConnection();
        $this->downloads = self::getContainer()->get(OfflineDownloadRepositoryInterface::class);
        $this->root = (string) $_SERVER['CONVERT_STORAGE_PATH'] . '/downloads';
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->made);
        parent::tearDown();
    }

    public function testAFetchedDownloadIsExpiredOnceItsGracePeriodEndedAndOnlyEndedDownloadsLoseTheirFiles(): void
    {
        $member = $this->member();
        $pastGrace = $this->download($member, "state = 'fetched', fetched_at = clock_timestamp() - interval '25 hours', purge_after = clock_timestamp() - interval '1 hour'");
        $inGrace = $this->download($member, "state = 'fetched', fetched_at = clock_timestamp() - interval '1 hour', purge_after = clock_timestamp() + interval '23 hours'");
        $ready = $this->download($member, "state = 'ready', ready_at = clock_timestamp() - interval '29 days'");
        $unfetched = $this->download($member, "state = 'ready', ready_at = clock_timestamp() - interval '31 days'");
        $videoGone = $this->download($member, "state = 'ready', ready_at = clock_timestamp() - interval '1 day', video_id = NULL");
        $cancelled = $this->download($member, "state = 'cancelled', reason = 'member'", work: true);
        $failed = $this->download($member, "state = 'failed', reason = 'encode_failed'", work: true);
        $stillHeld = $this->download($member, "state = 'cancelled', reason = 'member', lease_holder = 'worker-baander:1', lease_expires_at = clock_timestamp() + interval '1 minute'", work: true);
        $preparing = $this->download($member, "state = 'preparing', stage = 'video', reason = NULL", work: true);
        $orphan = $this->directory($this->root . '/' . new PublicId()->toString(), time() - 7200);
        $recentOrphan = $this->directory($this->root . '/' . new PublicId()->toString(), time() - 600);
        $unnamed = $this->directory($this->root . '/not-a-download', time() - 7200);

        $outcome = $this->purge();

        self::assertSame(
            ['expired', 'fetched', 'ready', 'released', 'released', 'cancelled', 'failed', 'cancelled', 'preparing'],
            array_map($this->state(...), [$pastGrace, $inGrace, $ready, $unfetched, $videoGone, $cancelled, $failed, $stillHeld, $preparing]),
        );
        self::assertNull($this->reason($pastGrace));
        self::assertNull($this->reason($unfetched));
        self::assertSame(
            [false, true, true, false, false, false, false, true, true],
            array_map(fn (PublicId $download): bool => is_dir($this->root . '/' . $download->toString()), [$pastGrace, $inGrace, $ready, $unfetched, $videoGone, $cancelled, $failed, $stillHeld, $preparing]),
            'A download keeps its directory while it holds its file or a work child holds its lease.',
        );
        self::assertSame([false, true, true], [is_dir($orphan), is_dir($recentOrphan), is_dir($unnamed)], 'A directory without a download goes once nothing changed it for an hour.');
        self::assertStringStartsWith('Expired 1 and released 2 unfetched, video-less or no-longer-eligible downloads;', $outcome);
    }

    /** Removing gigabytes takes seconds, in which the member may ask for the download again. */
    public function testTheFilesGoAfterTheCommit(): void
    {
        $failed = $this->download($this->member(), "state = 'failed', reason = 'encode_failed'");
        $steps = [];
        $step = function (string $step) use (&$steps): void {
            $steps[] = [$step, $this->connection->isTransactionActive()];
        };
        $files = $this->createStub(DownloadFilesInterface::class);
        $files->method('downloadDirectories')->willReturn([$failed->toString() => time() - 7200]);
        $files->method('discardDownload')->willReturnCallback(static fn () => $step('put aside'));
        $files->method('removeDiscarded')->willReturnCallback(static fn () => $step('remove'));

        new PurgeDownloadsHandler(
            $this->downloads,
            self::getContainer()->get(DownloadEstimateRepositoryInterface::class),
            $files,
            self::getContainer()->get(SystemSettingsPortInterface::class),
            self::getContainer()->get(StorageAdmission::class),
            self::getContainer()->get(OriginalChecksums::class),
            self::getContainer()->get(DownloadEligibility::class),
            self::getContainer()->get(TransactionPortInterface::class),
            self::getContainer()->get(JobCancellationCheckpointInterface::class),
        )(new PurgeDownloadsCommand());

        self::assertSame([['remove', false], ['put aside', true], ['remove', false]], $steps);
    }

    public function testTheNextRunRemovesWhatABrokenOneHadPutAside(): void
    {
        $left = $this->directory($this->root . '/discarded/' . new PublicId()->toString() . '-0123456789ab', time());

        $this->purge();

        self::assertDirectoryDoesNotExist($left);
    }

    public function testTheUnfetchedDaysSettingDecidesWhenAPreparedFileIsReleased(): void
    {
        $member = $this->member();
        $ready = $this->download($member, "state = 'ready', ready_at = clock_timestamp() - interval '3 days'");
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => ['download.unfetched_days' => 2]]), 200);

        $this->purge();

        self::assertSame('released', $this->state($ready));
        self::assertDirectoryDoesNotExist($this->root . '/' . $ready->toString());
    }

    public function testSettledEstimatesLoseTheirSamplesAndSourceIndexesGoOnceStale(): void
    {
        $member = $this->member();
        $settled = $this->estimate($member, "state = 'ready', updated_at = clock_timestamp() - interval '2 minutes'");
        $justEnded = $this->estimate($member, "state = 'failed', reason = 'encode_failed', updated_at = clock_timestamp()");
        $pending = $this->estimate($member, "updated_at = clock_timestamp() - interval '2 hours'");
        $outdated = $this->estimate($member, "state = 'cancelled', reason = 'member', updated_at = clock_timestamp() - interval '" . (DownloadEstimate::FRESH_DAYS + 1) . " days'");
        $recent = $this->estimate($member, "state = 'ready', updated_at = clock_timestamp() - interval '" . (DownloadEstimate::FRESH_DAYS - 1) . " days'");
        $orphan = $this->directory($this->root . '/estimates/' . new PublicId()->toString(), time() - 7200);
        $sources = $this->root . '/sources';
        $stale = $this->file($sources . '/' . bin2hex(random_bytes(16)) . '.json', time() - (DownloadEstimate::FRESH_DAYS + 1) * 86_400);
        $fresh = $this->file($sources . '/' . bin2hex(random_bytes(16)) . '.json', time() - 86_400);
        $temporary = $this->file($sources . '/' . bin2hex(random_bytes(16)) . '.json.tmp', time() - (DownloadEstimate::FRESH_DAYS + 1) * 86_400);

        $outcome = $this->purge();

        self::assertSame(
            [$settled, $justEnded, $pending, $recent],
            array_filter([$settled, $justEnded, $pending, $outdated, $recent], fn (PublicId $estimate): bool => $this->connection->fetchOne('SELECT 1 FROM download_estimates WHERE public_id = ?', [$estimate->toString()]) !== false) |> array_values(...),
            'An ended estimate whose result answers no request anymore is deleted.',
        );
        self::assertStringContainsString('deleted 1 outdated estimates', $outcome);
        self::assertSame(
            [false, true, true, false],
            array_map(is_dir(...), [$this->root . '/estimates/' . $settled, $this->root . '/estimates/' . $justEnded, $this->root . '/estimates/' . $pending, $orphan]),
            'Samples go once their estimate ended a minute ago, or have no estimate and lay unchanged for an hour.',
        );
        self::assertSame([false, true, true], array_map(is_file(...), [$stale, $fresh, $temporary]));
    }

    public function testThePurgeAdmitsTheDownloadsWaitingForTheStorageItFreed(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => ['download.storage_limit_gb' => 1]]), 200);
        $member = $this->member();
        $pastGrace = $this->download($member, "state = 'fetched', file_bytes = " . (int) (0.6 * self::GB) . ", fetched_at = clock_timestamp() - interval '25 hours', purge_after = clock_timestamp() - interval '1 hour'");
        $waiting = $this->download($member, "state = 'queued', stage = NULL, reason = 'storage', sha256 = NULL, file_bytes = NULL, ready_at = NULL, reserved_bytes = " . (int) (0.6 * self::GB));

        $this->purge();

        self::assertSame(['expired', 'queued'], [$this->state($pastGrace), $this->state($waiting)]);
        self::assertSame('slot', $this->reason($waiting));
    }

    public function testTheOriginalWaitingLongestIsQueuedForItsChecksumAgainOnceTheConsumerThatRanOneDied(): void
    {
        $member = $this->member();
        $running = $this->original($member, "lease_holder = 'checksum:worker-baander:1', lease_expires_at = clock_timestamp() + interval '30 seconds'");
        $this->original($member, "updated_at = clock_timestamp() - interval '1 hour'");
        $first = $this->original($member, "updated_at = clock_timestamp() - interval '2 hours'");
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();

        $this->purge();
        self::assertSame([], self::queuedChecksums($transport), 'The running checksum queues the next one when it ends.');

        $this->connection->executeStatement("UPDATE offline_downloads SET lease_expires_at = clock_timestamp() - interval '1 second' WHERE public_id = ?", [$running->toString()]);
        $this->purge();
        self::assertSame([$this->rowId($first)], self::queuedChecksums($transport));
    }

    /** @return list<string> */
    private static function queuedChecksums(InMemoryTransport $transport): array
    {
        $queued = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof ComputeOriginalChecksum) {
                $queued[] = $message->download->toString();
            }
        }

        return $queued;
    }

    private function purge(): string
    {
        return self::getContainer()->get(PurgeDownloadsHandler::class)(new PurgeDownloadsCommand());
    }

    private function member(): User
    {
        return $this->viewer($this->library());
    }

    /** A conversion with a prepared file in its directory, then changed by the assignment list. */
    private function download(User $member, string $assignments, bool $work = false): PublicId
    {
        $download = $this->request($member, DownloadSelection::converted('source', 'h264', RateMode::Bitrate, 4_000_000, [1]));
        $this->connection->executeStatement(
            "UPDATE offline_downloads SET state = 'ready', stage = NULL, reason = NULL, progress_percent = 100, file_bytes = 24, sha256 = ?, ready_at = clock_timestamp() WHERE public_id = ?",
            [hash('sha256', 'a prepared download file'), $download->toString()],
        );
        $this->connection->executeStatement('UPDATE offline_downloads SET ' . $assignments . ' WHERE public_id = ?', [$download->toString()]);
        $directory = $this->root . '/' . $download->toString();
        $this->made[] = $directory;
        $this->file($directory . '/file.mp4', time());
        if ($work) {
            $this->file($directory . '/work/chunk-00000.mp4', time() - 7200);
            touch($directory . '/work', time() - 7200);
        }
        touch($directory, time() - 7200);

        return $download;
    }

    /** An Original that waits for its checksum, changed by the assignment list. */
    private function original(User $member, string $assignments): PublicId
    {
        $download = $this->request($member, DownloadSelection::original());
        $this->connection->executeStatement('UPDATE offline_downloads SET ' . $assignments . ' WHERE public_id = ?', [$download->toString()]);

        return $download;
    }

    private function request(User $member, DownloadSelection $selection): PublicId
    {
        $library = $this->library();
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $library->getId());
        $video = $this->video($library);
        $download = OfflineDownload::request($member->getId(), $this->device($member), $video->getId(), $selection, new SourcePin($video->getHash(), 4096, 1_765_000_000), Uuid::v4()->toString());
        $this->downloads->add($download);

        return $download->getPublicId();
    }

    /** An estimate with a sample directory, changed by the assignment list. */
    private function estimate(User $member, string $assignments): PublicId
    {
        $estimate = DownloadEstimate::request($member->getId(), $this->video($this->library())->getId(), 'sample', 'estimate-' . bin2hex(random_bytes(6)), new EstimateRequest(
            new SourcePin('sha256:' . str_repeat('ab', 32), 4096, 1_765_000_000),
            DownloadSelection::converted('720p', 'h264', RateMode::Quality, 3, [1]),
            'vmaf_v1.0.16_3d0h',
        ));
        self::getContainer()->get(DownloadEstimateRepositoryInterface::class)->add($estimate);
        $this->connection->executeStatement('UPDATE download_estimates SET ' . $assignments . ' WHERE id = ?', [$estimate->getId()->toString()]);
        $this->directory($this->root . '/estimates/' . $estimate->getPublicId()->toString(), time() - 7200);

        return $estimate->getPublicId();
    }

    private function directory(string $path, int $changed): string
    {
        $this->made[] = $path;
        $this->file($path . '/sample-00000.mp4', $changed);
        touch($path, $changed);

        return $path;
    }

    private function file(string $path, int $changed): string
    {
        new Filesystem()->dumpFile($path, 'a prepared download file');
        touch($path, $changed);
        $this->made[] = $path;

        return $path;
    }

    private function state(PublicId $download): string
    {
        return (string) $this->connection->fetchOne('SELECT state FROM offline_downloads WHERE public_id = ?', [$download->toString()]);
    }

    private function reason(PublicId $download): ?string
    {
        $reason = $this->connection->fetchOne('SELECT reason FROM offline_downloads WHERE public_id = ?', [$download->toString()]);

        return $reason === null ? null : (string) $reason;
    }

    private function rowId(PublicId $download): string
    {
        return (string) $this->connection->fetchOne('SELECT id FROM offline_downloads WHERE public_id = ?', [$download->toString()]);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\DownloadLease;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\EstimateRequest;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Download\Infrastructure\Doctrine\DownloadEstimateRepository;
use App\Download\Infrastructure\Doctrine\OfflineDownloadRepository;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Download\DownloadDeletionRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An account deletion and a download's work child that writes under its lease both commit, in
 * either order. The child locks its one download row and no users or devices row; the deletion
 * locks the member's downloads, then their estimates, FOR UPDATE in ID order, after the user row
 * lock it holds FOR NO KEY UPDATE and before the DELETE that cascades into them. So a deletion that
 * comes second waits at the child's download without holding the user row in a mode that blocks
 * the child's foreign key checks, and a child that comes second waits for the deletion and then
 * finds its download gone.
 *
 * The test process runs one side through the production code over a disposable schema whose tables
 * copy the migrated ones with their indexes and foreign keys; a child process runs the other side
 * over its own PostgreSQL session. The catalogue decides which download rows the deletion reaches:
 * a cascade into another download table needs a place in DownloadAccountDeparture's lock order.
 */
final class DownloadAccountDeletionLockTest extends TestCase
{
    private Connection $observer;
    private Connection $worker;
    private int $workerPid;
    private EntityManager $manager;
    private OfflineDownloadRepository $downloads;
    private string $schema;

    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'download_deletion_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = PartyCreationRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        DownloadDeletionRace::createSchema($this->observer, $this->schema);
        $this->worker = PartyCreationRace::connect($this->schema);
        $this->workerPid = (int) $this->worker->fetchOne('SELECT pg_backend_pid()');
        $this->manager = DownloadDeletionRace::entityManager($this->worker);
        $this->downloads = new OfflineDownloadRepository($this->manager);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            if (is_resource($child['process']) && proc_get_status($child['process'])['running']) {
                proc_terminate($child['process'], 9);
            }
        }
        if (isset($this->worker)) {
            while ($this->worker->isTransactionActive()) {
                $this->worker->rollBack();
            }
            $this->worker->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    /** @return iterable<string, array{string}> the child's second write in the transaction that holds its download */
    public static function childWrites(): iterable
    {
        yield 'a lease renewal' => ['renewal'];
        // An insert's foreign key check takes FOR KEY SHARE on the user row, which the deletion's
        // FOR NO KEY UPDATE allows and its DELETE of the row would not.
        yield 'the estimate it measured, stored for the member' => ['estimate'];
    }

    #[DataProvider('childWrites')]
    public function testADeletionWaitsForTheChildAtItsDownloadAndBothCommit(string $then): void
    {
        $member = $this->user();
        $lease = $this->claimed($this->download($member['id']));

        $this->worker->beginTransaction();
        self::assertTrue($this->downloads->recordProgress($lease, PreparationStage::Video, 40));
        $deletion = $this->start('delete', $member['email']);
        $wait = BlockedLockWait::await($this->observer, $deletion, $this->workerPid);
        if ($then === 'renewal') {
            self::assertTrue($this->downloads->renew($lease, 60));
        } else {
            new DownloadEstimateRepository($this->manager)->add(DownloadEstimate::request($member['id'], Uuid::v4(), 'sample', 'measured-' . $this->schema, self::estimateRequest()));
        }
        $this->worker->commit();

        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame('transactionid', $wait['waitsOn'], 'The deletion waits for the child at the download.');
        self::assertSame(['downloads' => 0, 'estimates' => 0, 'devices' => 0], $this->rowsOf($member['id']));
    }

    /** @return iterable<string, array{string}> */
    public static function leaseWrites(): iterable
    {
        yield 'a progress write' => ['progress'];
        yield 'a lease renewal' => ['renew'];
    }

    #[DataProvider('leaseWrites')]
    public function testAChildsWriteWaitsForTheDeletionAndFindsItsDownloadGone(string $write): void
    {
        $member = $this->user();
        $lease = $this->claimed($this->download($member['id']));

        $child = null;
        $wait = null;
        // Runs after the download departure took its locks, inside the deletion's transaction.
        $holding = $this->participant(function () use ($write, $lease, &$child, &$wait): void {
            $child = $this->start($write, $lease->downloadId->toString(), (string) $lease->generation, $lease->holder);
            $wait = BlockedLockWait::await($this->observer, $child, $this->workerPid);
        });
        DownloadDeletionRace::delete($this->manager, $member['email'], $holding);

        self::assertIsArray($child);
        self::assertSame(['done' => false], $this->finish($child), 'The child finds no download to write and stops.');
        self::assertSame('transactionid', $wait['waitsOn'] ?? null, 'The child waits for the deletion at its download.');
        self::assertSame(['downloads' => 0, 'estimates' => 0, 'devices' => 0], $this->rowsOf($member['id']));
    }

    public function testTheDepartureLocksEveryDownloadAndEstimateOfTheMemberAndNoOther(): void
    {
        $departing = $this->user()['id'];
        $staying = $this->user()['id'];
        $downloads = [$this->download($departing), $this->download($departing)];
        $theirDownload = $this->download($staying);
        $estimate = $this->estimate($departing);
        $theirEstimate = $this->estimate($staying);

        $this->worker->beginTransaction();
        DownloadDeletionRace::departure($this->manager)->depart($departing, AccountDepartureReason::AccountDeleted);

        self::assertSame(
            [
                'the member\'s first download' => true,
                'the member\'s second download' => true,
                'the member\'s estimate' => true,
                'another member\'s download' => false,
                'another member\'s estimate' => false,
            ],
            [
                'the member\'s first download' => $this->isLocked('offline_downloads', $downloads[0]->getId()),
                'the member\'s second download' => $this->isLocked('offline_downloads', $downloads[1]->getId()),
                'the member\'s estimate' => $this->isLocked('download_estimates', $estimate->getId()),
                'another member\'s download' => $this->isLocked('offline_downloads', $theirDownload->getId()),
                'another member\'s estimate' => $this->isLocked('download_estimates', $theirEstimate->getId()),
            ],
        );
    }

    public function testTheMembersDeletionCascadesIntoTheDownloadTablesOnlyAlongThePathsTheDepartureTakes(): void
    {
        // The tables a DELETE from users reaches by cascade, and every foreign key into one of them
        // from a download table, or from any table into a download table, whatever its action.
        $paths = $this->observer->fetchFirstColumn(
            <<<'SQL'
                WITH RECURSIVE reached (relation) AS (
                    SELECT CAST('public.users' AS regclass)::oid
                    UNION
                    SELECT constraint_row.conrelid
                    FROM pg_constraint constraint_row
                    JOIN reached ON constraint_row.confrelid = reached.relation
                    JOIN pg_class owner ON owner.oid = constraint_row.conrelid
                    WHERE constraint_row.contype = 'f' AND constraint_row.confdeltype = 'c'
                      AND owner.relnamespace = 'public'::regnamespace
                )
                SELECT owner.relname || '.' || attribute.attname || ' ' || CAST(constraint_row.confdeltype AS text) || ' ' || referenced.relname
                FROM pg_constraint constraint_row
                JOIN reached ON reached.relation = constraint_row.confrelid
                JOIN pg_class owner ON owner.oid = constraint_row.conrelid
                JOIN pg_class referenced ON referenced.oid = constraint_row.confrelid
                JOIN pg_attribute attribute ON attribute.attrelid = constraint_row.conrelid AND attribute.attnum = constraint_row.conkey[1]
                WHERE constraint_row.contype = 'f'
                  AND owner.relnamespace = 'public'::regnamespace
                  AND (owner.relname IN ('offline_downloads', 'download_estimates', 'download_presets')
                       OR referenced.relname IN ('offline_downloads', 'download_estimates', 'download_presets'))
                ORDER BY 1
                SQL,
        );

        // A preset is written by no work child, so the cascade deletes the presets without a lock
        // of their own.
        self::assertSame([
            'download_estimates.user_id c users',
            'download_presets.device_public_id c devices',
            'download_presets.user_id c users',
            'offline_downloads.device_public_id c devices',
            'offline_downloads.user_id c users',
        ], $paths, 'A path from a user into a download table needs a place in DownloadAccountDeparture.');
    }

    /**
     * A committed, enabled account with one device.
     *
     * @return array{id: Uuid, email: string, device: PublicId}
     */
    private function user(): array
    {
        $id = Uuid::v4();
        $email = bin2hex(random_bytes(8)) . '@baander.app';
        $this->worker->executeStatement(
            'INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())',
            [$id->toString(), new PublicId()->toString(), 'Downloading member', $email, 'test-only'],
        );
        $device = new PublicId();
        $this->worker->executeStatement(
            'INSERT INTO devices (id, public_id, user_id, device_id, created_at) VALUES (?, ?, ?, ?, now())',
            [Uuid::v4()->toString(), $device->toString(), $id->toString(), Uuid::v4()->toString()],
        );

        return ['id' => $id, 'email' => $email, 'device' => $device];
    }

    /** The member's committed, queued download to their device; the schema holds no videos, so it names a made-up one. */
    private function download(Uuid $member): OfflineDownload
    {
        $device = PublicId::fromString((string) $this->worker->fetchOne('SELECT public_id FROM devices WHERE user_id = ?', [$member->toString()]));
        $download = OfflineDownload::request($member, $device, Uuid::v4(), DownloadSelection::converted('source', 'h264', RateMode::Bitrate, 4_000_000, [1]), new SourcePin('sha256:' . bin2hex(random_bytes(32)), 4096, 1_765_000_000), 'request-' . bin2hex(random_bytes(8)));
        $this->downloads->add($download);

        return $download;
    }

    private function estimate(Uuid $member): DownloadEstimate
    {
        $estimate = DownloadEstimate::request($member, Uuid::v4(), 'sample', 'cache-' . bin2hex(random_bytes(8)), self::estimateRequest());
        new DownloadEstimateRepository($this->manager)->add($estimate);

        return $estimate;
    }

    private function claimed(OfflineDownload $download): DownloadLease
    {
        $lease = $this->downloads->claim($download->getId(), 'media-child-' . bin2hex(random_bytes(4)), 60);
        self::assertNotNull($lease, 'The queued download is claimable.');

        return $lease;
    }

    /** @param \Closure(): void $depart */
    private function participant(\Closure $depart): AccountDepartureParticipantInterface
    {
        return new readonly class ($depart) implements AccountDepartureParticipantInterface {
            /** @param \Closure(): void $depart */
            public function __construct(private \Closure $depart)
            {
            }

            public function depart(Uuid $userId, AccountDepartureReason $reason): void
            {
                ($this->depart)();
            }
        };
    }

    /** Whether another transaction holds the row FOR UPDATE, the one mode FOR KEY SHARE waits for. */
    private function isLocked(string $table, Uuid $id): bool
    {
        try {
            $this->observer->fetchOne('SELECT 1 FROM ' . $this->schema . '.' . $table . ' WHERE id = ? FOR KEY SHARE NOWAIT', [$id->toString()]);
        } catch (DriverException $refused) {
            if ($refused->getSQLState() === '55P03') {
                return true;
            }
            throw $refused;
        }

        return false;
    }

    /** @return array{downloads: int, estimates: int, devices: int} the member's committed rows */
    private function rowsOf(Uuid $member): array
    {
        $count = fn (string $table): int => (int) $this->observer->fetchOne('SELECT count(*) FROM ' . $this->schema . '.' . $table . ' WHERE user_id = ?', [$member->toString()]);

        return ['downloads' => $count('offline_downloads'), 'estimates' => $count('download_estimates'), 'devices' => $count('devices')];
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function start(string $command, string ...$arguments): array
    {
        $child = DownloadDeletionRace::start($this->schema, $command, ...$arguments);
        $this->children[] = $child;

        return $child;
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array<string, mixed>
     */
    private function finish(array $child): array
    {
        $deadline = microtime(true) + 15;
        while (proc_get_status($child['process'])['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($child['process'], 9);
                self::fail('The child did not finish.');
            }
            usleep(1000);
        }
        rewind($child['output']);
        $result = (string) stream_get_contents($child['output']);
        self::assertSame(0, proc_close($child['process']), $result);

        $decoded = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private static function estimateRequest(): EstimateRequest
    {
        return new EstimateRequest(
            new SourcePin('sha256:' . str_repeat('ef', 32), 4096, 1_765_000_000),
            DownloadSelection::converted('720p', 'h264', RateMode::Quality, 3, [1]),
            'vmaf_v1.0.16_3d0h',
        );
    }
}

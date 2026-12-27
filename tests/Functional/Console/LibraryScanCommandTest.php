<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Shared\Domain\Event\Outbox\RelayOutboxCommand;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Library\Application\DTO\DirectoryScan;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\Port\LibraryPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Infrastructure\Scanner\DirectoryScanner;
use App\Shared\Application\Port\JobMonitorAdministrationInterface;
use App\Shared\Domain\Model\JobStatus;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Tests\Support\FinalSchemaBootstrap;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class LibraryScanCommandTest extends KernelTestCase
{
    private string $libraryDirectory;
    private ?string $schema = null;
    private string $searchPath;

    protected function setUp(): void
    {
        $this->libraryDirectory = sys_get_temp_dir() . '/baander-cli-scan-' . (random_bytes(4) |> bin2hex(...));
        mkdir($this->libraryDirectory . '/Album', 0o777, true);
        file_put_contents($this->libraryDirectory . '/Album/track.flac', 'not really audio');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->libraryDirectory);
        if ($this->schema !== null) {
            $connection = static::getContainer()->get(Connection::class);
            $connection->executeStatement('SET search_path TO ' . $this->searchPath);
            $connection->executeStatement('DROP SCHEMA ' . $connection->quoteIdentifier($this->schema) . ' CASCADE');
        }
        static::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testScanRunsTheScanInTheConsoleProcess(): void
    {
        $kernel = self::bootKernel();
        $container = static::getContainer();
        $this->isolateSchema();
        $libraries = $container->get(LibraryPortInterface::class);
        $slug = 'cli-scan-' . (random_bytes(4) |> bin2hex(...));
        $libraries->save(Library::create(
            'CLI scan',
            new LibrarySlug($slug),
            new LibraryPath($this->libraryDirectory),
            LibraryType::Music,
            FilesystemType::Local,
        ));

        $tester = new CommandTester(new Application($kernel)->find('app:library:scan'));
        $exitCode = $tester->execute(['library' => $slug]);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString(sprintf('Claimed "CLI scan" (%s); scanning...', $slug), $display);
        self::assertStringContainsString(sprintf('Scanned "%s": 1 files discovered', $slug), $display);
        self::assertStringContainsString('1 directories queued for ingestion', $display);

        // The inline run leaves the same job-monitor record as a queued scan.
        self::assertSame(1, preg_match('/Job ID: (\S+)/', $display, $job), $display);
        $record = $container->get(JobMonitorAdministrationInterface::class)->job(rtrim($job[1], '.'));
        self::assertSame('ScanLibraryCommand', $record->name);
        self::assertSame(JobStatus::Finished, $record->status);

        $scanned = $libraries->findBySlug(new LibrarySlug($slug));
        self::assertNotNull($scanned);
        self::assertSame('completed', $scanned->getDiscoveryStatus());
        self::assertSame(
            [$this->libraryDirectory . '/Album/track.flac'],
            $container->get(Connection::class)->fetchFirstColumn('SELECT path FROM library_file_index WHERE library_id = ?', [$scanned->getId()->toString()]),
            'The scan stored its file index.',
        );

        $container->get(RelayOutboxHandler::class)(new RelayOutboxCommand());
        $async = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $discovered = array_filter(
            $async->getSent(),
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof FilesDiscovered,
        ) |> array_values(...);
        self::assertCount(1, $discovered);
    }

    /** The library's drive is not connected, so its folder is an empty mount point. */
    public function testAScanOfAnEmptiedFolderFailsWithTheReasonAndKeepsEveryTitleAvailable(): void
    {
        $kernel = self::bootKernel();
        $container = static::getContainer();
        $this->isolateSchema();
        $libraries = $container->get(LibraryPortInterface::class);
        $connection = $container->get(Connection::class);
        $slug = 'cli-drive-' . (random_bytes(4) |> bin2hex(...));
        $libraries->save(Library::create(
            'CLI drive',
            new LibrarySlug($slug),
            new LibraryPath($this->libraryDirectory),
            LibraryType::Music,
            FilesystemType::Local,
        ));
        $application = new Application($kernel);
        self::assertSame(Command::SUCCESS, new CommandTester($application->find('app:library:scan'))->execute(['library' => $slug]));
        new Filesystem()->remove($this->libraryDirectory . '/Album');

        $tester = new CommandTester($application->find('app:library:scan'));
        $exitCode = $tester->execute(['library' => $slug]);

        self::assertSame(Command::FAILURE, $exitCode, $tester->getDisplay());
        $reason = sprintf('The folder %s is empty or cannot be read. If its drive is not connected, connect it.', $this->libraryDirectory);
        self::assertStringContainsString($reason, (string) preg_replace('/\s+/', ' ', str_replace('!', '', $tester->getDisplay())));
        self::assertSame('failed', $libraries->findBySlug(new LibrarySlug($slug))?->getDiscoveryStatus());
        self::assertTrue($connection->fetchOne('SELECT bool_and(available) FROM library_file_index'));
        self::assertStringStartsWith(
            $reason,
            (string) $connection->fetchOne("SELECT exception->>'message' FROM job_monitors WHERE name = 'ScanLibraryCommand' AND status = 'failed'"),
            'The job monitor records the same reason.',
        );
    }

    public function testAScanCancelledFromTheJobMonitorStopsReleasesItsClaimAndExitsOne(): void
    {
        $kernel = self::bootKernel();
        $container = static::getContainer();
        $this->isolateSchema();
        $libraries = $container->get(LibraryPortInterface::class);
        $slug = 'cli-cancel-' . (random_bytes(4) |> bin2hex(...));
        $libraries->save(Library::create(
            'CLI cancel',
            new LibrarySlug($slug),
            new LibraryPath($this->libraryDirectory),
            LibraryType::Music,
            FilesystemType::Local,
        ));
        $application = new Application($kernel);
        $connection = $container->get(Connection::class);
        $cancelled = [];
        // An operator cancels the scan's job while the scan walks the library.
        $cancelRunningScan = function () use ($connection, $application, &$cancelled): void {
            $jobId = (string) $connection->fetchOne("SELECT job_id FROM job_monitors WHERE name = 'ScanLibraryCommand' AND status = 'running'");
            $cancelled[] = $jobId;
            $cancel = new CommandTester($application->find('app:monitor:job:cancel'));
            self::assertSame(Command::SUCCESS, $cancel->execute(['jobId' => $jobId]), $cancel->getDisplay());
        };
        $container->set(DirectoryScanner::class, new readonly class ($cancelRunningScan) implements DirectoryScannerPortInterface {
            public function __construct(private \Closure $beforeScan)
            {
            }

            public function scan(LibraryPath $path, ?\Closure $checkpoint = null): DirectoryScan
            {
                ($this->beforeScan)();

                return new DirectoryScanner(new NullLogger())->scan($path, $checkpoint);
            }

            public function scanSources(LibraryPath $path, ?\Closure $checkpoint = null): DirectoryScan
            {
                ($this->beforeScan)();

                return new DirectoryScanner(new NullLogger())->scanSources($path, $checkpoint);
            }

            public function missing(LibraryPath $path, array $paths): array
            {
                return new DirectoryScanner(new NullLogger())->missing($path, $paths);
            }
        });

        try {
            $tester = new CommandTester($application->find('app:library:scan'));
            $exitCode = $tester->execute(['library' => $slug]);
        } finally {
            if ($cancelled !== []) {
                $container->get(RedisClientFactory::class)->borrow(
                    static fn (\Redis $redis): mixed => $redis->del(...array_map(static fn (string $jobId): string => 'job_cancel:' . $jobId, $cancelled)),
                );
            }
        }

        self::assertCount(1, $cancelled);
        self::assertSame(Command::FAILURE, $exitCode, $tester->getDisplay());
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString(sprintf('The scan of "%s" was cancelled: Job "%s" has been cancelled.', $slug, $cancelled[0]), $display);
        // Read the row itself: the cancel command left the running job in the entity manager.
        self::assertSame(
            JobStatus::Cancelled->value,
            $connection->fetchOne('SELECT status FROM job_monitors WHERE job_id = ?', [$cancelled[0]]),
        );

        // The claim is gone: the scan is marked failed, and a new scan may start.
        self::assertSame('failed', $libraries->findBySlug(new LibrarySlug($slug))?->getDiscoveryStatus());

        $container->get(RelayOutboxHandler::class)(new RelayOutboxCommand());
        $async = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        self::assertSame([], array_filter(
            $async->getSent(),
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof FilesDiscovered,
        ) |> array_values(...), 'The scan stopped before its first directory.');
    }

    private function isolateSchema(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $this->searchPath = (string) $connection->fetchOne('SHOW search_path');
        $this->schema = 'scan_test_' . (random_bytes(8) |> bin2hex(...));
        $schema = $connection->quoteIdentifier($this->schema);
        $connection->executeStatement('CREATE SCHEMA ' . $schema);
        $connection->executeStatement('SET search_path TO ' . $schema . ', public');
        FinalSchemaBootstrap::bootstrap($connection);
    }
}

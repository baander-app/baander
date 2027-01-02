<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Tests\Fixtures\Books\SampleBook;
use App\Tests\Fixtures\Pdf\SamplePdf;
use App\Tests\Integration\MediaRuntimePersistenceHarness;
use App\Tests\Support\NativeExecutionFixture;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureRequest;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Infrastructure\Doctrine\PagePictureBatches;
use App\Transcode\Infrastructure\PagePicture\PageWordsFile;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use App\Transcode\Infrastructure\Storage\PreparedBookFiles;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The media job's page path from the web server's queue to its files: the job runs as its own process,
 * as the media worker launches it, and draws with the image's Poppler through the native daemon.
 */
final class PagePictureWorkerJobTest extends TestCase
{
    use MediaRuntimePersistenceHarness {
        setUp as private prepareSchema;
        tearDown as private closeConnections;
    }

    private const string NAMESPACE = 'page-pictures.baander.app';
    private const string BOOT = 'd0c5d0c5d0c5d0c5d0c5d0c5d0c5d0c5';
    private const float JOB_SECONDS = 60.0;

    private string $root;
    private PagePictureBatches $batches;
    private PagePictureFiles $files;
    private ?NativeExecutionFixture $native = null;

    protected function setUp(): void
    {
        $this->prepareSchema();
        foreach ([$this->first, $this->second] as $connection) {
            // Both belong to this process, so one that waits for the other would wait for ever.
            $connection->executeStatement("SET lock_timeout TO '10s'");
        }
        $this->root = sys_get_temp_dir() . '/baander-page-job-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/storage', 0700, true);
        $this->batches = new PagePictureBatches($this->first);
        $this->files = new PagePictureFiles(self::createConfiguredStub(SystemSettingsPortInterface::class, ['get' => 1]), $this->root . '/storage');
    }

    protected function tearDown(): void
    {
        try {
            $this->native?->close();
        } finally {
            if (isset($this->root)) {
                new Filesystem()->remove($this->root);
            }
            $this->closeConnections();
        }
    }

    public function testAJobDrawsThePageAReaderWaitsForAndThenTheRestOfItsBatch(): void
    {
        $texts = array_map(static fn (int $page): string => 'page ' . $page, range(1, 44));
        $pdf = SamplePdf::document($texts) |> $this->pdf(...);
        $batch = PagePictureBatch::around($pdf, 44, 40, 1600);
        $this->batches->join(new PagePictureRequest($batch, 40, 'reader'));
        $firstSeen = [];

        [$exit, $errors] = $this->runJob($batch->key(), function () use ($batch, &$firstSeen): void {
            $this->mark(new PagePictureRequest($batch, 40, 'reader'));
            $firstSeen[] = array_filter(range(33, 40), fn (int $page): bool => $this->files->holds($batch, $page));
        });

        self::assertSame(0, $exit, $errors);
        $withPictures = array_filter($firstSeen);
        self::assertSame([40], array_values(reset($withPictures) ?: []), 'The page that is asked for comes before the seven before it.');
        self::assertNull($this->row($batch));
        foreach (range(33, 40) as $page) {
            $picture = (string) $this->files->read($batch, $page);
            self::assertSame([1600, 2265, IMAGETYPE_JPEG], array_slice((array) getimagesize($picture), 0, 3));
        }
        self::assertDirectoryDoesNotExist($this->root . '/storage/page-pictures/scratch');
    }

    public function testAJobGivesWayToAReaderOfOtherPagesOnceItsOwnReaderHasThePage(): void
    {
        $texts = array_map(static fn (int $page): string => 'page ' . $page, range(1, 70));
        $pdf = SamplePdf::slowBehindTheFirst($texts) |> $this->pdf(...);
        $opened = PagePictureBatch::around($pdf, 70, 1, 1600);
        $jumped = PagePictureBatch::around($pdf, 70, 61, 1600);
        $readers = [new PagePictureRequest($opened, 1, 'reader of 1'), new PagePictureRequest($jumped, 61, 'reader of 61')];
        array_walk($readers, $this->batches->join(...));
        $mark = function () use ($readers): void {
            array_walk($readers, $this->mark(...));
        };

        [$exit, $errors] = $this->runJob($opened->key(), $mark);

        self::assertSame(0, $exit, $errors);
        self::assertTrue($this->files->holds($opened, 1));
        self::assertFalse($this->files->holds($opened, 8));
        $mark();
        self::assertEquals([$jumped, $opened], array_map(static fn (PagePictureWork $work): PagePictureBatch => $work->batch, $this->batches->pending(10)));
        self::assertDirectoryDoesNotExist($this->root . '/storage/page-pictures/scratch');
    }

    public function testAJobDrawsTheSmallPicturesOfAnOverview(): void
    {
        $texts = array_map(static fn (int $page): string => 'page ' . $page, range(1, 30));
        $pdf = SamplePdf::document($texts) |> $this->pdf(...);
        $batch = PagePictureBatch::around($pdf, 30, 3, 240);
        $this->batches->admit($batch);

        [$exit, $errors] = $this->runJob($batch->key());

        self::assertSame(0, $exit, $errors);
        foreach (range(1, 24) as $page) {
            $picture = (string) $this->files->read($batch, $page);
            self::assertSame([240, 340, IMAGETYPE_JPEG], array_slice((array) getimagesize($picture), 0, 3));
        }
    }

    public function testAJobReadsTheWordsOfPages(): void
    {
        $texts = array_map(static fn (int $page): string => $page === 2 ? '' : 'side ' . $page, range(1, 60));
        $pdf = SamplePdf::document($texts) |> $this->pdf(...);
        $batch = PagePictureBatch::around($pdf, 60, 40, null);
        $this->batches->join(new PagePictureRequest($batch, 40, 'reader'));

        [$exit, $errors] = $this->runJob($batch->key());

        self::assertSame(0, $exit, $errors);
        self::assertNull($this->row($batch));
        $words = array_map(fn (int $page): array => PageWordsFile::read((string) $this->files->read($batch, $page)) ?? [['text' => 'missing']], [1, 2, 40, 50]);
        self::assertSame([['side', '1'], [], ['side', '40'], ['side', '50']], array_map(static fn (array $page): array => array_column($page, 'text'), $words));
        self::assertFalse($this->files->holds($batch, 51));
    }

    public function testAJobPreparesABook(): void
    {
        SampleBook::write($this->root . '/book.epub', [
            'OEBPS/book.opf' => SampleBook::package(['a.xhtml' => 'application/xhtml+xml', 'a.css' => 'text/css'], ['a.xhtml']),
            'OEBPS/a.xhtml' => SampleBook::section('<p>Fyret</p>', '<link rel="stylesheet" href="a.css"/>'),
            'OEBPS/a.css' => 'p{color:red}',
        ]);
        $batch = PagePictureBatch::ofBook($this->source('book.epub'));
        $this->batches->admit($batch);

        [$exit, $errors] = $this->runJob($batch->key());

        self::assertSame(0, $exit, $errors);
        self::assertNull($this->row($batch));
        $folder = $this->preparedBooks()->read($batch->source);
        self::assertStringEqualsFile($folder . '/s/1.css', 'p{color:red;}');
        self::assertStringContainsString('<p>Fyret</p>', (string) file_get_contents($folder . '/1.xhtml'));
        self::assertDirectoryDoesNotExist($this->root . '/storage/page-pictures/scratch');
    }

    public function testABookThatBringsItsReaderDownFailsItsBatchAndNotTheWorker(): void
    {
        SampleBook::write($this->root . '/book.epub', [
            'OEBPS/book.opf' => SampleBook::package(['a.xhtml' => 'application/xhtml+xml'], ['a.xhtml']),
            'OEBPS/a.xhtml' => str_repeat('<b>', 1_300_000),
        ]);
        $batch = PagePictureBatch::ofBook($this->source('book.epub'));
        $this->batches->admit($batch);

        [$exit, $errors] = $this->runJob($batch->key());

        self::assertSame(0, $exit, $errors);
        self::assertSame(DocumentOutcome::LimitReached, $this->row($batch)?->outcome);
        self::assertNull($this->preparedBooks()->read($batch->source));
    }

    public function testAFileThatCannotBeDrawnFailsItsBatchAndNotTheWorker(): void
    {
        $batch = PagePictureBatch::around($this->pdf(SamplePdf::truncated(['alpha', 'bravo'])), 2, 1, 2400);
        $this->batches->admit($batch);

        [$exit, $errors] = $this->runJob($batch->key());

        self::assertSame(0, $exit, $errors);
        self::assertSame(DocumentOutcome::Damaged, $this->row($batch)?->outcome);
    }

    public function testAJobLeavesABatchThatAnotherWorkerDraws(): void
    {
        $batch = PagePictureBatch::around($this->pdf(SamplePdf::document(['alpha'])), 1, 1, 1600);
        $this->batches->admit($batch);
        self::assertNotNull($this->batches->claim($batch->key(), $this->worker('b')));

        [$exit, $errors] = $this->runJob($batch->key());

        self::assertSame(0, $exit, $errors);
        self::assertFalse($this->files->holds($batch, 1));
    }

    /** The worker then starts the job again; any other failure would end the whole worker pair. */
    public function testAJobThatGetsNoAnswerBeforeItClaimedItsBatchAsksToBeStartedAgain(): void
    {
        $batch = PagePictureBatch::around($this->pdf(SamplePdf::document(['alpha'])), 1, 1, 1600);
        $this->batches->admit($batch);
        // Before the lock, which would hold up this process's own statements as well.
        $this->deploy();
        $this->second->beginTransaction();
        $this->second->executeStatement('LOCK TABLE worker_deployment_leases IN ACCESS EXCLUSIVE MODE');
        try {
            [$exit, $errors] = $this->runJob($batch->key());
        } finally {
            $this->second->rollBack();
        }
        self::assertSame(MediaWorkerRunner::DEFERRED_EXIT, $exit, $errors);
        self::assertStringContainsString('it is tried again', $errors);

        [$exit, $errors] = $this->runJob($batch->key(), generation: 2);
        self::assertSame(0, $exit, $errors);
        self::assertTrue($this->files->holds($batch, 1));
    }

    /** As when the host stands still while the job starts. */
    public function testAJobWaitsForADaemonThatStandsStillForSeconds(): void
    {
        $batch = PagePictureBatch::around($this->pdf(SamplePdf::document(['alpha'])), 1, 1, 1600);
        $this->batches->admit($batch);
        $this->deploy()->signal(SIGSTOP);
        $began = hrtime(true);
        $continued = false;
        [$exit, $errors] = $this->runJob($batch->key(), function () use ($began, &$continued): void {
            if (!$continued && hrtime(true) - $began > 4_000_000_000) {
                $continued = true;
                $this->native?->signal(SIGCONT);
            }
        });
        self::assertSame(0, $exit, $errors);
        self::assertTrue($this->files->holds($batch, 1));
    }

    /** Nothing was submitted yet, so nothing is left behind. */
    public function testAJobWithoutAnAnswerFromTheDaemonAsksToBeStartedAgain(): void
    {
        $batch = PagePictureBatch::around($this->pdf(SamplePdf::document(['alpha'])), 1, 1, 1600);
        $this->batches->admit($batch);
        $this->deploy()->signal(SIGSTOP);
        [$exit, $errors] = $this->runJob($batch->key());
        $this->native?->signal(SIGCONT);
        self::assertSame(MediaWorkerRunner::DEFERRED_EXIT, $exit, $errors);
    }

    /** The command was stopped and released, and another job can take the batch once its claim lapsed. */
    public function testAJobWhoseDatabaseFallsSilentAfterTheClaimAsksToBeStartedAgain(): void
    {
        $batch = $this->slowBatch();
        $locked = false;
        [$exit, $errors] = $this->runJob($batch->key(), function () use ($batch, &$locked): void {
            // A command runs now: it has drawn the first page and works on the others.
            if (!$locked && $this->files->holds($batch, 1)) {
                $locked = true;
                // Only this table: the job's authority and its kernel keep their answers.
                $this->second->beginTransaction();
                $this->second->executeStatement('LOCK TABLE page_picture_batches IN ACCESS EXCLUSIVE MODE');
            }
        }, options: ' -c lock_timeout=500');
        $this->second->rollBack();
        self::assertTrue($locked);
        self::assertFalse($this->files->holds($batch, 8), 'The command was stopped in the middle.');
        self::assertSame(MediaWorkerRunner::DEFERRED_EXIT, $exit, $errors);
        self::assertTrue($this->native?->client->handshake()['ready'] ?? false);
    }

    /** The daemon may still run the command, so only the end of the whole worker pair is safe. */
    public function testAJobThatLeavesACommandBehindFailsForGood(): void
    {
        $batch = $this->slowBatch();
        [$exit, $errors] = $this->runJob($batch->key(), $this->onceClaimed(function (): void {
            usleep(300_000);
            $this->native?->signal(SIGKILL);
        }));
        self::assertSame(1, $exit, $errors);
        self::assertStringContainsString('reconciliation is required', $errors);
    }

    /** Its exit status is all that the worker learns, so an orderly end must not hide the command. */
    public function testAJobThatEndsInOrderButLeavesACommandBehindFailsAsWell(): void
    {
        $batch = PagePictureBatch::around($this->pdf(SamplePdf::document(['alpha'])), 1, 1, 1600);
        $this->batches->admit($batch);
        self::assertNotNull($this->batches->claim($batch->key(), $this->worker('b')), 'Another worker has the batch, so this job has nothing to do.');
        [$exit, $errors] = $this->runJob($batch->key(), php: ['-d', 'auto_prepend_file=' . dirname(__DIR__, 2) . '/Fixtures/Worker/open-native-command.php']);
        self::assertSame(1, $exit, $errors);
    }

    /** A batch whose first page is drawn at once and whose others take long. */
    private function slowBatch(): PagePictureBatch
    {
        $texts = array_map(static fn (int $page): string => 'page ' . $page, range(1, 70));
        $batch = PagePictureBatch::around($this->pdf(SamplePdf::slowBehindTheFirst($texts)), 70, 1, 1600);
        $this->batches->admit($batch);

        return $batch;
    }

    /**
     * @param \Closure(): void $step
     * @return \Closure(): void
     */
    private function onceClaimed(\Closure $step): \Closure
    {
        $done = false;

        return function () use (&$done, $step): void {
            if (!$done && $this->first->fetchOne("SELECT 1 FROM page_picture_batches WHERE state = 'running'") !== false) {
                $done = true;
                $step();
            }
        };
    }

    /** What a request of the web server does while it waits. */
    private function mark(PagePictureRequest $request): void
    {
        $this->files->holds($request->batch, $request->page) ? $this->batches->leave($request) : $this->batches->watch($request);
    }

    /** The batch as the web server would find it; null once it is done. */
    private function row(PagePictureBatch $batch): ?PagePictureWork
    {
        return $this->batches->watch(new PagePictureRequest($batch, $batch->firstPage, 'test'));
    }

    private function pdf(string $document): DocumentSource
    {
        file_put_contents($this->root . '/issue.pdf', $document);

        return $this->source('issue.pdf');
    }

    private function source(string $name): DocumentSource
    {
        $path = $this->root . '/' . $name;

        return new DocumentSource($path, '0123456789abcdef', (int) filesize($path), (int) filemtime($path));
    }

    private function preparedBooks(): PreparedBookFiles
    {
        return new PreparedBookFiles(self::createConfiguredStub(SystemSettingsPortInterface::class, ['get' => 1]), $this->root . '/storage');
    }

    private static function profile(): DeploymentProfile
    {
        return new DeploymentProfile('remux', 1, 2, 1, sharedCopySlots: 1);
    }

    /** The active deployment that the jobs belong to, with its native daemon. */
    private function deploy(): NativeExecutionFixture
    {
        $this->first->executeStatement(
            "INSERT INTO worker_deployment_boots (namespace, boot_id, daemon_id, manifest_hash) VALUES (?, ?, 'page-pictures.baander.app', ?)",
            [self::NAMESPACE, self::BOOT, str_repeat('f', 16)],
        );
        $this->first->executeStatement(
            "INSERT INTO worker_deployment_leases (namespace, owner_boot_id, epoch, state, expires_at) VALUES (?, ?, 1, 'active', clock_timestamp() + interval '1 hour')",
            [self::NAMESPACE, self::BOOT],
        );

        return $this->native = new NativeExecutionFixture(self::NAMESPACE, self::BOOT, 1, self::profile());
    }

    /**
     * Runs bin/worker-media-job.php for the batch on the page slot of a remux deployment.
     *
     * @param (\Closure(): void)|null $watch called every few milliseconds while the job runs
     * @param int $generation the launch of the slot; its native client accepts each one once
     * @param string $options libpq options for every connection of the job
     * @param list<string> $php options of the interpreter
     *
     * @return array{int, string} exit code and standard error with the diagnostics
     */
    private function runJob(string $key, ?\Closure $watch = null, int $generation = 1, string $options = '', array $php = []): array
    {
        $native = $this->native ?? $this->deploy();
        $environment = [
            ...array_filter($_ENV, is_string(...)),
            ...getenv(),
            'APP_ENV' => 'test',
            'APP_DEBUG' => '0',
            'CONVERT_STORAGE_PATH' => $this->root . '/storage',
            'BAANDER_DEPLOYMENT_PROFILE' => self::profile()->toJson(),
            'BAANDER_WORKER_NAMESPACE' => self::NAMESPACE,
            'BAANDER_WORKER_BOOT_ID' => self::BOOT,
            'BAANDER_WORKER_ID' => 'media',
            'BAANDER_WORKER_ROLES' => 'media',
            'BAANDER_WORKER_GENERATION' => '1',
            'BAANDER_WORKER_LEASE_EPOCH' => '1',
            'BAANDER_NATIVE_SOCKET' => $native->socketPath(),
            'BAANDER_NATIVE_CLIENT_ID' => 'media-page-0',
            'BAANDER_NATIVE_CLIENT_GENERATION' => (string) $generation,
            'DATABASE_CONTROL_URL' => (string) getenv('OUTBOX_TEST_DATABASE_URL'),
            // libpq applies these options to every connection of the job, its kernel's and its authority's.
            'PGOPTIONS' => '-c search_path=' . $this->schema . ',public' . $options,
        ];
        $log = $this->root . '/job.log';
        $process = proc_open(
            [PHP_BINARY, ...$php, dirname(__DIR__, 3) . '/bin/worker-media-job.php', 'page', $key],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $log, 'a'], 3 => ['file', $log, 'a']],
            $pipes,
            null,
            $environment,
        );
        self::assertIsResource($process);
        $deadline = microtime(true) + self::JOB_SECONDS;
        while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
            $watch?->__invoke();
            usleep(5_000);
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process, SIGKILL);
        }

        return [proc_close($process), (string) file_get_contents($log)];
    }
}

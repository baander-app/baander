<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureRequest;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Infrastructure\Doctrine\PagePictureBatches;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20270102000000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** The batches that are queued or drawn while the migration replaces the one requested page of a batch. */
final class WaitingPageRequestMigrationTest extends KernelTestCase
{
    private Connection $connection;
    private PagePictureBatches $batches;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->batches = new PagePictureBatches($this->connection);
        $this->migrate('down');
    }

    public function testQueuedBatchesKeepTheirReadersAndAJobThatBeganBeforeEndsInOrder(): void
    {
        $this->insert(1, requestedPage: 4, requestedAgo: 1);
        $this->insert(9, requestedPage: 9, requestedAgo: 60);
        $this->insert(17, requestedPage: null, requestedAgo: null);
        $this->insert(25, requestedPage: 30, requestedAgo: 1);
        $token = str_repeat('c', 64);
        $this->connection->executeStatement(
            "UPDATE page_picture_batches SET state = 'running', generation = 1, claim_token = ?, lease_expires_at = clock_timestamp() + interval '15 seconds',
                worker_namespace = 'baander.app:workers', worker_boot_id = ?, worker_id = 'media', worker_launch_generation = 1, worker_lease_epoch = 1
             WHERE first_page = 25",
            [$token, str_repeat('a', 32)],
        );

        $this->migrate('up');

        self::assertSame(
            [1, 17, 9],
            array_map(static fn (PagePictureWork $work): int => $work->batch->firstPage, $this->batches->pending(10)),
            'Who asked a minute ago has left, and counts after what is drawn ahead.',
        );
        $claim = new PagePictureClaim(new PagePictureWork(self::batch(25), 1), $token);
        self::assertTrue($this->batches->renew($claim));
        self::assertEquals([[30], true], [$this->batches->demand($claim)->pages, $this->batches->demand($claim)->elsewhere]);
        self::assertTrue($this->batches->complete($claim));
        $queued = $this->batches->claim(self::batch(1)->key(), new MediaWorkerIdentity('baander.app:workers', str_repeat('a', 32), 'media', 1));
        self::assertNotNull($queued);
        self::assertSame([4], $this->batches->demand($queued)->pages);
    }

    public function testTheWayBackKeepsTheLatestReader(): void
    {
        $this->migrate('up');
        $this->batches->admit(self::batch(1));
        $this->batches->join(new PagePictureRequest(self::batch(9), 12, 'a'));
        $this->batches->join(new PagePictureRequest(self::batch(9), 14, 'b'));

        $this->migrate('down');

        self::assertSame(
            [[null, null], [14, true]],
            $this->connection->fetchAllNumeric("SELECT requested_page, requested_at > clock_timestamp() - interval '5 seconds' FROM page_picture_batches ORDER BY first_page"),
        );
    }

    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 2) . '/migrations/Version20270102000000.php';
        $migration = new Version20270102000000($this->connection, new NullLogger());
        $direction === 'up' ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }

    private function insert(int $first, ?int $requestedPage, ?int $requestedAgo): void
    {
        $batch = self::batch($first);
        $this->connection->executeStatement(
            "INSERT INTO page_picture_batches (batch_key, source_path, source_key, source_size, source_modified_at, width, first_page, last_page, requested_page, requested_at, state, generation, updated_at)
             VALUES (?, ?, ?, 1000, 1, 1600, ?, ?, ?, clock_timestamp() - ?::integer * interval '1 second', 'pending', 0, clock_timestamp())",
            [$batch->key(), $batch->source->path, $batch->source->key, $batch->firstPage, $batch->lastPage, $requestedPage, $requestedAgo],
        );
    }

    private static function batch(int $first): PagePictureBatch
    {
        return new PagePictureBatch(new DocumentSource('/media/a.pdf', '0123456789abcdef', 1000, 1), 1600, $first, $first + 7);
    }
}

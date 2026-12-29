<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Application\Port\Pdf\PdfOutcome;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** One statement per step, so no method needs a transaction, and each write names the claim that it needs. */
#[AsAlias(PagePictureBatchesInterface::class)]
#[AsAlias('worker.media.page_batches', public: true)]
final readonly class PagePictureBatches implements PagePictureBatchesInterface
{
    use MediaRuntimeOwnership;

    private const int LEASE_SECONDS = 15;

    /** A running batch whose lease ran out belongs to a worker that died. */
    private const string CLAIMABLE = "(state = 'pending' OR (state = 'running' AND lease_expires_at <= clock_timestamp()))";

    private const string OWNED = 'batch_key = :key AND claim_token = :token AND lease_expires_at > clock_timestamp()';

    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function admit(PagePictureBatch $batch): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO page_picture_batches (batch_key, source_path, source_hash, width, first_page, last_page, requested_page, state, generation, updated_at)
                VALUES (:key, :path, :hash, :width, :first, :last, :requested, 'pending', 0, clock_timestamp())
                ON CONFLICT (batch_key) DO UPDATE SET requested_page = EXCLUDED.requested_page
                WHERE page_picture_batches.state = 'pending' AND page_picture_batches.requested_page IS NULL AND EXCLUDED.requested_page IS NOT NULL
                SQL,
            [
                'key' => $batch->key(),
                'path' => $batch->sourcePath,
                'hash' => $batch->sourceHash,
                'width' => $batch->width,
                'first' => $batch->firstPage,
                'last' => $batch->lastPage,
                'requested' => $batch->requestedPage,
            ],
        );
    }

    #[\Override]
    public function find(string $key): ?PagePictureWork
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM page_picture_batches WHERE batch_key = :key', ['key' => $key]);

        return $row === false ? null : self::work($row);
    }

    #[\Override]
    public function pending(int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM page_picture_batches WHERE ' . self::CLAIMABLE . ' ORDER BY requested_page IS NULL, updated_at, batch_key LIMIT :limit',
            ['limit' => $limit],
        );

        return array_map(self::work(...), $rows);
    }

    #[\Override]
    public function claim(string $key, MediaWorkerIdentity $worker): ?PagePictureClaim
    {
        $token = bin2hex(random_bytes(32));
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                UPDATE page_picture_batches
                SET state = 'running', generation = generation + 1, claim_token = :claim_token,
                    lease_expires_at = clock_timestamp() + :lease * interval '1 second', updated_at = clock_timestamp(),
                    worker_namespace = :worker_namespace, worker_boot_id = :worker_boot_id, worker_id = :worker_id,
                    worker_launch_generation = :worker_launch_generation, worker_lease_epoch = :worker_lease_epoch
                WHERE batch_key = :key AND
                SQL . ' ' . self::CLAIMABLE . ' RETURNING *',
            $this->owner($worker, $token) + ['key' => $key, 'lease' => self::LEASE_SECONDS],
        );

        return $row === false ? null : new PagePictureClaim(self::work($row), $token);
    }

    #[\Override]
    public function renew(PagePictureClaim $claim): bool
    {
        return $this->change($claim, "lease_expires_at = clock_timestamp() + :lease * interval '1 second'", ['lease' => self::LEASE_SECONDS]);
    }

    #[\Override]
    public function complete(PagePictureClaim $claim): bool
    {
        return $this->connection->executeStatement(
            'DELETE FROM page_picture_batches WHERE ' . self::OWNED,
            ['key' => $claim->work->batch->key(), 'token' => $claim->token],
        ) === 1;
    }

    #[\Override]
    public function defer(PagePictureClaim $claim): bool
    {
        return $this->change($claim, "state = 'pending', " . $this->clearOwnerSql());
    }

    #[\Override]
    public function fail(PagePictureClaim $claim, ?PdfOutcome $outcome): bool
    {
        return $this->change($claim, "state = 'failed', outcome = :outcome, " . $this->clearOwnerSql(), ['outcome' => $outcome?->value]);
    }

    #[\Override]
    public function reopen(PagePictureWork $failed, PagePictureBatch $batch): bool
    {
        return $this->connection->executeStatement(
            <<<'SQL'
                UPDATE page_picture_batches
                SET state = 'pending', outcome = NULL, source_path = :path, requested_page = :requested, updated_at = clock_timestamp()
                WHERE batch_key = :key AND state = 'failed' AND generation = :generation
                SQL,
            [
                'path' => $batch->sourcePath,
                'requested' => $batch->requestedPage,
                'key' => $batch->key(),
                'generation' => $failed->generation,
            ],
        ) === 1;
    }

    /** @param array<string, int|string|null> $parameters */
    private function change(PagePictureClaim $claim, string $assignment, array $parameters = []): bool
    {
        return $this->connection->executeStatement(
            'UPDATE page_picture_batches SET ' . $assignment . ', updated_at = clock_timestamp() WHERE ' . self::OWNED,
            $parameters + ['key' => $claim->work->batch->key(), 'token' => $claim->token],
        ) === 1;
    }

    /** @param array<string, mixed> $row */
    private static function work(array $row): PagePictureWork
    {
        return new PagePictureWork(
            new PagePictureBatch(
                sourcePath: $row['source_path'],
                sourceHash: $row['source_hash'],
                width: $row['width'],
                firstPage: $row['first_page'],
                lastPage: $row['last_page'],
                requestedPage: $row['requested_page'],
            ),
            generation: $row['generation'],
            failed: $row['state'] === 'failed',
            outcome: $row['outcome'] === null ? null : PdfOutcome::from($row['outcome']),
        );
    }
}

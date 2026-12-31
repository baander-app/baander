<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\PagePicturesInterface;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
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

    /** The claims that may be lost in a row. Each lost one stops the media worker, and with it whatever others play. */
    private const int MAX_LOST_CLAIMS = 3;

    private const string OWNED = 'batch_key = :key AND claim_token = :token AND lease_expires_at > clock_timestamp()';

    /**
     * Null for a batch drawn ahead. A waiting request marks its row each second, and a client that was told
     * to ask again does so after two.
     */
    private const string WAITED_FOR = "page_picture_batches.requested_at > statement_timestamp() - interval '5 seconds'";

    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function admit(PagePictureBatch $batch): void
    {
        $waitedFor = self::WAITED_FOR;
        $this->connection->executeStatement(
            <<<SQL
                INSERT INTO page_picture_batches (
                    batch_key, source_path, source_key, source_size, source_modified_at, width, first_page, last_page,
                    requested_page, requested_at, state, generation, updated_at)
                VALUES (
                    :key, :path, :source_key, :size, :modified_at, :width, :first, :last,
                    :requested, CASE WHEN :requested::integer IS NOT NULL THEN clock_timestamp() END, 'pending', 0, clock_timestamp())
                ON CONFLICT (batch_key) DO UPDATE SET
                    source_path = EXCLUDED.source_path, source_size = EXCLUDED.source_size, source_modified_at = EXCLUDED.source_modified_at,
                    requested_page = CASE WHEN {$waitedFor} THEN page_picture_batches.requested_page
                        ELSE COALESCE(EXCLUDED.requested_page, page_picture_batches.requested_page) END,
                    requested_at = COALESCE(EXCLUDED.requested_at, page_picture_batches.requested_at)
                WHERE page_picture_batches.state = 'pending'
                SQL,
            [
                ...self::file($batch),
                'key' => $batch->key(),
                'source_key' => $batch->source->key,
                'width' => $batch->width,
                'first' => $batch->firstPage,
                'last' => $batch->lastPage,
                'requested' => $batch->requestedPage,
            ],
        );
    }

    #[\Override]
    public function watch(string $key): ?PagePictureWork
    {
        $row = $this->connection->fetchAssociative(
            'UPDATE page_picture_batches SET requested_at = clock_timestamp() WHERE batch_key = :key RETURNING *',
            ['key' => $key],
        );

        return $row === false ? null : self::work($row);
    }

    /**
     * A page that somebody reads, its words and a book go ahead of the small pictures of an overview. No index can give an
     * order that depends on the time of the query, so this reads and sorts the whole table, which holds
     * a row per batch of the last hour that is not drawn.
     */
    #[\Override]
    public function pending(int $limit): array
    {
        $waitedFor = self::WAITED_FOR;
        $claimable = self::CLAIMABLE;
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT * FROM page_picture_batches WHERE {$claimable}
                ORDER BY {$waitedFor} DESC NULLS LAST, width IS NOT DISTINCT FROM :overview, CASE WHEN {$waitedFor} THEN updated_at END,
                    requested_at DESC NULLS LAST, updated_at, batch_key
                LIMIT :limit
                SQL,
            ['limit' => $limit, 'overview' => PagePicturesInterface::OVERVIEW_WIDTH],
        );

        return array_map(self::work(...), $rows);
    }

    #[\Override]
    public function removeAbandoned(): void
    {
        $this->connection->executeStatement(<<<'SQL'
            DELETE FROM page_picture_batches
            WHERE (state = 'pending' AND COALESCE(requested_at, updated_at) < clock_timestamp() - interval '1 hour')
               OR (state = 'failed' AND updated_at < clock_timestamp() - interval '1 day')
            SQL);
    }

    #[\Override]
    public function claim(string $key, MediaWorkerIdentity $worker): ?PagePictureClaim
    {
        if ($this->giveUp($key)) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                UPDATE page_picture_batches
                SET state = 'running', generation = generation + 1, lost_claims = lost_claims + (state = 'running')::integer, claim_token = :claim_token,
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
        return $this->change($claim, "state = 'pending', lost_claims = 0, " . $this->clearOwnerSql());
    }

    #[\Override]
    public function fail(PagePictureClaim $claim, ?DocumentOutcome $outcome): bool
    {
        return $this->change($claim, "state = 'failed', lost_claims = 0, outcome = :outcome, " . $this->clearOwnerSql(), ['outcome' => $outcome?->value]);
    }

    #[\Override]
    public function reopen(PagePictureWork $failed, PagePictureBatch $batch): bool
    {
        return $this->connection->executeStatement(
            <<<'SQL'
                UPDATE page_picture_batches
                SET state = 'pending', outcome = NULL, source_path = :path, source_size = :size, source_modified_at = :modified_at,
                    requested_page = :requested, requested_at = clock_timestamp(), updated_at = clock_timestamp()
                WHERE batch_key = :key AND state = 'failed' AND generation = :generation AND lost_claims < :most
                SQL,
            [
                'most' => self::MAX_LOST_CLAIMS,
                ...self::file($batch),
                'requested' => $batch->requestedPage,
                'key' => $batch->key(),
                'generation' => $failed->generation,
            ],
        ) === 1;
    }

    /** Fails a batch whose last worker died as the ones before it did. */
    private function giveUp(string $key): bool
    {
        return $this->connection->executeStatement(
            "UPDATE page_picture_batches SET state = 'failed', lost_claims = lost_claims + 1, updated_at = clock_timestamp(), " . $this->clearOwnerSql()
                . " WHERE batch_key = :key AND state = 'running' AND lease_expires_at <= clock_timestamp() AND lost_claims >= :most - 1",
            ['key' => $key, 'most' => self::MAX_LOST_CLAIMS],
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

    /** @return array{path: string, size: int, modified_at: int} */
    private static function file(PagePictureBatch $batch): array
    {
        return ['path' => $batch->source->path, 'size' => $batch->source->size, 'modified_at' => $batch->source->modifiedAt];
    }

    /** @param array<string, mixed> $row */
    private static function work(array $row): PagePictureWork
    {
        return new PagePictureWork(
            new PagePictureBatch(
                source: new DocumentSource($row['source_path'], $row['source_key'], $row['source_size'], $row['source_modified_at']),
                width: $row['width'],
                firstPage: $row['first_page'],
                lastPage: $row['last_page'],
                requestedPage: $row['requested_page'],
                isBook: PagePictureBatch::isKeyOfBook($row['batch_key']),
            ),
            generation: $row['generation'],
            failed: $row['state'] === 'failed',
            outcome: $row['outcome'] === null ? null : DocumentOutcome::from($row['outcome']),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureDemand;
use App\Transcode\Application\DTO\PagePictureRequest;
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
     * An older mark in `waiting` counts for nothing. A request that waits renews its own each second, and a client
     * that was told to ask again does so after two.
     */
    private const string OLDEST_MARK = "jsonb_build_object('oldest', extract(epoch FROM statement_timestamp()) - 5)";

    private const string WAITED_FOR = "COALESCE(jsonb_path_exists(waiting, '\$[*] ? (@.at > \$oldest)', " . self::OLDEST_MARK . '), false)';

    /** The entries of the other requests, without those whose web worker died. */
    private const string OTHERS = "jsonb_path_query_array(COALESCE(page_picture_batches.waiting, '[]'), '\$[*] ? (@.at > \$oldest && @.token != \$token)', "
        . self::OLDEST_MARK . " || jsonb_build_object('token', :token::text))";

    private const string ENTRY = "jsonb_build_object('token', :token::text, 'page', :page::integer, 'at', extract(epoch FROM clock_timestamp()))";

    /** A job keeps the file that it draws. */
    private const string TAKE_FILE_OVER = <<<'SQL'
        source_path = CASE WHEN page_picture_batches.state = 'pending' THEN :path ELSE page_picture_batches.source_path END,
        source_size = CASE WHEN page_picture_batches.state = 'pending' THEN :size::bigint ELSE page_picture_batches.source_size END,
        source_modified_at = CASE WHEN page_picture_batches.state = 'pending' THEN :modified_at::bigint ELSE page_picture_batches.source_modified_at END
        SQL;

    /** A statement that waits for a lock stops the whole web worker, so a request writes only a row that is free. */
    private const string FREE_ROW = 'batch_key = (SELECT batch_key FROM page_picture_batches WHERE batch_key = :key FOR NO KEY UPDATE SKIP LOCKED)';

    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function admit(PagePictureBatch $batch): void
    {
        $this->queue($batch, 'NULL', 'page_picture_batches.waiting');
    }

    #[\Override]
    public function join(PagePictureRequest $request): void
    {
        $this->queue(
            $request->batch,
            'jsonb_build_array(' . self::ENTRY . ')',
            self::OTHERS . ' || ' . self::ENTRY,
            ['token' => $request->token, 'page' => $request->page],
        );
    }

    #[\Override]
    public function watch(PagePictureRequest $request): ?PagePictureWork
    {
        $key = ['key' => $request->batch->key()];
        $row = $this->connection->fetchAssociative(
            'UPDATE page_picture_batches SET waiting = ' . self::OTHERS . ' || ' . self::ENTRY . ', ' . self::TAKE_FILE_OVER . ' WHERE ' . self::FREE_ROW . ' RETURNING *',
            [...self::file($request->batch), ...$key, 'token' => $request->token, 'page' => $request->page],
        );
        if ($row === false) {
            $row = $this->connection->fetchAssociative('SELECT * FROM page_picture_batches WHERE batch_key = :key', $key);
        }

        return $row === false ? null : self::work($row);
    }

    #[\Override]
    public function leave(PagePictureRequest $request): void
    {
        $this->connection->executeStatement(
            'UPDATE page_picture_batches SET waiting = ' . self::OTHERS . ' WHERE ' . self::FREE_ROW,
            ['key' => $request->batch->key(), 'token' => $request->token],
        );
    }

    /**
     * A page that somebody reads, its words and a book go ahead of the small pictures of an overview. Those of the
     * file that is being read help with every page of it, and what a reader left behind helps nobody. No index can give an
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
                ORDER BY {$waitedFor} DESC, NOT {$waitedFor} AND waiting IS NOT NULL, width IS NOT DISTINCT FROM :overview,
                    CASE WHEN {$waitedFor} OR waiting IS NULL THEN updated_at END, updated_at DESC, batch_key
                LIMIT :limit
                SQL,
            ['limit' => $limit, 'overview' => PagePicturesInterface::OVERVIEW_WIDTH],
        );

        return array_map(self::work(...), $rows);
    }

    #[\Override]
    public function removeAbandoned(): void
    {
        $waitedFor = self::WAITED_FOR;
        $this->connection->executeStatement(<<<SQL
            DELETE FROM page_picture_batches
            WHERE (state = 'pending' AND updated_at < clock_timestamp() - interval '1 hour' AND NOT {$waitedFor})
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
    public function demand(PagePictureClaim $claim): PagePictureDemand
    {
        $oldestMark = self::OLDEST_MARK;
        $waitedFor = self::WAITED_FOR;
        $claimable = self::CLAIMABLE;
        $row = $this->connection->fetchAssociative(
            <<<SQL
                SELECT (SELECT jsonb_path_query_array(waiting, '\$[*] ? (@.at > \$oldest).page', {$oldestMark}) FROM page_picture_batches WHERE batch_key = :key) AS pages,
                    EXISTS (SELECT FROM page_picture_batches WHERE batch_key <> :key AND {$claimable} AND {$waitedFor}) AS elsewhere
                SQL,
            ['key' => $claim->work->batch->key()],
        );

        return new PagePictureDemand(json_decode($row['pages'] ?? '[]', flags: JSON_THROW_ON_ERROR), $row['elsewhere']);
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
                    updated_at = clock_timestamp()
                WHERE batch_key = :key AND state = 'failed' AND generation = :generation AND lost_claims < :most
                SQL,
            [
                'most' => self::MAX_LOST_CLAIMS,
                ...self::file($batch),
                'key' => $batch->key(),
                'generation' => $failed->generation,
            ],
        ) === 1;
    }

    /**
     * @param string                    $waiting    of a new row
     * @param string                    $waitingNow of a row that is there
     * @param array<string, int|string> $parameters of both
     */
    private function queue(PagePictureBatch $batch, string $waiting, string $waitingNow, array $parameters = []): void
    {
        $takeFileOver = self::TAKE_FILE_OVER;
        $this->connection->executeStatement(
            <<<SQL
                INSERT INTO page_picture_batches (
                    batch_key, source_path, source_key, source_size, source_modified_at, width, first_page, last_page,
                    waiting, state, generation, updated_at)
                VALUES (:key, :path, :source_key, :size, :modified_at, :width, :first, :last, {$waiting}, 'pending', 0, clock_timestamp())
                ON CONFLICT (batch_key) DO UPDATE SET waiting = {$waitingNow}, {$takeFileOver}
                SQL,
            [
                ...self::file($batch),
                ...$parameters,
                'key' => $batch->key(),
                'source_key' => $batch->source->key,
                'width' => $batch->width,
                'first' => $batch->firstPage,
                'last' => $batch->lastPage,
            ],
        );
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
                isBook: PagePictureBatch::isKeyOfBook($row['batch_key']),
            ),
            generation: $row['generation'],
            failed: $row['state'] === 'failed',
            outcome: $row['outcome'] === null ? null : DocumentOutcome::from($row['outcome']),
        );
    }
}

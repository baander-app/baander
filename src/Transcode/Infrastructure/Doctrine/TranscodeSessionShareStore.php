<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\HeldTranscodeSession;
use App\Transcode\Application\Port\TranscodeSessionSharePort;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuSessionRun;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * SQL because DQL has neither advisory locks, a row lock on one table of a join (FOR UPDATE OF), nor
 * UNION, which reads transcode sessions and disc menu sessions as one list.
 */
final readonly class TranscodeSessionShareStore implements TranscodeSessionSharePort
{
    private const int USER_STARTS_LOCK_SEED = 20261125160000;

    /** Session states that hold a job; matches stale session expiry. */
    public const string HOLDING = "s.state IN ('pending', 'preparing', 'active', 'paused')";

    /**
     * An execution that runs in a video slot, or waits for one while its start still waits for it: a
     * pending execution past its admission deadline has no start waiting, and a worker refuses it.
     * transaction_timestamp() rather than clock_timestamp(), so every statement of one start's
     * decision compares the deadline with the same instant.
     */
    private const string OCCUPIES_SLOT = "(r.outcome IN ('accepted', 'ready') OR (r.outcome = 'pending' AND r.admission_deadline > transaction_timestamp()))";

    /** Executions a session holds: those that occupy a slot, and finished ones. */
    private const string HELD = '(' . self::OCCUPIES_SLOT . " OR r.outcome = 'complete')";

    private const string SELECT_HELD = 'SELECT s.id, s.job_id, s.video_id, j.request_id, j.quality_tier_name, s.updated_at,'
        . ' ' . self::OCCUPIES_SLOT . ' AS holds_slot'
        . ' FROM transcode_sessions s'
        . ' JOIN transcode_runtime_state r ON r.job_id = s.job_id AND r.session_id = s.id'
        . ' JOIN transcode_jobs j ON j.id = s.job_id';

    /**
     * Open disc menu sessions, written as the predicate of the partial unique index of open sessions,
     * so a count of them reads that index. A menu whose worker's lease lapsed still counts until its
     * player reads it or the cache sweep finds it, and it fails; until then it still gives way to a
     * new menu of its player.
     */
    private const string DISC_MENU_HELD = "d.status IN ('preparing', 'menu', 'content')";

    /**
     * Of the held disc menu sessions, those whose runtime runs in a video slot, or waits for one while
     * its player still reads the session: a menu or a pop-up over the title under a live lease, and a
     * preparing session a worker runs or its player waits for. A title without a pop-up gave its slot
     * back, and a menu whose lease lapsed has no runtime left.
     */
    private const string DISC_MENU_OCCUPIES_SLOT = "((d.lease_expires_at > transaction_timestamp() AND (d.status = 'menu'"
        . " OR (d.status = 'content' AND d.state @> '{\"overlay\": {\"popup\": true}}')))"
        . " OR (d.status = 'preparing' AND (d.lease_expires_at > transaction_timestamp()"
        . ' OR d.client_read_at > transaction_timestamp() - make_interval(secs => ' . DiscMenuSessionRun::CLIENT_SILENCE_SECONDS . '))))';

    /** In the columns of SELECT_HELD, so the two read as one list; the idle instant is the sign of life. */
    private const string SELECT_DISC_MENU = 'SELECT d.id, NULL AS job_id, d.video_id, d.client_id::text AS request_id, NULL AS quality_tier_name,'
        . ' d.idle_since AS updated_at, ' . self::DISC_MENU_OCCUPIES_SLOT . ' AS holds_slot'
        . ' FROM disc_menu_sessions d';

    public function __construct(private Connection $connection)
    {
    }

    public function lockUser(Uuid $userId): void
    {
        if (!$this->connection->isTransactionActive()) {
            // Outside a transaction the lock would end with its own statement and serialize nothing.
            throw new \LogicException('Lock the user\'s session starts inside the start\'s transaction.');
        }
        // An advisory lock rather than a row lock: signing and every playback report update the
        // user's session rows, and a start must not queue behind them.
        $this->connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:user, ' . self::USER_STARTS_LOCK_SEED . '))',
            ['user' => $userId->toString()],
        )->free();
    }

    public function heldBy(Uuid $userId): array
    {
        return array_map($this->held(...), $this->connection->fetchAllAssociative(
            self::SELECT_HELD . ' WHERE s.user_id = :user AND ' . self::HOLDING . ' AND ' . self::HELD
            . ' UNION ALL ' . self::SELECT_DISC_MENU . ' WHERE d.owner_user_id = :user AND ' . self::DISC_MENU_HELD
            . ' ORDER BY updated_at, id',
            ['user' => $userId->toString()],
        ));
    }

    public function occupiedVideoSlots(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT (SELECT count(*) FROM transcode_runtime_state r WHERE ' . self::OCCUPIES_SLOT . ')'
            . ' + (SELECT count(*) FROM disc_menu_sessions d WHERE ' . self::DISC_MENU_HELD . ' AND ' . self::DISC_MENU_OCCUPIES_SLOT . ')',
        );
    }

    public function oldestSlotHolder(DateTimeImmutable $silentSince, array $excluding): ?HeldTranscodeSession
    {
        $row = $this->connection->fetchAssociative(
            self::SELECT_HELD . ' WHERE ' . self::HOLDING . ' AND ' . self::OCCUPIES_SLOT
            . ' AND s.updated_at <= :silent_since AND s.id <> ALL (CAST(:excluding AS uuid[]))'
            . ' UNION ALL ' . self::SELECT_DISC_MENU . ' WHERE ' . self::DISC_MENU_HELD . ' AND ' . self::DISC_MENU_OCCUPIES_SLOT
            . ' AND d.idle_since <= :silent_since AND d.id <> ALL (CAST(:excluding AS uuid[]))'
            . ' ORDER BY updated_at, id LIMIT 1',
            ['silent_since' => $silentSince, 'excluding' => self::uuidArray($excluding)],
            ['silent_since' => Types::DATETIME_IMMUTABLE],
        );

        return $row === false ? null : $this->held($row);
    }

    public function lock(Uuid $sessionId): ?HeldTranscodeSession
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Ending a held session requires the transaction that ends it.');
        }
        // The execution row first, as playback controls and the worker take it before the session row.
        $this->connection->executeQuery(
            'SELECT r.job_id FROM transcode_runtime_state r JOIN transcode_sessions s ON s.job_id = r.job_id WHERE s.id = :session FOR UPDATE OF r',
            ['session' => $sessionId->toString()],
        )->free();
        // The session row too: a stream signing renews the sign of life without the execution lock.
        $row = $this->connection->fetchAssociative(
            self::SELECT_HELD . ' WHERE s.id = :session AND ' . self::HOLDING . ' AND ' . self::HELD . ' FOR UPDATE OF s',
            ['session' => $sessionId->toString()],
        );

        return $row === false ? null : $this->held($row);
    }

    public function lockDiscMenu(Uuid $sessionId): ?HeldTranscodeSession
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Ending a held session requires the transaction that ends it.');
        }
        // The worker's renewal and the player's input lock this row alone, and take no lock after it.
        $row = $this->connection->fetchAssociative(
            self::SELECT_DISC_MENU . ' WHERE d.id = :session AND ' . self::DISC_MENU_HELD . ' FOR UPDATE OF d',
            ['session' => $sessionId->toString()],
        );

        return $row === false ? null : $this->held($row);
    }

    public function end(HeldTranscodeSession $session): void
    {
        if ($session->jobId === null) {
            // Its worker reads the close when it next renews the lease, stops the runtime and gives up the slot.
            $this->connection->executeStatement(
                "UPDATE disc_menu_sessions SET status = 'closed', revision = revision + 1, updated_at = clock_timestamp() WHERE id = :session AND status IN ('preparing', 'menu', 'content')",
                ['session' => $session->sessionId->toString()],
            );

            return;
        }
        $ended = $this->connection->executeStatement(
            "UPDATE transcode_sessions SET state = 'cancelled', updated_at = clock_timestamp() WHERE id = :session AND state IN ('pending', 'preparing', 'active', 'paused')",
            ['session' => $session->sessionId->toString()],
        );
        if ($ended === 1) {
            // Released, not cancelled: without a session the job is orphaned, which job cleanup removes.
            $this->connection->executeStatement(
                'UPDATE transcode_jobs SET reference_count = GREATEST(0, reference_count - 1), updated_at = clock_timestamp() WHERE id = :job',
                ['job' => $session->jobId->toString()],
            );
        }
    }

    /** @param array<string, mixed> $row */
    private function held(array $row): HeldTranscodeSession
    {
        $signOfLife = $this->connection->convertToPHPValue($row['updated_at'], Types::DATETIME_IMMUTABLE);
        if (!$signOfLife instanceof DateTimeImmutable) {
            throw new \UnexpectedValueException('A held session has no sign of life.');
        }
        if ($row['job_id'] === null) {
            return HeldTranscodeSession::discMenu(Uuid::fromString($row['id']), Uuid::fromString($row['video_id']), $row['request_id'], $signOfLife, (bool) $row['holds_slot']);
        }

        return new HeldTranscodeSession(
            Uuid::fromString($row['id']),
            Uuid::fromString($row['job_id']),
            Uuid::fromString($row['video_id']),
            $row['request_id'],
            $row['quality_tier_name'],
            $signOfLife,
            (bool) $row['holds_slot'],
        );
    }

    /** @param list<Uuid> $ids */
    private static function uuidArray(array $ids): string
    {
        return '{' . implode(',', array_map(static fn (Uuid $id): string => $id->toString(), $ids)) . '}';
    }
}

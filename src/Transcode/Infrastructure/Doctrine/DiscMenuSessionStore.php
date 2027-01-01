<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuControl;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuInput;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Infrastructure\Doctrine\Entity\DiscMenuSessionEntity;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

/**
 * Reads go through the mapping as DQL and return plain rows, never managed entities. A row is
 * changed by one DQL update whose predicate is the guard; the worker's writes are fenced by its
 * claim token, the player's by its owner and playback client. The database clock stamps every
 * instant. Three statements stay SQL, each for the reason given where it stands.
 */
final readonly class DiscMenuSessionStore implements DiscMenuSessionStoreInterface
{
    private const string ENTITY = DiscMenuSessionEntity::class;
    private const string OPEN = "('preparing', 'menu', 'content')";

    /** The purge of final sessions a day after they ended, in batches of :limit rows; see deleteFinal(). */
    public const string DELETE_FINAL = <<<'SQL'
        DELETE FROM disc_menu_sessions
        WHERE id = ANY (ARRAY(
            SELECT id FROM disc_menu_sessions
            WHERE status IN ('failed', 'closed')
              AND created_at < CURRENT_TIMESTAMP - INTERVAL '1 day'
              AND updated_at < CURRENT_TIMESTAMP - INTERVAL '1 day'
            ORDER BY created_at, id
            LIMIT :limit
        ))
        SQL;
    /**
     * The sweep's failure of menus and titles whose worker's lease lapsed, in batches of :limit rows,
     * with :reason as the error; see failLapsedSessions(). The predicate is the lapse rule of LAPSED.
     */
    public const string FAIL_LAPSED = <<<'SQL'
        UPDATE disc_menu_sessions
        SET status = 'failed', state = jsonb_set(state, '{error}', to_jsonb(CAST(:reason AS text))),
            revision = revision + 1, updated_at = CURRENT_TIMESTAMP
        WHERE id = ANY (ARRAY(
            SELECT id FROM disc_menu_sessions
            WHERE status IN ('menu', 'content')
              AND (claim_token IS NULL OR lease_expires_at <= CURRENT_TIMESTAMP)
            ORDER BY owner_user_id, client_id
            LIMIT :limit
            FOR UPDATE SKIP LOCKED
        ))
        SQL;
    /** Seconds a recorded client read stays current before a read records it again. */
    private const int READ_INTERVAL_SECONDS = 5;
    /** Queued commands kept per session; older ones are dropped as new ones arrive. */
    private const int RETAINED_INPUTS = 32;
    /** Session IDs bound into one lookup statement. */
    private const int LOOKUP_BATCH = 1000;
    /** The runtime reads one command line of at most 128 bytes, newline included. */
    private const int COMMAND_BYTES = 127;
    /** How long a menu, or a title's open pop-up menu, waits for its member's input before it closes and gives its video slot back. */
    public const int MENU_IDLE_SECONDS = 600;
    /** How long a title plays without its member's input before the session closes and its parked runtime goes. */
    public const int TITLE_IDLE_SECONDS = 21_600;
    private const string SILENT_CLIENT = 'The disc menu stopped because its player stopped reading it.';
    private const string IDLE_MENU = 'The disc menu stopped after ten minutes without input. Open it again to continue.';
    private const string IDLE_TITLE = 'The disc menu stopped after six hours without input. Open it again to continue.';
    private const string LAPSED_WORKER = 'The disc menu stopped because its media worker stopped. Open it again.';
    /** A runtime that shows a menu or plays a title holds a live lease; a lapsed one has no worker behind it. */
    private const string LAPSED = "s.status IN ('menu', 'content') AND (s.claimToken IS NULL OR s.leaseExpiresAt <= CURRENT_TIMESTAMP())";

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function open(Uuid $sessionId, Uuid $ownerId, Uuid $clientId, PublicId $videoPublicId): DiscMenuSessionView
    {
        // DQL has no INSERT. The statement resolves the video by its public ID and stamps the
        // database clock in one step, which a unit-of-work insert could only do after reading
        // another context's table and the clock separately.
        $inserted = $this->connection()->executeStatement(
            <<<'SQL'
                INSERT INTO disc_menu_sessions (
                    id, owner_user_id, client_id, video_id, video_public_id, status, revision, state, inputs,
                    last_input_sequence, forwarded_input_sequence, client_read_at, idle_since, created_at, updated_at
                )
                SELECT :id, :owner, :client, v.id, v.public_id, 'preparing', 0, :state, '[]', 0, 0,
                    CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
                FROM videos v WHERE v.public_id = :video
                SQL,
            [
                'id' => $sessionId->toString(),
                'owner' => $ownerId->toString(),
                'client' => $clientId->toString(),
                'state' => new DiscMenuState()->toArray(),
                'video' => $videoPublicId->toString(),
            ],
            ['state' => Types::JSON],
        );
        if ($inserted !== 1) {
            throw new NotFoundException('Video not found.');
        }

        return $this->read($sessionId, $ownerId, $clientId) ?? throw new \LogicException('An opened disc menu session disappeared.');
    }

    public function read(Uuid $sessionId, Uuid $ownerId, Uuid $clientId): ?DiscMenuSessionView
    {
        $result = $this->rows(
            'SELECT s, CASE WHEN s.clientReadAt < ' . self::before(self::READ_INTERVAL_SECONDS) . ' THEN true ELSE false END AS stale,'
            . ' CASE WHEN ' . self::LAPSED . ' THEN true ELSE false END AS lapsed'
            . ' FROM ' . self::ENTITY . ' s WHERE s.id = :id AND s.ownerUserId = :owner AND s.clientId = :client',
            ['id' => $sessionId, 'owner' => $ownerId, 'client' => $clientId],
        )[0] ?? null;
        if ($result === null) {
            return null;
        }
        $row = $result[0];
        if ($result['lapsed'] === true) {
            return self::view($this->failLapsed($sessionId->toString()) ?? $row);
        }
        if ($result['stale'] === true && DiscMenuStatus::from($row['status'])->isOpen()) {
            $this->recordReads([$sessionId->toString()]);
        }

        return self::view($row);
    }

    public function changedSince(array $watched): array
    {
        if ($watched === []) {
            return [];
        }
        $rows = $this->rows(
            'SELECT s.id, s.ownerUserId, s.clientId, s.status, s.revision,'
            . ' CASE WHEN s.clientReadAt < ' . self::before(self::READ_INTERVAL_SECONDS) . ' THEN true ELSE false END AS stale,'
            . ' CASE WHEN ' . self::LAPSED . ' THEN true ELSE false END AS lapsed'
            . ' FROM ' . self::ENTITY . ' s WHERE s.id IN (:ids)',
            ['ids' => array_map(strval(...), array_keys($watched))],
        );
        $stale = [];
        $changed = [];
        foreach ($rows as $row) {
            $watch = $watched[$row['id']->toString()] ?? null;
            if ($watch === null || !$watch['owner']->equals($row['ownerUserId']) || !$watch['client']->equals($row['clientId'])) {
                continue;
            }
            if ($row['lapsed'] === true && $this->failLapsed($row['id']->toString()) !== null) {
                $changed[] = $row['id']->toString();

                continue;
            }
            if ($row['stale'] === true && DiscMenuStatus::from($row['status'])->isOpen()) {
                $stale[] = $row['id']->toString();
            }
            if ($row['revision'] > $watch['revision']) {
                $changed[] = $row['id']->toString();
            }
        }
        $this->recordReads($stale);
        if ($changed === []) {
            return [];
        }

        return array_map(
            self::view(...),
            $this->rows('SELECT s FROM ' . self::ENTITY . ' s WHERE s.id IN (:ids) ORDER BY s.id', ['ids' => $changed]),
        );
    }

    public function queueInput(Uuid $sessionId, Uuid $ownerId, Uuid $clientId, DiscMenuControl $control): ?DiscMenuSessionView
    {
        $command = $control->command;
        if ($command === '' || strlen($command) > self::COMMAND_BYTES || preg_match('/[^\x20-\x7e]/', $command) === 1) {
            throw new InvalidArgumentException('A disc menu command is one line of printable ASCII.');
        }

        return $this->connection()->transactional(function () use ($sessionId, $ownerId, $clientId, $control, $command): ?DiscMenuSessionView {
            $row = $this->rows(
                'SELECT s FROM ' . self::ENTITY . ' s WHERE s.id = :id AND s.ownerUserId = :owner AND s.clientId = :client',
                ['id' => $sessionId, 'owner' => $ownerId, 'client' => $clientId],
                lock: true,
            )[0] ?? null;
            if ($row === null) {
                return null;
            }
            if (!$control->acceptedIn(DiscMenuStatus::from($row['status']), self::popupOpen($row))) {
                throw $control->refusal();
            }
            $sequence = $row['lastInputSequence'] + 1;
            $inputs = [
                ...array_slice($row['inputs'], 1 - self::RETAINED_INPUTS),
                ['sequence' => $sequence, 'command' => $command],
            ];
            $this->change(
                'UPDATE ' . self::ENTITY . ' s SET s.inputs = :inputs, s.lastInputSequence = :sequence,'
                . ' s.idleSince = CURRENT_TIMESTAMP(), s.updatedAt = CURRENT_TIMESTAMP() WHERE s.id = :id',
                ['inputs' => $inputs, 'sequence' => $sequence, 'id' => $sessionId],
                ['inputs' => Types::JSON],
            );

            return self::view($row);
        });
    }

    public function close(Uuid $sessionId, Uuid $ownerId, Uuid $clientId): void
    {
        $this->change(
            'UPDATE ' . self::ENTITY . " s SET s.status = 'closed', s.revision = s.revision + 1, s.updatedAt = CURRENT_TIMESTAMP()"
            . ' WHERE s.id = :id AND s.ownerUserId = :owner AND s.clientId = :client AND s.status IN ' . self::OPEN,
            ['id' => $sessionId, 'owner' => $ownerId, 'client' => $clientId],
        );
    }

    public function retainingFiles(array $sessionIds): array
    {
        $retaining = [];
        foreach (array_chunk($sessionIds, self::LOOKUP_BATCH) as $batch) {
            $rows = $this->rows(
                'SELECT s.id FROM ' . self::ENTITY . " s WHERE s.id IN (:ids) AND (s.status = 'preparing'"
                . ' OR (s.claimToken IS NOT NULL AND s.leaseExpiresAt > CURRENT_TIMESTAMP()))',
                ['ids' => array_map(static fn (Uuid $id): string => $id->toString(), $batch)],
            );
            array_push($retaining, ...array_map(static fn (array $row): Uuid => $row['id'], $rows));
        }

        return $retaining;
    }

    public function pending(int $limit): array
    {
        $bounded = max(1, min(1000, $limit));
        $rows = $this->rows(
            'SELECT s.id FROM ' . self::ENTITY . " s WHERE s.status = 'preparing'"
            . ' AND (s.claimToken IS NULL OR s.leaseExpiresAt <= CURRENT_TIMESTAMP()) ORDER BY s.createdAt, s.id',
            [],
            $bounded,
        );

        return array_map(static fn (array $row): Uuid => $row['id'], $rows);
    }

    public function claim(Uuid $sessionId, string $workerToken, int $leaseSeconds): ?DiscMenuSessionClaim
    {
        if ($workerToken === '') {
            throw new InvalidArgumentException('A disc menu claim needs a worker token.');
        }
        $lease = self::after($leaseSeconds);
        // Only a preparing session is claimed. A menu or title whose worker stopped renewing fails
        // when its player next reads it or the cache sweep finds it, because the runtime's
        // navigation went with the worker.
        $claimed = $this->change(
            'UPDATE ' . self::ENTITY . " s SET s.claimToken = :token, s.leaseExpiresAt = {$lease}, s.updatedAt = CURRENT_TIMESTAMP()"
            . " WHERE s.id = :id AND s.status = 'preparing' AND (s.claimToken IS NULL OR s.leaseExpiresAt <= CURRENT_TIMESTAMP())",
            ['token' => $workerToken, 'id' => $sessionId],
        );
        if ($claimed !== 1) {
            return null;
        }
        $row = $this->rows(
            'SELECT s FROM ' . self::ENTITY . ' s WHERE s.id = :id AND s.claimToken = :token',
            ['id' => $sessionId, 'token' => $workerToken],
        )[0] ?? null;

        return $row === null ? null : new DiscMenuSessionClaim(
            $row['id'],
            $workerToken,
            $row['ownerUserId'],
            PublicId::fromString($row['videoPublicId']),
        );
    }

    public function renew(DiscMenuSessionClaim $claim, int $leaseSeconds, int $clientSilenceSeconds): bool
    {
        $lease = self::after($leaseSeconds);
        $silence = self::before($clientSilenceSeconds);
        $idle = self::before(self::MENU_IDLE_SECONDS);
        $titleIdle = self::before(self::TITLE_IDLE_SECONDS);

        return $this->connection()->transactional(function () use ($claim, $lease, $silence, $idle, $titleIdle): bool {
            $result = $this->rows(
                "SELECT s, CASE WHEN s.clientReadAt < {$silence} THEN true ELSE false END AS silent,"
                . " CASE WHEN s.idleSince < {$idle} THEN true ELSE false END AS idle,"
                . " CASE WHEN s.idleSince < {$titleIdle} THEN true ELSE false END AS titleIdle"
                . ' FROM ' . self::ENTITY . ' s WHERE s.id = :id AND s.claimToken = :token AND s.status IN ' . self::OPEN
                . ' AND s.leaseExpiresAt > CURRENT_TIMESTAMP()',
                ['id' => $claim->sessionId, 'token' => $claim->token],
                lock: true,
            )[0] ?? null;
            if ($result === null) {
                return false;
            }
            $failure = match (true) {
                $result['silent'] === true => self::SILENT_CLIENT,
                $result['idle'] === true && self::awaitsInput($result[0]) => self::IDLE_MENU,
                $result['titleIdle'] === true && DiscMenuStatus::from($result[0]['status']) === DiscMenuStatus::Content => self::IDLE_TITLE,
                default => null,
            };
            if ($failure !== null) {
                $state = DiscMenuState::fromArray($result[0]['state']);
                $this->change(
                    'UPDATE ' . self::ENTITY . " s SET s.status = 'failed', s.state = :state, s.revision = s.revision + 1,"
                    . ' s.updatedAt = CURRENT_TIMESTAMP() WHERE s.id = :id AND s.claimToken = :token',
                    [
                        'state' => new DiscMenuState($state->presentations, $state->overlay, $state->title, $failure)->toArray(),
                        'id' => $claim->sessionId,
                        'token' => $claim->token,
                    ],
                    ['state' => Types::JSON],
                );

                return false;
            }

            return $this->change(
                'UPDATE ' . self::ENTITY . " s SET s.leaseExpiresAt = {$lease}, s.updatedAt = CURRENT_TIMESTAMP()"
                . ' WHERE s.id = :id AND s.claimToken = :token',
                ['id' => $claim->sessionId, 'token' => $claim->token],
            ) === 1;
        });
    }

    public function inputsAfter(DiscMenuSessionClaim $claim, int $sequence): array
    {
        $row = $this->rows(
            'SELECT s.inputs FROM ' . self::ENTITY . ' s WHERE s.id = :id AND s.claimToken = :token',
            ['id' => $claim->sessionId, 'token' => $claim->token],
        )[0] ?? null;
        if ($row === null) {
            return [];
        }

        return $row['inputs']
            |> (static fn (array $inputs): array => array_filter($inputs, static fn (array $input): bool => $input['sequence'] > $sequence))
            |> (static fn (array $inputs): array => array_map(
                static fn (array $input): DiscMenuInput => new DiscMenuInput((int) $input['sequence'], (string) $input['command']),
                $inputs,
            ))
            |> array_values(...);
    }

    public function publish(DiscMenuSessionClaim $claim, DiscMenuStatus $status, DiscMenuState $state, int $forwardedInputSequence): bool
    {
        if (!$status->isOpen()) {
            throw new InvalidArgumentException('A published disc menu session stays open; a final status finishes it.');
        }

        // The member can give no input before the first menu or title shows, so the wait starts there.
        return $this->change(
            'UPDATE ' . self::ENTITY . ' s SET s.status = :status, s.state = :state, s.forwardedInputSequence = :forwarded,'
            . " s.idleSince = CASE WHEN s.status = 'preparing' THEN CURRENT_TIMESTAMP() ELSE s.idleSince END,"
            . ' s.revision = s.revision + 1, s.updatedAt = CURRENT_TIMESTAMP()'
            . ' WHERE s.id = :id AND s.claimToken = :token AND s.status IN ' . self::OPEN
            . ' AND s.leaseExpiresAt > CURRENT_TIMESTAMP()',
            [
                'status' => $status->value,
                'state' => $state->toArray(),
                'forwarded' => $forwardedInputSequence,
                'id' => $claim->sessionId,
                'token' => $claim->token,
            ],
            ['state' => Types::JSON],
        ) === 1;
    }

    public function finish(DiscMenuSessionClaim $claim, DiscMenuStatus $status, DiscMenuState $state): void
    {
        if ($status->isOpen()) {
            throw new InvalidArgumentException('A disc menu session finishes with a final status.');
        }
        $this->connection()->transactional(function () use ($claim, $status, $state): void {
            // The second update checks the row's foreign keys again. An open holds the video before a menu of it, and so
            // does a deletion of the video. SQL because DQL has no FOR KEY SHARE, the mode of that check.
            $this->connection()->executeQuery(
                'SELECT 1 FROM videos WHERE id = (SELECT video_id FROM disc_menu_sessions WHERE id = :id) FOR KEY SHARE',
                ['id' => $claim->sessionId],
            )->free();
            // A close by the owner, a failure for a silent client and a lapsed lease stay as they are.
            $this->change(
                'UPDATE ' . self::ENTITY . ' s SET s.status = :status, s.state = :state, s.revision = s.revision + 1,'
                . ' s.updatedAt = CURRENT_TIMESTAMP() WHERE s.id = :id AND s.claimToken = :token AND s.status IN ' . self::OPEN
                . ' AND s.leaseExpiresAt > CURRENT_TIMESTAMP()',
                ['status' => $status->value, 'state' => $state->toArray(), 'id' => $claim->sessionId, 'token' => $claim->token],
                ['state' => Types::JSON],
            );
            $this->change(
                'UPDATE ' . self::ENTITY . ' s SET s.claimToken = NULL, s.leaseExpiresAt = NULL, s.updatedAt = CURRENT_TIMESTAMP()'
                . ' WHERE s.id = :id AND s.claimToken = :token',
                ['id' => $claim->sessionId, 'token' => $claim->token],
            );
        });
    }

    public function failLapsedSessions(int $limit): int
    {
        // DQL has neither a limited UPDATE, SKIP LOCKED, nor a write of one key of a JSON document;
        // setting only the error key keeps what the session showed. A read and the sweep each
        // re-check the lapse rule under the row lock, so neither fails a row twice, and SKIP LOCKED
        // keeps the sweep from waiting on a row another transaction holds: that row is left to its
        // holder, then to the next read or sweep. The batch is an array the update looks up by primary
        // key, as the purge's. It follows the key of the partial unique index of open sessions, so a
        // table scan would have to read every row before the limit and the plan reaches the open rows
        // through an index. Unordered, the planner expects a table scan to fill the batch early, while
        // lapsed rows are too few to fill it.
        return (int) $this->connection()->executeStatement(
            self::FAIL_LAPSED,
            ['reason' => self::LAPSED_WORKER, 'limit' => $limit],
            ['reason' => Types::STRING, 'limit' => Types::INTEGER],
        );
    }

    public function deleteFinal(int $limit): int
    {
        // DQL has no limited DELETE. No statement writes a final row, so its updated_at is when it
        // ended. The partial index of final sessions keys on created_at, which no write changes,
        // so the lease renewals that stamp updated_at stay HOT updates; a session opens before it
        // ends, so the cutoff bounds created_at as well, and the index range scan serves it. The
        // literal statuses prove the index predicate under a generic plan. The batch is an array
        // the delete looks up by primary key: as an IN subquery, a generic plan guesses the
        // limit's row count and hashes a scan of the whole table.
        return (int) $this->connection()->executeStatement(
            self::DELETE_FINAL,
            ['limit' => $limit],
            ['limit' => Types::INTEGER],
        );
    }

    /**
     * Fails a menu or title whose worker stopped renewing its lease, keeping what it showed, so
     * the player can open the menu again. Answers the failed row, or null when the session changed
     * in between.
     *
     * @return array<string, mixed>|null
     */
    private function failLapsed(string $sessionId): ?array
    {
        return $this->connection()->transactional(function () use ($sessionId): ?array {
            $row = $this->rows(
                'SELECT s FROM ' . self::ENTITY . ' s WHERE s.id = :id AND ' . self::LAPSED,
                ['id' => $sessionId],
                lock: true,
            )[0] ?? null;
            if ($row === null) {
                return null;
            }
            $state = DiscMenuState::fromArray($row['state']);
            $failed = new DiscMenuState($state->presentations, $state->overlay, $state->title, self::LAPSED_WORKER);
            $this->change(
                'UPDATE ' . self::ENTITY . " s SET s.status = 'failed', s.state = :state, s.revision = s.revision + 1,"
                . ' s.updatedAt = CURRENT_TIMESTAMP() WHERE s.id = :id',
                ['state' => $failed->toArray(), 'id' => $sessionId],
                ['state' => Types::JSON],
            );

            return ['status' => DiscMenuStatus::Failed->value, 'state' => $failed->toArray(), 'revision' => $row['revision'] + 1] + $row;
        });
    }

    /** @param list<string> $sessionIds */
    private function recordReads(array $sessionIds): void
    {
        if ($sessionIds === []) {
            return;
        }
        $this->change(
            'UPDATE ' . self::ENTITY . ' s SET s.clientReadAt = CURRENT_TIMESTAMP()'
            . ' WHERE s.id IN (:ids) AND s.clientReadAt < ' . self::before(self::READ_INTERVAL_SECONDS),
            ['ids' => $sessionIds],
        );
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * @param array<string, mixed> $parameters
     * @return list<array<array-key, mixed>>
     */
    private function rows(string $dql, array $parameters, ?int $limit = null, bool $lock = false): array
    {
        $query = $this->entityManager->createQuery($dql)->setParameters($parameters)->setMaxResults($limit);
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return $query->getArrayResult();
    }

    /**
     * One guarded statement. The predicate is the fence; no entity is loaded.
     *
     * @param array<string, mixed>  $parameters
     * @param array<string, string> $types
     */
    private function change(string $dql, array $parameters, array $types = []): int
    {
        $query = $this->entityManager->createQuery($dql);
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value, $types[$name] ?? null);
        }

        return (int) $query->execute();
    }

    private static function after(int $seconds): string
    {
        return sprintf("DATE_ADD(CURRENT_TIMESTAMP(), %d, 'second')", self::seconds($seconds));
    }

    private static function before(int $seconds): string
    {
        return sprintf("DATE_SUB(CURRENT_TIMESTAMP(), %d, 'second')", self::seconds($seconds));
    }

    private static function seconds(int $seconds): int
    {
        if ($seconds < 1 || $seconds > 86_400) {
            throw new InvalidArgumentException('Disc menu lease and silence limits are between one second and one day.');
        }

        return $seconds;
    }

    /**
     * A menu, or a title under its open pop-up menu, waits for the member; a title alone plays on.
     *
     * @param array<string, mixed> $row
     */
    private static function awaitsInput(array $row): bool
    {
        return match (DiscMenuStatus::from($row['status'])) {
            DiscMenuStatus::Menu => true,
            DiscMenuStatus::Content => self::popupOpen($row),
            default => false,
        };
    }

    /** @param array<string, mixed> $row */
    private static function popupOpen(array $row): bool
    {
        return DiscMenuState::fromArray($row['state'])->overlay?->popup === true;
    }

    /** @param array<string, mixed> $row */
    private static function view(array $row): DiscMenuSessionView
    {
        return new DiscMenuSessionView(
            $row['id'],
            $row['ownerUserId'],
            $row['clientId'],
            PublicId::fromString($row['videoPublicId']),
            DiscMenuStatus::from($row['status']),
            $row['revision'],
            DiscMenuState::fromArray($row['state']),
        );
    }
}

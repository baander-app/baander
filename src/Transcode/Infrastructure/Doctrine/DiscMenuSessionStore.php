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
 * instant. One statement stays SQL, for the reason given where it stands.
 */
final readonly class DiscMenuSessionStore implements DiscMenuSessionStoreInterface
{
    private const string ENTITY = DiscMenuSessionEntity::class;
    private const string OPEN = "('preparing', 'menu', 'content')";
    /** Seconds a recorded client read stays current before a read records it again. */
    private const int READ_INTERVAL_SECONDS = 5;
    /** Queued commands kept per session; older ones are dropped as new ones arrive. */
    private const int RETAINED_INPUTS = 32;
    /** Session IDs bound into one lookup statement. */
    private const int LOOKUP_BATCH = 1000;
    /** The runtime reads one command line of at most 128 bytes, newline included. */
    private const int COMMAND_BYTES = 127;
    private const string SILENT_CLIENT = 'The disc menu stopped because its player stopped reading it.';
    private const string LAPSED_WORKER = 'The disc menu stopped because its media worker stopped. Open it again.';
    /** A runtime that shows a menu or plays a title holds a live lease; a lapsed one has no worker behind it. */
    private const string LAPSED = "s.status IN ('menu', 'content') AND (s.claimToken IS NULL OR s.leaseExpiresAt <= CURRENT_TIMESTAMP())";

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function open(Uuid $sessionId, Uuid $ownerId, Uuid $clientId, PublicId $videoPublicId): DiscMenuSessionView
    {
        $this->connection()->transactional(function () use ($sessionId, $ownerId, $clientId, $videoPublicId): void {
            // Serializes the opens of one player, so the close below always sees the session a
            // concurrent open inserted and the unique index of open sessions never refuses the
            // insert. DQL has no advisory lock.
            $this->connection()->executeQuery(
                'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
                ['key' => 'disc-menu-session-player:' . $ownerId->toString() . ':' . $clientId->toString()],
            );
            $this->change(
                'UPDATE ' . self::ENTITY . " s SET s.status = 'closed', s.revision = s.revision + 1, s.updatedAt = CURRENT_TIMESTAMP()"
                . ' WHERE s.ownerUserId = :owner AND s.clientId = :client AND s.status IN ' . self::OPEN,
                ['owner' => $ownerId, 'client' => $clientId],
            );
            // DQL has no INSERT. The statement resolves the video by its public ID and stamps the
            // database clock in one step, which a unit-of-work insert could only do after reading
            // another context's table and the clock separately.
            $inserted = $this->connection()->executeStatement(
                <<<'SQL'
                    INSERT INTO disc_menu_sessions (
                        id, owner_user_id, client_id, video_id, video_public_id, status, revision, state, inputs,
                        last_input_sequence, forwarded_input_sequence, client_read_at, created_at, updated_at
                    )
                    SELECT :id, :owner, :client, v.id, v.public_id, 'preparing', 0, :state, '[]', 0, 0,
                        CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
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
        });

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
            $popupOpen = DiscMenuState::fromArray($row['state'])->overlay?->popup === true;
            if (!$control->acceptedIn(DiscMenuStatus::from($row['status']), $popupOpen)) {
                throw $control->refusal();
            }
            $sequence = $row['lastInputSequence'] + 1;
            $inputs = [
                ...array_slice($row['inputs'], 1 - self::RETAINED_INPUTS),
                ['sequence' => $sequence, 'command' => $command],
            ];
            $this->change(
                'UPDATE ' . self::ENTITY . ' s SET s.inputs = :inputs, s.lastInputSequence = :sequence,'
                . ' s.updatedAt = CURRENT_TIMESTAMP() WHERE s.id = :id',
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
        // when its player next reads it, because the runtime's navigation went with the worker.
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

        return $this->connection()->transactional(function () use ($claim, $lease, $silence): bool {
            $result = $this->rows(
                "SELECT s, CASE WHEN s.clientReadAt < {$silence} THEN true ELSE false END AS silent"
                . ' FROM ' . self::ENTITY . ' s WHERE s.id = :id AND s.claimToken = :token AND s.status IN ' . self::OPEN
                . ' AND s.leaseExpiresAt > CURRENT_TIMESTAMP()',
                ['id' => $claim->sessionId, 'token' => $claim->token],
                lock: true,
            )[0] ?? null;
            if ($result === null) {
                return false;
            }
            if ($result['silent'] === true) {
                $state = DiscMenuState::fromArray($result[0]['state']);
                $this->change(
                    'UPDATE ' . self::ENTITY . " s SET s.status = 'failed', s.state = :state, s.revision = s.revision + 1,"
                    . ' s.updatedAt = CURRENT_TIMESTAMP() WHERE s.id = :id AND s.claimToken = :token',
                    [
                        'state' => new DiscMenuState($state->presentations, $state->overlay, $state->title, self::SILENT_CLIENT)->toArray(),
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

        return $this->change(
            'UPDATE ' . self::ENTITY . ' s SET s.status = :status, s.state = :state, s.forwardedInputSequence = :forwarded,'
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

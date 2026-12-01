<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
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
 * claim token. The database clock stamps every instant. One statement stays SQL, for the reason
 * given where it stands.
 */
final readonly class DiscMenuSessionStore implements DiscMenuSessionStoreInterface
{
    private const string ENTITY = DiscMenuSessionEntity::class;
    private const string OPEN = "('preparing', 'menu')";
    /** Seconds a recorded client read stays current before a poll records it again. */
    private const int READ_INTERVAL_SECONDS = 5;
    /** Queued commands kept per session; older ones are dropped as new ones arrive. */
    private const int RETAINED_INPUTS = 32;
    /** The runtime reads one command line of at most 128 bytes, newline included. */
    private const int COMMAND_BYTES = 127;
    private const string SILENT_CLIENT = 'The disc menu stopped because its player stopped reading it.';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function open(Uuid $sessionId, Uuid $ownerId, PublicId $videoPublicId): DiscMenuSessionView
    {
        $this->connection()->transactional(function () use ($sessionId, $ownerId, $videoPublicId): void {
            // Serializes the opens of one owner, so two concurrent opens cannot both stay open.
            // DQL has no advisory lock.
            $this->connection()->executeQuery(
                'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
                ['key' => 'disc-menu-session-owner:' . $ownerId->toString()],
            );
            $this->change(
                'UPDATE ' . self::ENTITY . " s SET s.status = 'closed', s.updatedAt = CURRENT_TIMESTAMP()"
                . ' WHERE s.ownerUserId = :owner AND s.status IN ' . self::OPEN,
                ['owner' => $ownerId],
            );
            // DQL has no INSERT. The statement resolves the video by its public ID and stamps the
            // database clock in one step, which a unit-of-work insert could only do after reading
            // another context's table and the clock separately.
            $inserted = $this->connection()->executeStatement(
                <<<'SQL'
                    INSERT INTO disc_menu_sessions (
                        id, owner_user_id, video_id, video_public_id, status, revision, state, inputs,
                        last_input_sequence, forwarded_input_sequence, client_read_at, created_at, updated_at
                    )
                    SELECT :id, :owner, v.id, v.public_id, 'preparing', 0, :state, '[]', 0, 0,
                        CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
                    FROM videos v WHERE v.public_id = :video
                    SQL,
                [
                    'id' => $sessionId->toString(),
                    'owner' => $ownerId->toString(),
                    'state' => new DiscMenuState()->toArray(),
                    'video' => $videoPublicId->toString(),
                ],
                ['state' => Types::JSON],
            );
            if ($inserted !== 1) {
                throw new NotFoundException('Video not found.');
            }
        });

        return $this->read($sessionId, $ownerId) ?? throw new \LogicException('An opened disc menu session disappeared.');
    }

    public function read(Uuid $sessionId, Uuid $ownerId): ?DiscMenuSessionView
    {
        $result = $this->rows(
            'SELECT s, CASE WHEN s.clientReadAt < ' . self::before(self::READ_INTERVAL_SECONDS) . ' THEN true ELSE false END AS stale'
            . ' FROM ' . self::ENTITY . ' s WHERE s.id = :id AND s.ownerUserId = :owner',
            ['id' => $sessionId, 'owner' => $ownerId],
        )[0] ?? null;
        if ($result === null) {
            return null;
        }
        $row = $result[0];
        if ($result['stale'] === true && DiscMenuStatus::from($row['status'])->isOpen()) {
            $this->change(
                'UPDATE ' . self::ENTITY . ' s SET s.clientReadAt = CURRENT_TIMESTAMP()'
                . ' WHERE s.id = :id AND s.clientReadAt < ' . self::before(self::READ_INTERVAL_SECONDS),
                ['id' => $sessionId],
            );
        }

        return self::view($row);
    }

    public function queueInput(Uuid $sessionId, Uuid $ownerId, string $command): ?DiscMenuSessionView
    {
        if ($command === '' || strlen($command) > self::COMMAND_BYTES || preg_match('/[^\x20-\x7e]/', $command) === 1) {
            throw new InvalidArgumentException('A disc menu command is one line of printable ASCII.');
        }

        return $this->connection()->transactional(function () use ($sessionId, $ownerId, $command): ?DiscMenuSessionView {
            $row = $this->rows(
                'SELECT s FROM ' . self::ENTITY . ' s WHERE s.id = :id AND s.ownerUserId = :owner',
                ['id' => $sessionId, 'owner' => $ownerId],
                lock: true,
            )[0] ?? null;
            if ($row === null) {
                return null;
            }
            if ($row['status'] !== DiscMenuStatus::Menu->value) {
                throw new ConflictException('The disc menu is not showing a menu.', ['reason' => 'disc_menu_not_in_menu']);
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

    public function close(Uuid $sessionId, Uuid $ownerId): void
    {
        $this->change(
            'UPDATE ' . self::ENTITY . " s SET s.status = 'closed', s.updatedAt = CURRENT_TIMESTAMP()"
            . ' WHERE s.id = :id AND s.ownerUserId = :owner AND s.status IN ' . self::OPEN,
            ['id' => $sessionId, 'owner' => $ownerId],
        );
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
        $claimed = $this->change(
            'UPDATE ' . self::ENTITY . " s SET s.claimToken = :token, s.leaseExpiresAt = {$lease}, s.updatedAt = CURRENT_TIMESTAMP()"
            . " WHERE s.id = :id AND s.status = 'preparing' AND (s.claimToken IS NULL OR s.leaseExpiresAt <= CURRENT_TIMESTAMP())",
            ['token' => $workerToken, 'id' => $sessionId],
        );
        // A menu whose worker stopped renewing starts over in a fresh runtime. Its queued commands
        // were meant for the lost runtime's navigation, so they are dropped and counted as forwarded.
        $claimed = $claimed === 1 || $this->change(
            'UPDATE ' . self::ENTITY . " s SET s.claimToken = :token, s.leaseExpiresAt = {$lease}, s.status = 'preparing',"
            . ' s.state = :state, s.revision = s.revision + 1, s.inputs = :inputs,'
            . ' s.forwardedInputSequence = s.lastInputSequence, s.updatedAt = CURRENT_TIMESTAMP()'
            . " WHERE s.id = :id AND s.status = 'menu' AND s.leaseExpiresAt <= CURRENT_TIMESTAMP()",
            ['token' => $workerToken, 'state' => new DiscMenuState()->toArray(), 'inputs' => [], 'id' => $sessionId],
            ['state' => Types::JSON, 'inputs' => Types::JSON],
        ) === 1;
        if (!$claimed) {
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
                . ' FROM ' . self::ENTITY . ' s WHERE s.id = :id AND s.claimToken = :token AND s.status IN ' . self::OPEN,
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
            throw new InvalidArgumentException('A final disc menu status is stored by finishing the session.');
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
            // A close by the owner or a failure for a silent client stays as it was stored.
            $this->change(
                'UPDATE ' . self::ENTITY . ' s SET s.status = :status, s.state = :state, s.revision = s.revision + 1,'
                . ' s.updatedAt = CURRENT_TIMESTAMP() WHERE s.id = :id AND s.claimToken = :token AND s.status IN ' . self::OPEN,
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
            PublicId::fromString($row['videoPublicId']),
            DiscMenuStatus::from($row['status']),
            $row['revision'],
            DiscMenuState::fromArray($row['state']),
        );
    }
}

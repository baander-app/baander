<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Transcode\Application\DTO\MediaWorkerIdentity;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The slot record in media_slot_holders, on the media worker's Doctrine connection, which its
 * pending queries share. Every statement names this launch's whole identity, so a late write of a
 * runner that is going away cannot touch the rows of its successor.
 */
#[Exclude]
final readonly class DoctrineMediaSlotRecord implements MediaSlotRecordInterface
{
    /** SQLSTATE class 23, integrity constraint violation: the runner's set contradicts the record. */
    private const string CONSTRAINT_VIOLATION_CLASS = '23';

    private const string THIS_LAUNCH = 'namespace = :namespace AND boot_id = :boot AND worker_id = :worker'
        . ' AND launch_generation = :generation AND lease_epoch = :epoch';

    public function __construct(
        private Connection $connection,
        private MediaWorkerIdentity $identity,
        private LoggerInterface $logger,
    ) {}

    public static function forThisWorker(Connection $connection, LoggerInterface $logger): self
    {
        return new self($connection, MediaWorkerEnvironment::identity(), $logger);
    }

    public function removeOtherLaunches(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM media_slot_holders WHERE namespace = :namespace AND NOT (' . self::THIS_LAUNCH . ')'
            . ' AND EXISTS (SELECT 1 FROM worker_deployment_leases l WHERE l.namespace = :namespace AND l.owner_boot_id = :boot'
            . " AND l.epoch = :epoch AND l.state = 'active' AND l.expires_at > clock_timestamp())",
            $this->launch(),
        );
    }

    public function sync(array $holders): bool
    {
        $ownTransaction = !$this->connection->isTransactionActive();
        try {
            $this->connection->transactional(function (Connection $connection) use ($holders): void {
                $connection->executeStatement('DELETE FROM media_slot_holders WHERE ' . self::THIS_LAUNCH, $this->launch());
                if ($holders !== []) {
                    $this->insert($connection, $holders);
                }
            });
        } catch (DriverException $error) {
            if (str_starts_with($error->getSQLState() ?? '', self::CONSTRAINT_VIOLATION_CLASS)) {
                throw $error;
            }
            $this->logger->warning('The media slot record was not written; the runner retries it.', ['exception' => $error]);
            // DBAL raises the nesting level before it sends BEGIN and keeps it when BEGIN fails, so
            // every later write would fail at SAVEPOINT; a new connection starts at level zero. A
            // caller's own transaction stays the caller's.
            if ($ownTransaction) {
                $this->connection->close();
            }

            return false;
        }

        return true;
    }

    /** @param non-empty-list<MediaSlotHolder> $holders */
    private function insert(Connection $connection, array $holders): void
    {
        $launch = array_values($this->launch());
        $launchTypes = [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER];
        $rowTypes = [...$launchTypes, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, Types::DATETIME_IMMUTABLE];
        $parameters = [];
        $types = [];
        foreach ($holders as $holder) {
            array_push($parameters, ...$launch, ...[$holder->kind, $holder->key, $holder->sessionId, $holder->clientId, $holder->clientGeneration, $holder->launchedAt]);
            array_push($types, ...$rowTypes);
        }
        $rows = array_fill(0, count($holders), '(?, ?, ?, ?, ?, ?, ?, CAST(? AS uuid), ?, ?, ?)');
        $connection->executeStatement(
            'INSERT INTO media_slot_holders (namespace, boot_id, worker_id, launch_generation, lease_epoch, holder_kind, holder_key, session_id, client_id, client_generation, launched_at)'
            . ' VALUES ' . implode(', ', $rows),
            $parameters,
            $types,
        );
    }

    /** @return array<string, int|string> */
    private function launch(): array
    {
        return [
            'namespace' => $this->identity->namespace,
            'boot' => $this->identity->bootId,
            'worker' => $this->identity->workerId,
            'generation' => $this->identity->launchGeneration,
            'epoch' => $this->identity->leaseEpoch,
        ];
    }
}

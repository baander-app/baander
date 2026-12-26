<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine;

use App\Auth\Application\DTO\AdministratorActionPage;
use App\Auth\Application\DTO\RecordedAccount;
use App\Auth\Application\DTO\RecordedAdministratorAction;
use App\Auth\Application\Port\AdministratorActionLogInterface;
use App\Shared\Application\Actor;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\AdministratorActionsInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(AdministratorActionsInterface::class)]
#[AsAlias(AdministratorActionLogInterface::class)]
final readonly class AdministratorActionStore implements AdministratorActionsInterface, AdministratorActionLogInterface
{
    private const string RETAINED = "occurred_at >= now() - INTERVAL '1 year'";

    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function holdAccounts(string $actor, Uuid $affectedUser): bool
    {
        $this->requireTransaction();
        $held = $this->connection->fetchFirstColumn(
            'SELECT id FROM users WHERE id IN (CAST(:actor AS uuid), CAST(:affected AS uuid)) ORDER BY id FOR NO KEY UPDATE',
            ['actor' => self::administrator($actor), 'affected' => $affectedUser->toString()],
        );

        return in_array($affectedUser->toString(), $held, true);
    }

    #[\Override]
    public function record(
        AdministratorAction $action,
        string $actor,
        ?Uuid $affectedUser = null,
        ?PublicId $subject = null,
        array $details = [],
    ): void {
        $this->requireTransaction();
        // The locked subselects find no row for an account whose deletion committed while they
        // waited for it, where a plain value would fail the insert on its foreign key.
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO administrator_actions
                    (id, action, occurred_at, by_console, actor_user_id, affected_user_id, subject_public_id, details)
                VALUES (
                    :id, :action, clock_timestamp(), :byConsole,
                    (SELECT id FROM users WHERE id = CAST(:actor AS uuid) FOR KEY SHARE),
                    (SELECT id FROM users WHERE id = CAST(:affected AS uuid) FOR KEY SHARE),
                    :subject, CAST(:details AS jsonb)
                )
                SQL,
            [
                'id' => new Uuid()->toString(),
                'action' => $action->value,
                'byConsole' => $actor === Actor::CLI,
                'actor' => self::administrator($actor),
                'affected' => $affectedUser?->toString(),
                'subject' => $subject?->toString(),
                'details' => json_encode((object) $details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            ['byConsole' => ParameterType::BOOLEAN],
        );
    }

    #[\Override]
    public function page(int $limit, int $offset): AdministratorActionPage
    {
        /** @var list<array{action: string, occurred_at: string, by_console: bool, subject_public_id: ?string, details: string, actor_public_id: ?string, actor_name: ?string, affected_public_id: ?string, affected_name: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT recorded.action, recorded.occurred_at, recorded.by_console, recorded.subject_public_id, recorded.details,
                    actor.public_id AS actor_public_id, actor.name AS actor_name,
                    affected.public_id AS affected_public_id, affected.name AS affected_name
             FROM administrator_actions recorded
             LEFT JOIN users actor ON actor.id = recorded.actor_user_id
             LEFT JOIN users affected ON affected.id = recorded.affected_user_id
             WHERE recorded.' . self::RETAINED . '
             ORDER BY recorded.occurred_at DESC, recorded.id DESC
             LIMIT :limit OFFSET :offset',
            ['limit' => $limit, 'offset' => $offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return new AdministratorActionPage(
            array_map(
                static fn (array $row): RecordedAdministratorAction => new RecordedAdministratorAction(
                    AdministratorAction::from($row['action']),
                    new DateTimeImmutable($row['occurred_at']),
                    $row['by_console'],
                    self::account($row['actor_public_id'], $row['actor_name']),
                    self::account($row['affected_public_id'], $row['affected_name']),
                    $row['subject_public_id'] === null ? null : PublicId::fromString($row['subject_public_id']),
                    json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR),
                ),
                $rows,
            ),
            (int) $this->connection->fetchOne('SELECT count(*) FROM administrator_actions WHERE ' . self::RETAINED),
        );
    }

    #[\Override]
    public function purgeExpired(): int
    {
        // An account deletion clears itself from the records in the order of its foreign keys, so
        // waiting for a record it holds could deadlock with it. The next run finds what this one skips.
        return (int) $this->connection->executeStatement(
            'DELETE FROM administrator_actions WHERE id IN (
                SELECT id FROM administrator_actions WHERE NOT (' . self::RETAINED . ') FOR UPDATE SKIP LOCKED
             )',
        );
    }

    private static function administrator(string $actor): ?string
    {
        return $actor === Actor::CLI ? null : Uuid::fromString($actor)->toString();
    }

    private static function account(?string $publicId, ?string $name): ?RecordedAccount
    {
        return $publicId === null || $name === null ? null : new RecordedAccount(PublicId::fromString($publicId), $name);
    }

    private function requireTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('An administrator action is recorded inside the transaction that makes the change.');
        }
    }
}

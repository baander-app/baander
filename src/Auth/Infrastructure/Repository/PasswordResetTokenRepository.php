<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Repository;

use App\Auth\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Writes password_reset_tokens (mapped by PasswordResetTokenEntity) with single statements,
 * so that replacing and redeeming a token are atomic. The entity is never loaded, so these
 * statements leave no stale managed state behind.
 */
final class PasswordResetTokenRepository implements PasswordResetTokenRepositoryInterface
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function issue(Uuid $userId, string $token, \DateTimeImmutable $expiresAt): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO password_reset_tokens (user_id, token_hash, created_at, expires_at)
                VALUES (:userId, :tokenHash, :createdAt, :expiresAt)
                ON CONFLICT (user_id) DO UPDATE
                   SET token_hash = EXCLUDED.token_hash,
                       created_at = EXCLUDED.created_at,
                       expires_at = EXCLUDED.expires_at
                SQL,
            [
                'userId' => $userId->toString(),
                'tokenHash' => self::hash($token),
                'createdAt' => new \DateTimeImmutable(),
                'expiresAt' => $expiresAt,
            ],
            [
                'createdAt' => Types::DATETIME_IMMUTABLE,
                'expiresAt' => Types::DATETIME_IMMUTABLE,
            ],
        );
    }

    public function ownerOf(string $token): ?Uuid
    {
        $userId = $this->connection->fetchOne(
            'SELECT user_id FROM password_reset_tokens WHERE token_hash = :tokenHash',
            ['tokenHash' => self::hash($token)],
        );

        return $userId === false ? null : Uuid::fromString((string) $userId);
    }

    public function redeem(string $token, Uuid $userId, \DateTimeImmutable $at): bool
    {
        // Deleting first makes redemption single-use under concurrency; an expired token is
        // removed as well, since it can never be redeemed. Matching the user too leaves a token
        // that changed hands since ownerOf() read it untouched.
        return $this->connection->fetchOne(
            'DELETE FROM password_reset_tokens WHERE token_hash = :tokenHash AND user_id = :userId RETURNING expires_at > :at',
            ['tokenHash' => self::hash($token), 'userId' => $userId->toString(), 'at' => $at],
            ['at' => Types::DATETIME_IMMUTABLE],
        ) === true;
    }

    public function revokeForUser(Uuid $userId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM password_reset_tokens WHERE user_id = :userId',
            ['userId' => $userId->toString()],
        );
    }

    private static function hash(string $token): string
    {
        // Tokens are 256-bit random values, so a fast unsalted hash cannot be brute-forced.
        return hash('sha256', $token);
    }
}

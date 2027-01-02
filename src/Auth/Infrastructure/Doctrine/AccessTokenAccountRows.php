<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionPartInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/** The tokens of an account, all of which are revoked by then. Each refresh of a session left two rows. */
final readonly class AccessTokenAccountRows implements AccountDeletionPartInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockSome(Uuid $userId, int $most): ?\Closure
    {
        $tokens = ['tokens' => $this->connection->fetchFirstColumn(
            'SELECT id FROM oauth_access_tokens WHERE user_id = :user LIMIT :most',
            ['user' => $userId->toString(), 'most' => $most],
            ['most' => Types::INTEGER],
        )];
        if ($tokens['tokens'] === []) {
            return null;
        }
        $types = ['tokens' => ArrayParameterType::STRING];
        // The refresh tokens first, as every revocation of a chain locks them.
        $this->connection->executeQuery('SELECT 1 FROM oauth_refresh_tokens WHERE access_token_id IN (:tokens) ORDER BY id FOR UPDATE', $tokens, $types)->free();
        $this->connection->executeQuery('SELECT 1 FROM oauth_access_tokens WHERE id IN (:tokens) ORDER BY id FOR UPDATE', $tokens, $types)->free();

        return function () use ($tokens, $types): void {
            $this->connection->executeStatement('DELETE FROM oauth_access_tokens WHERE id IN (:tokens)', $tokens, $types);
        };
    }
}

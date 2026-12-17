<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Port\ViewingMemberLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * FOR KEY SHARE is the mode the foreign-key checks of the member's viewing rows take later in the
 * transaction. It passes the deletion's FOR NO KEY UPDATE of the row and blocks only its DELETE.
 * Under READ COMMITTED a locking read that waited for a deletion finds no row once it commits.
 */
#[AsAlias(ViewingMemberLockInterface::class)]
final readonly class ViewingMemberLock implements ViewingMemberLockInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function hold(Uuid $memberId): bool
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('A member\'s row lock lasts only as long as the transaction that takes it.');
        }

        return $this->connection->fetchOne('SELECT 1 FROM users WHERE id = :id FOR KEY SHARE', ['id' => $memberId->toString()]) !== false;
    }
}

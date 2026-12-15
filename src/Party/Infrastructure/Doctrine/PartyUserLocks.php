<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use App\Party\Application\Port\PartyUserLockPortInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Locks Auth's `users` rows from Party's side. Under READ COMMITTED a locking read that waited for
 * another transaction evaluates its WHERE clause again on the row that transaction committed, so
 * an account disabled or deleted while the lock was waited for is not locked and not answered.
 *
 * A join's lock also refuses a guest at or past its expiry, as User::isAccessEndedAt() does, before
 * the expired-guest sweep disables it. The expiry is compared with clock_timestamp(), the instant
 * of the read, not now(), the instant the transaction started; a guest whose expiry is "never"
 * stores NULL, which the term spells out so the guest keeps its row. The term is evaluated when
 * the row is read, and again only when the transaction the read waited for updated the row, so an
 * expiry that passes during a lock wait can be missed; the sweep disables that guest.
 */
#[AsAlias(PartyUserLockPortInterface::class)]
final readonly class PartyUserLocks implements PartyUserLockPortInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function holdForJoin(Uuid $userId): bool
    {
        return $this->hold(
            'SELECT 1 FROM users WHERE id = :id AND NOT disabled'
            . ' AND NOT (guest AND guest_expires_at IS NOT NULL AND guest_expires_at <= clock_timestamp())'
            . ' FOR SHARE',
            $userId,
        );
    }

    public function holdForReference(Uuid $userId): bool
    {
        return $this->hold('SELECT 1 FROM users WHERE id = :id FOR KEY SHARE', $userId);
    }

    private function hold(string $sql, Uuid $userId): bool
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('A user row lock lasts only as long as the transaction that takes it.');
        }

        return $this->connection->fetchOne($sql, ['id' => $userId->toString()]) !== false;
    }
}

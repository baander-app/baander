<?php

declare(strict_types=1);

namespace App\Recommendation\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionCascadeLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Locks the recommendations a user's deletion cascades to in ID order, as a catalog merge locks those
 * it moves. A merge locks a member's plays, loves and ratings before them, and so does the deletion: its
 * priority puts this lock after Activity's.
 */
#[AsTaggedItem(priority: -10)]
final readonly class RecommendationAccountDeletionLock implements AccountDeletionCascadeLockInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockFor(Uuid $userId): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Lock a user\'s recommendations inside the transaction that deletes the user.');
        }

        $this->connection->executeQuery(
            'SELECT rec.id FROM recommendations rec WHERE rec.user_id = :user ORDER BY rec.id FOR UPDATE',
            ['user' => $userId->toString()],
        )->free();
    }
}

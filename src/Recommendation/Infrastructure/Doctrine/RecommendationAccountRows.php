<?php

declare(strict_types=1);

namespace App\Recommendation\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionPartInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\MemberRows;
use Doctrine\DBAL\Connection;

/** What was recommended to a member, and what the member recommended. */
final readonly class RecommendationAccountRows implements AccountDeletionPartInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockSome(Uuid $userId, int $most): ?\Closure
    {
        return new MemberRows($this->connection, 'recommendations')->lockSome($userId, $most);
    }
}

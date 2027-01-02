<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionPartInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\MemberRows;
use Doctrine\DBAL\Connection;

/** The places and marks of a member in issues. */
final readonly class ReadingAccountRows implements AccountDeletionPartInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockSome(Uuid $userId, int $most): ?\Closure
    {
        return new MemberRows($this->connection, 'reading_positions', 'issue_id')->lockSome($userId, $most)
            ?? new MemberRows($this->connection, 'page_marks', order: 'issue_id, id')->lockSome($userId, $most);
    }
}

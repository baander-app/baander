<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionCascadeLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;

/**
 * Locks the Transcode rows a user's deletion cascades to, whose DELETE locks the user's row first: the user's
 * own start or disc menu open holds the sessions and menus that give way and then inserts a row whose foreign
 * key takes FOR KEY SHARE on the user's row. With these rows locked first, the deletion waits for such a
 * writer, or a media worker, while it holds nothing the writer needs.
 */
final readonly class TranscodeAccountDeletionLock implements AccountDeletionCascadeLockInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockFor(Uuid $userId): void
    {
        new TranscodeDeletionLock($this->connection)->lock('job.owner_user_id = :user', 'session.user_id = :user', 'menu.owner_user_id = :user', ['user' => $userId->toString()]);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Shared;

use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\AdministratorActionsInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** Keeps the records in memory, for unit tests. With a failure set, it stores none and throws it. */
final class CollectedAdministratorActions implements AdministratorActionsInterface
{
    /** @var list<array{AdministratorAction, string, ?string, ?string, array<string, mixed>}> action, actor, affected user ID, subject, details */
    public array $records = [];

    public ?\Throwable $failure = null;

    #[\Override]
    public function holdAccounts(string $actor, Uuid $affectedUser): bool
    {
        return true;
    }

    #[\Override]
    public function record(
        AdministratorAction $action,
        string $actor,
        ?Uuid $affectedUser = null,
        ?PublicId $subject = null,
        array $details = [],
    ): void {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->records[] = [$action, $actor, $affectedUser?->toString(), $subject?->toString(), $details];
    }
}

<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

final readonly class RecordedAdministratorAction
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public AdministratorAction $action,
        public DateTimeImmutable $occurredAt,
        public bool $byConsole,
        /** Null for the console, and once the administrator's account is deleted. */
        public ?RecordedAccount $actor,
        /** Null for an action that affects no user, and once the account is deleted. */
        public ?RecordedAccount $affectedUser,
        public ?PublicId $subject,
        public array $details,
    ) {
    }
}

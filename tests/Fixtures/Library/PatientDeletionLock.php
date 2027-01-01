<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Library;

use App\Shared\Application\DTO\DeletionLimits;
use App\Shared\Application\Port\DeletionLockInterface;

/**
 * Lets a deletion wait for longer than PostgreSQL needs to find a deadlock. With the limits of production it would give
 * way and run again, and a race would end well in any order of its locks. A test of giving way asks for those limits in
 * the environment.
 */
final readonly class PatientDeletionLock implements DeletionLockInterface
{
    public const string IMPATIENT = 'TITLE_RACE_IMPATIENT';

    private const int MILLISECONDS = 20_000;

    public function __construct(private DeletionLockInterface $lock)
    {
    }

    public function shareForTitles(DeletionLimits $limits): void
    {
        $this->lock->shareForTitles(self::patient($limits));
    }

    public function holdForAccount(DeletionLimits $limits): void
    {
        $this->lock->holdForAccount(self::patient($limits));
    }

    public function limitStatements(int $milliseconds): void
    {
        $this->lock->limitStatements(getenv(self::IMPATIENT) !== false ? $milliseconds : 2 * self::MILLISECONDS);
    }

    public function commitBeforeTheDisk(): void
    {
        $this->lock->commitBeforeTheDisk();
    }

    private static function patient(DeletionLimits $limits): DeletionLimits
    {
        return getenv(self::IMPATIENT) !== false ? $limits : new DeletionLimits(self::MILLISECONDS, self::MILLISECONDS, 2 * self::MILLISECONDS);
    }
}

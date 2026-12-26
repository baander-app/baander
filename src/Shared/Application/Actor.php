<?php

declare(strict_types=1);

namespace App\Shared\Application;

use App\Shared\Domain\Model\Uuid;

/**
 * Actors recorded in audit fields and logs when no signed-in user made the change.
 */
final class Actor
{
    /** A change made with a console command, which acts with full authority while nobody is signed in. */
    public const string CLI = 'cli';

    /** A change the application made on its own, such as a scheduled run. */
    public const string SYSTEM = 'system';

    /** The user's ID, or CLI when a console command acted for nobody. */
    public static function orConsole(?Uuid $user): string
    {
        return $user?->toString() ?? self::CLI;
    }

    private function __construct()
    {
    }
}

<?php

declare(strict_types=1);

namespace App\Playlist\Application\Service;

use App\Playlist\Application\Exception\PlaylistWriteConflictException;
use Closure;
use Throwable;

/**
 * A change that names no revision is applied again, to the playlist as the writer that overtook it left it. It must
 * say only what it changes: one that also repeats what its client read before would undo the other writer.
 */
final class OvertakenChange
{
    private const int ATTEMPTS = 5;

    /**
     * @template T
     *
     * @param Closure(): T $change reads the playlist, changes it and saves it
     *
     * @return T
     *
     * @throws PlaylistWriteConflictException when other writers overtook every attempt
     * @throws Throwable                      what the change throws
     */
    public static function repeat(Closure $change): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $change();
            } catch (PlaylistWriteConflictException $conflict) {
                if ($attempt === self::ATTEMPTS) {
                    throw $conflict;
                }
            }
        }
    }
}

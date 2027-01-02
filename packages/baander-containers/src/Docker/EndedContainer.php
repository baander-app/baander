<?php

declare(strict_types=1);

namespace Baander\Containers\Docker;

/** Says in a few words how a container that should run ended. Docker forgets it with the container. */
final class EndedContainer
{
    /** @param array<string,mixed>|null $inspection the container as `docker inspect` lists it; null when Docker has none */
    public static function describe(?array $inspection): string
    {
        if ($inspection === null) {
            return 'its container is gone';
        }
        $state = $inspection['State'] ?? [];
        $finished = is_string($state['FinishedAt'] ?? null) ? strtotime($state['FinishedAt']) : false;
        return ($state['Status'] ?? '') === 'created' || $finished === false || $finished <= 0
            ? 'it was never started'
            : 'it ended at ' . date(DATE_ATOM, $finished) . ' with status ' . ($state['ExitCode'] ?? 'unknown')
                . (($state['OOMKilled'] ?? false) === true ? ', out of memory' : '');
    }
}

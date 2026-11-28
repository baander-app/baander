<?php

declare(strict_types=1);

namespace App\Catalog\Application\Intro;

/** Removes obsolete automatic decisions before any replacement can encounter them. */
final class IntroPublicationBatch
{
    /**
     * @param array<string,mixed> $state
     * @param array<string,array{source:string,startMs:int,endMs:int}|null> $decisions
     * @return array{state:array<string,mixed>,complete:bool,results:array<string,array{source:string,startMs:int,endMs:int}|null>}
     */
    public static function next(array $state, array $decisions): array
    {
        if (!($state['publicationActive'] ?? false)) {
            $state['publicationActive'] = true;
            $state['publicationDeletes'] = array_fill_keys(array_keys($decisions), null);
            $state['publicationResults'] = array_filter($decisions, static fn (?array $decision): bool => $decision !== null);
        }
        if ($state['publicationDeletes'] !== []) {
            $results = array_slice($state['publicationDeletes'], 0, 25, true);
            $state['publicationDeletes'] = array_slice($state['publicationDeletes'], 25, null, true);
        } else {
            $results = array_slice($state['publicationResults'], 0, 25, true);
            $state['publicationResults'] = array_slice($state['publicationResults'], 25, null, true);
        }
        $complete = $state['publicationDeletes'] === [] && $state['publicationResults'] === [];
        if ($complete) {
            unset($state['publicationActive'], $state['publicationDeletes'], $state['publicationResults']);
            if (isset($state['afterPublication'])) {
                $state = $state['afterPublication'];
                $complete = false;
            }
        }
        return ['state' => $state, 'complete' => $complete, 'results' => $results];
    }
}

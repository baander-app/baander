<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Catalog;

use App\Activity\Infrastructure\Doctrine\ArtistActivityMerge;
use App\Activity\Infrastructure\Doctrine\LoveStore;
use App\Activity\Infrastructure\Doctrine\RatingStore;
use App\Catalog\Infrastructure\ArtistMergeService;
use App\Recommendation\Infrastructure\Doctrine\ArtistRecommendationMerge;
use App\Recommendation\Infrastructure\Doctrine\ItemRecommendations;
use Doctrine\ORM\EntityManager;
use Symfony\Component\Clock\NativeClock;

/**
 * The production artist merge over a disposable schema, shared by ArtistMergeRaceTest and the
 * child process it runs (artist-merge.php) as a second PostgreSQL session. Connections, entity
 * managers and the child's result come from {@see ArtistImportIdentityRace}.
 */
final class ArtistMergeRace
{
    public static function merges(EntityManager $manager): ArtistMergeService
    {
        return new ArtistMergeService(
            $manager,
            new ArtistActivityMerge($manager, new LoveStore($manager, new NativeClock()), new RatingStore($manager, new NativeClock())),
            new ArtistRecommendationMerge(new ItemRecommendations($manager)),
        );
    }

    /**
     * Starts the child session. `credit` credits the artist on the song $otherId in one
     * transaction and prints {"credited": true}, or {"sqlstate": "..."} when the insert fails;
     * `uncredited` locks the artist through the merge port's lockUncredited() in one transaction and
     * prints the IDs it returned; `merge` locks the artist and the target $otherId and merges the artist into the
     * target in one transaction, as a match apply does, and prints {"merged": true,
     * "imagesToDiscard": [...]}, or {"sqlstate": "..."} when a statement fails; `recommend` stores a
     * member's recommendation from the artist to the artist $otherId through the handler of the API and
     * prints {"stored": true}, or {"notFound": true} when one of the two is gone.
     *
     * @param 'credit'|'uncredited'|'merge'|'recommend' $mode
     *
     * @return array{process: resource, output: resource, application: string}
     */
    public static function start(string $schema, string $mode, string $artistId, ?string $otherId = null): array
    {
        $application = 'artist_merge_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create the contender output.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/artist-merge.php', $schema, $application, $mode, $artistId, $otherId ?? ''],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        if (!is_resource($process)) {
            fclose($output);
            throw new \RuntimeException('Cannot start the contender.');
        }

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }
}

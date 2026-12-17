<?php

declare(strict_types=1);

/*
 * Child process of EpisodeCreditsReportTest: reports a member's credits over its own PostgreSQL
 * session, so it can wait on a lock the test process holds.
 *
 * Arguments: schema, application name, library ID, member ID, video public ID, episode public ID,
 * position in seconds and the report's observation time. The member sees the library.
 * Prints the outcome as JSON: {"credited": true}, {"not_found": message}, {"conflict": message}
 * or {"failed": the database error}.
 */

use App\Activity\Application\Command\ReportEpisodeCreditsCommand;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Activity\EpisodeCreditsRace;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Symfony\Component\Clock\NativeClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = array_map(strval(...), $_SERVER['argv'] ?? []);
if (count($arguments) !== 9) {
    throw new InvalidArgumentException('Expected a schema, an application name, a library, a member, a video, an episode, a position and a time.');
}
[, $schema, $application, $library, $member, $video, $episode, $position, $reportedAt] = $arguments;

$connection = ArtistImportIdentityRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$manager = ArtistImportIdentityRace::entityManager($connection);
$memberId = Uuid::fromString($member);

$outcome = EpisodeCreditsRace::outcome(
    EpisodeCreditsRace::handler($manager, Uuid::fromString($library), [$memberId], new NativeClock()),
    new ReportEpisodeCreditsCommand(
        $memberId,
        PublicId::fromString($video),
        PublicId::fromString($episode),
        (float) $position,
        new DateTimeImmutable($reportedAt),
    ),
);

echo json_encode($outcome, JSON_THROW_ON_ERROR);

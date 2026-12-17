<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Activity;

use App\Activity\Application\Command\ReportEpisodeCreditsCommand;
use App\Activity\Application\CommandHandler\ReportEpisodeCreditsHandler;
use App\Activity\Infrastructure\Doctrine\EpisodeAdvanceProgress;
use App\Activity\Infrastructure\Doctrine\Query\ViewingHistoryReadQuery;
use App\Activity\Infrastructure\Doctrine\Repository\ResumePositionRepository;
use App\Activity\Infrastructure\Doctrine\Repository\WatchedMarkRepository;
use App\Activity\Infrastructure\Doctrine\SeriesViewingProgress;
use App\Activity\Infrastructure\Doctrine\ViewingMemberLock;
use App\Activity\Infrastructure\Doctrine\ViewingState;
use App\Catalog\Application\Port\EpisodeTimelineReadInterface;
use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Catalog\Domain\ReadModel\VideoPlacementPath;
use App\Catalog\Infrastructure\Doctrine\Query\MemberViewingReadQuery;
use App\Catalog\Infrastructure\Doctrine\Query\VideoWorkAvailability;
use App\Catalog\Infrastructure\Doctrine\WatchableTitleLookup;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Party\Infrastructure\Doctrine\WatchMembershipLookup;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Party\PartyCreationRace;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManager;
use Psr\Clock\ClockInterface;

/**
 * The production credits report and Up Next read over one disposable schema, shared by
 * EpisodeCreditsReportTest and the child process it runs (episode-credits.php) as a second
 * PostgreSQL session. Every video file is available, the members the test names see only the
 * one library and everyone else sees none, and every episode's credits start at 88% of its file.
 */
final class EpisodeCreditsRace
{
    public const int DURATION_SECONDS = 1000;

    public const float CREDITS_START_SECONDS = 880.0;

    /** @param list<Uuid> $viewers the members who see the library */
    public static function handler(EntityManager $manager, Uuid $library, array $viewers, ClockInterface $clock): ReportEpisodeCreditsHandler
    {
        $connection = $manager->getConnection();
        $scopes = self::scopes($library, $viewers);
        $titles = new WatchableTitleLookup($connection, $scopes, self::availability($library));

        return new ReportEpisodeCreditsHandler(
            PartyCreationRace::transaction($manager, null),
            new ViewingMemberLock($connection),
            self::viewing($manager, $library, $clock),
            $scopes,
            $titles,
            new WatchMembershipLookup($connection),
            new EpisodeAdvanceProgress(
                $connection,
                $titles,
                new ResumePositionRepository($connection),
                new WatchedMarkRepository($connection, $manager),
                new SeriesViewingProgress($connection),
            ),
            $clock,
        );
    }

    public static function viewing(EntityManager $manager, Uuid $library, ClockInterface $clock): MemberViewingReadQuery
    {
        $connection = $manager->getConnection();
        $availability = self::availability($library);

        return new MemberViewingReadQuery(
            $connection,
            new ViewingHistoryReadQuery($connection),
            new ViewingState($manager),
            new VideoWorkAvailability($connection, $availability),
            self::timeline(),
            self::settings(),
            $clock,
            $availability,
        );
    }

    /**
     * Runs the report and answers how it ended: credited, refused as not found or in conflict, or
     * the database error that failed it.
     *
     * @return array<string, string|true>
     */
    public static function outcome(ReportEpisodeCreditsHandler $handler, ReportEpisodeCreditsCommand $command): array
    {
        try {
            $handler($command);
        } catch (NotFoundException $missing) {
            return ['not_found' => $missing->getMessage()];
        } catch (ConflictException $refused) {
            return ['conflict' => $refused->getMessage()];
        } catch (DriverException $failure) {
            return ['failed' => $failure->getSQLState() . ' ' . $failure->getMessage()];
        }

        return ['credited' => true];
    }

    /**
     * Starts the child session, which reports the member's credits and prints the outcome.
     *
     * @return array{process: resource, output: resource, application: string}
     */
    public static function start(string $schema, Uuid $library, Uuid $member, PublicId $video, PublicId $episode, float $position, string $reportedAt): array
    {
        $application = 'episode_credits_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create the child\'s output.');
        }
        $process = proc_open(
            [
                PHP_BINARY, __DIR__ . '/episode-credits.php', $schema, $application, $library->toString(), $member->toString(),
                $video->toString(), $episode->toString(), (string) $position, $reportedAt,
            ],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        if (!is_resource($process)) {
            fclose($output);
            throw new \RuntimeException('Cannot start the child.');
        }

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }

    /** @param list<Uuid> $viewers */
    private static function scopes(Uuid $library, array $viewers): LibraryReadScopeProviderInterface
    {
        return new readonly class ($library, $viewers) implements LibraryReadScopeProviderInterface {
            /** @param list<Uuid> $viewers */
            public function __construct(private Uuid $library, private array $viewers)
            {
            }

            public function forUser(Uuid $userId): LibraryReadScope
            {
                $sees = array_any($this->viewers, static fn (Uuid $viewer): bool => $viewer->equals($userId));

                return $sees ? LibraryReadScope::restricted([$this->library]) : LibraryReadScope::none();
            }

            public function current(): LibraryReadScope
            {
                return LibraryReadScope::none();
            }
        };
    }

    private static function availability(Uuid $library): VideoAvailabilityPortInterface
    {
        return new readonly class ($library) implements VideoAvailabilityPortInterface {
            public function __construct(private Uuid $library)
            {
            }

            public function availablePaths(array $videoIds, LibraryReadScope $scope): array
            {
                $paths = [];
                foreach ($videoIds as $video) {
                    $paths[$video->toString()] = [new VideoPlacementPath($video, $this->library, '/media/baander.app/' . $video . '.mkv', 'revision-' . $video)];
                }

                return $paths;
            }

            public function forVideos(array $videoIds, LibraryReadScope $scope): array
            {
                return array_fill_keys(array_map(static fn (Uuid $video): string => $video->toString(), $videoIds), true);
            }
        };
    }

    private static function timeline(): EpisodeTimelineReadInterface
    {
        return new class implements EpisodeTimelineReadInterface {
            public function forPlayback(PublicId $episodeId, PublicId $videoId, LibraryReadScope $scope): array
            {
                return [
                    'episodePublicId' => $episodeId->toString(),
                    'videoPublicId' => $videoId->toString(),
                    'fileHash' => 'revision-' . $videoId,
                    'creditsStartMs' => (int) (EpisodeCreditsRace::CREDITS_START_SECONDS * 1000),
                    'episodeStartMs' => 0,
                    'episodeEndMs' => EpisodeCreditsRace::DURATION_SECONDS * 1000,
                    'ranges' => [['episodePublicId' => $episodeId->toString(), 'startMs' => 0, 'endMs' => EpisodeCreditsRace::DURATION_SECONDS * 1000]],
                ];
            }
        };
    }

    /** Up Next keeps a series for 30 days after its last play. */
    private static function settings(): SystemSettingsPortInterface
    {
        return new class implements SystemSettingsPortInterface {
            public function get(string $key): int
            {
                return 30;
            }
        };
    }
}

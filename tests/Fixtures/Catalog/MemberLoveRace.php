<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Catalog;

use App\Activity\Infrastructure\Doctrine\LoveStore;
use App\Activity\Infrastructure\Doctrine\RatingStore;
use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Infrastructure\Doctrine\Repository\MovieRepository;
use App\Catalog\Infrastructure\MemberLove;
use App\Catalog\Infrastructure\MemberRating;
use App\Catalog\Infrastructure\MovieService;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\ORM\EntityManager;
use Psr\Clock\ClockInterface;

/**
 * The production member love and rating services over a disposable schema, shared by LoveSetRaceTest and the
 * child process it runs (member-love-set.php) as a second PostgreSQL session. The catalog services
 * and their transaction port come from {@see MatchApplyRace}; connections, entity managers and the
 * child's result from {@see ArtistImportIdentityRace}. The races love music, never a
 * movie, so the movie lookups refuse.
 */
final class MemberLoveRace
{
    public static function service(EntityManager $manager, ClockInterface $clock): MemberLove
    {
        $services = MatchApplyRace::services($manager, null);

        return new MemberLove(
            new LoveStore($manager, $clock),
            $services['songs'],
            $services['albums'],
            $services['artists'],
            new MovieService(new MovieRepository($manager)),
            self::noMovieLookups(),
            $services['transaction'],
        );
    }

    public static function ratings(EntityManager $manager, ClockInterface $clock): MemberRating
    {
        $services = MatchApplyRace::services($manager, null);

        return new MemberRating(
            new RatingStore($manager, $clock),
            $services['songs'],
            $services['albums'],
            $services['artists'],
            $services['transaction'],
        );
    }

    /**
     * Starts the child session, which sets the member's love of the song, album or artist with this
     * public ID, or their rating of it, through the service, and prints what it answered.
     *
     * @param 'song'|'album'|'artist' $kind
     * @param 'love'|'rating'         $mark
     *
     * @return array{process: resource, output: resource, application: string}
     */
    public static function startSet(string $schema, string $member, string $kind, string $publicId, string $mark): array
    {
        $application = 'member_love_set_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create the contender output.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/member-love-set.php', $schema, $application, $member, $kind, $publicId, $mark],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        if (!is_resource($process)) {
            fclose($output);
            throw new \RuntimeException('Cannot start the contender.');
        }

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }

    private static function noMovieLookups(): MovieDiscoveryReadInterface
    {
        return new class () implements MovieDiscoveryReadInterface {
            public function discovery(LibraryReadScope $scope, ?Uuid $memberId): array
            {
                throw self::refused();
            }

            public function genres(SearchOptions $options, LibraryReadScope $scope): SearchResult
            {
                throw self::refused();
            }

            public function franchises(SearchOptions $options, LibraryReadScope $scope): SearchResult
            {
                throw self::refused();
            }

            public function franchise(int $collectionId, SearchOptions $options, LibraryReadScope $scope, ?Uuid $memberId): ?array
            {
                throw self::refused();
            }

            public function moviesByPublicIds(array $ids, LibraryReadScope $scope, ?Uuid $memberId): array
            {
                throw self::refused();
            }

            public function moviesByIds(array $ids, LibraryReadScope $scope, ?Uuid $memberId): array
            {
                throw self::refused();
            }

            public function visibleMoviePosters(array $publicIds, LibraryReadScope $scope): array
            {
                throw self::refused();
            }

            private static function refused(): \LogicException
            {
                return new \LogicException('The love races love no movie.');
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Catalog;

use App\Catalog\Application\CommandHandler\VideoMatch\ApplyVideoMatchHandler;
use App\Catalog\Application\Dto\ResolvedVideoMatch;
use App\Catalog\Application\Message\RefreshVideoMatchMessage;
use App\Catalog\Application\Port\VideoMatchAdminWriteInterface;
use App\Catalog\Application\Port\VideoMatchApplyInterface;
use App\Catalog\Application\Port\VideoMatchRefreshStoreInterface;
use App\Catalog\Application\Port\VideoMatchTargetLoaderInterface;
use App\Catalog\Application\Query\VideoMatch\VideoMatchTargetIdentity;
use App\Catalog\Domain\Repository\TvCatalogRepositoryInterface;
use App\Catalog\Domain\Repository\VideoMatchStateRepositoryInterface;
use App\Catalog\Domain\Service\VideoName\EpisodeNameParser;
use App\Metadata\Application\DTO\Video\VideoCandidate;
use App\Metadata\Application\DTO\Video\VideoCredit;
use App\Metadata\Application\DTO\Video\VideoEpisode;
use App\Metadata\Application\DTO\Video\VideoKind;
use App\Metadata\Application\DTO\Video\VideoOrdering;
use App\Metadata\Application\DTO\Video\VideoProviderId;
use App\Metadata\Application\DTO\Video\VideoRequest;
use App\Metadata\Application\DTO\Video\VideoSeason;
use App\Metadata\Application\DTO\Video\VideoTitle;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Shared\JobKernel;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

/** A committed series whose files were imported, for tests with several database sessions, and its match in a worker's kernel. */
final readonly class SeriesOnDisk
{
    /** What the match needs of the kernel. */
    public const array SERVICES = [
        VideoMatchApplyInterface::class, VideoMatchStateRepositoryInterface::class, VideoMatchTargetLoaderInterface::class, ApplyVideoMatchHandler::class,
    ];

    private function __construct(private Connection $connection, public Uuid $library, public string $folder, public Uuid $id)
    {
    }

    public static function insert(Connection $connection): self
    {
        $slug = 'matador-' . bin2hex(random_bytes(6));
        $library = Uuid::v7();
        $connection->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, sort_order, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'tv_show', 0, now(), now())",
            [$library->toString(), new PublicId()->toString(), $slug, $slug, "/media/{$slug}"],
        );
        $series = Uuid::v7();
        $connection->executeStatement(
            "INSERT INTO tv_series (id, public_id, library_id, folder_path, name, created_at, updated_at) VALUES (?, ?, ?, 'Matador', 'Matador', now(), now())",
            [$series->toString(), new PublicId()->toString(), $library->toString()],
        );

        return new self($connection, $library, "/media/{$slug}", $series);
    }

    /** The series of another process. */
    public static function of(Connection $connection, string $library, string $folder, string $id): self
    {
        return new self($connection, Uuid::fromString($library), $folder, Uuid::fromString($id));
    }

    /**
     * Matches the series in a process with a worker's kernel of its own, series-match.php.
     *
     * @return array{process: resource, output: resource, application: string}
     */
    public function startMatch(string $directory, int $episodes): array
    {
        $application = 'series_match_' . bin2hex(random_bytes(6));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create the output of the match.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/series-match.php', $directory, $application, $this->library->toString(), $this->folder, $this->id->toString(), (string) $episodes],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        if (!is_resource($process)) {
            fclose($output);
            throw new \RuntimeException('Cannot start the match.');
        }

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }

    /**
     * An episode with its file, as an import leaves them.
     *
     * @param int|null $number in the first season; null for one that is known by its absolute number alone
     *
     * @return array{id: string, publicId: string, video: string, videoId: string}
     */
    public function episode(string $file, ?int $number, ?int $absolute = null): array
    {
        $season = $number === null ? null : $this->season();
        $path = "Matador/{$file}";
        $hash = bin2hex(random_bytes(8));
        $ids = ['id' => Uuid::v7()->toString(), 'publicId' => new PublicId()->toString(), 'video' => new PublicId()->toString(), 'videoId' => Uuid::v7()->toString()];
        $placement = Uuid::v7()->toString();
        $this->connection->executeStatement(
            'INSERT INTO tv_episodes (id, public_id, series_id, season_id, episode_number, absolute_number, name) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$ids['id'], $ids['publicId'], $this->id->toString(), $season, $number, $absolute, 'Episode ' . ($number ?? $absolute)],
        );
        $this->connection->executeStatement(
            "INSERT INTO videos (id, public_id, path, hash, duration, probe, created_at, updated_at) VALUES (?, ?, ?, ?, 1000, '{}', now(), now())",
            [$ids['videoId'], $ids['video'], "{$this->folder}/{$path}", $hash],
        );
        $this->connection->executeStatement(
            "INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at, available) VALUES (gen_random_uuid(), ?, ?, ?, 1, 'mkv', 0, now(), TRUE)",
            [$this->library->toString(), "{$this->folder}/{$path}", $hash],
        );
        $this->connection->executeStatement(
            'INSERT INTO video_placements (id, public_id, library_id, video_id, series_id, relative_path, raw_parse, created_at) VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), now())',
            [$placement, new PublicId()->toString(), $this->library->toString(), $ids['videoId'], $this->id->toString(), $path, json_encode(new EpisodeNameParser()->parse($path)->jsonSerialize(), JSON_THROW_ON_ERROR)],
        );
        $this->connection->executeStatement('INSERT INTO video_placement_episode (id, placement_id, episode_id, sort_order) VALUES (gen_random_uuid(), ?, ?, 0)', [$placement, $ids['id']]);

        return $ids;
    }

    /** What the provider says of the series: one season, whose episodes credit so many people each. */
    public static function metadata(int $episodes, int $credits = 1, string $entry = '3190'): VideoTitle
    {
        $cast = static fn (int $episode): array => array_map(
            static fn (int $place): VideoCredit => new VideoCredit(['tmdb_person' => (string) (7_000_000 + $place)], "Skuespiller {$place}", 'cast', 'actor', 'Actor', billingOrder: $place, providerCreditId: "{$episode}-{$place}"),
            range(1, $credits),
        );

        return new VideoTitle(
            new VideoCandidate($entry, 'Matador', 1978),
            overview: 'Livet i Korsbæk.',
            orderings: [new VideoOrdering('aired', 'Aired', 'aired')],
            seasons: [new VideoSeason(1, episodes: array_map(
                static fn (int $number): VideoEpisode => new VideoEpisode((string) (900 + $number), $number, "Afsnit {$number}", absoluteNumber: $number, cast: $cast($number), crew: []),
                range(1, $episodes),
            ))],
            cast: $cast(0),
            crew: [],
        );
    }

    /** Matches the series as the worker of the match queue does, once the provider has answered. */
    public function match(JobKernel $worker, VideoTitle $metadata, string $source = 'ingest'): bool
    {
        $states = $worker->service(VideoMatchStateRepositoryInterface::class);
        $now = new DateTimeImmutable();
        // Before any other request that a test left in the database.
        $states->requestSeries($this->id, $source, $now->modify('-10 years'));
        $claim = $states->claimOldestDueRequest($now, Uuid::v7(), 900) ?? throw new \LogicException('The series waits for its match.');
        $target = $worker->service(VideoMatchTargetLoaderInterface::class)->load($claim);
        if ($target === null || !$target->id->equals($this->id)) {
            throw new \LogicException('The claim is for the series.');
        }
        $handler = $worker->service(ApplyVideoMatchHandler::class);
        $prepared = $handler->prepare($this->library, $metadata);
        $isCommitted = false;
        try {
            return $isCommitted = $worker->service(VideoMatchApplyInterface::class)->apply($claim, $target, VideoProviderId::Tmdb, new ResolvedVideoMatch($metadata, 'aired'), $prepared);
        } finally {
            $handler->discard($prepared, $isCommitted);
        }
    }

    /** Matches the series again as an administrator does; the kernel exposes VideoMatchAdminWriteInterface and TvCatalogRepositoryInterface besides. */
    public function rematch(JobKernel $server, VideoTitle $metadata): bool
    {
        $series = $server->service(TvCatalogRepositoryInterface::class)->findSeriesByUuid($this->id) ?? throw new \LogicException('The series exists.');

        return $server->service(VideoMatchAdminWriteInterface::class)->rematch(
            new VideoMatchTargetIdentity($this->id, VideoKind::Series, $series->getPublicId()->toString(), $this->library, $series->isHandMatched(), $series->getMatchedProvider(), $series->getProviderId(), $series->getOrdering()),
            $server->service(VideoMatchTargetLoaderInterface::class)->forTitle($series),
            VideoProviderId::Tmdb,
            $metadata,
        );
    }

    /** Refreshes the matched series as a worker does; its kernel exposes VideoMatchRefreshStoreInterface besides. */
    public function refresh(JobKernel $worker, RefreshVideoMatchMessage $message, VideoTitle $metadata): bool
    {
        $handler = $worker->service(ApplyVideoMatchHandler::class);
        $prepared = $handler->prepare($this->library, $metadata);
        $isCommitted = false;
        try {
            return $isCommitted = $worker->service(VideoMatchRefreshStoreInterface::class)->apply(
                $message,
                VideoProviderId::Tmdb,
                new VideoRequest(VideoKind::Series, 'Matador', externalIds: ['tmdb' => $metadata->entry->id], libraryId: $this->library, titleId: $this->id),
                new ResolvedVideoMatch($metadata, 'aired'),
                $prepared,
            );
        } finally {
            $handler->discard($prepared, $isCommitted);
        }
    }

    /** Removes the series with all that refers to it. */
    public function delete(): void
    {
        $videos = $this->connection->fetchFirstColumn('SELECT video_id FROM video_placements WHERE library_id = ?', [$this->library->toString()]);
        $this->connection->executeStatement('DELETE FROM libraries WHERE id = ?', [$this->library->toString()]);
        foreach ($videos as $video) {
            $this->connection->executeStatement('DELETE FROM videos WHERE id = ?', [$video]);
        }
    }

    private function season(): string
    {
        $season = $this->connection->fetchOne('SELECT id FROM tv_seasons WHERE series_id = ?', [$this->id->toString()]);
        if (is_string($season)) {
            return $season;
        }
        $season = Uuid::v7()->toString();
        $this->connection->executeStatement('INSERT INTO tv_seasons (id, public_id, series_id, season_number) VALUES (?, ?, ?, 1)', [$season, new PublicId()->toString(), $this->id->toString()]);

        return $season;
    }
}

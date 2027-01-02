<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Catalog;

use App\Catalog\Application\Service\MovieDiscIngest;
use App\Catalog\Domain\Service\VideoName\MovieNameParser;
use App\Catalog\Infrastructure\Doctrine\Repository\DiscTitleBindingRepository;
use App\Catalog\Infrastructure\Doctrine\Repository\MovieRepository;
use App\Catalog\Infrastructure\Doctrine\Repository\TvCatalogRepository;
use App\Catalog\Infrastructure\Doctrine\Repository\VideoRepository;
use App\Library\Infrastructure\DiscFolderWalkMemo;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\Doctrine\Repository\LibraryRepository;
use App\Library\Infrastructure\Filesystem\LibraryMediaFiles;
use App\Library\Infrastructure\Filesystem\MediaFileGuard;
use App\Library\Infrastructure\LibraryDiscBackups;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use App\Transcode\Application\Port\VideoProbePortInterface;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;

/** Runs a disc backup's ingest in the caller's session, or in a child process with a session of its own. */
final class DiscJudgingRace
{
    /** The tables a disc ingest reads and writes. */
    public const array TABLES = [
        'libraries',
        'library_file_index',
        'library_disc_backups',
        'videos',
        'video_disc_titles',
        'movies',
        'movie_video',
        'video_placements',
        'video_placement_episode',
    ];

    /** Ingests the backup inside the caller's transaction; every title probes as one playable video stream. */
    public static function ingest(EntityManager $manager, Uuid $backupId): void
    {
        $clock = new NativeClock();
        $libraries = new LibraryRepository($manager, $clock);
        $ingest = new MovieDiscIngest(
            new LibraryDiscBackups($manager, $libraries, new DiscFolderWalkMemo($clock)),
            new DiscTitleBindingRepository($manager),
            new VideoRepository($manager),
            new MovieRepository($manager),
            new TvCatalogRepository($manager),
            new MovieNameParser(),
            self::probe(),
            new LibraryMediaFiles($libraries, new LibraryFileIndexRepository($manager), new MediaFileGuard(), $manager, $clock, new NullLogger()),
            new PassThroughTransaction(),
            new NullLogger(),
            $clock,
        );
        $ingest->ingest($backupId);
    }

    /** @return array{process: resource, output: resource, application: string} */
    public static function start(string $schema, Uuid $backupId): array
    {
        $application = 'disc_judging_' . bin2hex(random_bytes(6));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create the disc ingest output.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/disc-judging-race.php', $schema, $application, $backupId->toString()],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        if (!is_resource($process)) {
            fclose($output);
            throw new \RuntimeException('Cannot start the disc ingest.');
        }

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }

    /**
     * Waits until the child waits for a row another session has locked, and returns the table of
     * that row: a session waiting for a row holds the row's tuple lock while it waits for the
     * holder's transaction to end.
     *
     * @param array{process: resource, output: resource, application: string} $child
     */
    public static function awaitRowLockWait(Connection $observer, array $child): string
    {
        $deadline = microtime(true) + BlockedLockWait::LONGEST_SECONDS;
        do {
            $observer->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
            $table = $observer->fetchOne(
                <<<'SQL'
                    SELECT held.relation::regclass::text
                    FROM pg_stat_activity activity
                    JOIN pg_locks waiting ON waiting.pid = activity.pid AND NOT waiting.granted
                    JOIN pg_locks held ON held.pid = activity.pid AND held.granted AND held.locktype = 'tuple'
                    WHERE activity.application_name = ?
                    SQL,
                [$child['application']],
            );
            if (is_string($table)) {
                return $table;
            }
            if (!proc_get_status($child['process'])['running']) {
                break;
            }
            usleep(1000);
        } while (microtime(true) < $deadline);
        rewind($child['output']);
        throw new \RuntimeException('The disc ingest did not wait for a row: ' . stream_get_contents($child['output']));
    }

    /** @param array{process: resource, output: resource, application: string} $child */
    public static function finish(array $child): void
    {
        $status = proc_close($child['process']);
        rewind($child['output']);
        $output = stream_get_contents($child['output']);
        fclose($child['output']);
        if ($status !== 0) {
            throw new \RuntimeException('The disc ingest failed: ' . $output);
        }
    }

    private static function probe(): VideoProbePortInterface
    {
        return new class implements VideoProbePortInterface {
            public function probeVideo(string $sourcePath): VideoProbeResult
            {
                throw new \RuntimeException('A disc title is never probed as a file.');
            }

            public function probeDiscTitle(string $sourcePath, DiscTitle $title): VideoProbeResult
            {
                return VideoProbeResult::fromSerialized([
                    'duration' => 1.0,
                    'containerFormat' => 'dvdvideo',
                    'videoStreamIndex' => 0,
                    'width' => 720,
                    'height' => 480,
                    'framerate' => 25.0,
                    'videoCodec' => 'mpeg2video',
                    'pixFmt' => 'yuv420p',
                    'audioStreams' => [['streamIndex' => 1, 'codec' => 'ac3', 'channels' => 2, 'language' => 'eng', 'isDefault' => true]],
                    'subtitleStreams' => [],
                    'chapters' => [],
                ]);
            }
        };
    }
}

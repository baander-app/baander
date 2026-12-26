<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Activity;

use App\Activity\Application\Command\RecordPlayCommand;
use App\Activity\Application\CommandHandler\RecordPartyHistoryHandler;
use App\Activity\Application\CommandHandler\RecordPlayHandler;
use App\Activity\Domain\Repository\ResumePositionRepositoryInterface;
use App\Activity\Domain\Repository\WatchedMarkRepositoryInterface;
use App\Activity\Infrastructure\Doctrine\MovieActivityWrite;
use App\Activity\Infrastructure\Doctrine\Repository\MediaActivityRepository;
use App\Catalog\Application\Port\SongLookupInterface;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\AlbumMergeRace;
use App\Tests\Fixtures\Catalog\MatchApplyRace;
use App\Tests\Unit\Party\Application\PartySettings;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The production play recorder over a disposable schema, shared by the tests that race a play and
 * the child process they run (record-play.php) as a second PostgreSQL session.
 *
 * @phpstan-type Play array{member: string, song: string, album?: string, artist?: string, id?: string}
 */
final class PlayRace
{
    /**
     * Copies the tables of an album merge and adds the keys of a play that it leaves out, onto the
     * member, the album and the artist.
     */
    public static function copyTables(Connection $connection): void
    {
        AlbumMergeRace::copyTables($connection);
        $connection->executeStatement('ALTER TABLE media_activities ADD CONSTRAINT fk_media_activities_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $connection->executeStatement('ALTER TABLE media_activities ADD CONSTRAINT fk_media_activities_album_id FOREIGN KEY (album_id) REFERENCES albums (id) ON DELETE SET NULL');
        $connection->executeStatement('ALTER TABLE media_activities ADD CONSTRAINT fk_media_activities_artist_id FOREIGN KEY (artist_id) REFERENCES artists (id) ON DELETE SET NULL');
    }

    public static function handler(EntityManager $manager): RecordPlayHandler
    {
        $transaction = MatchApplyRace::services($manager, null)['transaction'];
        $activities = new MediaActivityRepository($manager);

        return new RecordPlayHandler($activities, $activities, new MovieActivityWrite($manager, $transaction), $transaction);
    }

    /**
     * The handler that records a finished party item, for members who count party playback in their
     * history and see every song. It dispatches each play on the bus.
     *
     * @param \Closure(class-string): object $stub creates a stub of an interface
     */
    public static function partyHandler(EntityManager $manager, MessageBusInterface $bus, \Closure $stub): RecordPartyHistoryHandler
    {
        $scopes = $stub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(LibraryReadScope::unrestricted());
        $songs = $stub(SongLookupInterface::class);
        $songs->method('visibleSongIds')->willReturnArgument(0);

        return new RecordPartyHistoryHandler(
            new PartySettings()->userSettings(),
            new PresentMembers(),
            $stub(WatchableTitlePortInterface::class),
            $stub(WatchedMarkRepositoryInterface::class),
            $stub(ResumePositionRepositoryInterface::class),
            new MediaActivityRepository($manager),
            $scopes,
            $songs,
            $bus,
            MatchApplyRace::services($manager, null)['transaction'],
        );
    }

    /**
     * Records the play and returns the member's count of the song after it.
     *
     * @param Play $play
     */
    public static function record(EntityManager $manager, array $play): int
    {
        $id = static fn (?string $value): ?Uuid => $value === null ? null : Uuid::fromString($value);

        return self::handler($manager)(new RecordPlayCommand(
            Uuid::fromString($play['member']),
            songId: Uuid::fromString($play['song']),
            albumId: $id($play['album'] ?? null),
            artistId: $id($play['artist'] ?? null),
            platform: 'ios',
            player: 'Baander',
            playId: $id($play['id'] ?? null),
        ))->getPlayCount();
    }

    /**
     * Starts the child session, which records the play in a transaction of its own and prints
     * {"plays": count}, {"notFound": true}, {"memberGone": true} or {"sqlstate": "..."}.
     *
     * @param Play $play
     *
     * @return array{process: resource, output: resource, application: string}
     */
    public static function start(string $schema, array $play): array
    {
        $application = 'record_play_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create the contender output.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/record-play.php', $schema, $application, json_encode($play, JSON_THROW_ON_ERROR)],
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

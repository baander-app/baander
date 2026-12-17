<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Infrastructure\Doctrine\LoveStore;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\AlbumMergeRace;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A member holds one love of an item, under the primary key (item, member). A set inserts with ON
 * CONFLICT DO NOTHING on that key, so under READ COMMITTED it waits for a transaction that holds an
 * uncommitted love under the key: once that commits, the set stores nothing and the member keeps
 * the committed love and its time; once it rolls back, the set stores its own. The insert's foreign
 * key check of the member waits for an account deletion that holds the member's row, and once it
 * commits the store reports the member gone.
 *
 * Each test holds the competing change uncommitted in the test session while the set runs in a
 * child process through the love store, waits until the child waits for it, then ends the
 * transaction. The tables copy the migrated ones without their triggers; the love's foreign keys
 * to its song and its member are added back.
 */
final class LoveSetRaceTest extends TestCase
{
    private const string FIRST_SET_AT = '2026-11-01 10:00:00.123456+00';

    private Connection $writer;
    private int $writerPid;
    private Connection $observer;
    private string $schema;
    private string $member;
    private string $song;
    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'love_set_race_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = ArtistImportIdentityRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        // The waiting insert sees the competing commit only under READ COMMITTED.
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        foreach (['users', 'songs', 'song_loves'] as $table) {
            ArtistImportIdentityRace::copyTableWithoutPgroonga($this->observer, $table);
        }
        $this->observer->executeStatement('ALTER TABLE song_loves ADD CONSTRAINT fk_song_loves_song_id FOREIGN KEY (song_id) REFERENCES songs (id) ON DELETE CASCADE');
        $this->observer->executeStatement('ALTER TABLE song_loves ADD CONSTRAINT fk_song_loves_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->member = AlbumMergeRace::member($this->observer);
        $this->song = AlbumMergeRace::insertSong($this->observer, (new Uuid())->toString(), 'Something', 'something-' . $this->schema);

        $this->writer = ArtistImportIdentityRace::connect($this->schema);
        $this->writerPid = (int) $this->writer->fetchOne('SELECT pg_backend_pid()');
    }

    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            $this->writer->close();
        }
        foreach ($this->children as $child) {
            // The test failed while the child ran; its own failure is the one to report.
            try {
                ArtistImportIdentityRace::finish($child);
            } catch (\RuntimeException|\JsonException) {
            }
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    public function testASetThatWaitedOnAnUncommittedSetOfTheSameLoveStoresNothingOnceItCommits(): void
    {
        $this->writer->beginTransaction();
        $this->firstSet();

        $set = $this->startSet();
        self::assertSame('transactionid', BlockedLockWait::await($this->observer, $set, $this->writerPid)['waitsOn'], 'The set waits for the other set to end.');
        $this->writer->commit();

        self::assertSame(['set' => true], $this->finish($set));
        self::assertSame([self::FIRST_SET_AT], $this->lovedAt());
    }

    public function testASetThatWaitedOnASetThatRolledBackStoresItsOwnLove(): void
    {
        $this->writer->beginTransaction();
        $this->firstSet();

        $set = $this->startSet();
        self::assertSame('transactionid', BlockedLockWait::await($this->observer, $set, $this->writerPid)['waitsOn'], 'The set waits for the other set to end.');
        $this->writer->rollBack();

        self::assertSame(['set' => true], $this->finish($set));
        $lovedAt = $this->lovedAt();
        self::assertCount(1, $lovedAt);
        self::assertNotSame(self::FIRST_SET_AT, $lovedAt[0], 'The love is the waiting set\'s own.');
    }

    public function testASetThatWaitedOnTheDeletionOfItsMembersAccountReportsTheMemberGone(): void
    {
        $this->writer->beginTransaction();
        self::assertSame(1, $this->writer->executeStatement('DELETE FROM users WHERE id = ?', [$this->member]));

        $set = $this->startSet();
        self::assertSame('transactionid', BlockedLockWait::await($this->observer, $set, $this->writerPid)['waitsOn'], 'The set\'s check of the member waits for the deletion to end.');
        $this->writer->commit();

        self::assertSame(['memberGone' => true], $this->finish($set));
        self::assertSame([], $this->lovedAt());
    }

    /** The test session's set of the member's love of the song, at FIRST_SET_AT. */
    private function firstSet(): void
    {
        $clock = new MockClock(new \DateTimeImmutable(self::FIRST_SET_AT));
        new LoveStore(ArtistImportIdentityRace::entityManager($this->writer), $clock)
            ->set(Uuid::fromString($this->member), LoveKind::Song, Uuid::fromString($this->song));
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function startSet(): array
    {
        $application = 'love_set_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Activity/love-set.php', $this->schema, $application, $this->member, $this->song],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);
        $child = ['process' => $process, 'output' => $output, 'application' => $application];
        $this->children[] = $child;

        return $child;
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array<string, mixed> what the child printed once it ended
     */
    private function finish(array $child): array
    {
        $this->children = array_values(array_filter($this->children, static fn (array $running): bool => $running['application'] !== $child['application']));

        return ArtistImportIdentityRace::finish($child, $this->observer);
    }

    /** @return list<string> the time of each love the member holds of the song */
    private function lovedAt(): array
    {
        return $this->observer->fetchFirstColumn(
            'SELECT loved_at FROM song_loves WHERE song_id = ? AND user_id = ?',
            [$this->song, $this->member],
        ) |> (static fn (array $times): array => array_map(strval(...), $times));
    }
}

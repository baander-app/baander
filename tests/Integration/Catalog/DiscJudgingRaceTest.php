<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog;

use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Repository\DiscBackupObservation;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\DiscJudgingRace;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Two discs of one movie in different folders judge each other by the bonus-disc rule. An ingest
 * holds the movie's row from before it reads the movie's discs until it commits, so a second ingest
 * of the movie waits for the first and judges with the lengths the first committed. The tables copy
 * the migrated ones with their unique and B-tree indexes but not their PGroonga indexes, foreign
 * keys or triggers.
 *
 * @phpstan-import-type DiscMetadata from DiscBackupObserved
 */
final class DiscJudgingRaceTest extends TestCase
{
    private const string MOVIE_DISC = 'Heat (1995)/Heat.iso';
    private const string BONUS_DISC = 'Heat Bonus Disc/Heat - Disc 2.iso';

    private Connection $writer;
    private Connection $observer;
    private EntityManager $manager;
    private string $schema;
    private string $root;
    private Uuid $library;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a migrated disposable PostgreSQL database.');
        }
        $this->schema = 'disc_judging_' . bin2hex(random_bytes(8));
        $this->root = sys_get_temp_dir() . '/baander-' . $this->schema;
        foreach ([self::MOVIE_DISC, self::BONUS_DISC] as $disc) {
            (new Filesystem())->dumpFile($this->root . '/' . $disc, 'disc image');
        }
        $this->observer = ArtistImportIdentityRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        // The reads after the row lock see a competing commit only under READ COMMITTED.
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        foreach (DiscJudgingRace::TABLES as $table) {
            ArtistImportIdentityRace::copyTableWithoutPgroonga($this->observer, $table);
        }
        $this->writer = ArtistImportIdentityRace::connect($this->schema);
        $this->manager = ArtistImportIdentityRace::entityManager($this->writer);
        $library = new LibraryEntity('Movies', 'disc-judging', $this->root, 'movie', 'local');
        $this->manager->persist($library);
        $this->manager->flush();
        $this->library = $library->getId();
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            (new Filesystem())->remove($this->root);
        }
        if (isset($this->writer)) {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            $this->manager->close();
            $this->writer->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    /**
     * The movie disc's ingest shortens its feature and judges the bonus disc a version; the bonus
     * disc's ingest, which lengthens its own feature, starts while the first is uncommitted. Taken
     * one after the other, the bonus disc's feature is the longest and the movie disc's feature,
     * under half its length, becomes an extra.
     */
    public function testASecondIngestOfAMovieWaitsForTheFirstAndJudgesWithItsLengths(): void
    {
        [$movieDisc, $bonusDisc] = $this->observe(6000.0, 980.0);
        $this->ingestCommitted($movieDisc);
        $this->ingestCommitted($bonusDisc);
        $this->assignToTheMovieOf($bonusDisc, $movieDisc);
        $this->ingestCommitted($bonusDisc);
        self::assertSame([self::MOVIE_DISC => null, self::BONUS_DISC => 'other'], $this->featureKinds());
        self::assertSame([self::MOVIE_DISC], $this->versionsOfTheMovie());

        $this->observe(1500.0, 3200.0);
        $this->writer->beginTransaction();
        DiscJudgingRace::ingest($this->manager, $movieDisc);
        $child = DiscJudgingRace::start($this->schema, $bonusDisc);
        try {
            self::assertSame(
                'movies',
                DiscJudgingRace::awaitRowLockWait($this->observer, $child),
                'The second ingest waits for the movie row before it reads the movie\'s discs.',
            );
            $this->writer->commit();
        } finally {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            DiscJudgingRace::finish($child);
        }

        self::assertSame([self::MOVIE_DISC => 'other', self::BONUS_DISC => null], $this->featureKinds());
        self::assertSame([self::BONUS_DISC], $this->versionsOfTheMovie());
    }

    /**
     * Records both discs' title tables as a complete scan does: a feature of the given length and
     * a minute-long extra.
     *
     * @return array{Uuid, Uuid} the backups of the movie disc and of the bonus disc
     */
    private function observe(float $movieFeature, float $bonusFeature): array
    {
        $this->writer->transactional(function () use ($movieFeature, $bonusFeature): void {
            (new DiscBackupObservation($this->manager))->reconcile(
                $this->library,
                [$this->candidate(self::MOVIE_DISC), $this->candidate(self::BONUS_DISC)],
                [self::MOVIE_DISC => self::titleTable($movieFeature), self::BONUS_DISC => self::titleTable($bonusFeature)],
            );
        });
        $this->manager->clear();

        return [$this->backupAt(self::MOVIE_DISC), $this->backupAt(self::BONUS_DISC)];
    }

    /** Ingests in a committed transaction of its own, as a worker handles each message with a cleared entity manager. */
    private function ingestCommitted(Uuid $backup): void
    {
        $this->writer->transactional(function () use ($backup): void {
            DiscJudgingRace::ingest($this->manager, $backup);
        });
        $this->manager->clear();
    }

    /** Moves the disc's placements and versions to the other disc's movie, as an admin assignment of the folder does. */
    private function assignToTheMovieOf(Uuid $disc, Uuid $other): void
    {
        $movieOf = fn (Uuid $backup): string => (string) $this->observer->fetchOne(
            'SELECT p.movie_id FROM video_placements p JOIN video_disc_titles t ON t.video_id = p.video_id WHERE t.disc_backup_id = ? LIMIT 1',
            [$backup->toString()],
        );
        [$from, $to] = [$movieOf($disc), $movieOf($other)];
        self::assertNotSame($from, $to);
        $this->observer->transactional(static function (Connection $connection) use ($from, $to): void {
            $connection->executeStatement('UPDATE video_placements SET movie_id = ? WHERE movie_id = ?', [$to, $from]);
            $connection->executeStatement('UPDATE movie_video SET movie_id = ? WHERE movie_id = ?', [$to, $from]);
            $connection->executeStatement('DELETE FROM movies WHERE id = ?', [$from]);
        });
    }

    /** @return array<string, string|null> each disc's feature placement's extra kind, by backup path */
    private function featureKinds(): array
    {
        $kinds = $this->observer->fetchAllKeyValue(
            <<<'SQL'
                SELECT b.relative_path, p.extra_kind
                FROM video_placements p
                JOIN video_disc_titles t ON t.video_id = p.video_id
                JOIN library_disc_backups b ON b.id = t.disc_backup_id
                WHERE t.title_key = 'dvd:title:1'
                SQL,
        );
        ksort($kinds);

        return $kinds;
    }

    /** @return list<string> the backup path of each version link of the one movie, a disc listed once per link */
    private function versionsOfTheMovie(): array
    {
        self::assertSame(1, (int) $this->observer->fetchOne('SELECT count(*) FROM movies'));

        return $this->observer->fetchFirstColumn(
            <<<'SQL'
                SELECT b.relative_path
                FROM movie_video mv
                JOIN video_disc_titles t ON t.video_id = mv.video_id
                JOIN library_disc_backups b ON b.id = t.disc_backup_id
                ORDER BY b.relative_path
                SQL,
        );
    }

    private function candidate(string $relativePath): DiscCandidate
    {
        return new DiscCandidate($this->root . '/' . $relativePath, $relativePath, DiscCandidateKind::IsoImage);
    }

    private function backupAt(string $relativePath): Uuid
    {
        return Uuid::fromString((string) $this->observer->fetchOne(
            'SELECT id FROM library_disc_backups WHERE relative_path = ?',
            [$relativePath],
        ));
    }

    /** @return DiscMetadata */
    private static function titleTable(float $feature): array
    {
        $title = static fn (int $number, float $duration): array => [
            'key' => 'dvd:title:' . $number,
            'number' => $number,
            'duration' => $duration,
            'chapters' => [['number' => 1, 'start' => 0.0, 'end' => $duration]],
            'linear' => true,
        ];

        return ['format' => 'dvd', 'titles' => [$title(1, $feature), $title(2, 60.0)]];
    }
}

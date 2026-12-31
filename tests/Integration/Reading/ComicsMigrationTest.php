<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reading;

use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Support\FixtureTables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261231150000;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The migration that tells comics from magazines, run on copies of the reading tables that hold rows from before it. */
final class ComicsMigrationTest extends TestCase
{
    private const array TABLES = ['publications', 'publication_issues', 'issue_copies'];

    private const string LIBRARY = '01a2ce5c-6ad0-7c63-9b7e-000000000001';

    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'comics_' . (random_bytes(8) |> bin2hex(...));
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        FixtureTables::copy($this->connection, [...self::TABLES, 'query_change_inbox']);
        FixtureTables::copyTriggers($this->connection, self::TABLES, 'query\_capture\_%');
        $this->migrate('down');
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO publications (id, public_id, library_id, title_key, title, title_locked, created_at, updated_at)
            VALUES (gen_random_uuid(), 'samplePublication0001', :library, 'sample weekly', 'Sample Weekly', FALSE, now(), now())
            SQL, ['library' => self::LIBRARY]);
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO publication_issues (id, public_id, library_id, publication_id, week, year, sort_date, designation_locked, publication_locked, created_at, updated_at)
            SELECT gen_random_uuid(), 'sampleIssuePublicId01', library_id, id, 52, 2026, '2026-12-21', FALSE, FALSE, now(), now() FROM publications
            SQL);
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO issue_copies (id, public_id, issue_id, library_id, path, relative_path, hash, size, name_read, condition, page_count, page_sizes, has_text, fully_read, created_at, updated_at)
            SELECT gen_random_uuid(), 'sampleCopyPublicId001', id, library_id, '/media/a.pdf', 'a.pdf', 'hash', 1000, TRUE, 'readable', 1, '[[595, 842]]', TRUE, TRUE, now(), now() FROM publication_issues
            SQL);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testEveryIssueFromBeforeIsAMagazineThatIsReadFromLeftToRight(): void
    {
        $this->migrate('up');

        self::assertSame(
            ['title' => 'Sample Weekly', 'right_to_left' => false, 'direction_locked' => false, 'kind' => 'magazine', 'week' => 52, 'name' => null, 'stated' => null],
            $this->connection->fetchAssociative(<<<'SQL'
                SELECT title, right_to_left, direction_locked, kind, week, name, stated
                FROM publications JOIN publication_issues ON publication_id = publications.id JOIN issue_copies ON issue_id = publication_issues.id
                SQL),
        );
    }

    #[DataProvider('changes')]
    public function testOpenClientsHearOfTheNewColumns(string $change): void
    {
        $this->migrate('up');
        $this->connection->executeStatement('DELETE FROM query_change_inbox');

        $this->connection->executeStatement($change);
        self::assertSame([['catalog', 'library', self::LIBRARY]], $this->connection->fetchAllNumeric('DELETE FROM query_change_inbox RETURNING family, scope_kind, scope_id'));
        $this->connection->executeStatement('UPDATE publications SET updated_at = now()');
        self::assertSame([], $this->connection->fetchAllNumeric('SELECT family FROM query_change_inbox'));
    }

    /** @return iterable<string, array{string}> */
    public static function changes(): iterable
    {
        yield 'direction' => ['UPDATE publications SET right_to_left = TRUE'];
        yield 'story' => ["UPDATE publication_issues SET name = 'Ulven er løs'"];
        yield 'statement' => ["UPDATE issue_copies SET stated = '{\"rightToLeft\": true}'"];
    }

    #[DataProvider('refused')]
    public function testValuesThatMeanNothingAreRefused(string $change, string $constraint): void
    {
        $this->migrate('up');

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage($constraint);
        $this->connection->executeStatement($change);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        yield 'another kind' => ["UPDATE publication_issues SET kind = 'book'", 'chk_publication_issues_kind'];
        yield 'a blank story' => ["UPDATE publication_issues SET name = ' '", 'chk_publication_issues_name_not_blank'];
        yield 'a list for a statement' => ["UPDATE issue_copies SET stated = '[]'", 'chk_issue_copies_stated_object'];
    }

    public function testItCanBeTakenBack(): void
    {
        $columns = fn (): array => $this->connection->fetchAllNumeric('SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = :schema ORDER BY table_name, column_name', ['schema' => $this->schema]);
        $before = $columns();

        $this->migrate('up');
        self::assertNotSame($before, $columns());
        $this->migrate('down');

        self::assertSame($before, $columns());
        self::assertSame(1, $this->connection->executeStatement("UPDATE publications SET title = 'Sample Week'"), 'The triggers name no column that is gone.');
    }

    /** @param 'up'|'down' $direction */
    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/Version20261231150000.php';
        $migration = new Version20261231150000($this->connection, new NullLogger());
        $migration->$direction(new Schema());
        $this->connection->transactional(static function (Connection $connection) use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement());
            }
        });
    }
}

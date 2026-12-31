<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Reading\Domain\Service\PublicationTitleKey;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261231203000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The migration that folds the titles of publications again, run on a copy of the table in a disposable schema. */
final class PublicationKeyMigrationTest extends TestCase
{
    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'publication_keys_' . (random_bytes(8) |> bin2hex(...));
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $this->connection->executeStatement('CREATE TABLE publications (LIKE public.publications INCLUDING ALL)');
        $this->connection->executeStatement('CREATE TABLE publication_issues AS SELECT id, publication_id FROM public.publication_issues WITH NO DATA');
        $this->connection->executeStatement('CREATE TABLE issue_copies AS SELECT id, issue_id, relative_path, stated, created_at FROM public.issue_copies WITH NO DATA');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testEveryTitleHasTheKeyThatItsNextIssueLooksFor(): void
    {
        $keys = new PublicationTitleKey();
        $titles = ['ที่นี่' => 'ทน', 'ガードマン' => 'カートマン', 'Fødevare Bladet' => 'foedevare bladet', 'Élan' => 'elan', '***' => '***'];
        $ids = array_combine(array_keys($titles), array_map($this->publication(...), array_keys($titles), $titles));
        $corrected = [
            $this->publication('นิตยสาร', 'ทน', 'ที่นี่.2026-12-17.pdf') => 'ที่นี่',
            $this->publication('Vagten', 'カートマン vol 2', 'Tegneserier/bind 2.cbz', '{"series": "ガードマン"}') => 'ガードマン vol 2',
            $this->publication('Ugebladet', 'the name of its files', 'ที่นี่.pdf') => 'the name of its files',
        ];

        $this->migrate('up');

        foreach ($ids as $title => $id) {
            self::assertSame($keys->of($title), $this->key($id), $title);
        }
        foreach ($corrected as $id => $words) {
            self::assertSame($keys->of($words), $this->key($id), 'The next issue looks for the name of its file.');
        }

        $this->migrate('down');

        self::assertSame($titles, array_map($this->key(...), $ids));
        $ids = array_keys($corrected);
        self::assertSame(['ทน', 'カートマン vol 2', 'the name of its files'], array_map($this->key(...), $ids));
    }

    /** @param ?string $path of the file of its only issue; null for one without */
    private function publication(string $title, string $key, ?string $path = null, ?string $stated = null): string
    {
        $id = Uuid::v7()->toString();
        $this->connection->executeStatement(
            'INSERT INTO publications (id, public_id, library_id, title, title_key, title_locked, created_at, updated_at) VALUES (?, ?, ?, ?, ?, false, now(), now())',
            [$id, new PublicId()->toString(), Uuid::v7()->toString(), $title, $key],
        );
        if ($path !== null) {
            $issue = Uuid::v7()->toString();
            $this->connection->insert('publication_issues', ['id' => $issue, 'publication_id' => $id]);
            $this->connection->insert('issue_copies', ['id' => Uuid::v7()->toString(), 'issue_id' => $issue, 'relative_path' => $path, 'stated' => $stated]);
        }

        return $id;
    }

    private function key(string $id): string
    {
        return $this->connection->fetchOne('SELECT title_key FROM publications WHERE id = ?', [$id]);
    }

    /** @param 'up'|'down' $direction */
    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 2) . '/migrations/Version20261231203000.php';
        $migration = new Version20261231203000($this->connection, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters());
        }
    }
}

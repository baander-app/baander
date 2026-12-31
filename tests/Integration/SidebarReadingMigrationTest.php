<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261230220000;
use DoctrineMigrations\Version20261231210000;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The migrations that add a page of Reading to the saved sidebars, each run on a copy of the table in a disposable schema. */
final class SidebarReadingMigrationTest extends TestCase
{
    private const array ENTRIES = [
        Version20261230220000::class => ['id' => 'ebooks-bookmarks', 'type' => 'page_link', 'label' => 'Bookmarks', 'icon' => 'bookmark', 'config' => ['route' => '/reading/bookmarks']],
        Version20261231210000::class => ['id' => 'ebooks-books', 'type' => 'page_link', 'label' => 'Books', 'icon' => 'book', 'config' => ['route' => '/reading/books']],
    ];

    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'sidebar_reading_' . (random_bytes(8) |> bin2hex(...));
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $this->connection->executeStatement('CREATE TABLE user_sidebar_configs (LIKE public.user_sidebar_configs INCLUDING ALL)');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    /**
     * @param class-string<AbstractMigration> $migration
     * @param array<string, list<string>>     $saved     the items of each section
     * @param array<string, list<string>>     $expected
     */
    #[DataProvider('savedSidebars')]
    public function testASavedSidebarGetsTheEntryAndLosesItOnTheWayBack(string $migration, array $saved, array $expected): void
    {
        $id = $this->save('ebooks', $saved);
        $before = $this->stored($id);

        $this->migrate($migration, 'up');

        self::assertSame($expected, array_map(
            static fn (array $section): array => array_column($section['items'], 'id'),
            array_column($this->stored($id), null, 'id'),
        ));

        $this->migrate($migration, 'down');

        self::assertSame($before, $this->stored($id));
    }

    /** @return iterable<string, array{class-string<AbstractMigration>, array<string, list<string>>, array<string, list<string>>}> */
    public static function savedSidebars(): iterable
    {
        foreach (self::ENTRIES as $migration => ['id' => $entry]) {
            foreach (self::sidebarsWith($entry) as $name => [$saved, $expected]) {
                yield "{$entry}, {$name}" => [$migration, $saved, $expected];
            }
        }
    }

    /** @return iterable<string, array{array<string, list<string>>, array<string, list<string>>}> */
    private static function sidebarsWith(string $entry): iterable
    {
        yield 'as it was offered' => [
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => ['ebooks-publications'], 'ebooks-yours' => ['ebooks-parties', 'ebooks-downloads']],
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => ['ebooks-publications', $entry], 'ebooks-yours' => ['ebooks-parties', 'ebooks-downloads']],
        ];
        yield 'with entries of the member below "All Titles"' => [
            ['ebooks-library' => ['page_link-1', 'ebooks-publications', 'page_link-2']],
            ['ebooks-library' => ['page_link-1', 'ebooks-publications', $entry, 'page_link-2']],
        ];
        yield 'with "All Titles" in another section' => [
            ['ebooks-library' => ['page_link-1'], 'mine' => ['ebooks-publications', 'ebooks-home']],
            ['ebooks-library' => ['page_link-1'], 'mine' => ['ebooks-publications', $entry, 'ebooks-home']],
        ];
        yield 'without "All Titles"' => [
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => ['page_link-1', 'page_link-2']],
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => ['page_link-1', 'page_link-2', $entry]],
        ];
        yield 'with an empty section of the library' => [
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => []],
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => [$entry]],
        ];
        yield 'without the section of the library' => [
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-yours' => ['ebooks-parties']],
            ['ebooks-quick-jump' => ['ebooks-home', $entry], 'ebooks-yours' => ['ebooks-parties']],
        ];
        yield 'with nothing but an empty section' => [['mine' => []], ['mine' => [$entry]]];
        yield 'empty, which stands for the default sidebar' => [[], []];
    }

    /** @return iterable<string, array{class-string<AbstractMigration>}> */
    public static function migrations(): iterable
    {
        foreach (self::ENTRIES as $migration => ['id' => $entry]) {
            yield $entry => [$migration];
        }
    }

    /** @param class-string<AbstractMigration> $migration */
    #[DataProvider('migrations')]
    public function testTheEntryLeadsToThePageAndOtherSidebarsStayAsTheyAre(string $migration): void
    {
        $ebooks = $this->save('ebooks', ['ebooks-library' => ['ebooks-publications']]);
        $audiobooks = $this->save('audiobooks', ['audiobooks-library' => ['audiobooks-books']]);
        $before = $this->stored($audiobooks);

        $this->migrate($migration, 'up');

        self::assertEquals(
            self::ENTRIES[$migration],
            $this->stored($ebooks)[0]['items'][1],
        );
        self::assertSame($before, $this->stored($audiobooks));
    }

    /**
     * @param class-string<AbstractMigration> $class
     * @param 'up'|'down'                     $direction
     */
    private function migrate(string $class, string $direction): void
    {
        require_once dirname(__DIR__, 2) . '/migrations/' . substr($class, strlen('DoctrineMigrations\\')) . '.php';
        $migration = new $class($this->connection, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }

    /** @param array<string, list<string>> $sections */
    private function save(string $mediaType, array $sections): string
    {
        $id = Uuid::v7()->toString();
        $layout = array_map(static fn (string $section, array $items): array => [
            'id' => $section,
            'label' => 'Label of ' . $section,
            'type' => 'navigation',
            'items' => array_map(static fn (string $item): array => [
                'id' => $item,
                'type' => 'page_link',
                'label' => 'Label of ' . $item,
                'icon' => 'home',
                'config' => ['route' => '/' . $item],
            ], $items),
        ], array_keys($sections), $sections);
        $this->connection->executeStatement(
            'INSERT INTO user_sidebar_configs (id, user_id, media_type, sections, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())',
            [$id, Uuid::v7()->toString(), $mediaType, json_encode($layout, JSON_THROW_ON_ERROR)],
        );

        return $id;
    }

    /** @return list<array<string, mixed>> */
    private function stored(string $id): array
    {
        return json_decode((string) $this->connection->fetchOne('SELECT sections FROM user_sidebar_configs WHERE id = ?', [$id]), true, flags: JSON_THROW_ON_ERROR);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261230220000;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The migration that adds the page of all bookmarks, run on a copy of the table in a disposable schema. */
final class SidebarBookmarksMigrationTest extends TestCase
{
    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'sidebar_bookmarks_' . (random_bytes(8) |> bin2hex(...));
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
     * @param array<string, list<string>> $saved    the items of each section
     * @param array<string, list<string>> $expected
     */
    #[DataProvider('savedSidebars')]
    public function testASavedSidebarGetsTheEntryAndLosesItOnTheWayBack(array $saved, array $expected): void
    {
        $id = $this->save('ebooks', $saved);
        $before = $this->stored($id);

        $this->migrate('up');

        self::assertSame($expected, array_map(
            static fn (array $section): array => array_column($section['items'], 'id'),
            array_column($this->stored($id), null, 'id'),
        ));

        $this->migrate('down');

        self::assertSame($before, $this->stored($id));
    }

    /** @return iterable<string, array{array<string, list<string>>, array<string, list<string>>}> */
    public static function savedSidebars(): iterable
    {
        yield 'as it was offered' => [
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => ['ebooks-publications'], 'ebooks-yours' => ['ebooks-parties', 'ebooks-downloads']],
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => ['ebooks-publications', 'ebooks-bookmarks'], 'ebooks-yours' => ['ebooks-parties', 'ebooks-downloads']],
        ];
        yield 'with entries of the member below "All Titles"' => [
            ['ebooks-library' => ['page_link-1', 'ebooks-publications', 'page_link-2']],
            ['ebooks-library' => ['page_link-1', 'ebooks-publications', 'ebooks-bookmarks', 'page_link-2']],
        ];
        yield 'with "All Titles" in another section' => [
            ['ebooks-library' => ['page_link-1'], 'mine' => ['ebooks-publications', 'ebooks-home']],
            ['ebooks-library' => ['page_link-1'], 'mine' => ['ebooks-publications', 'ebooks-bookmarks', 'ebooks-home']],
        ];
        yield 'without "All Titles"' => [
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => ['page_link-1', 'page_link-2']],
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => ['page_link-1', 'page_link-2', 'ebooks-bookmarks']],
        ];
        yield 'with an empty section of the library' => [
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => []],
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-library' => ['ebooks-bookmarks']],
        ];
        yield 'without the section of the library' => [
            ['ebooks-quick-jump' => ['ebooks-home'], 'ebooks-yours' => ['ebooks-parties']],
            ['ebooks-quick-jump' => ['ebooks-home', 'ebooks-bookmarks'], 'ebooks-yours' => ['ebooks-parties']],
        ];
        yield 'with nothing but an empty section' => [['mine' => []], ['mine' => ['ebooks-bookmarks']]];
        yield 'empty, which stands for the default sidebar' => [[], []];
    }

    public function testTheEntryLeadsToThePageAndOtherSidebarsStayAsTheyAre(): void
    {
        $ebooks = $this->save('ebooks', ['ebooks-library' => ['ebooks-publications']]);
        $audiobooks = $this->save('audiobooks', ['audiobooks-library' => ['audiobooks-books']]);
        $before = $this->stored($audiobooks);

        $this->migrate('up');

        self::assertEquals(
            ['id' => 'ebooks-bookmarks', 'type' => 'page_link', 'label' => 'Bookmarks', 'icon' => 'bookmark', 'config' => ['route' => '/reading/bookmarks']],
            $this->stored($ebooks)[0]['items'][1],
        );
        self::assertSame($before, $this->stored($audiobooks));
    }

    /** @param 'up'|'down' $direction */
    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 2) . '/migrations/Version20261230220000.php';
        $migration = new Version20261230220000($this->connection, new NullLogger());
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

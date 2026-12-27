<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261227133000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The migration from flat items to sections, run on a copy of the table in a disposable schema. */
final class SidebarSectionsMigrationTest extends TestCase
{
    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'sidebar_sections_' . (random_bytes(8) |> bin2hex(...));
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $this->connection->executeStatement('CREATE TABLE user_sidebar_configs (LIKE public.user_sidebar_configs INCLUDING ALL)');
        // LIKE copies no triggers, and the migration replaces those of the live updates.
        foreach (['insert', 'update', 'delete'] as $event) {
            $this->connection->executeStatement("CREATE TRIGGER query_capture_{$event} AFTER {$event} ON user_sidebar_configs FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement()");
        }
        $this->migrate('down');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testSavedItemsAreGroupedByTheirIdsAndTheNewSectionFollows(): void
    {
        $music = $this->save('music', ['music-home', 'music-albums', 'page_link-1', 'music-genres', 'music-favorites', 'music-radio']);
        $movies = $this->save('movies', ['movies-people', 'movies-collections-page', 'movies-recently-watched']);

        $this->migrate('up');

        self::assertSame([
            ['music-quick-jump', 'Quick Jump', ['music-home']],
            ['music-library', 'Library', ['music-albums', 'music-genres']],
            ['music-discover', 'Discover', ['page_link-1', 'music-radio']],
            ['music-collections', 'Collections', ['music-favorites']],
            ['music-yours', 'Yours', ['music-parties', 'music-downloads']],
        ], $this->sections($music));
        self::assertSame([
            ['movies-library', 'Library', ['movies-people']],
            ['movies-collections', 'Collections', ['movies-collections-page']],
            ['movies-discover', 'Discover', ['movies-recently-watched']],
            ['movies-yours', 'Yours', ['movies-parties', 'movies-downloads']],
        ], $this->sections($movies));
    }

    public function testAnItemKeepsItsValuesAndAnEmptyLayoutStaysEmpty(): void
    {
        $tv = $this->save('tv', ['tv-shows']);
        $empty = $this->save('podcasts', []);

        $this->migrate('up');

        $sections = $this->stored($tv, 'sections');
        self::assertSame('navigation', $sections[0]['type']);
        self::assertEquals($this->item('tv-shows'), $sections[0]['items'][0]);
        self::assertSame([], $this->stored($empty, 'sections'));
    }

    public function testTheWayBackLeavesTheItemsInTheirOrder(): void
    {
        $ids = ['music-home', 'music-albums', 'music-favorites', 'music-radio'];
        $music = $this->save('music', $ids);

        $this->migrate('up');
        $own = json_encode($this->item('page_link-1'), JSON_THROW_ON_ERROR);
        $this->connection->executeStatement("UPDATE user_sidebar_configs SET sections = jsonb_insert(sections, '{-1,items,0}', ?)", [$own]);
        $this->migrate('down');

        self::assertSame([...$ids, 'page_link-1'], array_column($this->stored($music, 'items'), 'id'));
    }

    /** The live updates compare the columns by the names that the triggers are given. */
    public function testTheTriggersWatchTheRenamedColumn(): void
    {
        $this->migrate('up');

        $triggers = $this->connection->fetchFirstColumn(
            'SELECT pg_get_triggerdef(oid) FROM pg_trigger WHERE tgrelid = CAST(? AS regclass) AND NOT tgisinternal',
            [$this->schema . '.user_sidebar_configs'],
        );
        self::assertCount(3, $triggers);
        foreach ($triggers as $trigger) {
            self::assertStringContainsString("query_live_capture_users_statement('{id,user_id,media_type,sections,created_at}', '{preferences}', '{user}')", $trigger);
        }
    }

    /** @param 'up'|'down' $direction */
    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 2) . '/migrations/Version20261227133000.php';
        $migration = new Version20261227133000($this->connection, new NullLogger());
        $migration->$direction(new Schema());
        $this->connection->transactional(static function (Connection $connection) use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement());
            }
        });
        // A saved row would otherwise send a live update.
        $this->connection->executeStatement('ALTER TABLE user_sidebar_configs DISABLE TRIGGER USER');
    }

    /** @param list<string> $ids */
    private function save(string $mediaType, array $ids): string
    {
        $id = (new Uuid())->toString();
        $this->connection->executeStatement(
            'INSERT INTO user_sidebar_configs (id, user_id, media_type, items, created_at, updated_at) VALUES (?, ?, ?, ?, now(), now())',
            [$id, (new Uuid())->toString(), $mediaType, json_encode(array_map($this->item(...), $ids), JSON_THROW_ON_ERROR)],
        );

        return $id;
    }

    /** @return array<string, mixed> */
    private function item(string $id): array
    {
        return [
            'id' => $id,
            'type' => 'page_link',
            'label' => 'Label of ' . $id,
            'icon' => 'home',
            'config' => ['route' => '/' . $id],
        ];
    }

    /** @return list<array{string, string, list<string>}> */
    private function sections(string $id): array
    {
        return array_map(
            static fn (array $section): array => [$section['id'], $section['label'], array_column($section['items'], 'id')],
            $this->stored($id, 'sections'),
        );
    }

    /** @return list<array<string, mixed>> */
    private function stored(string $id, string $column): array
    {
        return json_decode((string) $this->connection->fetchOne("SELECT {$column} FROM user_sidebar_configs WHERE id = ?", [$id]), true, flags: JSON_THROW_ON_ERROR);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\GenrePortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Song;
use App\Kernel;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Metadata\Application\EnrichmentResult;
use App\Metadata\Application\SongMetadataEnricher;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\GenreImportRace;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Enrichment loads its target, spends seconds on provider lookups, then writes. Another process
 * (an operator's edit, a cover extraction) commits through its own connection meanwhile; the
 * enrichment must decide and write against that committed row, not the copy this process still
 * holds in Doctrine's identity map.
 *
 * applyData() is invoked directly because the provider adapters make real HTTP requests; it is
 * the step that runs after the lookups.
 */
#[SkipDatabaseRollback]
final class EnrichmentFreshStateTest extends TestCase
{
    private Kernel $kernel;
    private ContainerInterface $container;
    private Connection $observer;
    private LibraryEntity $library;

    /** @var list<array{string, string}> table and id, deleted in reverse order */
    private array $created = [];

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL and DATABASE_URL to the same fully migrated disposable PostgreSQL database.');
        }

        $params = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url);
        $params['serverVersion'] = '18';
        $this->observer = DriverManager::getConnection($params);
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $this->container = $this->kernel->getContainer()->get('test.service_container');
        $manager = $this->entityManager();
        self::assertSame(0, $manager->getConnection()->getTransactionNestingLevel(), 'The observer must see committed writes.');
        self::assertSame($this->observer->fetchOne('SELECT current_database()'), $manager->getConnection()->fetchOne('SELECT current_database()'));
        $this->library = new LibraryEntity('Enrichment fixture', 'enrichment-' . bin2hex(random_bytes(8)), '/tmp/enrichment-fixture', 'music', 'local');
        $manager->persist($this->library);
        $manager->flush();
        $this->created[] = ['libraries', $this->library->getId()->toString()];
    }

    protected function tearDown(): void
    {
        if (!isset($this->observer)) {
            return;
        }
        foreach ($this->created as [$table, $id]) {
            if ($table === 'albums') {
                $this->observer->executeStatement('UPDATE albums SET cover_image_id = NULL WHERE id = ?', [$id]);
            }
        }
        foreach (array_reverse($this->created) as [$table, $id]) {
            $this->observer->executeStatement('DELETE FROM ' . $table . ' WHERE id = ?', [$id]);
        }
        $this->kernel->shutdown();
        $this->observer->close();
    }

    public function testASongKeepsAnMbidCommittedDuringTheLookup(): void
    {
        $loaded = $this->storedSong();
        $id = $loaded->getId()->toString();
        $stored = '6b4f1a46-4a2e-4f3a-9d6c-6a3e2b7f1c22';

        $this->observer->executeStatement('UPDATE songs SET mbid = ? WHERE id = ?', [$stored, $id]);
        $result = $this->applyData($this->container->get(SongMetadataEnricher::class), [$loaded, [
            'source' => 'musicbrainz',
            'quality' => 1.0,
            'mbid' => '0b4f1a46-4a2e-4f3a-9d6c-6a3e2b7f1c11',
            'title' => 'Come Together',
            'tags' => [],
        ], false]);

        self::assertSame($stored, $this->observer->fetchOne('SELECT mbid FROM songs WHERE id = ?', [$id]));
        self::assertSame([], $result->getUpdatedFields());
    }

    /**
     * The import runs in a second session. It waits for the end of the transaction that tags the
     * song and then reads the genre that transaction created.
     */
    public function testAnImportCreatingAGenreWhileASongIsTaggedWithItUsesTheSameGenre(): void
    {
        $genres = $this->container->get(GenrePortInterface::class);
        self::assertInstanceOf(GenrePortInterface::class, $genres);
        $songId = $this->storedSong()->getId();
        $rock = 'Rock ' . bin2hex(random_bytes(4));
        $connection = $this->entityManager()->getConnection();

        $connection->beginTransaction();
        self::assertTrue($genres->tagSong($songId, [$rock, strtolower($rock)]));
        $child = GenreImportRace::start('public', [$rock]);
        GenreImportRace::awaitLockWait($this->observer, $child);
        $connection->commit();
        $imported = ArtistImportIdentityRace::finish($child, $this->observer)['genres'] ?? null;

        $linked = $this->observer->fetchAllAssociative(
            'SELECT g.id::text AS id, g.name FROM genre_song gs JOIN genres g ON g.id = gs.genre_id WHERE gs.song_id = ?',
            [$songId->toString()],
        );
        array_push($this->created, ...array_map(static fn (array $genre): array => ['genres', (string) $genre['id']], $linked));
        self::assertSame([$rock], array_column($linked, 'name'));
        self::assertSame(array_column($linked, 'id'), $imported);
    }

    public function testTagsOfASongThatDoesNotExistCreateNoGenre(): void
    {
        $genres = $this->container->get(GenrePortInterface::class);
        self::assertInstanceOf(GenrePortInterface::class, $genres);
        $name = 'Rock ' . bin2hex(random_bytes(4));

        self::assertFalse($genres->tagSong(Uuid::generate(), [$name]));

        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM genres WHERE name = ?', [$name]));
    }

    private function storedSong(): Song
    {
        $albums = $this->container->get(AlbumPortInterface::class);
        $songs = $this->container->get(SongPortInterface::class);
        self::assertInstanceOf(AlbumPortInterface::class, $albums);
        self::assertInstanceOf(SongPortInterface::class, $songs);
        $album = Album::create($this->library->getId(), 'Abbey Road', 'album');
        $albums->save($album);
        $this->created[] = ['albums', $album->getId()->toString()];
        $created = Song::create($album->getId(), 'Come Together', '/tmp/enrichment-fixture/come-together.flac', 1024, 'audio/flac');
        $songs->save($created);
        $this->created[] = ['songs', $created->getId()->toString()];

        return $songs->findByUuid($created->getId()) ?? throw new \LogicException('The stored song is missing.');
    }

    /** @param list<mixed> $arguments */
    private function applyData(object $enricher, array $arguments): EnrichmentResult
    {
        $result = (new \ReflectionMethod($enricher, 'applyData'))->invoke($enricher, ...$arguments);
        self::assertInstanceOf(EnrichmentResult::class, $result);
        self::assertTrue($result->isSuccess());

        return $result;
    }

    private function entityManager(): EntityManagerInterface
    {
        $manager = $this->container->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }
}

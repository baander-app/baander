<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveUpdates;

use App\Auth\Infrastructure\LiveUpdates\DoctrineCurrentUserAuthorityReader;
use App\Catalog\Domain\Model\DiscTitleBinding;
use App\Catalog\Infrastructure\Doctrine\Repository\DiscTitleBindingRepository;
use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Infrastructure\Doctrine\Repository\DiscBackupObservation;
use App\Library\Infrastructure\LiveUpdates\DoctrineLibraryAudienceReader;
use App\Playlist\Infrastructure\LiveUpdates\DoctrinePlaylistAudienceReader;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Infrastructure\Doctrine\Type\CustomTypesRegistrar;
use App\Shared\Infrastructure\LiveUpdates\DoctrineLiveChangeProjector;
use App\Shared\Infrastructure\LiveUpdates\DoctrineLiveRevisionStore;
use App\Shared\Infrastructure\LiveUpdates\DoctrineLiveSnapshotReader;
use App\Tests\Support\FinalSchemaBootstrap;
use App\Tests\Support\LockOrder\RecordedConnection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\TestCase;

/**
 * A disc backup's observation and its title bindings publish a catalog change for the backup's
 * library: the application writers commit, the projector advances the scope revision, and the
 * authorization snapshot shows it to a member of that library and to nobody else.
 *
 * @phpstan-import-type DiscMetadata from DiscBackupObserved
 */
final class DiscCaptureAudienceTest extends TestCase
{
    private const string BACKUP = 'Heat (1995)/Heat.iso';

    private Connection $writer;
    private Connection $observer;
    private EntityManager $manager;
    private string $schema;
    private string $library;
    private Uuid $member;
    private Uuid $outsider;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url);
        $this->writer = RecordedConnection::open($params);
        $this->observer = DriverManager::getConnection($params);
        $this->schema = 'live_disc_' . bin2hex(random_bytes(8));
        $this->writer->executeStatement('CREATE SCHEMA ' . $this->schema);
        foreach ([$this->writer, $this->observer] as $connection) {
            $connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
            $connection->executeStatement("SET TIME ZONE 'UTC'");
        }
        FinalSchemaBootstrap::bootstrap($this->writer);
        $this->manager = self::entityManager($this->writer);
        $this->library = $this->library();
        $this->member = $this->user($this->library);
        $this->outsider = $this->user($this->library());
        $this->clearInbox();
    }

    protected function tearDown(): void
    {
        if (!isset($this->writer)) {
            return;
        }
        if (isset($this->manager)) {
            $this->manager->close();
        }
        foreach ([$this->writer, $this->observer] as $connection) {
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
        $this->writer->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
        $this->writer->close();
        $this->observer->close();
    }

    public function testBackupPresenceChangesReachOnlyMembersOfItsLibrary(): void
    {
        $this->observe(present: true);
        self::assertSame([$this->libraryScope()], $this->scopes());
        $this->project();
        self::assertSame([$this->libraryKey() => '1'], $this->revisions($this->member));

        $this->observe(present: true);
        self::assertSame([], $this->scopes(), 'A rescan that finds the backup unchanged publishes nothing.');

        $this->observe(present: false);
        self::assertSame([$this->libraryScope()], $this->scopes());
        $this->project();
        self::assertSame([$this->libraryKey() => '2'], $this->revisions($this->member));
        self::assertSame([], $this->revisions($this->outsider));

        $this->observe(present: true);
        self::assertSame([$this->libraryScope()], $this->scopes());
        $this->project();
        self::assertSame([$this->libraryKey() => '3'], $this->revisions($this->member));
        self::assertSame([], $this->revisions($this->outsider));
    }

    public function testTitleBindingChangesReachOnlyMembersOfTheBackupLibrary(): void
    {
        $backup = $this->observe(present: true);
        $video = $this->video();
        $this->project();
        $bindings = new DiscTitleBindingRepository($this->manager);
        $binding = new DiscTitleBinding($video, $backup, DiscTitle::fromKey('dvd:title:1'), str_repeat('a', 16));

        $bindings->save($binding);
        self::assertSame([$this->libraryScope()], $this->scopes());
        $this->project();
        self::assertSame([$this->libraryKey() => '2'], $this->revisions($this->member));
        self::assertSame([], $this->revisions($this->outsider));

        $bindings->save($binding);
        self::assertSame([], $this->scopes(), 'Saving an unchanged binding publishes nothing.');

        $revised = $binding->withRevision(str_repeat('b', 16));
        $bindings->save($revised);
        self::assertSame([$this->libraryScope()], $this->scopes());
        $this->project();
        self::assertSame([$this->libraryKey() => '3'], $this->revisions($this->member));
        self::assertSame([], $this->revisions($this->outsider));

        // No movie links this Video, so only its binding names the library when the Video goes.
        $this->writer->delete('videos', ['id' => $video->toString()]);
        $this->manager->clear();
        self::assertSame([$this->libraryScope()], $this->catalogScopes());
        $this->project();
        self::assertSame([$this->libraryKey() => '4'], $this->revisions($this->member));

        // The backup's bindings go with it; their own capture finds no backup row by then.
        $bindings->save(new DiscTitleBinding($this->video(), $backup, DiscTitle::fromKey('dvd:title:2'), str_repeat('b', 16)));
        $this->clearInbox();
        $this->writer->delete('library_disc_backups', ['id' => $backup->toString()]);
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM video_disc_titles'));
        self::assertSame([$this->libraryScope()], $this->scopes());
        $this->project();
        self::assertSame([$this->libraryKey() => '5'], $this->revisions($this->member));
        self::assertSame([], $this->revisions($this->outsider));
    }

    private static function entityManager(Connection $connection): EntityManager
    {
        CustomTypesRegistrar::register();
        $source = dirname(__DIR__, 3) . '/src';
        $config = ORMSetup::createAttributeMetadataConfig([
            $source . '/Library/Infrastructure/Doctrine/Entity',
            $source . '/Catalog/Infrastructure/Doctrine/Entity',
        ], isDevMode: true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $config->enableNativeLazyObjects(true);

        return new EntityManager($connection, $config);
    }

    /** Reconciles one complete scan that finds the backup, or finds nothing, and commits it. */
    private function observe(bool $present): Uuid
    {
        $candidates = $present ? [new DiscCandidate('/media/movies/' . self::BACKUP, self::BACKUP, DiscCandidateKind::IsoImage)] : [];
        $observed = $this->writer->transactional(fn (): array => (new DiscBackupObservation($this->manager))->reconcile(
            Uuid::fromString($this->library),
            $candidates,
            $present ? [self::BACKUP => self::metadata()] : [],
        ));
        $this->manager->clear();
        self::assertCount(1, $observed);
        self::assertSame($present, $observed[0]->present);

        return $observed[0]->backupId;
    }

    /** @return DiscMetadata */
    private static function metadata(): array
    {
        return [
            'format' => 'dvd',
            'titles' => [
                ['key' => 'dvd:title:1', 'number' => 1, 'duration' => 6000.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 6000.0]]],
                ['key' => 'dvd:title:2', 'number' => 2, 'duration' => 120.5, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 120.5]]],
            ],
        ];
    }

    private function library(): string
    {
        $id = (new Uuid())->toString();
        $this->writer->insert('libraries', [
            'id' => $id, 'public_id' => (new PublicId())->toString(), 'name' => 'Movies', 'slug' => 'movies-' . bin2hex(random_bytes(6)),
            'path' => '/media/movies-' . $id, 'type' => 'movie', 'created_at' => '2026-12-02 12:00:00+00', 'updated_at' => '2026-12-02 12:00:00+00',
        ]);

        return $id;
    }

    private function user(string $library): Uuid
    {
        $id = new Uuid();
        $this->writer->insert('users', [
            'id' => $id->toString(), 'public_id' => (new PublicId())->toString(), 'name' => 'Member',
            'email' => bin2hex(random_bytes(8)) . '@baander.app', 'password' => 'secret',
            'created_at' => '2026-12-02 12:00:00+00', 'updated_at' => '2026-12-02 12:00:00+00',
        ]);
        $this->writer->insert('user_library_access', ['user_id' => $id->toString(), 'library_id' => $library]);

        return $id;
    }

    private function video(): Uuid
    {
        $id = new Uuid();
        $this->writer->insert('videos', [
            'id' => $id->toString(), 'public_id' => (new PublicId())->toString(), 'path' => '/media/movies/' . self::BACKUP,
            'hash' => 'disc:' . $id->toString(), 'created_at' => '2026-12-02 12:00:00+00', 'updated_at' => '2026-12-02 12:00:00+00',
        ]);

        return $id;
    }

    private function project(): void
    {
        self::assertGreaterThan(0, (new DoctrineLiveChangeProjector($this->observer))->project());
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM query_change_inbox'));
    }

    /** @return array<string, string> the revisions the principal's live snapshot shows */
    private function revisions(Uuid $principal): array
    {
        $snapshots = new DoctrineLiveSnapshotReader(
            $this->observer,
            new DoctrineCurrentUserAuthorityReader($this->observer),
            new DoctrineLibraryAudienceReader($this->observer),
            new DoctrinePlaylistAudienceReader($this->observer),
            new DoctrineLiveRevisionStore($this->observer),
        );

        return $snapshots->read($principal)->revisions;
    }

    private function clearInbox(): void
    {
        $this->writer->executeStatement('DELETE FROM query_change_inbox');
    }

    private function libraryKey(): string
    {
        return 'catalog:library:' . $this->library;
    }

    /** @return array{family: string, scope_kind: string, scope_id: string} */
    private function libraryScope(): array
    {
        return ['family' => 'catalog', 'scope_kind' => 'library', 'scope_id' => $this->library];
    }

    /**
     * @return list<array{family: string, scope_kind: string, scope_id: string}>
     * @phpstan-impure
     */
    private function scopes(): array
    {
        return $this->observer->fetchAllAssociative('SELECT DISTINCT family, scope_kind, scope_id FROM query_change_inbox ORDER BY family, scope_kind, scope_id');
    }

    /**
     * @return list<array{family: string, scope_kind: string, scope_id: string}>
     * @phpstan-impure
     */
    private function catalogScopes(): array
    {
        return array_values(array_filter($this->scopes(), static fn (array $scope): bool => $scope['family'] === 'catalog'));
    }
}

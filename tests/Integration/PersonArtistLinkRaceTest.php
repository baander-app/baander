<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Command\Person\ManagePersonCommand;
use App\Catalog\Application\Port\PersonAdministrationPortInterface;
use App\Catalog\Application\Port\PersonArtistLinkPortInterface;
use App\Catalog\Infrastructure\Doctrine\ImportIdentity\ImportIdentityLock;
use App\Catalog\Infrastructure\Doctrine\Repository\PersonIdentityRepository;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Tests\Fixtures\Catalog\ArtistSyncRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use App\Tests\Fixtures\Shared\CommittedRows;
use App\Tests\Fixtures\Shared\JobKernel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** An administrator links an artist to a person while a sync of the artist does the same. */
final class PersonArtistLinkRaceTest extends TestCase
{
    private const string MUSICIAN = '22222222-3333-4444-8555-666666666666';
    private const string TMDB = '7100001';

    private string $directory;
    private JobKernel $kernel;
    private Connection $observer;
    private CommittedRows $committedRows;
    private Connection $gate;

    /** @var array{id: string, public_id: string} */
    private array $artist;
    private string $person;

    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Disposable PostgreSQL and Redis services are required.');
        }
        $parameters = new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url);
        $this->observer = DriverManager::getConnection($parameters);
        $this->gate = DriverManager::getConnection($parameters);
        $this->committedRows = CommittedRows::watch($this->observer);
        $this->directory = sys_get_temp_dir() . '/baander-person-link-' . bin2hex(random_bytes(8));
        // The children boot the container that this compiles.
        $this->kernel = JobKernel::start($this->directory, [PersonAdministrationPortInterface::class, PersonArtistLinkPortInterface::class, TransactionPortInterface::class]);
        $this->artist = $this->observer->fetchAssociative('SELECT id, public_id FROM artists WHERE id = ?', [ArtistSyncRace::insertArtist($this->observer, 'Liva Weel', self::MUSICIAN)])
            ?: self::fail('The artist exists.');
        $this->person = $this->kernel->service(PersonAdministrationPortInterface::class)->execute(new ManagePersonCommand('create', null, null, null, ['name' => 'Liva Weel']))['publicId'];
    }

    protected function tearDown(): void
    {
        while (isset($this->gate) && $this->gate->isTransactionActive()) {
            $this->gate->rollBack();
        }
        foreach ($this->children as $child) {
            if (is_resource($child['process'])) {
                proc_terminate($child['process'], 9);
                proc_close($child['process']);
            }
        }
        if (isset($this->artist)) {
            $this->observer->executeStatement('DELETE FROM people WHERE id IN (SELECT person_id FROM person_artist_links WHERE artist_id = ?)', [$this->artist['id']]);
            $this->observer->executeStatement('DELETE FROM artists WHERE id = ?', [$this->artist['id']]);
        }
        if (isset($this->person)) {
            $this->observer->executeStatement('DELETE FROM people WHERE public_id = ?', [$this->person]);
        }
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
            new Filesystem()->remove($this->directory);
        }
        if (isset($this->committedRows)) {
            $this->committedRows->end();
        }
    }

    public function testASyncAndAnAdministratorWhoLinkOneArtistBothEnd(): void
    {
        // The sync stops here between its two locks, as it does behind a match that credits the person.
        $this->gate->beginTransaction();
        ImportIdentityLock::acquire($this->gate, [PersonIdentityRepository::identifierLock('tmdb_person', self::TMDB)]);
        $sync = $this->start('sync', $this->artist['id'], self::MUSICIAN, self::TMDB);
        BlockedLockWait::await($this->observer, $sync, (int) $this->gate->fetchOne('SELECT pg_backend_pid()'));
        $link = $this->start('link', $this->person, $this->artist['public_id']);
        $wait = BlockedLockWait::awaitTestSession($this->observer, $link);

        $this->gate->rollBack();

        self::assertSame('advisory', $wait['waitsOn']);
        self::assertSame(['done' => true], $this->finish($sync));
        $outcome = $this->finish($link);
        // The sync was first, and its person has the artist.
        self::assertStringContainsString('Another Person owns the Artist MBID', $outcome['failed'] ?? '');
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function start(string $operation, string ...$arguments): array
    {
        $application = 'person_link_' . bin2hex(random_bytes(6));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Catalog/person-artist-link.php', $this->directory, $application, $operation, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);
        $child = ['process' => $process, 'output' => $output, 'application' => $application];
        $this->children[] = $child;
        // The time in which the child boots its kernel is no time of waiting for a lock.
        $deadline = microtime(true) + BlockedLockWait::LONGEST_SECONDS;
        while ($this->observer->fetchOne('SELECT 1 FROM pg_stat_activity WHERE application_name = ?', [$application]) === false
            && proc_get_status($process)['running'] && microtime(true) < $deadline) {
            usleep(5000);
        }

        return $child;
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array<string, mixed>
     */
    private function finish(array $child): array
    {
        $deadline = microtime(true) + BlockedLockWait::LONGEST_SECONDS;
        while (proc_get_status($child['process'])['running'] && microtime(true) < $deadline) {
            usleep(5000);
        }
        rewind($child['output']);
        $output = (string) stream_get_contents($child['output']);

        return json_decode($output, true) ?? self::fail($output);
    }
}

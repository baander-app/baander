<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Intro\IntroPublicationBatch;
use App\Catalog\Application\Model\IntroDecision;
use App\Catalog\Infrastructure\Doctrine\DbalIntroAnalysisRuns;
use App\Catalog\Infrastructure\Doctrine\Repository\IntroDecisionStore;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\LibraryFileAvailability;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261128170000;
use DoctrineMigrations\Version20261128220000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class IntroPublicationReplacementTest extends TestCase
{
    private Connection $connection;
    private string $schema;
    private Uuid $library;
    private Uuid $season;
    /** @var list<Uuid> */
    private array $links = [];
    private IntroDecisionStore $decisions;
    private DbalIntroAnalysisRuns $runs;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Requires disposable PostgreSQL.');
        }
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->schema = 'intro_replace_' . bin2hex(random_bytes(6));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        foreach ([
            'libraries' => 'id uuid PRIMARY KEY, path text, type text',
            'tv_series' => 'id uuid PRIMARY KEY, library_id uuid',
            'tv_seasons' => 'id uuid PRIMARY KEY, public_id text DEFAULT substr(md5(random()::text), 1, 21), series_id uuid, season_number integer',
            'tv_episodes' => 'id uuid PRIMARY KEY, season_id uuid, series_id uuid, public_id text, episode_number integer, name text',
            'videos' => 'id uuid PRIMARY KEY, public_id text, hash text, probe jsonb',
            'video_placements' => 'id uuid PRIMARY KEY, public_id text DEFAULT substr(md5(random()::text), 1, 21), library_id uuid, series_id uuid, video_id uuid, relative_path text',
            'video_placement_episode' => 'id uuid PRIMARY KEY, episode_id uuid, placement_id uuid',
            'library_file_index' => 'id uuid PRIMARY KEY, library_id uuid, path text, hash text, available boolean',
            'scheduled_jobs' => 'id uuid, public_id text, revision uuid, name text, expression text, job_type text, command text, status text, description text, parameters jsonb, created_at timestamptz, updated_at timestamptz, next_run_at timestamptz, recovery_after timestamptz, run_count int',
        ] as $table => $columns) {
            $this->connection->executeStatement('CREATE TABLE ' . $table . ' (' . $columns . ')');
        }
        $this->connection->executeStatement('CREATE TABLE captured_job_inserts (id uuid)');
        $this->connection->executeStatement(<<<'SQL'
            CREATE FUNCTION capture_job_insert() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO captured_job_inserts (id) VALUES (NEW.id);
                RETURN NULL;
            END $$
            SQL);
        $this->connection->executeStatement('CREATE TRIGGER query_capture_insert AFTER INSERT ON scheduled_jobs FOR EACH ROW EXECUTE FUNCTION capture_job_insert()');
        require_once dirname(__DIR__, 2) . '/migrations/Version20261128170000.php';
        require_once dirname(__DIR__, 2) . '/migrations/Version20261128220000.php';
        foreach ([Version20261128170000::class, Version20261128220000::class] as $class) {
            $migration = new $class($this->connection, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM captured_job_inserts'));
        self::assertSame('O', $this->connection->fetchOne("SELECT tgenabled FROM pg_trigger WHERE tgrelid = 'scheduled_jobs'::regclass AND tgname = 'query_capture_insert'"));
        $this->library = Uuid::v7();
        $this->season = Uuid::v7();
        $series = Uuid::v7()->toString();
        $video = Uuid::v7()->toString();
        $placement = Uuid::v7()->toString();
        $this->connection->insert('libraries', ['id' => $this->library->toString(), 'path' => '/media/tv', 'type' => 'tv_show', 'intro_analysis_enabled' => true]);
        $this->connection->insert('tv_series', ['id' => $series, 'library_id' => $this->library->toString()]);
        $this->connection->insert('tv_seasons', ['id' => $this->season->toString(), 'series_id' => $series, 'season_number' => 1]);
        $this->connection->insert('videos', ['id' => $video, 'public_id' => (new PublicId())->toString(), 'hash' => 'shared', 'probe' => '{"duration":3600}']);
        $this->connection->insert('video_placements', ['id' => $placement, 'library_id' => $this->library->toString(), 'series_id' => $series, 'video_id' => $video, 'relative_path' => 'shared.mkv']);
        $this->connection->insert('library_file_index', ['id' => Uuid::v7()->toString(), 'library_id' => $this->library->toString(), 'path' => '/media/tv/shared.mkv', 'hash' => 'shared', 'available' => true]);
        for ($number = 1; $number <= 26; ++$number) {
            $episode = Uuid::v7()->toString();
            $link = Uuid::v7();
            $this->links[] = $link;
            $this->connection->insert('tv_episodes', ['id' => $episode, 'public_id' => (new PublicId())->toString(), 'season_id' => $this->season->toString(), 'series_id' => $series, 'episode_number' => $number, 'name' => 'Episode ' . $number]);
            $this->connection->insert('video_placement_episode', ['id' => $link->toString(), 'episode_id' => $episode, 'placement_id' => $placement]);
        }
        $manager = ArtistImportIdentityRace::entityManager($this->connection);
        $this->decisions = new IntroDecisionStore($manager, new LibraryFileAvailability(new LibraryFileIndexRepository($manager)));
        $this->runs = new DbalIntroAnalysisRuns($this->connection, $this->decisions);
        self::assertTrue($this->decisions->saveAutomatic(new IntroDecision($this->links[25], 'shared', 'old', 'fingerprint', 'interval', 1000, 2000)));
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testRemovalBatchesPrecedeReplacementsAndKeepManualChanges(): void
    {
        self::assertTrue($this->decisions->saveManual(new IntroDecision($this->links[1], 'shared', 'manual', 'manual', 'interval', 5000, 6000)));
        $decisions = array_fill_keys(array_map(static fn (Uuid $id): string => $id->toString(), $this->links), null);
        $decisions[$this->links[0]->toString()] = ['source' => 'chapter', 'startMs' => 1000, 'endMs' => 2000];
        $decisions[$this->links[1]->toString()] = ['source' => 'chapter', 'startMs' => 3000, 'endMs' => 4000];
        $decisions[$this->links[2]->toString()] = ['source' => 'chapter', 'startMs' => 7000, 'endMs' => 8000];
        $state = $this->state();
        for ($batch = 0; $batch < 3; ++$batch) {
            $claim = $this->runs->claim();
            self::assertNotNull($claim);
            $next = IntroPublicationBatch::next($state, $decisions);
            self::assertTrue($this->runs->finish($claim, $next['state'], $next['complete'], $next['results']));
            $state = $next['state'];
            if ($batch === 0) {
                self::assertNull($this->decisions->find($this->links[0]));
                self::assertNotNull($this->decisions->find($this->links[25]));
                self::assertTrue($this->decisions->saveManual(new IntroDecision($this->links[2], 'shared', 'manual', 'manual', 'no_intro')));
            }
        }
        self::assertSame(1000, $this->decisions->find($this->links[0])?->startMs);
        self::assertSame(5000, $this->decisions->find($this->links[1])?->startMs);
        $manual = $this->decisions->find($this->links[2]);
        self::assertNotNull($manual);
        self::assertSame('manual', $manual->source);
        self::assertSame('no_intro', $manual->outcome);
        self::assertNull($this->decisions->find($this->links[25]));
        self::assertFalse($this->runs->pending());
    }

    public function testAnExpiredCleanupCannotDeleteEvidenceFromTheNewGeneration(): void
    {
        $oldClaim = $this->runs->claim();
        self::assertNotNull($oldClaim);
        $this->connection->executeStatement("UPDATE catalog_intro_runs SET lease_until = clock_timestamp() - interval '1 second'");
        $this->runs->requestSeason($this->library, $this->season);
        $newClaim = $this->runs->claim();
        self::assertNotNull($newClaim);
        self::assertTrue($this->runs->finish($newClaim, $this->state(), true, [$this->links[25]->toString() => ['source' => 'chapter', 'startMs' => 9000, 'endMs' => 10000]]));
        self::assertFalse($this->runs->finish($oldClaim, $this->state(), false, [$this->links[25]->toString() => null]));
        $fresh = $this->decisions->find($this->links[25]);
        self::assertNotNull($fresh);
        self::assertSame(9000, $fresh->startMs);
        self::assertSame('chapter', $fresh->source);
    }

    /** @return array<string,mixed> */
    private function state(): array
    {
        return ['version' => 'new', 'hashes' => array_fill_keys(array_map(static fn (Uuid $id): string => $id->toString(), $this->links), 'shared')];
    }
}

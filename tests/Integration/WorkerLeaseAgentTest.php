<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Infrastructure\Worker\DoctrineDeploymentLease;
use App\Shared\Infrastructure\Worker\LeaseAgentProcess;
use App\Shared\Infrastructure\Worker\LeaseAuthority;
use App\Tests\Support\DeploymentJournalFixture;
use App\Tests\Support\FixtureSchema;
use App\Tests\Support\LockOrder\RecordedConnection;
use Baander\Core\PhpRole;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkerLeaseAgentTest extends TestCase
{
    private Connection $connection;
    private string $schema;
    /** @var array<string, string> */
    private array $environment;
    /** @var list<LeaseAgentProcess> */
    private array $agents = [];
    /** @var list<string> */
    private array $fixtures = [];

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $this->connection = RecordedConnection::open((new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url));
        $this->schema = FixtureSchema::take('lease_agent_test');
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        DeploymentJournalFixture::ready($this->connection, 'baander.app:workers', str_repeat('a', 32));
        $this->environment = [...getenv(), 'DATABASE_URL' => $url, 'DATABASE_CONTROL_URL' => $url, 'PGOPTIONS' => '-c search_path=' . $this->schema . ',public'];
    }

    public function testRealHelperAcquiresAndRenewsWithBoundSequenceAndIdentity(): void
    {
        $agent = $this->start($this->request());
        self::assertNull($agent->takeResult(), 'A running/unpolled helper cannot grant admission.');
        $result = $this->finish($agent);
        self::assertSame(['action' => 'acquire', 'sequence' => 1, 'success' => true, 'category' => 'acquired', 'lease' => ['namespace' => 'baander.app:workers', 'bootId' => str_repeat('a', 32), 'epoch' => 1]], $result);
        self::assertNull($agent->takeResult(), 'Results are consumed once.');
        self::assertSame('active', $this->connection->fetchOne('SELECT state FROM worker_deployment_leases'));
        $renew = $this->finish($this->start($this->request('renew', 2, 1)));
        self::assertTrue($renew['success']);
        self::assertSame('renewed', $renew['category']);
        self::assertSame(2, $renew['sequence']);
        self::assertSame($result['lease'], $renew['lease']);
    }

    public function testRealObserverReadsAuthorityWithoutRenewingAndRejectsRetirement(): void
    {
        self::assertTrue($this->finish($this->start($this->request()))['success']);
        $before = $this->connection->fetchAssociative('SELECT * FROM worker_deployment_leases');
        $observe = $this->request('observe', 2, 1);
        $result = $this->finish($this->start($observe));
        self::assertTrue($result['success']);
        self::assertSame('observed', $result['category']);
        self::assertSame(1, $result['lease']['epoch']);
        self::assertGreaterThan(50, $result['lease']['remainingSeconds']);
        self::assertLessThan(60, $result['lease']['remainingSeconds']);
        self::assertSame($before, $this->connection->fetchAssociative('SELECT * FROM worker_deployment_leases'));
        $this->connection->executeStatement('UPDATE worker_deployment_boots SET retirement_requested_at = clock_timestamp()');
        self::assertSame('retiring', $this->finish($this->start($observe))['category']);
        self::assertSame('retiring', $this->finish($this->start($this->request('renew', 3, 1)))['category']);
        self::assertSame($before, $this->connection->fetchAssociative('SELECT * FROM worker_deployment_leases'));
    }

    public function testTheHelperStartsFromTheLeaseAgentRoleIni(): void
    {
        $directory = $this->fixture(<<<'PHP'
file_put_contents(__DIR__ . '/configuration', json_encode([
    'ini' => php_ini_loaded_file(),
    'scanned' => php_ini_scanned_files(),
    'pdo_pgsql' => extension_loaded('pdo_pgsql'),
    'pcntl' => extension_loaded('pcntl'),
    'memoryLimit' => ini_get('memory_limit'),
]));
echo json_encode(['action' => 'acquire', 'sequence' => 1, 'success' => false, 'category' => 'denied', 'lease' => null]);
PHP);
        self::assertSame('denied', $this->finish($this->start($this->request(), directory: $directory))['category']);
        $configuration = file_get_contents($directory . '/bin/configuration');
        self::assertIsString($configuration);
        self::assertSame(
            ['ini' => PhpRole::LeaseAgent->ini(), 'scanned' => false, 'pdo_pgsql' => true, 'pcntl' => false, 'memoryLimit' => '64M'],
            json_decode($configuration, true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testFreshHelperUsesIndependentBackendWhileParentTransactionRemainsUsable(): void
    {
        $this->connection->executeStatement('CREATE TABLE parent_transaction_markers (marker text NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE helper_session_observations (backend_pid integer NOT NULL, parent_markers integer NOT NULL)');
        $this->connection->executeStatement(<<<'SQL'
            CREATE FUNCTION capture_helper_session() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO helper_session_observations
                SELECT pg_backend_pid(), count(*) FROM parent_transaction_markers;
                RETURN NEW;
            END;
            $$
            SQL);
        $this->connection->executeStatement('CREATE TRIGGER capture_helper_session AFTER INSERT ON worker_deployment_leases FOR EACH ROW EXECUTE FUNCTION capture_helper_session()');
        $observer = DriverManager::getConnection($this->connection->getParams());
        try {
            $observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
            $observerPid = (int) $observer->fetchOne('SELECT pg_backend_pid()');
            $parentPid = (int) $this->connection->fetchOne('SELECT pg_backend_pid()');
            self::assertNotSame($parentPid, $observerPid);
            $this->connection->beginTransaction();
            $transactionId = $this->connection->fetchOne('SELECT txid_current()');
            $this->connection->executeStatement('INSERT INTO parent_transaction_markers (marker) VALUES (?)', ['before-helper']);

            self::assertTrue($this->finish($this->start($this->request()))['success']);
            $observation = $observer->fetchAssociative('SELECT backend_pid, parent_markers FROM helper_session_observations');
            self::assertNotFalse($observation, 'The real helper lease write must record its own backend.');
            self::assertNotSame($parentPid, (int) $observation['backend_pid']);
            self::assertNotSame($observerPid, (int) $observation['backend_pid']);
            self::assertSame(0, (int) $observation['parent_markers']);
            self::assertSame(0, (int) $observer->fetchOne('SELECT count(*) FROM parent_transaction_markers'));
            self::assertTrue($this->connection->isTransactionActive());
            self::assertSame($parentPid, (int) $this->connection->fetchOne('SELECT pg_backend_pid()'));
            self::assertSame($transactionId, $this->connection->fetchOne('SELECT txid_current()'));
            $this->connection->executeStatement('INSERT INTO parent_transaction_markers (marker) VALUES (?)', ['after-helper']);
            self::assertSame(2, (int) $this->connection->fetchOne('SELECT count(*) FROM parent_transaction_markers'));
            self::assertSame(0, (int) $observer->fetchOne('SELECT count(*) FROM parent_transaction_markers'));

            $this->connection->rollBack();
            self::assertSame(0, (int) $observer->fetchOne('SELECT count(*) FROM parent_transaction_markers'));
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM parent_transaction_markers'));
            self::assertSame('active', $observer->fetchOne('SELECT state FROM worker_deployment_leases'), 'Parent rollback cannot undo the independently committed helper lease.');
            self::assertSame($parentPid, (int) $this->connection->fetchOne('SELECT pg_backend_pid()'));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $observer->close();
        }
    }

    public function testRealHelperDeniesWrongOwnerExpiredOwnerAndDuplicateAcquisition(): void
    {
        self::assertTrue($this->finish($this->start($this->request()))['success']);
        self::assertSame('denied', $this->finish($this->start($this->request('acquire', 2)))['category']);
        $wrong = $this->request('renew', 3, 1);
        $wrong['bootId'] = str_repeat('b', 32);
        self::assertSame('denied', $this->finish($this->start($wrong))['category']);
        $this->connection->executeStatement("UPDATE worker_deployment_leases SET expires_at = clock_timestamp() - interval '1 second'");
        $expired = $this->finish($this->start($this->request('renew', 4, 1)));
        self::assertFalse($expired['success']);
        self::assertNull($expired['lease']);
        self::assertSame('denied', $expired['category']);
        self::assertSame('active', $this->connection->fetchOne('SELECT state FROM worker_deployment_leases'), 'The ordinary helper cannot acknowledge containment or free ownership.');
    }

    public function testUnavailableDatabaseReturnsSanitizedFailure(): void
    {
        $environment = $this->environment;
        $environment['DATABASE_CONTROL_URL'] = 'postgresql://lease-user:do-not-leak-password@127.0.0.1:1/baander_test';
        // An acquisition would ask again until its time is over.
        $result = $this->finish($this->start($this->request('renew', 1, 1), environment: $environment));
        self::assertFalse($result['success']);
        self::assertSame('database_error', $result['category']);
        self::assertStringNotContainsString('do-not-leak-password', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertNull($result['lease']);
    }

    public function testBlockedRealDatabaseHelperTimesOutWithoutGrantingAuthority(): void
    {
        $lease = (new DoctrineDeploymentLease($this->connection))->acquire('baander.app:workers', str_repeat('a', 32), 60);
        self::assertNotNull($lease);
        $expiry = $this->connection->fetchOne('SELECT expires_at FROM worker_deployment_leases');
        $this->connection->beginTransaction();
        $this->connection->executeQuery('SELECT namespace FROM worker_deployment_leases FOR UPDATE')->free();
        try {
            $result = $this->finish($this->start($this->request('renew', 2, 1), timeout: 0.03));
            self::assertSame('timeout', $result['category']);
            self::assertFalse($result['success']);
            self::assertNull($result['lease']);
        } finally {
            $this->connection->rollBack();
        }
        self::assertSame($expiry, $this->connection->fetchOne('SELECT expires_at FROM worker_deployment_leases'));
    }

    /**
     * A parent whose loop stalls past the helper's deadline still takes a reply the helper
     * committed and exited with before it. The lease authority dates the grant from the request's
     * start, so the late poll extends nothing.
     */
    public function testAReplyFinishedBeforeTheDeadlineCountsWhenTheFirstPollComesAfterIt(): void
    {
        $agent = $this->start($this->request(), timeout: 2.0);
        $pid = (new \ReflectionProperty(LeaseAgentProcess::class, 'child'))->getValue($agent)->pid();
        // An independent observer establishes the commit, and /proc the helper's exit, before any parent poll.
        $deadline = microtime(true) + 1.5;
        while ((int) $this->connection->fetchOne('SELECT count(*) FROM worker_deployment_leases') !== 1 || !self::exited($pid)) {
            if (microtime(true) > $deadline) {
                self::fail('Real helper did not commit and exit within the fixture observation window.');
            }
            usleep(1000);
        }
        $result = $this->finish($agent, hrtime(true) / 1e9 + 2.1);
        self::assertSame(['action' => 'acquire', 'sequence' => 1, 'success' => true, 'category' => 'acquired', 'lease' => ['namespace' => 'baander.app:workers', 'bootId' => str_repeat('a', 32), 'epoch' => 1]], $result);
    }

    /** @return iterable<string,array{string,?int,string}> */
    public static function slowAnswers(): iterable
    {
        yield 'the acquisition, which happens once' => ['acquire', null, 'denied'];
        yield 'a renewal, which another one follows' => ['renew', 1, 'timeout'];
    }

    #[DataProvider('slowAnswers')]
    public function testOnlyAnAcquisitionWaitsForAnAnswerThatTakesLongerThanALeaseCheckMay(string $action, ?int $epoch, string $category): void
    {
        $directory = $this->fixture(<<<'PHP'
usleep(2500000);
$action = json_decode(base64_decode($argv[1]), true)['action'];
echo json_encode(['action' => $action, 'sequence' => 1, 'success' => false, 'category' => 'denied', 'lease' => null]);
PHP);
        self::assertGreaterThan(LeaseAuthority::FIRST_ATTEMPT_SECONDS, 2.5);
        $agent = $this->agents[] = LeaseAgentProcess::start($this->request($action, 1, $epoch), $directory, hrtime(true) / 1e9, environment: $this->environment);
        while ($agent->poll(hrtime(true) / 1e9)) {
            usleep(1000);
        }
        self::assertSame($category, $agent->takeResult()['category'] ?? null);
    }

    public function testCancellationReapsTermIgnoringFreshExecChild(): void
    {
        $directory = $this->fixture('file_put_contents(__DIR__."/ready", "ready"); while (true) { usleep(1000); }');
        // The helper's role ini loads no pcntl; it ignores SIGTERM because it starts with the
        // signal ignored, a disposition exec keeps.
        $previous = pcntl_signal_get_handler(SIGTERM);
        pcntl_signal(SIGTERM, SIG_IGN);
        try {
            $agent = $this->start($this->request(), directory: $directory);
        } finally {
            pcntl_signal(SIGTERM, $previous);
        }
        $deadline = microtime(true) + 2;
        while (!is_file($directory . '/bin/ready')) {
            if (microtime(true) > $deadline) {
                self::fail('Term-ignoring fixture did not become ready.');
            }
            usleep(1000);
        }
        $now = hrtime(true) / 1e9;
        $agent->cancel($now);
        self::assertNull($agent->takeResult());
        $result = $this->finish($agent, $now + 0.2);
        self::assertSame('cancelled', $result['category']);
        self::assertFalse($result['success']);
    }

    public function testParserRejectsOversizedValidFrameIndependentlyOfPrePollSizeCheck(): void
    {
        $code = <<<'PHP'
$reply = ["action"=>"acquire","sequence"=>1,"success"=>true,"category"=>"acquired","lease"=>["namespace"=>"baander.app:workers","bootId"=>str_repeat("a",32),"epoch"=>1]];
echo str_pad(json_encode($reply), 8193, " ");
file_put_contents(__DIR__."/ready", "ready");
PHP;
        $directory = $this->fixture($code);
        $agent = $this->start($this->request(), directory: $directory);
        $deadline = microtime(true) + 2;
        while (!is_file($directory . '/bin/ready')) {
            if (microtime(true) > $deadline) {
                self::fail('Oversized real-child frame was not written.');
            }
            usleep(1000);
        }
        // Exercise the parser's independent defense with actual child output,
        // bypassing poll's earlier size check deterministically. This reproduces
        // the unsafe late-append branch without a scheduler-dependent race.
        $parser = new \ReflectionMethod(LeaseAgentProcess::class, 'readResult');
        $parsed = $parser->invoke($agent);
        self::assertFalse($parsed['success']);
        self::assertSame('output_limit', $parsed['category']);
        self::assertSame('output_limit', $this->finish($agent)['category']);
    }

    #[DataProvider('invalidReplies')]
    public function testUntrustedOutputCannotGrantAdmission(string $code, string $category): void
    {
        $result = $this->finish($this->start($this->request(), directory: $this->fixture($code)));
        self::assertSame($category, $result['category']);
        self::assertFalse($result['success']);
        self::assertNull($result['lease']);
        self::assertStringNotContainsString('private-fixture-error', json_encode($result, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidReplies(): iterable
    {
        yield 'malformed' => ['echo "not-json";', 'invalid_response'];
        yield 'extra frame' => ['echo "{}\\n{}";', 'invalid_response'];
        yield 'mismatched sequence' => ['echo json_encode(["action"=>"acquire","sequence"=>2,"success"=>true,"category"=>"acquired","lease"=>["namespace"=>"baander.app:workers","bootId"=>str_repeat("a",32),"epoch"=>1]]);', 'invalid_response'];
        yield 'mismatched identity' => ['echo json_encode(["action"=>"acquire","sequence"=>1,"success"=>true,"category"=>"acquired","lease"=>["namespace"=>"foreign","bootId"=>str_repeat("a",32),"epoch"=>1]]);', 'invalid_response'];
        yield 'retiring with a lease' => ['echo json_encode(["action"=>"acquire","sequence"=>1,"success"=>false,"category"=>"retiring","lease"=>["namespace"=>"baander.app:workers","bootId"=>str_repeat("a",32),"epoch"=>1]]);', 'invalid_response'];
        yield 'oversized stdout' => ['echo str_repeat("x",9000);', 'output_limit'];
        yield 'oversized stderr' => ['fwrite(STDERR,str_repeat("private-fixture-error",500));', 'output_limit'];
    }

    public function testContainmentActionIsRejectedBeforeLaunching(): void
    {
        $request = $this->request();
        $request['action'] = 'acknowledgeContainment';
        $this->expectException(\InvalidArgumentException::class);
        $this->start($request);
    }

    /** @return array{action: string, sequence: int, namespace: string, bootId: string, epoch: ?int, ttlSeconds: int, timeoutSeconds: float} */
    private function request(string $action = 'acquire', int $sequence = 1, ?int $epoch = null): array
    {
        return ['action' => $action, 'sequence' => $sequence, 'namespace' => 'baander.app:workers', 'bootId' => str_repeat('a', 32), 'epoch' => $epoch, 'ttlSeconds' => 60,
            'timeoutSeconds' => $action === 'acquire' ? LeaseAuthority::ACQUISITION_SECONDS : LeaseAuthority::FIRST_ATTEMPT_SECONDS];
    }

    /**
     * @param array<string, mixed> $request
     * @param array<string, string>|null $environment
     */
    private function start(array $request, float $timeout = 2, ?string $directory = null, ?array $environment = null): LeaseAgentProcess
    {
        $agent = LeaseAgentProcess::start($request, $directory ?? dirname(__DIR__, 2), hrtime(true) / 1e9, $timeout, $environment ?? $this->environment);
        $this->agents[] = $agent;
        return $agent;
    }

    /** @return array<string, mixed> */
    private function finish(LeaseAgentProcess $agent, float $minimumTime = 0): array
    {
        $deadline = microtime(true) + 3;
        while ($agent->poll(max($minimumTime, hrtime(true) / 1e9))) {
            if (microtime(true) > $deadline) {
                self::fail('Lease agent did not reap within its bounded fixture deadline.');
            }
            usleep(1000);
        }
        $result = $agent->takeResult();
        self::assertNotNull($result);
        return $result;
    }

    /** Whether the process has exited; the parent has not reaped it, so it stays a zombie until then. */
    private static function exited(int $pid): bool
    {
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        return $stat === false || preg_match('/\) [ZX] /', $stat) === 1;
    }

    private function fixture(string $code): string
    {
        $directory = sys_get_temp_dir() . '/baander-lease-agent-fixture-' . bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        mkdir($directory . '/bin', 0700);
        file_put_contents($directory . '/bin/worker-lease-agent.php', "<?php\n" . $code);
        $this->fixtures[] = $directory;
        return $directory;
    }

    protected function tearDown(): void
    {
        array_splice($this->agents, 0);
        gc_collect_cycles();
        foreach ($this->fixtures as $directory) {
            foreach (glob($directory . '/bin/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory . '/bin');
            rmdir($directory);
        }
        if (isset($this->connection)) {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->connection->close();
        }
    }
}

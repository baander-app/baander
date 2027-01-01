<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Auth;

use App\Auth\Domain\Model\User;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\ClientEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use App\Tests\Fixtures\Shared\CommittedRows;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Races a request against a change the test holds open, through the production kernel
 * (PasswordChangeOAuthKernel) over the disposable PostgreSQL and Redis. The test makes its
 * change in a transaction of its own; a child process sends the request to the same kernel
 * over its own PostgreSQL session (session-request-race.php). Once pg_locks shows that session
 * waiting on a lock the test's transaction holds, the test commits and reads the child's answer.
 *
 * The using test calls bootRaceKernel() in setUp(), shutDownRaceKernel() in tearDown() and
 * removeRaceDirectory() in tearDownAfterClass().
 */
trait SessionRequestRaces
{
    private const string ORIGIN = 'https://baander.app';
    private const string PASSWORD = 'session-race-password';
    private const int CHILD_STARTUP_SECONDS = 180;
    private const int LOCK_WAIT_SECONDS = 20;

    private static string $raceDirectory;
    private PasswordChangeOAuthKernel $kernel;
    private Connection $connection;
    /** The client IP of this test's requests, so the per-IP limits count them apart. */
    private string $ip;
    private Connection $observer;
    private CommittedRows $committedRows;

    private static function removeRaceDirectory(): void
    {
        if (isset(self::$raceDirectory)) {
            new Filesystem()->remove(self::$raceDirectory);
        }
    }

    private function bootRaceKernel(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Disposable PostgreSQL and Redis services are required.');
        }
        if (!isset(self::$raceDirectory)) {
            self::$raceDirectory = sys_get_temp_dir() . '/baander-session-race-' . (random_bytes(8) |> bin2hex(...));
            self::assertTrue(mkdir(self::$raceDirectory, 0700));
            AccessTokenTestKey::create(self::$raceDirectory);
        }
        $this->kernel = new PasswordChangeOAuthKernel(self::$raceDirectory, $url);
        $this->kernel->boot();
        $this->connection = $this->entityManager()->getConnection();
        // The child's competing statement re-reads the row in a statement of its own after the lock.
        self::assertSame('read committed', $this->connection->fetchOne('SHOW default_transaction_isolation'));
        $this->ip = sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));

        $spaClientId = $this->kernel->getContainer()->getParameter('auth.spa_client_id');
        self::assertIsString($spaClientId);
        if ($this->connection->fetchOne('SELECT 1 FROM oauth_clients WHERE public_id = ?', [$spaClientId]) === false) {
            $this->entityManager()->persist(new ClientEntity(
                PublicId::fromString($spaClientId),
                'Session race SPA',
                json_encode([self::ORIGIN . '/callback'], JSON_THROW_ON_ERROR),
                passwordClient: true,
                firstParty: true,
            ));
            $this->entityManager()->flush();
        }
        $this->committedRows = CommittedRows::watch($this->observer());
    }

    /** Once the test has deleted what it created. */
    private function shutDownRaceKernel(): void
    {
        try {
            if (isset($this->committedRows)) {
                $this->committedRows->end();
            }
        } finally {
            if (isset($this->observer)) {
                $this->observer->close();
            }
            $this->kernel->shutdown();
        }
    }

    private function entityManager(): EntityManagerInterface
    {
        $manager = $this->kernel->getContainer()->get('oauth.acceptance.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->kernel->getContainer()->get('oauth.acceptance.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    /**
     * Runs the change in a transaction this test holds open, starts the child's request, waits
     * until the child waits on this session, commits, and returns the child's answer.
     *
     * @param \Closure(): mixed                                                     $change
     * @param \Closure(): array{process: resource, output: resource, application: string} $request
     *
     * @return array{status: int, body: mixed}
     */
    private function raceAgainst(\Closure $change, \Closure $request): array
    {
        $this->connection->beginTransaction();
        try {
            $change();
            $child = $request();
            $this->awaitWaitOnThisSession($child);
            $this->connection->commit();
        } catch (\Throwable $failure) {
            $this->connection->rollBack();
            throw $failure;
        }

        return $this->finish($child);
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return array{process: resource, output: resource, application: string}
     */
    private function startSessionRequest(string $keyPath, string $accessToken, string $method, string $path, array $json): array
    {
        $application = 'session_race_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [
                PHP_BINARY,
                __DIR__ . '/session-request-race.php',
                self::$raceDirectory,
                $application,
                $this->ip,
                $keyPath,
                $accessToken,
                $method,
                $path,
                json_encode($json, JSON_THROW_ON_ERROR),
            ],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }

    /**
     * Waits until the child's session waits on a lock (pg_locks shows it ungranted) that this
     * test's open transaction holds. Checked while the child waits, never after a timeout.
     *
     * @param array{process: resource, output: resource, application: string} $child
     */
    private function awaitWaitOnThisSession(array $child): void
    {
        $holder = (int) $this->connection->fetchOne('SELECT pg_backend_pid()');
        $startupDeadline = microtime(true) + self::CHILD_STARTUP_SECONDS;
        $lockDeadline = null;
        while (true) {
            $this->observer()->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
            $state = $this->observer()->fetchOne(
                "SELECT CASE WHEN EXISTS (
                    SELECT 1 FROM pg_locks l
                    WHERE l.pid = a.pid AND NOT l.granted AND ? = ANY (pg_blocking_pids(a.pid))
                 ) THEN 'blocked' ELSE 'started' END
                 FROM pg_stat_activity a WHERE a.application_name = ?",
                [$holder, $child['application']],
            );
            if ($state === 'blocked') {
                return;
            }
            // The child names its session after booting its production kernel; cold compilation is not lock-wait time.
            if ($state !== false && $lockDeadline === null) {
                $lockDeadline = microtime(true) + self::LOCK_WAIT_SECONDS;
            }
            $running = proc_get_status($child['process'])['running'];
            if (microtime(true) > ($lockDeadline ?? $startupDeadline) || !$running) {
                rewind($child['output']);
                $output = stream_get_contents($child['output']);
                if ($running) {
                    proc_terminate($child['process'], 9);
                }
                proc_close($child['process']);
                fclose($child['output']);
                $phase = $lockDeadline === null ? 'before registering its database session' : 'after registering its database session';
                self::fail('The child must wait on the lock this test holds (' . $phase . '): ' . $output);
            }
            usleep(5000);
        }
    }

    /**
     * As BlockedLockWait::await(), which counts from the moment at which the child has booted its kernel.
     *
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return string what it waits on: "advisory" for a key, "transactionid" or "tuple" for a row
     */
    private function awaitWaitOn(Connection $holder, array $child): string
    {
        $deadline = microtime(true) + self::CHILD_STARTUP_SECONDS;
        while ($this->observer()->fetchOne('SELECT 1 FROM pg_stat_activity WHERE application_name = ?', [$child['application']]) === false
            && proc_get_status($child['process'])['running'] && microtime(true) < $deadline) {
            usleep(5000);
        }

        return BlockedLockWait::await($this->observer(), $child, (int) $holder->fetchOne('SELECT pg_backend_pid()'))['waitsOn'];
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array{status: int, body: mixed}
     */
    private function finish(array $child): array
    {
        $deadline = microtime(true) + 30;
        while (proc_get_status($child['process'])['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($child['process'], 9);
                self::fail('The child did not finish after this test committed.');
            }
            usleep(5000);
        }
        rewind($child['output']);
        $result = (string) stream_get_contents($child['output']);
        fclose($child['output']);
        self::assertSame(0, proc_close($child['process']), $result);
        $decoded = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsInt($decoded['status'] ?? null, $result);

        /** @var array{status: int, body: mixed} $decoded */
        return $decoded;
    }

    /** A connection of its own, outside the test's transaction. */
    private function observer(): Connection
    {
        if (!isset($this->observer)) {
            $url = getenv('OUTBOX_TEST_DATABASE_URL');
            self::assertIsString($url);
            $this->observer = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        }

        return $this->observer;
    }

    /**
     * Signs the user in with a DPoP key written to a file the child process reads.
     *
     * @return array{array{accessToken: string, refreshToken: string}, SignedDpopProof, string} the session, its key and the key's path
     */
    private function signInWithExportedKey(User $user): array
    {
        $pem = '';
        $generated = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($generated);
        self::assertTrue(openssl_pkey_export($generated, $pem));
        $path = self::$raceDirectory . '/dpop-' . (random_bytes(6) |> bin2hex(...)) . '.pem';
        self::assertSame(strlen($pem), file_put_contents($path, $pem));
        self::assertTrue(chmod($path, 0600));
        $key = new SignedDpopProof($pem);

        return [$this->signIn($user, $key), $key, $path];
    }

    /** @return array{accessToken: string, refreshToken: string} */
    private function signIn(User $user, SignedDpopProof $key): array
    {
        $response = $this->send('POST', '/api/auth/login', json: ['email' => $user->getEmail(), 'password' => self::PASSWORD], headers: [
            'DPoP' => $key->createWithNonce('POST', self::ORIGIN . '/api/auth/login', $this->nonce()),
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];

        return ['accessToken' => $data['accessToken'], 'refreshToken' => $data['refreshToken']];
    }

    /** Nonces are single-use and endpoint-independent; a nonce-less proof yields a fresh challenge. */
    private function nonce(): string
    {
        $probe = new SignedDpopProof();
        $response = $this->send('POST', '/api/auth/refresh', json: ['refreshToken' => 'nonce-probe-' . (random_bytes(8) |> bin2hex(...))], headers: [
            'DPoP' => $probe->create('POST', self::ORIGIN . '/api/auth/refresh', 'no-access-token'),
        ]);
        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $nonce = $response->headers->get('DPoP-Nonce');
        self::assertIsString($nonce);

        return $nonce;
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string>     $headers
     */
    private function send(string $method, string $path, ?string $accessToken = null, ?SignedDpopProof $key = null, ?array $json = null, array $headers = []): Response
    {
        $server = ['REMOTE_ADDR' => $this->ip, 'HTTP_ACCEPT' => 'application/json'];
        if ($json !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $request = Request::create(self::ORIGIN . $path, $method, server: $server, content: $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR));
        if ($accessToken !== null && $key !== null) {
            $request->headers->set('Authorization', 'DPoP ' . $accessToken);
            $request->headers->set('DPoP', $key->create($method, self::ORIGIN . $path, $accessToken));
        }
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }
}

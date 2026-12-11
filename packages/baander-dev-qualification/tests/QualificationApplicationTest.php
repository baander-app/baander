<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\DevQualification\Acceptance\MediaClient;
use Baander\DevQualification\Fixtures\Qualification\Application;
use Baander\DevQualification\Fixtures\Qualification\Dataset;
use Baander\DevQualification\Fixtures\Qualification\Qualification;
use Baander\DevQualification\Tests\Support\QualificationApplicationRunner;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class QualificationApplicationTest extends TestCase
{
    public function testProvisioningBootsTheTwoBootstrapConsolesAndSendsEveryOtherStepOverHttp(): void
    {
        [$app, $runner] = $this->application();
        $users = $this->users();
        $result = $app->provision(Dataset::plan('fixture-run'), $users, $this->administrator());
        $consoles = array_values(array_filter($runner->calls, static fn(ProcessSpec $call): bool => in_array('php', $call->argv, true)));
        self::assertSame(
            [['app:auth:setup-clients', '--origin=https://baander.app'], ['app:user:create', '--password', '--role=super-admin', '--force']],
            array_map(static fn(ProcessSpec $call): array => array_values(array_intersect($call->argv, ['app:auth:setup-clients', '--origin=https://baander.app', 'app:user:create', '--password', '--role=super-admin', '--force'])), $consoles),
        );
        $expected = ['POST /api/auth/login', 'POST /api/auth/login', ...array_fill(0, 6, 'POST /api/admin/users')];
        foreach ($result['libraries'] as $library) {
            $expected[] = 'POST /api/libraries';
            foreach ($result['users'] as $user) {
                $expected[] = 'PUT /api/admin/users/' . $user['publicId'] . '/libraries/' . $library['publicId'];
            }
        }
        self::assertSame($expected, $runner->routes(), 'The sign-in asks for the DPoP nonce once; then each account, library and grant is one request.');
        $creates = array_values(array_filter($runner->requests, static fn(array $request): bool => $request['url'] === 'https://baander.app/api/admin/users'));
        foreach ($users as $index => $user) {
            self::assertSame(['email' => $user['email'], 'password' => $user['password'], 'name' => $user['name'], 'roles' => ['ROLE_USER']], json_decode((string) $creates[$index]['body'], true, flags: JSON_THROW_ON_ERROR));
        }
        $episodes = array_find($runner->requests, static fn(array $request): bool => $request['url'] === 'https://baander.app/api/libraries' && str_contains((string) $request['body'], 'episodes'));
        self::assertNotNull($episodes);
        self::assertSame(['name' => 'Qualification fixture-run episodes', 'path' => '/storage/media/fixture-run/episodes', 'type' => 'movie', 'filesystemType' => 'local', 'slug' => 'qualification-fixture-run-episodes'], json_decode((string) $episodes['body'], true, flags: JSON_THROW_ON_ERROR));
        self::assertCount(6, $result['users']);
        self::assertSame('movie', $result['libraries']['episodes']['type']);
        self::assertSame('00000000-0000-4000-8000-000000000002', $result['libraries']['episodes']['id']);
        self::assertSame(['publicId' => str_repeat('B', 21), 'email' => 'qualification-administrator@baander.app'], $result['administrator']);
        self::assertSame('first_party', $result['oauth']['type']);
    }

    public function testNoPasswordReachesACommandLineALogOrTheReceipt(): void
    {
        [$app, $runner] = $this->application();
        $users = $this->users();
        $administrator = $this->administrator();
        $receipt = json_encode($app->provision(Dataset::plan('fixture-run'), $users, $administrator), JSON_THROW_ON_ERROR);
        $passwords = [...array_column($users, 'password'), $administrator['password']];
        foreach ($passwords as $password) {
            self::assertStringNotContainsString($password, $receipt);
            foreach ($runner->calls as $call) {
                self::assertFalse(array_any($call->argv, static fn(string $argument): bool => str_contains($argument, $password)));
                self::assertNull($call->logPath);
            }
        }
        $bootstrap = array_find($runner->calls, static fn(ProcessSpec $call): bool => in_array('app:user:create', $call->argv, true));
        self::assertNotNull($bootstrap);
        self::assertSame($administrator['password'] . "\n", $bootstrap->stdin, 'The bootstrap console reads its password from standard input.');
        self::assertSame(['--', 'qualification-administrator@baander.app', 'Qualification administrator'], array_slice($bootstrap->argv, -3));
    }

    public function testEachRequestAfterSignInCarriesTheAccessTokenAndAProofForItsMethodAndUrl(): void
    {
        [$app, $runner, $client] = $this->application();
        $app->provision(Dataset::plan('fixture-run'), $this->users(), $this->administrator());
        [$refused, $login] = $runner->requests;
        foreach ([$refused, $login] as $request) {
            self::assertSame('https://baander.app/api/auth/login', $request['url']);
            self::assertNull(self::header($request, 'Authorization'));
            self::assertArrayNotHasKey('ath', self::claims($request));
        }
        self::assertArrayNotHasKey('nonce', self::claims($refused));
        self::assertSame(QualificationApplicationRunner::NONCE, self::claims($login)['nonce']);
        $ath = hash('sha256', QualificationApplicationRunner::ACCESS_TOKEN, true) |> base64_encode(...) |> (static fn(string $digest): string => rtrim(strtr($digest, '+/', '-_'), '='));
        foreach (array_slice($runner->requests, 2) as $request) {
            self::assertSame('DPoP ' . QualificationApplicationRunner::ACCESS_TOKEN, self::header($request, 'Authorization'));
            $claims = self::claims($request);
            self::assertSame([$request['method'], $request['url'], $ath, QualificationApplicationRunner::NONCE], [$claims['htm'], $claims['htu'], $claims['ath'], $claims['nonce']]);
        }
        foreach ($runner->requests as $request) {
            self::assertSame($client->jwk, self::part($request, 0)['jwk'], 'Every proof names the key the access token is bound to.');
        }
        $identifiers = array_map(static fn(array $request): string => self::claims($request)['jti'], $runner->requests);
        self::assertSame($identifiers, array_unique($identifiers));
    }

    public function testANon2xxAnswerStopsProvisioningNamingTheStepTheStatusAndTheBody(): void
    {
        [$app, $runner] = $this->application();
        $users = $this->users();
        $runner->responses['POST /api/admin/users'] = [422, '{"error":{"message":"Validation failed.","details":{"password":["' . $users[0]['password'] . ' is refused."]}}}'];
        try {
            $app->provision(Dataset::plan('fixture-run'), $users, $this->administrator());
            self::fail('A refused account creation continued provisioning.');
        } catch (RuntimeException $error) {
            self::assertSame('Provisioning step "create fixture account 0" failed: POST /api/admin/users returned HTTP 422: {"error":{"message":"Validation failed.","details":{"password":["[withheld] is refused."]}}}', $error->getMessage());
            self::assertNull($error->getPrevious(), 'A previous exception would still carry the password.');
        }
        self::assertSame(['POST /api/auth/login', 'POST /api/auth/login', 'POST /api/admin/users'], $runner->routes());
    }

    public function testAnUnexpectedSuccessStatusAlsoStopsProvisioning(): void
    {
        [$app, $runner] = $this->application();
        $runner->responses['POST /api/libraries'] = [200, '{"data":{"publicId":"LLLLLLLLLLLLLLLLLLLL0"}}'];
        $this->expectExceptionMessage('Provisioning step "create the music library" failed: POST /api/libraries returned HTTP 200 where 201 was expected: {"data":{"publicId":"LLLLLLLLLLLLLLLLLLLL0"}}');
        $app->provision(Dataset::plan('fixture-run'), $this->users(), $this->administrator());
    }

    public function testAFailedSignInStopsProvisioningBeforeAnyAccountIsCreated(): void
    {
        [$app, $runner] = $this->application();
        $runner->responses['POST /api/auth/login'] = [500, '{"error":{"message":"Invalid client configuration.","code":500}}'];
        try {
            $app->provision(Dataset::plan('fixture-run'), $this->users(), $this->administrator());
            self::fail('Provisioning continued without a session.');
        } catch (RuntimeException $error) {
            self::assertSame('Provisioning step "sign in as the bootstrap administrator" failed: POST /api/auth/login returned HTTP 500: {"error":{"message":"Invalid client configuration.","code":500}}', $error->getMessage());
        }
        self::assertSame(['POST /api/auth/login'], $runner->routes());
    }

    public function testASignInAnswerWithoutAnAccessTokenStopsProvisioning(): void
    {
        [$app, $runner] = $this->application();
        $runner->responses['POST /api/auth/login'] = [200, '{"data":{"user":{"email":"qualification-administrator@baander.app"}}}'];
        $this->expectExceptionMessage('Provisioning step "sign in as the bootstrap administrator" failed: The sign-in returned no access token.');
        try {
            $app->provision(Dataset::plan('fixture-run'), $this->users(), $this->administrator());
        } finally {
            self::assertSame(['POST /api/auth/login'], $runner->routes());
        }
    }

    public function testARefusalWithoutADpopNonceIsNotRetried(): void
    {
        [$app, $runner] = $this->application();
        $runner->nonceHeader = false;
        $this->expectExceptionMessage('Provisioning step "sign in as the bootstrap administrator" failed: POST /api/auth/login returned HTTP 401: {"error":"use_dpop_nonce"}');
        try {
            $app->provision(Dataset::plan('fixture-run'), $this->users(), $this->administrator());
        } finally {
            self::assertSame(['POST /api/auth/login'], $runner->routes());
        }
    }

    public function testRejectsReusedAccountsAndEscapingDatasetPathsBeforeMutation(): void
    {
        foreach (['users', 'administrator', 'path'] as $case) {
            [$app, $runner] = $this->application();
            $users = $this->users();
            $administrator = $this->administrator();
            $dataset = Dataset::plan('fixture-run');
            if ($case === 'users') {
                $users[5] = $users[0];
            } elseif ($case === 'administrator') {
                $administrator['email'] = $users[2]['email'];
            } else {
                $dataset['libraries']['episodes']['path'] = 'fixture-run/../outside';
            }
            try {
                $app->provision($dataset, $users, $administrator);
                self::fail('Invalid fixture provisioning accepted: ' . $case);
            } catch (RuntimeException $error) {
                self::assertNotSame('', $error->getMessage());
            }
            self::assertSame([], $runner->calls, $case);
            self::assertSame([], $runner->requests, $case);
        }
    }

    public function testRejectsWrongSourceVolumeBeforeProvisioning(): void
    {
        [$app, $runner] = $this->application();
        $runner->wrongVolume = true;
        try {
            $app->provision(Dataset::plan('fixture-run'), $this->users(), $this->administrator());
            self::fail('A wrong media volume was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('media volume', $error->getMessage());
        }
        self::assertSame([], $runner->requests);
    }

    public function testRejectsANonDefaultLoginClientBeforeAnyConsoleOrRequest(): void
    {
        [$app, $runner] = $this->application(environment: ['AUTH_SPA_CLIENT_ID' => 'baander_custom_spa_01']);
        try {
            $app->provision(Dataset::plan('fixture-run'), $this->users(), $this->administrator());
            self::fail('Unsupported login client accepted');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('AUTH_SPA_CLIENT_ID', $error->getMessage());
        }
        self::assertSame([], array_filter($runner->calls, static fn(ProcessSpec $call): bool => in_array('php', $call->argv, true)));
        self::assertSame([], $runner->requests);
    }

    public function testTheClientMustReachTheDeploymentAtItsConfiguredOrigin(): void
    {
        $this->expectExceptionMessage('configured origin');
        $this->application(origin: 'https://media.baander.app');
    }

    public function testScansAndTheMetadataSyncGoOverHttpAndTheLibrarySyncsIdentifyTheSync(): void
    {
        [$app, $runner] = $this->application();
        $provisioned = $app->provision(Dataset::plan('fixture-run'), $this->users(), $this->administrator());
        [$restored] = $this->application($runner, $provisioned['libraries']);
        $consoles = count(array_filter($runner->calls, static fn(ProcessSpec $call): bool => in_array('php', $call->argv, true)));
        $restored->signIn($this->administrator());
        $scans = $restored->startScan(array_column($provisioned['libraries'], 'id'));
        self::assertSame(1796980223.5, $scans['requestedAtEpochSeconds']);
        self::assertSame(['-LLLLLLLLLLLLLLLLLLL0', 'LLLLLLLLLLLLLLLLLLLL1', 'LLLLLLLLLLLLLLLLLLLL2'], array_column($scans['libraries'], 'publicId'));
        $sync = $restored->startMetadataSync();
        self::assertSame(['scope' => 'all-libraries', 'jobsDispatched' => 5, 'requestedAtEpochSeconds' => 1796980223.5, 'answeredAtEpochSeconds' => 1796980223.5], $sync);
        self::assertSame(
            ['POST /api/libraries/-LLLLLLLLLLLLLLLLLLL0/scan', 'POST /api/libraries/LLLLLLLLLLLLLLLLLLLL1/scan', 'POST /api/libraries/LLLLLLLLLLLLLLLLLLLL2/scan', 'POST /api/admin/metadata/trigger-sync'],
            array_slice($runner->routes(), -4),
        );
        $bodies = array_column(array_slice($runner->requests, -4), 'body');
        self::assertSame(['{}', '{}', '{}', '{}'], $bodies);
        self::assertCount($consoles, array_filter($runner->calls, static fn(ProcessSpec $call): bool => in_array('php', $call->argv, true)), 'Maintenance starts no console.');
        $jobs = $restored->metadataSyncJobs($sync['requestedAtEpochSeconds']);
        self::assertStringContainsString("WHERE name = 'SyncLibraryMessage' AND created_at >= to_timestamp(1796980223.500000)", (string) $runner->calls[array_key_last($runner->calls)]->stdin);
        self::assertSame(['library-sync-1', 'library-sync-2', 'library-sync-3'], Qualification::finishedLibrarySyncJobs($sync, $jobs, 3));
    }

    public function testStagedScanRejectsChangedCatalogPathBeforeScanning(): void
    {
        [$app, $runner] = $this->application();
        $provisioned = $app->provision(Dataset::plan('fixture-run'), $this->users(), $this->administrator());
        [$restored] = $this->application($runner, $provisioned['libraries']);
        $runner->changedLibrary = true;
        try {
            $restored->startScan(array_column($provisioned['libraries'], 'id'));
            self::fail('A changed library path was scanned.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('identity changed', $error->getMessage());
        }
        self::assertFalse(array_any($runner->routes(), static fn(string $route): bool => str_ends_with($route, '/scan')));
    }

    public function testPlaybackLookupRequiresActualCatalogRowsForEveryRequestedPath(): void
    {
        [$app, $runner] = $this->application();
        $dataset = Dataset::plan('fixture-run');
        $slots = $app->playbackSlots($dataset);
        self::assertSame('/movies/MMMMMMMMMMMMMMMMMMMMM', $slots['originalVideos'][0]['route']);
        self::assertSame('/albums/AAAAAAAAAAAAAAAAAAAAA', $slots['music']['route']);
        self::assertSame('SSSSSSSSSSSSSSSSSSSSS', $slots['music']['songPublicId']);
        $runner->missingCatalog = true;
        $this->expectExceptionMessage('catalog');
        $app->playbackSlots($dataset);
    }

    public function testCommandFailuresAreReportedWithoutLeakingRawOutput(): void
    {
        [$app, $runner] = $this->application();
        $runner->fail = true;
        try {
            $app->provision(Dataset::plan('fixture-run'), $this->users(), $this->administrator());
            self::fail('Failed application command accepted');
        } catch (RuntimeException $error) {
            self::assertStringNotContainsString('private-secret', $error->getMessage());
        }
    }

    public function testQueueSamplesPreserveUnknownStateAndRejectMissingEvidence(): void
    {
        [$app, $runner] = $this->application();
        $queues = $app->queues();
        self::assertSame('known', $queues['async']['state']);
        self::assertSame(0, $queues['async']['pendingCount']);
        self::assertSame(2.0, $queues['async']['oldestUnreadAgeSeconds']);
        self::assertSame('uninitialized', $queues['scheduler']['state']);
        self::assertNull($queues['scheduler']['unreadCount']);
        self::assertSame(1, $queues['scheduler']['dueCount']);
        self::assertSame(3.0, $queues['scheduler']['oldestDueAgeSeconds']);
        self::assertSame(1796980223.123, $queues['async']['sampledAt']);
        $runner->missingQueues = true;
        $this->expectExceptionMessage('queue observation');
        $app->queues();
    }

    public function testQueueDepthsComeFromOneRedisClientWithThePasswordOffItsArguments(): void
    {
        [$app, $runner] = $this->application();
        $app->queues();
        $probes = array_values(array_filter($runner->calls, static fn(ProcessSpec $call): bool => in_array('EVAL', $call->argv, true)));
        self::assertCount(1, $probes);
        $probe = $probes[0];
        self::assertNotContains('php', $probe->argv);
        $client = array_search('redis-cli', $probe->argv, true);
        self::assertSame(['redis-cli', '--user', 'baander'], array_slice($probe->argv, $client, 3));
        self::assertSame(['4', 'messages', 'messages__queue', 'scheduler_occurrences', 'scheduler_occurrences__queue', 'baander'], array_slice($probe->argv, -6));
        self::assertContains('BAANDER_QUALIFICATION_HARNESS=probe', $probe->argv);
        self::assertSame('private-redis-secret', $probe->environment['REDISCLI_AUTH'] ?? null);
        self::assertFalse(array_any($probe->argv, static fn(string $argument): bool => str_contains($argument, 'private-redis')));
    }

    /** @return list<array{email:string,name:string,password:string}> */
    private function users(): array
    {
        return array_map(static fn(int $index): array => ['email' => 'qualification-' . $index . '@baander.app', 'name' => 'Fixture ' . $index, 'password' => 'private-secret-' . $index], range(1, 6));
    }

    /** @return array{email:string,name:string,password:string} */
    private function administrator(): array
    {
        return ['email' => 'qualification-administrator@baander.app', 'name' => 'Qualification administrator', 'password' => 'private-administrator-secret'];
    }

    /**
     * @param array{method:string,url:string,headers:list<string>,body:?string} $request
     */
    private static function header(array $request, string $name): ?string
    {
        $line = array_find($request['headers'], static fn(string $header): bool => str_starts_with($header, $name . ': '));
        return $line === null ? null : substr($line, strlen($name) + 2);
    }

    /**
     * @param array{method:string,url:string,headers:list<string>,body:?string} $request
     * @return array<string,mixed>
     */
    private static function claims(array $request): array
    {
        return self::part($request, 1);
    }

    /**
     * One decoded part of the request's DPoP proof: 0 for its header, 1 for its claims.
     *
     * @param array{method:string,url:string,headers:list<string>,body:?string} $request
     * @return array<string,mixed>
     */
    private static function part(array $request, int $index): array
    {
        $part = explode('.', (string) self::header($request, 'DPoP'))[$index] ?? '';
        $decoded = base64_decode(strtr($part, '-_', '+/'), true);
        return json_decode((string) $decoded, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string,array<string,mixed>> $libraries
     * @param array<string,string> $environment
     * @return array{Application, QualificationApplicationRunner, MediaClient}
     */
    private function application(?QualificationApplicationRunner $runner = null, array $libraries = [], array $environment = [], string $origin = 'https://baander.app'): array
    {
        $runner ??= new QualificationApplicationRunner();
        $docker = new Client($runner, new Target('/usr/bin/docker', 'unix:///fixture.sock', 'fixture', null, null), []);
        $configuration = [
            'version' => 2, 'name' => 'qualification-fixture', 'capability' => 'remux',
            'size' => ['webWorkers' => 2, 'databaseSlots' => 4, 'ordinaryConsumers' => 1, 'sharedBuffersMiB' => 128, 'workMemMiB' => 4, 'copySlots' => 2],
            'origin' => 'https://baander.app', 'listen' => ['address' => '127.0.0.1', 'port' => 8080],
            'images' => array_fill_keys(['application', 'worker', 'operator', 'postgres', 'gateway', 'redis'], 'baander/fixture:local'),
            'environment' => ['APP_SECRET' => 'private-app-secret', 'STREAM_URL_HMAC_SECRET' => 'private-stream-secret', 'AUTH_TOTP_ENCRYPTION_KEY' => 'cHJpdmF0ZS10b3RwLWVuY3J5cHRpb24ta2V5LTMyYiE=', 'DB_USERNAME' => 'baander', 'DB_PASSWORD' => 'private-database-secret', 'DB_DATABASE' => 'baander', 'REDIS_PASSWORD' => 'private-redis-secret'] + $environment,
        ];
        $configuration['volumes'] = ['media' => 'fixture-media'];
        $state = ['version' => 1, 'phase' => 'running', 'owner' => 'fixture-owner', 'configuration' => $configuration, 'layout' => ['version' => 1, 'root' => '/srv/baander'], 'composeFile' => '/tmp/fixture-compose.json', 'target' => $docker->target->toArray(), 'images' => ['application' => ['id' => 'sha256:' . str_repeat('a', 64)], 'postgres' => ['id' => 'sha256:' . str_repeat('b', 64)], 'redis' => ['id' => 'sha256:' . str_repeat('b', 64)]]];
        $client = new MediaClient($origin, null, new ExecutionContext(getenv()), $runner->exchange(...));
        return [new Application($docker, $state, $client, $libraries), $runner, $client];
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Domain\Repository\OAuth\AuthCodeRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\DeviceCodeRepositoryInterface;
use App\Scheduler\Domain\Service\SchedulerRegistry;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\DriverException;
use DoctrineMigrations\Version20261223210000;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/migrations/Version20261223210000.php';

/**
 * Client secret digests and first-party flags, device code decisions and the expired-code purge,
 * on the fully migrated disposable PostgreSQL inside one rolled-back transaction.
 */
final class OAuthSecretHashAndCodePurgeTest extends TestCase
{
    use OwnershipPersistenceHarness;

    public function testClientChecksTieTheSecretAndKeysToTheAuthenticationMethod(): void
    {
        self::assertSame([
            'chk_oauth_clients_confidential_auth_method' => "CHECK ((confidential = (token_endpoint_auth_method <> 'none'::text)))",
            'chk_oauth_clients_key_source_auth_method' => "CHECK ((num_nonnulls(jwks, jwks_uri) = ((token_endpoint_auth_method = 'private_key_jwt'::text))::integer))",
            'chk_oauth_clients_personal_access_not_first_party' => 'CHECK ((NOT (personal_access_client AND first_party)))',
            'chk_oauth_clients_secret_hash_auth_method' => "CHECK (((secret_hash IS NOT NULL) = (token_endpoint_auth_method = 'client_secret_post'::text)))",
            'chk_oauth_clients_secret_hash_format' => "CHECK ((secret_hash ~ '^[0-9a-f]{64}$'::text))",
            'chk_oauth_clients_token_endpoint_auth_method' => "CHECK ((token_endpoint_auth_method = ANY (ARRAY['none'::text, 'client_secret_post'::text, 'private_key_jwt'::text])))",
        ], $this->checks('oauth_clients'));

        $digest = hash('sha256', 'constraint-secret');
        $jwks = '{"keys":[{"kty":"EC","crv":"P-256","x":"f83OJ3D2xF1Bg8vub9tLe1gHMzV76e8Tus9uPHvRVEU","y":"x_FEzRu9m36HLN_tue659LNpXW6pCyStikYjKIWI5a0"}]}';
        $jwksUri = 'https://keys.baander.app/jwks.json';
        $this->insertClient(method: 'client_secret_post', secretHash: $digest);
        $this->insertClient(method: 'none');
        $this->insertClient(method: 'private_key_jwt', jwks: $jwks);
        $this->insertClient(method: 'private_key_jwt', jwksUri: $jwksUri);

        // DBAL 4.4 has no CHECK violation exception class; 23514 is check_violation.
        $this->assertRejected(fn () => $this->insertClient(method: 'client_secret_post'));
        $this->assertRejected(fn () => $this->insertClient(method: 'none', secretHash: $digest));
        $this->assertRejected(fn () => $this->insertClient(method: 'none', confidential: true));
        $this->assertRejected(fn () => $this->insertClient(method: 'client_secret_post', confidential: false, secretHash: $digest));
        $this->assertRejected(fn () => $this->insertClient(method: 'client_secret_post', secretHash: strtoupper($digest)));
        $this->assertRejected(fn () => $this->insertClient(method: 'client_secret_post', secretHash: substr($digest, 1)));
        $this->assertRejected(fn () => $this->insertClient(method: 'client_secret_post', secretHash: 'plain-text-secret'));
        $this->assertRejected(fn () => $this->insertClient(method: 'private_key_jwt', secretHash: $digest, jwks: $jwks));
        $this->assertRejected(fn () => $this->insertClient(method: 'private_key_jwt', jwks: $jwks, jwksUri: $jwksUri));
        $this->assertRejected(fn () => $this->insertClient(method: 'private_key_jwt'));
        $this->assertRejected(fn () => $this->insertClient(method: 'client_secret_post', secretHash: $digest, jwksUri: $jwksUri));
        $this->assertRejected(fn () => $this->insertClient(method: 'client_secret_basic', secretHash: $digest));
        $this->assertRejected(fn () => $this->insertClient(method: null, confidential: false), '23502');
    }

    public function testAPersonalAccessClientCannotBeFirstParty(): void
    {
        $personalAccess = $this->insertClient(personalAccess: true);
        $this->insertClient(firstParty: true);

        $this->assertRejected(fn () => $this->insertClient(personalAccess: true, firstParty: true));
        $this->assertRejected(fn () => $this->manager->getConnection()->executeStatement(
            'UPDATE oauth_clients SET first_party = TRUE WHERE id = ?',
            [$personalAccess->toString()],
        ));
    }

    public function testDeviceCodeChecksRequireOneDecisionAndAnApprovingUser(): void
    {
        self::assertSame([
            'chk_oauth_device_codes_approved_user_id' => 'CHECK (((NOT approved) OR (user_id IS NOT NULL)))',
            'chk_oauth_device_codes_consumed_approved' => 'CHECK (((consumed_at IS NULL) OR approved))',
            'chk_oauth_device_codes_single_decision' => 'CHECK ((NOT (approved AND denied)))',
        ], $this->checks('oauth_device_codes'));

        $client = $this->insertClient();
        $user = $this->createUser();
        $this->insertDeviceCode($client);
        $this->insertDeviceCode($client, ['denied' => 'true']);
        $this->insertDeviceCode($client, ['approved' => 'true', 'user_id' => $user->toString(), 'consumed_at' => '2026-10-07 12:00:00+00']);

        $this->assertRejected(fn () => $this->insertDeviceCode($client, ['approved' => 'true']));
        $this->assertRejected(fn () => $this->insertDeviceCode($client, ['approved' => 'true', 'denied' => 'true', 'user_id' => $user->toString()]));
        $this->assertRejected(fn () => $this->insertDeviceCode($client, ['consumed_at' => '2026-10-07 12:00:00+00']));
    }

    public function testDailyPurgeIsScheduledForTheRegisteredCommand(): void
    {
        $purge = Version20261223210000::SCHEDULED_JOBS['purge-oauth-codes'];
        $job = $this->scheduledPurge($purge['id']);
        self::assertIsArray($job);
        $scheduledFields = array_intersect_key($job, array_flip(['name', 'expression', 'job_type', 'command', 'status', 'parameters', 'evaluated_through']));
        self::assertSame([
            'name' => 'Purge expired OAuth codes',
            'expression' => '30 3 * * *',
            'job_type' => 'messenger',
            'command' => $purge['command'],
            'status' => 'active',
            'parameters' => '[]',
            'evaluated_through' => null,
        ], $scheduledFields);
        self::assertTrue((bool) $this->manager->getConnection()->fetchOne(
            "SELECT next_run_at > clock_timestamp() - INTERVAL '1 day' AND to_char(next_run_at AT TIME ZONE 'UTC', 'HH24:MI:SS') = '03:30:00' FROM scheduled_jobs WHERE id = ?",
            [$purge['id']],
        ));

        $registry = $this->kernel->getContainer()->get('test.service_container')->get(SchedulerRegistry::class);
        self::assertInstanceOf(SchedulerRegistry::class, $registry);
        self::assertTrue($registry->isMessengerCommandAllowed($purge['command']));
    }

    public function testPurgeDeletesOnlyCodesExpiredBeforeTheCutoff(): void
    {
        $client = $this->insertClient();
        $user = $this->createUser();
        $cutoff = new DateTimeImmutable('2026-10-07T12:00:00.500000+00:00');

        $authCodes = [
            'expired' => $this->insertAuthCode($client, $user, '2026-10-07 11:59:59+00'),
            'expired and used' => $this->insertAuthCode($client, $user, '2026-10-06 12:00:00+00', revoked: true),
            'half a second after the cutoff' => $this->insertAuthCode($client, $user, '2026-10-07 12:00:01+00'),
            'unexpired' => $this->insertAuthCode($client, $user, '2026-10-07 13:00:00+00'),
            'no expiry' => $this->insertAuthCode($client, $user, null),
        ];
        $deviceCodes = [
            'expired pending' => $this->insertDeviceCode($client, ['expires_at' => '2026-10-07 11:00:00+00']),
            'expired denied' => $this->insertDeviceCode($client, ['expires_at' => '2026-10-07 11:59:59+00', 'denied' => 'true']),
            'expired consumed' => $this->insertDeviceCode($client, ['expires_at' => '2026-10-07 11:59:59+00', 'approved' => 'true', 'user_id' => $user->toString(), 'consumed_at' => '2026-10-07 11:50:00+00']),
            'unexpired' => $this->insertDeviceCode($client, ['expires_at' => '2026-10-07 12:00:01+00']),
            'no expiry' => $this->insertDeviceCode($client, ['expires_at' => null]),
        ];

        $container = $this->kernel->getContainer()->get('test.service_container');
        $authCodeRepository = $container->get(AuthCodeRepositoryInterface::class);
        $deviceCodeRepository = $container->get(DeviceCodeRepositoryInterface::class);
        self::assertInstanceOf(AuthCodeRepositoryInterface::class, $authCodeRepository);
        self::assertInstanceOf(DeviceCodeRepositoryInterface::class, $deviceCodeRepository);

        // Other rows of the shared database may also be expired, so only the fixture rows are compared.
        self::assertGreaterThanOrEqual(2, $authCodeRepository->deleteExpiredBefore($cutoff));
        self::assertGreaterThanOrEqual(3, $deviceCodeRepository->deleteExpiredBefore($cutoff));

        self::assertSame(['half a second after the cutoff', 'unexpired', 'no expiry'], $this->remaining('oauth_auth_codes', $authCodes));
        self::assertSame(['unexpired', 'no expiry'], $this->remaining('oauth_device_codes', $deviceCodes));
    }

    /**
     * @param array<string, Uuid> $rows label => id
     *
     * @return list<string> The labels of rows still present, in fixture order
     */
    private function remaining(string $table, array $rows): array
    {
        $present = $this->manager->getConnection()->fetchFirstColumn(
            'SELECT id::text FROM ' . $table . ' WHERE id IN (?)',
            [array_map(static fn (Uuid $id): string => $id->toString(), array_values($rows))],
            [ArrayParameterType::STRING],
        );

        return array_keys(array_filter($rows, static fn (Uuid $id): bool => in_array($id->toString(), $present, true)));
    }

    /** Runs $write in a savepoint and expects PostgreSQL to reject it, by default as a CHECK violation. */
    private function assertRejected(\Closure $write, string $state = '23514'): void
    {
        $connection = $this->manager->getConnection();
        $connection->beginTransaction();
        try {
            $write();
            self::fail('Expected SQLSTATE ' . $state);
        } catch (DriverException $exception) {
            self::assertSame($state, $exception->getSQLState());
        } finally {
            $connection->rollBack();
        }
    }

    /** @param ?bool $confidential Defaults to whether the method authenticates the client */
    private function insertClient(
        ?string $method = 'none',
        ?bool $confidential = null,
        ?string $secretHash = null,
        ?string $jwks = null,
        ?string $jwksUri = null,
        bool $personalAccess = false,
        bool $firstParty = false,
    ): Uuid {
        $id = Uuid::generate();
        $this->manager->getConnection()->insert('oauth_clients', [
            'id' => $id->toString(),
            'public_id' => (new PublicId())->toString(),
            'name' => 'Constraint client',
            'redirect' => '["https://app.baander.app/callback"]',
            'confidential' => ($confidential ?? $method !== 'none') ? 'true' : 'false',
            'token_endpoint_auth_method' => $method,
            'secret_hash' => $secretHash,
            'jwks' => $jwks,
            'jwks_uri' => $jwksUri,
            'personal_access_client' => $personalAccess ? 'true' : 'false',
            'first_party' => $firstParty ? 'true' : 'false',
            'created_at' => '2026-10-07 12:00:00+00',
            'updated_at' => '2026-10-07 12:00:00+00',
        ]);

        return $id;
    }

    private function insertAuthCode(Uuid $client, Uuid $user, ?string $expiresAt, bool $revoked = false): Uuid
    {
        $id = Uuid::generate();
        $this->manager->getConnection()->insert('oauth_auth_codes', [
            'id' => $id->toString(),
            'code_id' => bin2hex(random_bytes(16)),
            'client_id' => $client->toString(),
            'user_id' => $user->toString(),
            'redirect_uri' => 'https://app.baander.app/callback',
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            'code_challenge_method' => 'S256',
            'dpop_jkt' => 'NzbLsXh8uDCcd-6MNwXF4W_7noWXFZAfHkxZsRGC9Xs',
            'credential_epoch' => 0,
            'revoked' => $revoked ? 'true' : 'false',
            'expires_at' => $expiresAt,
            'created_at' => '2026-10-06 12:00:00+00',
            'updated_at' => '2026-10-06 12:00:00+00',
        ]);

        return $id;
    }

    /** @param array<string, string|null> $overrides */
    private function insertDeviceCode(Uuid $client, array $overrides = []): Uuid
    {
        $id = Uuid::generate();
        $this->manager->getConnection()->insert('oauth_device_codes', [
            'id' => $id->toString(),
            'device_code' => bin2hex(random_bytes(16)),
            'user_code' => random_bytes(6) |> bin2hex(...) |> strtoupper(...),
            'client_id' => $client->toString(),
            'verification_uri' => 'https://app.baander.app/device',
            'expires_at' => '2026-10-07 12:15:00+00',
            'created_at' => '2026-10-07 12:00:00+00',
            'updated_at' => '2026-10-07 12:00:00+00',
            ...$overrides,
        ]);

        return $id;
    }

    /** @return array<string, mixed>|false */
    private function scheduledPurge(string $id): array|false
    {
        return $this->manager->getConnection()->fetchAssociative(
            'SELECT name, expression, job_type, command, status, parameters::text AS parameters, evaluated_through FROM scheduled_jobs WHERE id = ?',
            [$id],
        );
    }

    /** @return array<string, string> CHECK constraint name => definition */
    private function checks(string $table): array
    {
        return $this->manager->getConnection()->fetchAllKeyValue(
            "SELECT conname, pg_get_constraintdef(oid) FROM pg_constraint
              WHERE contype = 'c' AND conrelid = CAST(:table AS regclass) ORDER BY 1",
            ['table' => $table],
        );
    }
}

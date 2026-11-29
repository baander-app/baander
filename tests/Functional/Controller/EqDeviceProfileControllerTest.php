<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Shared\Application\Http\BaanderHeader;
use App\Tests\Functional\TestCase;
use App\UserPreference\Application\Port\EqDeviceProfilePortInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Functional tests for EQ device profile management.
 *
 * Covers EqDeviceProfileController:
 *   GET    /api/user/eq-profiles/           list
 *   POST   /api/user/eq-profiles/           create (201)
 *   GET    /api/user/eq-profiles/{id}       show
 *   PUT    /api/user/eq-profiles/{id}       update
 *   DELETE /api/user/eq-profiles/{id}       delete (422 for default)
 *   POST   /api/user/eq-profiles/{id}/activate  activate
 *
 * Profile reads and mutations require the requesting owner; unrelated admins have
 * no bypass. Missing, malformed, and foreign profile IDs all return 404.
 */
final class EqDeviceProfileControllerTest extends TestCase
{
    // ---------------------------------------------------------------
    // GET / (index)
    // ---------------------------------------------------------------

    public function testIndexRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('GET', '/api/user/eq-profiles/');

        $this->assertJsonResponse($response, 401);
    }

    public function testIndexReturnsEmptyForNewUser(): void
    {
        $user = $this->createTestUser();

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/eq-profiles/', $user),
            200,
            'data',
        );

        $this->assertSame([], $data['data']['profiles']);
    }

    // ---------------------------------------------------------------
    // POST / (create)
    // ---------------------------------------------------------------

    public function testCreateRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('POST', '/api/user/eq-profiles/', [
            'name' => 'Headphones',
            'icon' => 'headphones',
        ]);

        $this->assertJsonResponse($response, 401);
    }

    public function testCreateReturns201AndPersists(): void
    {
        $user = $this->createTestUser();

        $data = $this->assertJsonResponse(
            $this->createProfile($user, 'Studio Headphones', 'headphones'),
            201,
            'data',
        );

        $this->assertSame('Studio Headphones', $data['data']['name']);
        $this->assertSame('headphones', $data['data']['icon']);
        $this->assertFalse($data['data']['isDefault']);

        // Visible in the list.
        $listData = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/eq-profiles/', $user),
            200,
            'data',
        );
        $this->assertCount(1, $listData['data']['profiles']);
    }

    public function testCreateWithBlankNameFailsValidation(): void
    {
        $user = $this->createTestUser();

        $response = $this->createProfile($user, '', 'headphones');

        $this->assertJsonResponse($response, 422);
    }

    public function testCreateWithInvalidIconFailsValidation(): void
    {
        $user = $this->createTestUser();

        $response = $this->createProfile($user, 'My Profile', 'nonexistent-icon');

        $this->assertJsonResponse($response, 422);
    }

    public function testCreateAcceptsCustomIcon(): void
    {
        $user = $this->createTestUser();

        $response = $this->createProfile($user, 'Custom Device', 'custom');

        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
    }

    /** @return iterable<string, array{string, int}> */
    public static function malformedCreateBodies(): iterable
    {
        yield 'name is a list' => ['{"name": [], "icon": "custom"}', 422];
        yield 'device id is an object' => ['{"name": "Headphones", "icon": "custom", "deviceId": {"a": 1}}', 422];
        yield 'device id over 255 characters' => [json_encode(['name' => 'Headphones', 'icon' => 'custom', 'deviceId' => str_repeat('d', 256)], JSON_THROW_ON_ERROR), 422];
        yield 'malformed json' => ['{"name":', 400];
        yield 'empty body' => ['', 400];
    }

    #[DataProvider('malformedCreateBodies')]
    public function testMalformedCreateAnswersAClientErrorAndStoresNothing(string $body, int $status): void
    {
        $user = $this->createTestUser();

        $this->assertJsonResponse($this->rawRequest('POST', '/api/user/eq-profiles/', $user, $body), $status, 'error');
        $this->assertSame(0, $this->storedProfiles($user));
    }

    public function testThe51stProfileIsRefused(): void
    {
        $user = $this->createTestUser();
        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO eq_device_profiles (id, public_id, user_id, name, sort_order)
                SELECT gen_random_uuid(), 'eqp' || lpad(i::text, 18, '0'), ?, 'Profile ' || i, i
                FROM generate_series(1, 50) AS i
                SQL,
            [$user->getId()->toString()],
        );

        $error = $this->assertJsonResponse($this->createProfile($user, 'One too many', 'custom'), 409, 'error');

        $this->assertSame(['reason' => 'eq_profile_limit', 'limit' => 50], $error['error']['details']);
        $this->assertSame(50, $this->storedProfiles($user));
    }

    // ---------------------------------------------------------------
    // GET /{id} (show)
    // ---------------------------------------------------------------

    public function testShowRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('GET', '/api/user/eq-profiles/' . $this->zeroUuid());

        $this->assertJsonResponse($response, 401);
    }

    public function testShowReturnsProfileDetails(): void
    {
        $user = $this->createTestUser();
        $created = $this->assertJsonResponse($this->createProfile($user, 'Speakers', 'speakers'), 201, 'data');
        $id = $created['data']['publicId'];

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/eq-profiles/' . $id, $user),
            200,
            'data',
        );

        $this->assertSame('Speakers', $data['data']['name']);
    }

    // ---------------------------------------------------------------
    // PUT /{id} (update)
    // ---------------------------------------------------------------

    public function testUpdateRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('PUT', '/api/user/eq-profiles/' . $this->zeroUuid(), ['name' => 'X']);

        $this->assertJsonResponse($response, 401);
    }

    public function testUpdateChangesName(): void
    {
        $user = $this->createTestUser();
        $created = $this->assertJsonResponse($this->createProfile($user, 'Old Name', 'headphones'), 201, 'data');

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('PUT', '/api/user/eq-profiles/' . $created['data']['publicId'], $user, [
                'name' => 'New Name',
            ]),
            200,
            'data',
        );

        $this->assertSame('New Name', $data['data']['name']);
    }

    public function testUpdateIncrementsVersionWhenPayloadChanges(): void
    {
        $user = $this->createTestUser();
        $created = $this->assertJsonResponse($this->createProfile($user, 'P', 'headphones'), 201, 'data');
        $originalVersion = $created['data']['version'];

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('PUT', '/api/user/eq-profiles/' . $created['data']['publicId'], $user, [
                'payload' => self::completePayload(),
            ]),
            200,
            'data',
        );

        $this->assertSame($originalVersion + 1, $data['data']['version']);
    }

    // ---------------------------------------------------------------
    // DELETE /{id}
    // ---------------------------------------------------------------

    public function testDeleteRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('DELETE', '/api/user/eq-profiles/' . $this->zeroUuid());

        $this->assertJsonResponse($response, 401);
    }

    public function testDeleteRemovesProfile(): void
    {
        $user = $this->createTestUser();
        $created = $this->assertJsonResponse($this->createProfile($user, 'To Delete', 'headphones'), 201, 'data');

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('DELETE', '/api/user/eq-profiles/' . $created['data']['publicId'], $user),
            200,
            'data',
        );

        $this->assertTrue($data['data']['deleted']);

        // Gone from the list.
        $listData = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/eq-profiles/', $user),
            200,
            'data',
        );
        $this->assertSame([], $listData['data']['profiles']);
    }

    // ---------------------------------------------------------------
    // POST /{id}/activate
    // ---------------------------------------------------------------

    public function testActivateRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('POST', '/api/user/eq-profiles/' . $this->zeroUuid() . '/activate');

        $this->assertJsonResponse($response, 401);
    }

    public function testActivateReturnsActiveProfileId(): void
    {
        $user = $this->createTestUser();
        $created = $this->assertJsonResponse($this->createProfile($user, 'Active', 'headphones'), 201, 'data');

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', '/api/user/eq-profiles/' . $created['data']['publicId'] . '/activate', $user),
            200,
            'data',
        );

        $this->assertSame($created['data']['publicId'], $data['data']['activeProfileId']);
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function profileOperations(): iterable
    {
        yield 'show' => ['GET', '', []];
        yield 'update' => ['PUT', '', ['name' => 'Hacked', 'payload' => self::completePayload()]];
        yield 'delete' => ['DELETE', '', []];
        yield 'activate' => ['POST', '/activate', []];
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, bool}> */
    public static function foreignProfileOperations(): iterable
    {
        foreach (self::profileOperations() as $operation => $arguments) {
            yield $operation . ' ordinary user' => [...$arguments, false];
            yield $operation . ' unrelated admin' => [...$arguments, true];
        }
    }

    /** @param array<string, mixed> $content */
    #[DataProvider('foreignProfileOperations')]
    public function testForeignProfileIsNotAccessibleOrMutated(string $method, string $suffix, array $content, bool $admin): void
    {
        $owner = $this->createTestUser();
        $intruder = $admin ? $this->createAdminUser() : $this->createTestUser();
        $created = $this->assertJsonResponse($this->createProfile($owner, 'Private EQ Profile', 'headphones', 'private-device-id'), 201, 'data');
        $uri = '/api/user/eq-profiles/' . $created['data']['publicId'];
        $response = $this->authenticatedRequest($method, $uri . $suffix, $intruder, $content);
        $error = $this->assertJsonResponse($response, 404);
        $this->assertArrayNotHasKey('data', $error);
        $this->assertStringNotContainsString('Private EQ Profile', $response->getContent());
        $this->assertStringNotContainsString('private-device-id', $response->getContent());
        $this->entityManager->clear();
        $stored = $this->assertJsonResponse($this->authenticatedRequest('GET', $uri, $owner), 200, 'data');
        $this->assertSame($created['data'], $stored['data']);
    }

    /** @param array<string, mixed> $content */
    #[DataProvider('profileOperations')]
    public function testMissingProfileReturns404(string $method, string $suffix, array $content): void
    {
        $user = $this->createTestUser();
        $this->assertJsonResponse($this->authenticatedRequest($method, '/api/user/eq-profiles/' . $this->zeroUuid() . $suffix, $user, $content), 404);
    }

    /** @param array<string, mixed> $content */
    #[DataProvider('profileOperations')]
    public function testMalformedProfileIdReturns404(string $method, string $suffix, array $content): void
    {
        $user = $this->createTestUser();
        $this->assertJsonResponse($this->authenticatedRequest($method, '/api/user/eq-profiles/invalid-id' . $suffix, $user, $content), 404);
    }

    public function testDefaultProfileDeletionRemainsOwnerOnlyAndProtected(): void
    {
        $owner = $this->createTestUser();
        $admin = $this->createAdminUser();
        $port = static::getContainer()->get(EqDeviceProfilePortInterface::class);
        $profile = $port->createProfile($owner->getId(), 'Private Default', 'custom', null, [], isDefault: true);
        $uri = '/api/user/eq-profiles/' . $profile['publicId'];
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $uri, $admin), 404);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $uri, $owner), 422);
        $this->entityManager->clear();
        $stored = $this->assertJsonResponse($this->authenticatedRequest('GET', $uri, $owner), 200, 'data');
        $this->assertSame($profile, $stored['data']);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    public function testAPayloadOver16KibIsRefusedAndTheProfileIsUnchanged(): void
    {
        $user = $this->createTestUser();
        $created = $this->assertJsonResponse($this->createProfile($user, 'Speakers', 'speakers'), 201, 'data');
        $id = $created['data']['publicId'];

        $response = $this->authenticatedRequest('PUT', '/api/user/eq-profiles/' . $id, $user, [
            'payload' => ['bands' => str_repeat('b', 16384)],
        ]);

        $error = $this->assertJsonResponse($response, 422, 'error');
        $this->assertArrayHasKey('payload', $error['error']['details']);
        $shown = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/eq-profiles/' . $id, $user), 200, 'data');
        $this->assertSame([], $shown['data']['payload']);
    }

    public function testAMalformedUpdateAnswers422(): void
    {
        $user = $this->createTestUser();
        $created = $this->assertJsonResponse($this->createProfile($user, 'Speakers', 'speakers'), 201, 'data');

        $response = $this->rawRequest('PUT', '/api/user/eq-profiles/' . $created['data']['publicId'], $user, '{"payload": "flat", "sortOrder": "first"}');

        $this->assertJsonResponse($response, 422, 'error');
    }

    private function rawRequest(string $method, string $uri, User $user, string $body): Response
    {
        $this->client->request($method, $uri, [], [], [
            'CONTENT_TYPE' => 'application/json',
            BaanderHeader::TestUserId->serverKey() => $user->getId()->toString(),
        ], $body);

        return $this->client->getResponse();
    }

    private function storedProfiles(User $user): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM eq_device_profiles WHERE user_id = ?',
            [$user->getId()->toString()],
        );
    }

    private function createProfile(User $user, string $name, string $icon, ?string $deviceId = null): Response
    {
        return $this->authenticatedRequest('POST', '/api/user/eq-profiles/', $user, [
            'name' => $name,
            'icon' => $icon,
            'deviceId' => $deviceId,
        ]);
    }

    private function zeroUuid(): string
    {
        return '00000000-0000-0000-0000-000000000000';
    }
    public function testCompleteCreateAndMetadataSaveReturnPersistedRevisionAndInstant(): void
    {
        $user = $this->createTestUser();
        $created = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-profiles/', $user, [
            'name' => 'Whole chain', 'icon' => 'headphones', 'payload' => self::completePayload(),
        ]), 201)['data'];
        $uri = '/api/user/eq-profiles/' . $created['publicId'];
        $saved = $this->assertJsonResponse($this->authenticatedRequest('PUT', $uri, $user, [
            'name' => 'Renamed chain', 'baselineRevision' => $created['version'],
        ]), 200)['data'];
        self::assertSame(2, $saved['version']);
        self::assertFalse($saved['superseded']);
        self::assertEquals(self::completePayload(), $saved['payload']);
        $this->entityManager->clear();
        $persisted = $this->assertJsonResponse($this->authenticatedRequest('GET', $uri, $user), 200)['data'];
        self::assertSame($saved['updatedAt'], $persisted['updatedAt']);
        self::assertSame($created['createdAt'], $persisted['createdAt']);
        $later = $this->assertJsonResponse($this->authenticatedRequest('PUT', $uri, $user, [
            'icon' => 'speakers', 'baselineRevision' => $created['version'],
        ]), 200)['data'];
        self::assertSame(3, $later['version']);
        self::assertTrue($later['superseded']);
    }

    public function testRecoveryReplaySurvivesQuotaAndReportsDeletionWithoutRecreating(): void
    {
        $user = $this->createTestUser();
        $body = ['name' => 'Recovered', 'icon' => 'headphones', 'payload' => self::completePayload(), 'recoveryKey' => new \App\Shared\Domain\Model\Uuid()->toString()];
        $created = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-profiles/', $user, $body), 201)['data'];
        for ($index = 1; $index < 50; ++$index) {
            $this->assertJsonResponse($this->createProfile($user, 'Profile ' . $index, 'custom'), 201);
        }
        self::assertEquals($created, $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-profiles/', $user, $body), 201)['data']);
        $changed = [...$body, 'name' => 'Different'];
        $conflict = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-profiles/', $user, $changed), 409);
        self::assertSame('eq_recovery_conflict', $conflict['error']['details']['reason']);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/user/eq-profiles/' . $created['publicId'], $user), 200);
        $deleted = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-profiles/', $user, $body), 409);
        self::assertSame('eq_recovery_deleted', $deleted['error']['details']['reason']);
        self::assertSame(49, count($this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/eq-profiles/', $user), 200)['data']['profiles']));
    }

    public function testCreateRejectsPartialPayloadAndInvalidRecoveryKey(): void
    {
        $user = $this->createTestUser();
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-profiles/', $user, [
            'name' => 'Invalid', 'icon' => 'custom', 'payload' => ['schemaVersion' => 1],
        ]), 422);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-profiles/', $user, [
            'name' => 'Invalid', 'icon' => 'custom', 'recoveryKey' => 'not-a-uuid',
        ]), 422);
    }

    public function testExplicitLegacyArchivePreservesSettingsAndCannotBypassVersionValidation(): void
    {
        $user = $this->createTestUser();
        foreach ([[], ['legacy' => ['gain' => 4], 'unknown' => true]] as $index => $legacy) {
            $created = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-profiles/', $user, [
                'name' => 'Archive ' . $index, 'icon' => 'custom', 'archivedLegacyPayload' => $legacy,
            ]), 201)['data'];
            $stored = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/eq-profiles/' . $created['publicId'], $user), 200)['data'];
            self::assertEquals($legacy, $stored['payload']);
        }
        foreach ([
            ['archivedLegacyPayload' => ['schemaVersion' => 99]],
            ['archivedLegacyPayload' => ['schemaVersion' => 1]],
            ['archivedLegacyPayload' => ['not-an-object']],
            ['archivedLegacyPayload' => [], 'payload' => self::completePayload()],
            ['archivedLegacyPayload' => [], 'recoveryKey' => (new \App\Shared\Domain\Model\Uuid())->toString()],
            ['archivedLegacyPayload' => ['big' => str_repeat('a', 16384)]],
        ] as $fields) {
            $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-profiles/', $user, [
                'name' => 'Rejected archive', 'icon' => 'custom', ...$fields,
            ]), 422);
        }
    }

    public function testHistoricalUpdateStillAcceptsOpaqueSettingsWhileRejectingMalformedVersionedSettings(): void
    {
        $user = $this->createTestUser();
        $created = $this->assertJsonResponse($this->createProfile($user, 'Legacy API', 'custom'), 201)['data'];
        $uri = '/api/user/eq-profiles/' . $created['publicId'];
        $updated = $this->assertJsonResponse($this->authenticatedRequest('PUT', $uri, $user, ['payload' => ['gain' => 6]]), 200)['data'];
        self::assertSame(['gain' => 6], $updated['payload']);
        $this->assertJsonResponse($this->authenticatedRequest('PUT', $uri, $user, ['payload' => ['schemaVersion' => 1, 'gain' => 6]]), 422);
    }

    /** @return array<string, mixed> */
    private static function completePayload(): array
    {
        $fixtures = json_decode(file_get_contents(__DIR__ . '/../../Fixtures/Equalizer/snapshots.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($fixtures as $fixture) {
            if (($fixture['value']['schemaVersion'] ?? null) === 1 && $fixture['complete']) {
                return $fixture['value'];
            }
        }
        throw new \LogicException('A complete EQ fixture is required.');
    }

}

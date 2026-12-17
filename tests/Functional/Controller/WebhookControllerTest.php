<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Notification\Application\Port\WebhookSecretPortInterface;
use App\Notification\Infrastructure\Doctrine\Entity\WebhookEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\Notification\WebhookDnsStub;
use App\Tests\Functional\TestCase;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * Functional tests for outgoing webhook management (Notification bounded context).
 *
 * Covers WebhookController — the entire controller is ROLE_ADMIN-gated.
 *
 *   GET    /api/webhooks/         list
 *   POST   /api/webhooks/                    create (201, returns secret once)
 *   PUT    /api/webhooks/{id}                update
 *   DELETE /api/webhooks/{id}                delete (204)
 *   POST   /api/webhooks/{id}/rotate-secret  rotate (returns the new secret once)
 */
final class WebhookControllerTest extends TestCase
{
    use WebhookDnsStub;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stubWebhookDns();
    }

    // ---------------------------------------------------------------
    // Class-level ROLE_ADMIN guard
    // ---------------------------------------------------------------

    public function testIndexRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('GET', '/api/webhooks/');

        $this->assertJsonResponse($response, 401);
    }

    public function testIndexRequiresAdminRole(): void
    {
        $user = $this->createTestUser();

        $response = $this->authenticatedRequest('GET', '/api/webhooks/', $user);

        $this->assertJsonResponse($response, 403);
    }

    // ---------------------------------------------------------------
    // GET / (index)
    // ---------------------------------------------------------------

    public function testIndexReturnsEmptyForNewDatabase(): void
    {
        $admin = $this->createAdminUser();

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/webhooks/', $admin),
            200,
            'data',
        );

        $this->assertSame([], $data['data']);
    }

    public function testIndexReturnsCreatedWebhooks(): void
    {
        $admin = $this->createAdminUser();
        $this->createWebhook($admin, 'https://baander.app/hook1');

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/webhooks/', $admin),
            200,
            'data',
        );

        $this->assertCount(1, $data['data']);
        $this->assertSame('https://baander.app/hook1', $data['data'][0]['url']);
    }

    // ---------------------------------------------------------------
    // POST / (create)
    // ---------------------------------------------------------------

    public function testCreateRequiresAdminRole(): void
    {
        $user = $this->createTestUser();

        $response = $this->authenticatedRequest('POST', '/api/webhooks/', $user, [
            'url' => 'https://baander.app/hook',
        ]);

        $this->assertJsonResponse($response, 403);
    }

    public function testCreateReturns201AndSecret(): void
    {
        $admin = $this->createAdminUser();

        $data = $this->createWebhook($admin, 'https://baander.app/hook');

        $this->assertSame(['publicId', 'url', 'category_filter', 'secret', 'signing_version', 'created_at', 'updated_at'], array_keys($data));
        $this->assertSame('https://baander.app/hook', $data['url']);
        $this->assertArrayHasKey('secret', $data);
        $this->assertNotEmpty($data['secret']);
        $this->assertMatchesRegularExpression(PublicId::REGEX, $data['publicId']);
        $this->assertArrayNotHasKey('id', $data);
    }

    public function testCreateWithBlankUrlFailsValidation(): void
    {
        $admin = $this->createAdminUser();

        $response = $this->authenticatedRequest('POST', '/api/webhooks/', $admin, ['url' => '']);

        $this->assertJsonResponse($response, 422);
    }

    public function testCreateWithInvalidUrlFailsValidation(): void
    {
        $admin = $this->createAdminUser();

        $response = $this->authenticatedRequest('POST', '/api/webhooks/', $admin, ['url' => 'not-a-url']);

        $this->assertJsonResponse($response, 422);
    }

    // ---------------------------------------------------------------
    // PUT /{id} (update)
    // ---------------------------------------------------------------

    public function testUpdateChangesUrl(): void
    {
        $admin = $this->createAdminUser();
        $created = $this->createWebhook($admin, 'https://old.baander.app');

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('PUT', '/api/webhooks/' . $created['publicId'], $admin, [
                'url' => 'https://new.baander.app',
            ]),
            200,
            'data',
        );

        $this->assertSame('https://new.baander.app', $data['data']['url']);
    }

    public function testUpdateReturns404ForUnknownId(): void
    {
        $admin = $this->createAdminUser();

        $response = $this->authenticatedRequest('PUT', '/api/webhooks/' . (new PublicId())->toString(), $admin, [
            'url' => 'https://baander.app',
        ]);

        $this->assertJsonResponse($response, 404);
    }

    // ---------------------------------------------------------------
    // DELETE /{id}
    // ---------------------------------------------------------------

    public function testDeleteRemovesWebhook(): void
    {
        $admin = $this->createAdminUser();
        $created = $this->createWebhook($admin, 'https://baander.app');

        $response = $this->authenticatedRequest('DELETE', '/api/webhooks/' . $created['publicId'], $admin);

        $this->assertSame(204, $response->getStatusCode());

        // Gone.
        $listData = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/webhooks/', $admin),
            200,
            'data',
        );
        $this->assertSame([], $listData['data']);
    }

    public function testDeleteReturns404ForUnknownId(): void
    {
        $admin = $this->createAdminUser();

        $response = $this->authenticatedRequest('DELETE', '/api/webhooks/' . (new PublicId())->toString(), $admin);

        $this->assertJsonResponse($response, 404);
    }

    public function testAMalformedIdIsInvalidInputOnEveryRouteThatTakesOne(): void
    {
        $admin = $this->createAdminUser();

        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/webhooks/not-a-public-id', $admin, ['url' => 'https://baander.app/hook']), 422);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/webhooks/not-a-public-id', $admin), 422);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/webhooks/not-a-public-id/rotate-secret', $admin), 422);
    }

    public function testRotatingAnUnknownWebhookAnswers404(): void
    {
        $admin = $this->createAdminUser();

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/webhooks/' . (new PublicId())->toString() . '/rotate-secret', $admin), 404);
    }

    public function testKnownInternalUuidIsRejectedOnEveryMutationWithoutChangingTheWebhook(): void
    {
        $admin = $this->createAdminUser();
        $created = $this->createWebhook($admin, 'https://baander.app/hook');
        $stored = $this->storedWebhook($created['publicId']);
        $internalId = $stored->getId()->toString();
        $originalCiphertext = $stored->getEncryptedSecret();

        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/webhooks/' . $internalId, $admin, ['url' => 'https://new.baander.app/hook']), 422);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/webhooks/' . $internalId, $admin), 422);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/webhooks/' . $internalId . '/rotate-secret', $admin), 422);

        $after = $this->storedWebhook($created['publicId']);
        $this->assertSame('https://baander.app/hook', $after->getUrl());
        $this->assertSame($originalCiphertext, $after->getEncryptedSecret());
        $listed = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/webhooks/', $admin), 200, 'data')['data'];
        $this->assertCount(1, $listed);
        $json = json_encode($listed, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($internalId, $json);
        $this->assertStringNotContainsString($created['secret'], $json);
        $this->assertStringNotContainsString($originalCiphertext, $json);
    }

    public function testMixedPublicAndPrivateDnsAnswersAreRejectedWithoutChangingStoredConfiguration(): void
    {
        $admin = $this->createAdminUser();
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/webhooks/', $admin, [
            'url' => 'https://mixed.baander.app/hook',
        ]), 422);
        $this->assertSame([], $this->entityManager->getRepository(WebhookEntity::class)->findAll());

        $created = $this->createWebhook($admin, 'https://baander.app/hook');
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/webhooks/' . $created['publicId'], $admin, [
            'url' => 'https://mixed.baander.app/hook',
            'category_filter' => ['security'],
        ]), 422);

        $stored = $this->storedWebhook($created['publicId']);
        $this->assertSame('https://baander.app/hook', $stored->getUrl());
        $this->assertNull($stored->getCategoryFilter());
    }

    public function testInvalidCategoryFiltersAreRejectedWithoutChangingStoredConfiguration(): void
    {
        $admin = $this->createAdminUser();
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/webhooks/', $admin, [
            'url' => 'https://baander.app/hook',
            'category_filter' => ['unknown'],
        ]), 422);
        $this->assertSame([], $this->entityManager->getRepository(WebhookEntity::class)->findAll());

        $created = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/webhooks/', $admin, [
            'url' => 'https://baander.app/hook',
            'category_filter' => ['security'],
        ]), 201, 'data')['data'];
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/webhooks/' . $created['publicId'], $admin, [
            'url' => 'https://new.baander.app/hook',
            'category_filter' => ['key' => 'security'],
        ]), 422);

        $stored = $this->storedWebhook($created['publicId']);
        $this->assertSame('https://baander.app/hook', $stored->getUrl());
        $this->assertSame(['security'], $stored->getCategoryFilter());
    }

    public function testSecretRotationRequiresAuthentication(): void
    {
        $this->assertJsonResponse($this->anonymousRequest('POST', '/api/webhooks/' . (new PublicId())->toString() . '/rotate-secret'), 401);
    }

    public function testSecretRotationRequiresAdminRole(): void
    {
        $admin = $this->createAdminUser();
        $created = $this->createWebhook($admin, 'https://baander.app/hook');
        $originalCiphertext = $this->storedWebhook($created['publicId'])->getEncryptedSecret();
        $user = $this->createTestUser();

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/webhooks/' . $created['publicId'] . '/rotate-secret', $user), 403);

        $this->assertSame($originalCiphertext, $this->storedWebhook($created['publicId'])->getEncryptedSecret());
    }

    public function testAdminRotatesTheStoredEncryptedSecretAndListDoesNotExposeIt(): void
    {
        $admin = $this->createAdminUser();
        $created = $this->createWebhook($admin, 'https://baander.app/hook');
        $originalCiphertext = $this->storedWebhook($created['publicId'])->getEncryptedSecret();
        $rotated = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/webhooks/' . $created['publicId'] . '/rotate-secret', $admin), 200, 'data')['data'];

        $this->assertSame($created['publicId'], $rotated['publicId']);
        $this->assertSame(2, $rotated['signing_version']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $rotated['secret']);
        $this->assertNotSame($created['secret'], $rotated['secret']);
        $stored = $this->storedWebhook($created['publicId']);
        $this->assertSame(2, $stored->getSigningVersion());
        $ciphertext = $stored->getEncryptedSecret();
        $this->assertNotSame($originalCiphertext, $ciphertext);
        $this->assertNotSame($rotated['secret'], $ciphertext);
        $secrets = static::getContainer()->get(WebhookSecretPortInterface::class);
        $this->assertSame($rotated['secret'], $secrets->decrypt($ciphertext));

        $listed = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/webhooks/', $admin), 200, 'data')['data'];
        $this->assertCount(1, $listed);
        $this->assertArrayNotHasKey('secret', $listed[0]);
        $this->assertArrayNotHasKey('secret_hash', $listed[0]);
        $this->assertArrayNotHasKey('encrypted_secret', $listed[0]);
    }

    public function testFreshSchemaAndGeneratedMappingRequireOnlyEncryptedSecrets(): void
    {
        $metadata = $this->entityManager->getClassMetadata(WebhookEntity::class);
        $sql = (new SchemaTool($this->entityManager))->getCreateSchemaSql([$metadata]);
        $ddl = implode("\n", $sql);
        $this->assertStringContainsString('encrypted_secret TEXT NOT NULL', $ddl);
        $this->assertStringNotContainsString('secret_hash', $ddl);
        $this->assertStringNotContainsString('signing_version', $ddl);

        $columns = $this->entityManager->getConnection()->createSchemaManager()->listTableColumns('webhooks');
        $this->assertTrue($columns['encrypted_secret']->getNotnull());
        $this->assertArrayNotHasKey('secret_hash', $columns);
        $this->assertArrayNotHasKey('signing_version', $columns);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /** @return array<string, mixed> the `data` payload of the 201 response */
    private function createWebhook(User $admin, string $url): array
    {
        return $this->assertJsonResponse(
            $this->authenticatedRequest('POST', '/api/webhooks/', $admin, ['url' => $url]),
            201,
            'data',
        )['data'];
    }

    private function storedWebhook(string $id): WebhookEntity
    {
        $webhook = $this->entityManager->getRepository(WebhookEntity::class)->findOneBy(['publicId' => PublicId::fromString($id)]);
        $this->assertInstanceOf(WebhookEntity::class, $webhook);
        $this->entityManager->refresh($webhook);

        return $webhook;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Functional tests for player-preferences management.
 *
 * Covers PlayerPreferencesController:
 *   GET    /api/user/player-preferences/          get (204 when absent)
 *   PUT    /api/user/player-preferences/          save (versioned)
 *   GET    /api/user/player-preferences/history   version history
 *   POST   /api/user/player-preferences/rollback  restore a previous version
 *
 * Saves require the current persisted version and reject stale writes without adding history.
 */
final class PlayerPreferencesControllerTest extends TestCase
{
    // ---------------------------------------------------------------
    // GET /
    // ---------------------------------------------------------------

    public function testIndexRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('GET', '/api/user/player-preferences/');

        $this->assertJsonResponse($response, 401);
    }

    public function testIndexReturnsNoContentWhenAbsent(): void
    {
        $user = $this->createTestUser();

        $response = $this->authenticatedRequest('GET', '/api/user/player-preferences/', $user);

        $this->assertNoContentResponse($response);
    }

    public function testIndexReturnsSavedPreferences(): void
    {
        $user = $this->createTestUser();
        $payload = $this->validPayload(0.8, 'off');

        $this->savePreferences($user, $payload, 0);

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/player-preferences/', $user),
            200,
            'data',
        );

        $this->assertEquals($payload, $data['data']['payload']);
        $this->assertSame(1, $data['data']['version']);
    }

    // ---------------------------------------------------------------
    // PUT /
    // ---------------------------------------------------------------

    public function testSaveRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('PUT', '/api/user/player-preferences/', [
            'payload' => ['volume' => 50],
            'version' => 0,
        ]);

        $this->assertJsonResponse($response, 401);
    }

    public function testSaveCreatesPreferencesWithVersionOne(): void
    {
        $user = $this->createTestUser();
        $payload = $this->validPayload(0.5, 'all');

        $data = $this->assertJsonResponse($this->savePreferences($user, $payload, 0), 200, 'data');

        $this->assertEquals($payload, $data['data']['payload']);
        $this->assertSame(1, $data['data']['version']);
    }

    public function testSaveIncrementsVersion(): void
    {
        $user = $this->createTestUser();

        $first = $this->assertJsonResponse($this->savePreferences($user, $this->validPayload(0.5), 0), 200, 'data');
        $this->assertSame(1, $first['data']['version']);

        $second = $this->assertJsonResponse($this->savePreferences($user, $this->validPayload(0.8), 1), 200, 'data');
        $this->assertSame(2, $second['data']['version']);
    }

    public function testSaveRejectsStaleVersionWithoutChangingPayloadOrHistory(): void
    {
        $user = $this->createTestUser();

        $this->savePreferences($user, $this->validPayload(0.5), 0);
        $stale = $this->savePreferences($user, $this->validPayload(0.8), 0);

        $conflict = $this->assertJsonResponse($stale, 409);
        $this->assertSame(1, $conflict['error']['details']['currentVersion']);
        $saved = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/player-preferences/', $user), 200, 'data');
        $this->assertEquals($this->validPayload(0.5), $saved['data']['payload']);
        $this->assertSame(1, $saved['data']['version']);
        $history = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/player-preferences/history', $user), 200, 'data');
        $this->assertCount(1, $history['data']['history']);
        $retry = $this->assertJsonResponse($this->savePreferences($user, $this->validPayload(0.5), 1), 200, 'data');
        $this->assertSame(2, $retry['data']['version']);
    }

    public function testSaveRejectsNonzeroVersionWhenAbsent(): void
    {
        $user = $this->createTestUser();
        $conflict = $this->assertJsonResponse($this->savePreferences($user, $this->validPayload(0.5), 3), 409);
        $this->assertSame(0, $conflict['error']['details']['currentVersion']);
        $this->assertNoContentResponse($this->authenticatedRequest('GET', '/api/user/player-preferences/', $user));
    }

    public function testSaveRejectsStalePositiveAndFutureVersions(): void
    {
        $user = $this->createTestUser();
        $this->assertJsonResponse($this->savePreferences($user, $this->validPayload(0.5), 0), 200);
        $this->assertJsonResponse($this->savePreferences($user, $this->validPayload(0.5), 1), 200);
        foreach ([1, 9] as $expectedVersion) {
            $conflict = $this->assertJsonResponse($this->savePreferences($user, $this->validPayload(0.5), $expectedVersion), 409);
            $this->assertSame(2, $conflict['error']['details']['currentVersion']);
        }
    }

    public function testSaveWithNegativeVersionFailsValidation(): void
    {
        $user = $this->createTestUser();

        $response = $this->savePreferences($user, $this->validPayload(0.5), -1);

        $this->assertJsonResponse($response, 422);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidNumbers(): iterable
    {
        foreach (['volume' => [0, 1], 'crossfadeDuration' => [0, 12], 'replayGainPreAmp' => [-15, 15]] as $field => [$min, $max]) {
            foreach ([
                'numeric string' => '0.5',
                'integer string' => '0',
                'true' => true,
                'false' => false,
                'null' => null,
                'array' => [0.5],
                'object' => (object) ['value' => 0.5],
                'below minimum' => $min - 0.1,
                'above maximum' => $max + 0.1,
            ] as $case => $value) {
                yield $field . ' ' . $case => [$field, $value];
            }
        }
    }

    #[DataProvider('invalidNumbers')]
    public function testSaveRejectsInvalidNumberWithoutChangingPayloadVersionOrHistory(string $field, mixed $value): void
    {
        $user = $this->createTestUser();
        $payload = $this->validPayload();
        $this->assertJsonResponse($this->savePreferences($user, $payload, 0), 200);
        $savedBefore = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/player-preferences/', $user),
            200,
            'data',
        );
        $historyBefore = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/player-preferences/history', $user),
            200,
            'data',
        );
        $invalidPayload = $payload;
        $invalidPayload[$field] = $value;

        $this->assertJsonResponse($this->savePreferences($user, $invalidPayload, 1), 422);

        $saved = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/player-preferences/', $user),
            200,
            'data',
        );
        $this->assertSame($savedBefore['data'], $saved['data']);
        $this->assertSame(1, $saved['data']['version']);
        $historyAfter = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/player-preferences/history', $user),
            200,
            'data',
        );
        $this->assertSame($historyBefore['data']['history'], $historyAfter['data']['history']);
    }

    /** @return iterable<string, array{string, int|float}> */
    public static function validNumbers(): iterable
    {
        foreach (['volume' => [0, 1], 'crossfadeDuration' => [0, 12], 'replayGainPreAmp' => [-15, 15]] as $field => [$min, $max]) {
            foreach ([
                'minimum integer' => $min,
                'maximum integer' => $max,
                'minimum float' => (float) $min,
                'maximum float' => (float) $max,
                'fractional number' => 0.5,
            ] as $case => $value) {
                yield $field . ' ' . $case => [$field, $value];
            }
        }
    }

    #[DataProvider('validNumbers')]
    public function testSaveAcceptsNumbersAndInclusiveBoundaries(string $field, int|float $value): void
    {
        $user = $this->createTestUser();
        $payload = $this->validPayload();
        $payload[$field] = $value;

        $data = $this->assertJsonResponse($this->savePreferences($user, $payload, 0), 200, 'data');

        $this->assertEquals($payload, $data['data']['payload']);
        $this->assertSame(1, $data['data']['version']);
    }

    // ---------------------------------------------------------------
    // GET /history
    // ---------------------------------------------------------------

    public function testHistoryRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('GET', '/api/user/player-preferences/history');

        $this->assertJsonResponse($response, 401);
    }

    public function testHistoryReturnsSnapshotsForEachSave(): void
    {
        $user = $this->createTestUser();

        $this->savePreferences($user, $this->validPayload(0.5), 0);
        $this->savePreferences($user, $this->validPayload(0.8), 1);

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/player-preferences/history', $user),
            200,
            'data',
        );

        $this->assertGreaterThanOrEqual(2, count($data['data']['history']));
    }

    // ---------------------------------------------------------------
    // POST /rollback
    // ---------------------------------------------------------------

    public function testRollbackRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('POST', '/api/user/player-preferences/rollback', ['version' => 1]);

        $this->assertJsonResponse($response, 401);
    }

    public function testRollbackRestoresPreviousVersionPayload(): void
    {
        $user = $this->createTestUser();
        $firstPayload = $this->validPayload(0.5);
        $secondPayload = $this->validPayload(0.8);

        $this->savePreferences($user, $firstPayload, 0);   // version 1
        $this->savePreferences($user, $secondPayload, 1);  // version 2

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', '/api/user/player-preferences/rollback', $user, ['version' => 1]),
            200,
            'data',
        );

        $this->assertEquals($firstPayload, $data['data']['payload'], 'Rollback must restore the version-1 payload.');
        $this->assertSame(3, $data['data']['version']);
    }

    public function testRollbackWithVersionBelowOneFailsValidation(): void
    {
        $user = $this->createTestUser();

        $response = $this->authenticatedRequest('POST', '/api/user/player-preferences/rollback', $user, ['version' => 0]);

        $this->assertJsonResponse($response, 422);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /** @return array{shuffle: bool, repeat: string, volume: float, muted: bool, crossfadeEnabled: bool, crossfadeDuration: float, replayGainEnabled: bool, replayGainMode: string, replayGainPreAmp: float} */
    private function validPayload(float $volume = 0.8, string $repeat = 'off'): array
    {
        return [
            'shuffle' => false,
            'repeat' => $repeat,
            'volume' => $volume,
            'muted' => false,
            'crossfadeEnabled' => false,
            'crossfadeDuration' => 5.5,
            'replayGainEnabled' => false,
            'replayGainMode' => 'track',
            'replayGainPreAmp' => 0.5,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function savePreferences(User $user, array $payload, int $version): Response
    {
        $this->client->request('PUT', '/api/user/player-preferences/', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BAANDER_TEST_USER_ID' => $user->getId()->toString(),
        ], json_encode([
            'payload' => $payload,
            'version' => $version,
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        return $this->client->getResponse();
    }
}

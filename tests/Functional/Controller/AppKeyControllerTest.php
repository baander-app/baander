<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Application\Command\AppKey\CreateAppKeyCommand;
use App\Auth\Application\CommandHandler\AppKey\CreateAppKeyHandler;
use App\Auth\Domain\Model\AppKey;
use App\Auth\Domain\Model\User;
use App\Auth\Infrastructure\Doctrine\Entity\AppKeyEntity;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class AppKeyControllerTest extends TestCase
{
    private const string URI = '/api/user/app-keys';
    private const string PASSWORD = 'password123';

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser('listener@baander.app', password: self::PASSWORD);
    }

    public function testAKeyIsShownOnceAndThenListedWithoutItsSecret(): void
    {
        $response = $this->make($this->member, ' Phone ');
        $created = $this->assertJsonResponse($response, 201, 'data')['data'];

        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame(['publicId', 'name', 'key', 'createdAt'], array_keys($created));
        self::assertSame('Phone', $created['name']);
        self::assertSame([[
            'publicId' => $created['publicId'],
            'name' => 'Phone',
            'createdAt' => $created['createdAt'],
            'lastUsedAt' => null,
        ]], $this->listed($this->member));
        $stored = $this->entityManager->getRepository(AppKeyEntity::class)->findAll();
        self::assertCount(1, $stored);
        self::assertStringNotContainsString($created['key'], serialize($stored[0]));
    }

    public function testAMusicAppSignsInWithTheKeyInEachModeUntilItIsRevoked(): void
    {
        ['publicId' => $id, 'key' => $key] = $this->made($this->member, 'Phone');
        $signIns = [
            'apiKey=' . $key,
            'u=listener@baander.app&p=' . $key,
            'u=listener@baander.app&p=enc:' . bin2hex($key),
            'u=listener@baander.app&s=c19b2d&t=' . md5($key . 'c19b2d'),
        ];

        foreach ($signIns as $signIn) {
            self::assertSame('listener@baander.app', $this->subsonic('tokenInfo', $signIn)['tokenInfo']['username'] ?? null, $signIn);
        }
        self::assertIsString($this->listed($this->member)[0]['lastUsedAt']);

        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', self::URI . '/' . $id, $this->member));
        self::assertSame([], $this->listed($this->member));
        self::assertSame(
            [44, 40, 40, 40],
            array_map(fn (string $signIn): int => $this->subsonic('ping', $signIn)['error']['code'], $signIns),
        );
    }

    public function testTheTimeOfLastUseFollowsAnHourBehindAtMost(): void
    {
        $key = $this->made($this->member, 'Phone')['key'];
        $lastUse = function (string $storedAs) use ($key): string {
            $this->entityManager
                ->createQuery('UPDATE ' . AppKeyEntity::class . ' k SET k.lastUsedAt = :at')
                ->setParameter('at', new \DateTimeImmutable($storedAs), 'datetime_immutable')
                ->execute();
            $this->entityManager->clear();
            $this->subsonic('ping', 'apiKey=' . $key);

            return (string) $this->listed($this->member)[0]['lastUsedAt'];
        };

        self::assertLessThan(new \DateTimeImmutable('-10 minutes'), new \DateTimeImmutable($lastUse('-50 minutes')));
        self::assertGreaterThan(new \DateTimeImmutable('-10 minutes'), new \DateTimeImmutable($lastUse('-70 minutes')));
    }

    public function testAKeyOpensNothingButTheSubsonicApi(): void
    {
        $key = $this->made($this->member, 'Phone')['key'];

        $this->client->request('GET', '/api/auth/me', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $key]);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        $login = $this->anonymousRequest('POST', '/api/auth/login', ['email' => 'listener@baander.app', 'password' => $key]);
        self::assertNotSame(200, $login->getStatusCode());
    }

    public function testAnotherMembersKeyIsNeitherListedNorRevocable(): void
    {
        $other = $this->createTestUser('other@baander.app', password: self::PASSWORD);
        $made = $this->made($other, 'Tablet');

        self::assertSame([], $this->listed($this->member));
        $refusal = $this->authenticatedRequest('DELETE', self::URI . '/' . $made['publicId'], $this->member);
        self::assertSame(404, $refusal->getStatusCode());
        self::assertSame('ok', $this->subsonic('ping', 'apiKey=' . $made['key'])['status']);
    }

    /** @return iterable<string, array{array<string, mixed>, int, string|null}> */
    public static function refusals(): iterable
    {
        yield 'a wrong password' => [['name' => 'Phone', 'currentPassword' => 'not-the-password'], 422, 'step_up_failed'];
        yield 'no password' => [['name' => 'Phone'], 422, null];
        yield 'a blank name' => [['name' => ' ', 'currentPassword' => self::PASSWORD], 422, null];
        yield 'a name that is too long' => [['name' => str_repeat('a', CreateAppKeyCommand::NAME_LENGTH + 1), 'currentPassword' => self::PASSWORD], 422, null];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('refusals')]
    public function testARefusedRequestMakesNoKey(array $payload, int $status, ?string $reason): void
    {
        $error = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $this->member, $payload), $status, 'error');

        if ($reason !== null) {
            self::assertSame($reason, $error['error']['details']['reason'] ?? null);
        }
        self::assertSame([], $this->listed($this->member));
    }

    public function testAnUnverifiedAddressMakesNoKey(): void
    {
        $user = $this->createTestUser('unverified@baander.app', password: self::PASSWORD, verified: false);

        $error = $this->assertJsonResponse($this->make($user, 'Phone'), 403, 'error');
        self::assertSame('email_unverified', $error['error']['details']['reason'] ?? null);
    }

    public function testAMemberWithAsManyKeysAsAllowedIsToldToRevokeOne(): void
    {
        for ($number = 1; $number <= CreateAppKeyHandler::KEYS_PER_USER; ++$number) {
            $this->entityManager->persist(new AppKeyEntity(
                AppKey::create($this->member->getId(), "App {$number}", "hash-{$number}", 'sealed', new \DateTimeImmutable("2026-12-01 12:{$number}:00")),
            ));
        }
        $this->entityManager->flush();

        $error = $this->assertJsonResponse($this->make($this->member, 'One more'), 409, 'error');
        self::assertSame(['app_key_limit', 20], [$error['error']['details']['reason'] ?? null, $error['error']['details']['limit'] ?? null]);
        self::assertSame('App 20', $this->listed($this->member)[0]['name']);
    }

    private function make(User $user, string $name): Response
    {
        return $this->authenticatedRequest('POST', self::URI, $user, ['name' => $name, 'currentPassword' => self::PASSWORD]);
    }

    /** @return array{publicId: string, name: string, key: string, createdAt: string} */
    private function made(User $user, string $name): array
    {
        return $this->assertJsonResponse($this->make($user, $name), 201, 'data')['data'];
    }

    /** @return list<array{publicId: string, name: string, createdAt: string, lastUsedAt: string|null}> */
    private function listed(User $user): array
    {
        // Every request of a test shares this entity manager; the time of last use is a DQL statement.
        $this->entityManager->clear();

        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI, $user), 200, 'data')['data'];
    }

    /** @return array<string, mixed> */
    private function subsonic(string $method, string $signIn): array
    {
        $response = $this->anonymousRequest('GET', "/rest/{$method}?f=json&{$signIn}");

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['subsonic-response'];
    }
}

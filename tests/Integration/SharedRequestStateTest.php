<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use App\Tests\Fixtures\Swoole\OverlappingRequestsKernel;
use App\Tests\Fixtures\Swoole\RememberedMember;
use App\Tests\Fixtures\Transcode\WebWorkerWithTwoConnections;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * No request of a web worker may leave its own state in an object that the others use, because another request runs
 * wherever it waits. Every read route without a parameter and some writes run through the production container; before
 * their statements the shared objects must look as they do at rest (shared-request-state.php).
 */
final class SharedRequestStateTest extends TestCase
{
    /** @use WebWorkerWithTwoConnections<OverlappingRequestsKernel> */
    use WebWorkerWithTwoConnections {
        tearDown as private closeWebWorker;
    }

    private UserEntity $otherMember;

    /** What may differ, by the start of its name: nothing here belongs to one request. */
    private const array SHARED_ON_PURPOSE = [
        'ArrayObject::default' => 'the time at which a connection is idle for too long, which Symfony sets whenever one is opened',
        'App\Shared\Infrastructure\Redis\RedisClientFactory::idle' => 'the connections that nobody uses at the moment',
        'App\Shared\Infrastructure\OpenTelemetry\HttpSpanCapturePolicy::' => 'the worker looks a setting up every five seconds',
        'App\Tests\Fixtures\Swoole\StatementObserver::' => 'the observer of this test',
        'Doctrine\Deprecations\Deprecation::$triggeredDeprecations' => 'a count for the whole process',
        'Doctrine\Instantiator\Instantiator::' => 'a cache by class',
        'Symfony\Component\Cache\Adapter\PhpFilesAdapter::$valuesCache' => 'a cache by file',
        'Symfony\Component\HttpFoundation\IpUtils::$checkedIps' => 'a cache by address',
        'Symfony\Component\HttpFoundation\Request::$formats' => 'a fixed table, built on first use',
        'Symfony\Component\Uid\UuidV7::' => 'the generator counts up for the whole process',
        'Symfony\Polyfill\DeepClone\DeepClone::' => 'a cache by class',
    ];

    protected function tearDown(): void
    {
        if (isset($this->otherMember)) {
            $this->manager->getConnection()->executeStatement('DELETE FROM users WHERE id = ?', [$this->otherMember->getId()->toString()]);
        }
        $this->closeWebWorker();
    }

    private function kernel(string $directory, string $databaseUrl): OverlappingRequestsKernel
    {
        return new OverlappingRequestsKernel($directory, $databaseUrl);
    }

    public function testNoRequestLeavesItsStateInAnObjectThatOthersUse(): void
    {
        $seen = $this->observe('pooled', [...$this->writes(), ...$this->reads()]);

        self::assertGreaterThan(1000, $seen['objects']);
        $answered = array_filter($seen['statuses'], static fn (int $status): bool => $status < 300);
        self::assertGreaterThan(100, count($answered), json_encode($seen['statuses'], JSON_THROW_ON_ERROR));
        $unexpected = array_filter(
            $seen['changed'],
            static fn (string $property): bool => !array_any(array_keys(self::SHARED_ON_PURPOSE), static fn (string $start): bool => str_starts_with($property, $start)),
            ARRAY_FILTER_USE_KEY,
        );
        self::assertSame([], $unexpected, 'the requests that changed a shared value, by property');
        self::assertSame([], $seen['leftBehind'], 'the requests after which a shared object knew their member, by property');
    }

    public function testASharedTokenStorageAndARememberedMemberAreFound(): void
    {
        $seen = $this->observe('shared', [['GET', '/api/playlists/', null]]);

        $answer = json_encode($seen, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage::token', $seen['changed'], $answer);
        self::assertArrayHasKey(RememberedMember::class . '::latest', $seen['changed'], $answer);
        self::assertArrayHasKey(RememberedMember::class . '::first', $seen['leftBehind'], $answer);
    }

    /** @return list<array{string, string, array<string, mixed>|null}> */
    private function writes(): array
    {
        return [
            ['POST', '/api/playlists/', ['name' => 'Aften', 'description' => null, 'isPublic' => false]],
            ['PUT', '/api/auth/me', ['name' => 'Ghita Nørby']],
            ['PUT', '/api/notifications/preferences/', ['preferences' => [['category' => 'security', 'channel' => 'email', 'enabled' => true]]]],
            ['POST', '/api/party/rooms', ['name' => 'Fest']],
        ];
    }

    /** @return list<array{string, string, null}> */
    private function reads(): array
    {
        $reads = [];
        foreach ($this->service('test.router', RouterInterface::class)->getRouteCollection() as $route) {
            $path = $route->getPath();
            // The API's description is built from every class of the application, which takes seconds.
            if (in_array('GET', $route->getMethods(), true) && str_starts_with($path, '/api/') && !str_contains($path, '{') && $path !== '/api/doc.json') {
                $reads[] = ['GET', $path, null];
            }
        }

        return $reads;
    }

    /**
     * @param list<array{string, string, array<string, mixed>|null}> $requests
     * @return array{objects: int, statuses: array<string, int>, changed: array<string, list<string>>, leftBehind: array<string, list<string>>}
     */
    private function observe(string $variant, array $requests): array
    {
        $this->openLibrary(LibraryType::Music);
        $this->otherMember = new UserEntity(new PublicId(), 'Ove Sprogøe', 'member-' . bin2hex(random_bytes(8)) . '@baander.app', 'test-only-unused-password');
        $this->otherMember->markEmailAsVerified();
        $this->manager->persist($this->otherMember);
        $members = [];
        foreach ([$this->member, $this->otherMember] as $member) {
            $member->setRoles(['ROLE_USER', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN']);
            $this->manager->flush();
            [$key, $token] = $this->signIn($member);
            $members[] = ['key' => $key, 'token' => $token, 'traces' => [$member->getId()->toString(), $member->getPublicId()->toString(), $member->getEmail(), $token]];
        }
        file_put_contents($this->directory . '/members.json', json_encode($members, JSON_THROW_ON_ERROR));
        file_put_contents($this->directory . '/requests.json', json_encode($requests, JSON_THROW_ON_ERROR));
        $probe = CoroutineProbe::create([dirname(__DIR__) . '/Fixtures/Swoole/shared-request-state.php', $this->directory, $variant]);
        $probe->setEnv([...$probe->getEnv(), 'CONVERT_STORAGE_PATH' => $this->directory . '/storage']);
        $probe->setTimeout(300);
        $probe->run();
        self::assertTrue($probe->isSuccessful(), $probe->getOutput() . $probe->getErrorOutput());

        return json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}

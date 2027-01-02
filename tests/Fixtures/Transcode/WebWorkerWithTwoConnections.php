<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\Auth\AccessTokenTestKey;
use App\Tests\Fixtures\Auth\FirstPartyOAuthClient;
use App\Tests\Fixtures\Auth\ProductionOAuthKernel;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\Shared\CommittedRows;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use App\Tests\Fixtures\Swoole\YieldingQueries;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Requests of one member that overlap through the production firewall and the service pools of a web worker
 * with two database connections, over PostgreSQL and Redis. They run in a child process, which sends them
 * with CoroutineRequests.
 *
 * @template K of ProductionOAuthKernel
 */
trait WebWorkerWithTwoConnections
{
    private string $directory;
    /** @var K */
    private ProductionOAuthKernel $kernel;
    private EntityManagerInterface $manager;
    private CommittedRows $committedRows;
    private UserEntity $member;
    private Library $library;
    private AccessTokenTestKey $tokenKey;
    private bool $queriesYield = false;

    /** @return K */
    abstract private function kernel(string $directory, string $databaseUrl): ProductionOAuthKernel;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Disposable PostgreSQL and Redis services are required.');
        }
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/baander-web-worker-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/library', 0700, true);
        mkdir($this->directory . '/storage', 0700);
        $this->tokenKey = AccessTokenTestKey::create($this->directory);
        $this->kernel = $this->kernel($this->directory, $url);
        $this->kernel->boot();
        $this->manager = $this->service('oauth.acceptance.entity_manager', EntityManagerInterface::class);
        $this->committedRows = CommittedRows::watch($this->manager->getConnection());
    }

    protected function tearDown(): void
    {
        if (isset($this->library)) {
            $this->manager->getConnection()->executeStatement('DELETE FROM libraries WHERE id = ?', [$this->library->getId()->toString()]);
        }
        if (isset($this->member)) {
            $this->manager->getConnection()->executeStatement('DELETE FROM users WHERE id = ?', [$this->member->getId()->toString()]);
        }
        try {
            if (isset($this->committedRows)) {
                $this->committedRows->end();
            }
        } finally {
            if (isset($this->kernel)) {
                $this->kernel->shutdown();
            }
            if (isset($this->directory)) {
                new Filesystem()->remove($this->directory);
            }
        }
    }

    /**
     * Runs a script beside this trait with the kernel's directory, the path of the member's DPoP key, an access token
     * bound to it, and the arguments.
     *
     * @return array<string, array{status: int, type: ?string, seconds: float, reason: ?string, bytes: int}> the answers by path
     */
    private function answers(string $script, string ...$arguments): array
    {
        [$keyPath, $token] = $this->signIn();
        $probe = CoroutineProbe::create([dirname(__DIR__, 2) . '/Fixtures/Transcode/' . $script, $this->directory, $keyPath, $token, ...array_values($arguments)]);
        $probe->setEnv([
            ...$probe->getEnv(),
            'BAANDER_DEPLOYMENT_PROFILE' => new DeploymentProfile(doctrinePoolSlots: 2)->toJson(),
            'CONVERT_STORAGE_PATH' => $this->directory . '/storage',
        ]);
        if ($this->queriesYield) {
            YieldingQueries::demandOf($probe);
        }
        $probe->setTimeout(300);
        $probe->run();
        self::assertTrue($probe->isSuccessful(), $probe->getOutput() . $probe->getErrorOutput());

        return json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array{string, string} the path of the member's DPoP key, and an access token bound to it */
    private function signIn(?UserEntity $member = null): array
    {
        $member ??= $this->member;
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $pem));
        $path = $this->directory . '/dpop-' . $member->getPublicId()->toString() . '.pem';
        file_put_contents($path, $pem);
        $token = FirstPartyOAuthClient::accessToken($this->kernel->getContainer(), $this->manager, $member, SignInGrant::Password, new SignedDpopProof($pem)->thumbprint());
        $this->manager->persist($token);
        $this->manager->flush();

        return [$path, $this->tokenKey->token($token)];
    }

    /** A library in the test's folder and a member who may open it. */
    private function openLibrary(LibraryType $type): void
    {
        $this->member = new UserEntity(new PublicId(), 'Member', 'member-' . bin2hex(random_bytes(8)) . '@baander.app', 'test-only-unused-password');
        $this->member->markEmailAsVerified();
        $this->manager->persist($this->member);
        $this->manager->flush();
        $this->library = Library::create('Library', new LibrarySlug('library-' . bin2hex(random_bytes(4))), new LibraryPath($this->directory . '/library'), $type, FilesystemType::Local);
        $this->service('test.' . LibraryRepositoryInterface::class, LibraryRepositoryInterface::class)->save($this->library);
        $this->service('test.' . LibraryAccessPortInterface::class, LibraryAccessPortInterface::class)
            ->grant(Uuid::fromString($this->member->getId()->toString()), $this->library->getId());
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $id, string $class): object
    {
        $service = $this->kernel->getContainer()->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}

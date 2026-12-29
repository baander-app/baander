<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Reading\Domain\Service\IssueNameParser;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueContents;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\Auth\AccessTokenTestKey;
use App\Tests\Fixtures\Auth\FirstPartyOAuthClient;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use App\Tests\Fixtures\Transcode\PageReadersKernel;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Requests that wait for a page, through the production firewall and the service pools of a web worker
 * with two database connections, over PostgreSQL and Redis. They run in a child process (page-readers.php).
 */
final class PagePictureWaitTest extends TestCase
{
    private const string HASH = '0123456789abcdef';

    private string $directory;
    private PageReadersKernel $kernel;
    private EntityManagerInterface $manager;
    private UserEntity $member;
    private Library $library;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Disposable PostgreSQL and Redis services are required.');
        }
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/baander-page-readers-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/library', 0700, true);
        mkdir($this->directory . '/storage', 0700);
        $this->kernel = new PageReadersKernel($this->directory, $url);
    }

    protected function tearDown(): void
    {
        if (isset($this->manager)) {
            $connection = $this->manager->getConnection();
            $connection->executeStatement('DELETE FROM page_picture_batches WHERE source_key = ?', [$this->pictureKey()]);
            $connection->executeStatement('DELETE FROM libraries WHERE id = ?', [$this->library->getId()->toString()]);
            $connection->executeStatement('DELETE FROM users WHERE id = ?', [$this->member->getId()->toString()]);
        }
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
        if (isset($this->directory)) {
            new Filesystem()->remove($this->directory);
        }
    }

    public function testMoreWaitingReadersThanConnectionsDoNotHoldUpAnotherRequestAndGetTheirPages(): void
    {
        $tokenKey = AccessTokenTestKey::create($this->directory);
        $this->kernel->boot();
        $this->manager = $this->service('oauth.acceptance.entity_manager', EntityManagerInterface::class);
        [$keyPath, $token] = $this->signIn($tokenKey);
        $issue = '/api/reading/issues/' . $this->issue()->getPublicId()->toString();

        $probe = CoroutineProbe::create([
            dirname(__DIR__, 2) . '/Fixtures/Transcode/page-readers.php',
            $this->directory,
            $keyPath,
            $token,
            basename($issue),
            $this->pictureKey(),
        ]);
        $probe->setEnv([
            ...$probe->getEnv(),
            'BAANDER_DEPLOYMENT_PROFILE' => new DeploymentProfile(doctrinePoolSlots: 2)->toJson(),
            'CONVERT_STORAGE_PATH' => $this->directory . '/storage',
        ]);
        $probe->setTimeout(90);
        $probe->run();

        self::assertTrue($probe->isSuccessful(), $probe->getOutput() . $probe->getErrorOutput());
        $answers = json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertLessThan(5.0, $answers['/api/auth/me']['seconds'], 'A page is waited for 20 seconds.');
        self::assertSame(200, $answers['/api/auth/me']['status']);
        foreach ([1, 9, 17, 25] as $page) {
            $answer = $answers[$issue . '/pages/' . $page];
            self::assertSame([200, 'image/jpeg'], [$answer['status'], $answer['type']]);
        }
        $failed = $answers[$issue . '/pages/33'];
        self::assertSame([502, 'page_not_drawn'], [$failed['status'], $failed['reason']]);
    }

    /** @return array{string, string} the path of the member's DPoP key, and an access token bound to it */
    private function signIn(AccessTokenTestKey $tokenKey): array
    {
        $this->member = new UserEntity(new PublicId(), 'Page reader', 'pages-' . bin2hex(random_bytes(8)) . '@baander.app', 'test-only-unused-password');
        $this->member->markEmailAsVerified();
        $this->manager->persist($this->member);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $pem));
        $path = $this->directory . '/dpop.pem';
        file_put_contents($path, $pem);
        $token = FirstPartyOAuthClient::accessToken($this->kernel->getContainer(), $this->manager, $this->member, SignInGrant::Password, new SignedDpopProof($pem)->thumbprint());
        $this->manager->persist($token);
        $this->manager->flush();

        return [$path, $tokenKey->token($token)];
    }

    private function issue(): Issue
    {
        $this->library = Library::create('Magazines', new LibrarySlug('magazines-' . bin2hex(random_bytes(4))), new LibraryPath($this->directory . '/library'), LibraryType::Publication, FilesystemType::Local);
        $this->service('test.' . LibraryRepositoryInterface::class, LibraryRepositoryInterface::class)->save($this->library);
        $this->service('test.' . LibraryAccessPortInterface::class, LibraryAccessPortInterface::class)
            ->grant(Uuid::fromString($this->member->getId()->toString()), $this->library->getId());
        $file = $this->directory . '/library/Sample.Weekly.Week.52.2026.pdf';
        file_put_contents($file, '%PDF');

        $publications = $this->service('test.' . PublicationRepositoryInterface::class, PublicationRepositoryInterface::class);
        $publication = Publication::create($this->library->getId(), 'sample weekly', 'Sample Weekly');
        $publications->add($publication);
        $issue = Issue::create($publication, new IssueNameParser()->parse(basename($file))->designation);
        $publications->addIssue($issue);
        $publications->addCopy(IssueCopy::create(
            issueId: $issue->getId(),
            libraryId: $this->library->getId(),
            path: $file,
            relativePath: basename($file),
            hash: self::HASH,
            size: 4,
            nameRead: true,
            contents: new IssueContents(CopyCondition::Readable, array_fill(0, 40, [595.0, 842.5])),
        ));
        $this->manager->getConnection()->insert('library_file_index', [
            'id' => Uuid::v7()->toString(),
            'library_id' => $this->library->getId()->toString(),
            'path' => $file,
            'hash' => self::HASH,
            'size' => 4,
            'extension' => 'pdf',
            'modified_at' => filemtime($file),
            'discovered_at' => '2026-12-29 12:00:00+00',
        ]);

        return $issue;
    }

    private function pictureKey(): string
    {
        return substr(hash('sha256', $this->library->getId()->toString() . ':' . self::HASH), 0, 16);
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

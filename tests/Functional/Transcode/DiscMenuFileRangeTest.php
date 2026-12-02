<?php

declare(strict_types=1);

namespace App\Tests\Functional\Transcode;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use App\Transcode\Infrastructure\Doctrine\DiscMenuSessionStore;
use App\Transcode\Infrastructure\Storage\DiscMenuFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Http\Response as SwooleResponse;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\ResponseProcessor;
use Symfony\Component\HttpFoundation\Response;

/**
 * A menu video or overlay is fetched with HTTP byte ranges, as a browser's media element does.
 * The prepared response must also hand the server's sendfile transport only the selected bytes.
 */
final class DiscMenuFileRangeTest extends TestCase
{
    private const string CONTENT = '0123456789';
    private const array FILES = ['presentation video' => 'presentations/1', 'overlay image' => 'overlays/1'];

    private User $member;
    private Uuid $player;
    private DiscMenuFiles $files;
    private Uuid $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->player = Uuid::v7();
        $this->files = new DiscMenuFiles((string) ($_SERVER['CONVERT_STORAGE_PATH'] ?? $_ENV['CONVERT_STORAGE_PATH']));
        $this->session = $this->openSession($this->member);
        $this->files->directory($this->session);
        file_put_contents($this->files->presentationPath($this->session, 1), self::CONTENT);
        file_put_contents($this->files->overlayPath($this->session, 1), self::CONTENT);
    }

    protected function tearDown(): void
    {
        if (isset($this->session)) {
            $this->files->remove($this->session);
        }
        parent::tearDown();
    }

    #[DataProvider('ranges')]
    public function testARangeSelectsTheBytesOfTheFile(string $file, ?string $range, int $status, ?string $contentRange, string $body): void
    {
        $response = $this->fetch($this->member, $file, $range === null ? [] : ['HTTP_RANGE' => $range]);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($contentRange, $response->headers->get('Content-Range'));
        self::assertSame($body, $this->client->getInternalResponse()->getContent());
        self::assertSame('bytes', $response->headers->get('Accept-Ranges'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    #[DataProvider('ranges')]
    public function testTheTransportSendsOnlyTheSelectedBytes(string $file, ?string $range, int $status, ?string $contentRange, string $body): void
    {
        $prepared = $this->fetch($this->member, $file, $range === null ? [] : ['HTTP_RANGE' => $range]);

        [$sentStatus, $headers, $sentBody] = $this->transmit($prepared);

        self::assertSame($status, $sentStatus);
        self::assertSame($body, $sentBody, 'The bytes the transport sends.');
        self::assertSame((string) strlen($body), $headers['content-length'] ?? null);
        self::assertSame($contentRange, $headers['content-range'] ?? null);
    }

    /** @return iterable<string, array{string, ?string, int, ?string, string}> */
    public static function ranges(): iterable
    {
        $cases = [
            'whole file' => [null, 200, null, self::CONTENT],
            'bounded range' => ['bytes=2-4', 206, 'bytes 2-4/10', '234'],
            'open-ended range' => ['bytes=7-', 206, 'bytes 7-9/10', '789'],
            'suffix range' => ['bytes=-3', 206, 'bytes 7-9/10', '789'],
            'range ending past the file' => ['bytes=6-99', 206, 'bytes 6-9/10', '6789'],
            'range starting past the file' => ['bytes=10-20', 416, 'bytes */10', ''],
            'reversed range, ignored' => ['bytes=4-2', 200, null, self::CONTENT],
            'several ranges, ignored' => ['bytes=0-1,4-5', 200, null, self::CONTENT],
            'other unit, ignored' => ['items=0-2', 200, null, self::CONTENT],
        ];
        foreach (self::FILES as $name => $file) {
            foreach ($cases as $case => $expected) {
                yield $name . ', ' . $case => [$file, ...$expected];
            }
        }
    }

    #[DataProvider('files')]
    public function testIfRangeAppliesTheRangeOnlyWhileTheFileIsUnchanged(string $file): void
    {
        $lastModified = $this->fetch($this->member, $file)->headers->get('Last-Modified');
        self::assertNotNull($lastModified);

        $current = $this->fetch($this->member, $file, ['HTTP_RANGE' => 'bytes=2-4', 'HTTP_IF_RANGE' => $lastModified]);
        self::assertSame(206, $current->getStatusCode());
        self::assertSame('234', $this->client->getInternalResponse()->getContent());

        $stale = gmdate('D, d M Y H:i:s', strtotime($lastModified) - 3600) . ' GMT';
        foreach ([$stale, '"an-entity-tag-the-route-never-issued"'] as $validator) {
            $changed = $this->fetch($this->member, $file, ['HTTP_RANGE' => 'bytes=2-4', 'HTTP_IF_RANGE' => $validator]);
            self::assertSame(200, $changed->getStatusCode(), $validator);
            self::assertSame(self::CONTENT, $this->client->getInternalResponse()->getContent(), $validator);
        }
    }

    #[DataProvider('files')]
    public function testARangeRequestForAnotherPlayersSessionIsNotFound(string $file): void
    {
        $stranger = $this->createTestUser();

        foreach ([$this->fetch($stranger, $file, ['HTTP_RANGE' => 'bytes=2-4']), $this->fetch($this->member, $file, ['HTTP_RANGE' => 'bytes=2-4'], Uuid::v7())] as $response) {
            self::assertSame(404, $response->getStatusCode());
            self::assertNull($response->headers->get('Content-Range'));
            self::assertStringNotContainsString('234', (string) $this->client->getInternalResponse()->getContent());
        }
        $unknown = $this->request($this->member, $this->path(Uuid::v7(), $file), ['HTTP_RANGE' => 'bytes=2-4']);
        self::assertSame(404, $unknown->getStatusCode());
        $missingFile = str_replace('/1', '/2', $file);
        $missing = $this->request($this->member, $this->path($this->session, $missingFile), ['HTTP_RANGE' => 'bytes=2-4']);
        self::assertSame(404, $missing->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function files(): iterable
    {
        foreach (self::FILES as $name => $file) {
            yield $name => [$file];
        }
    }

    /** @param array<string, string> $server */
    private function fetch(User $user, string $file, array $server = [], ?Uuid $player = null): Response
    {
        return $this->request($user, $this->path($this->session, $file, $player), $server);
    }

    /** A file route of the session as a player, by default the test's own. */
    private function path(Uuid $session, string $file, ?Uuid $player = null): string
    {
        return sprintf('/api/disc-menus/%s/%s?requestId=%s', $session->toString(), $file, ($player ?? $this->player)->toString());
    }

    /** @param array<string, string> $server */
    private function request(User $user, string $uri, array $server): Response
    {
        $this->client->request('GET', $uri, server: [BaanderHeader::TestUserId->serverKey() => $user->getId()->toString(), ...$server]);

        return $this->client->getResponse();
    }

    /**
     * Hands the prepared response to the server's response processor, as the Swoole request
     * handler does, and records what reaches the connection.
     *
     * @return array{?int, array<string, string>, ?string} status, headers by lower-case name, body bytes
     */
    private function transmit(Response $prepared): array
    {
        $status = null;
        $headers = [];
        $body = null;
        $connection = $this->createStub(SwooleResponse::class);
        $connection->method('status')->willReturnCallback(static function (int $code) use (&$status): bool {
            $status = $code;

            return true;
        });
        $connection->method('header')->willReturnCallback(static function (string $name, string $value) use (&$headers): bool {
            $headers[strtolower($name)] = $value;

            return true;
        });
        // Swoole sends from the offset to the end of the file when the length is zero.
        $connection->method('sendfile')->willReturnCallback(static function (string $path, int $offset = 0, int $length = 0) use (&$body): bool {
            $body = substr((string) file_get_contents($path), $offset, $length === 0 ? null : $length);

            return true;
        });
        $connection->method('end')->willReturnCallback(static function (?string $content = null) use (&$body): bool {
            $body = $content ?? '';

            return true;
        });
        $processor = self::getContainer()->get(ResponseProcessor::class);
        self::assertInstanceOf(ResponseProcessor::class, $processor);

        $processor->process($prepared, $connection);

        return [$status, $headers, $body];
    }

    /** A preparing session of the member's player; the file routes serve any session its player can read. */
    private function openSession(User $owner): Uuid
    {
        $video = new VideoEntity(new PublicId(), '/media/disc-menu-range/VIDEO_TS', bin2hex(random_bytes(16)));
        $this->entityManager->persist($video);
        $this->entityManager->flush();

        return new DiscMenuSessionStore($this->entityManager)->open(Uuid::v7(), $owner->getId(), $this->player, $video->getPublicId())->id;
    }
}

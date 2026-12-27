<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Application\Command\OAuth\IssueTokenCommand;
use App\Auth\Application\Command\User\SetUserPasswordCommand;
use App\Auth\Application\DTO\TokenResponseDTO;
use App\Auth\Application\Service\ClientRevoker;
use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Download\Application\Command\PurgeDownloadsCommand;
use App\Download\Application\CommandHandler\PurgeDownloadsHandler;
use App\Download\Application\Message\ComputeOriginalChecksum;
use App\Download\Application\MessageHandler\ComputeOriginalChecksumHandler;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use Closure;
use Doctrine\DBAL\Connection;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\OpenFile;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\SwooleBinaryFileResponse;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The transfer of a prepared download over its capability URL, and the device's confirmation of its
 * fetch. The URL is read with a real sign-in session: the test firewall's authenticator sets no
 * access token, so a request listener sets the attribute the production authenticator sets.
 */
final class DownloadTransferTest extends TestCase
{
    use DownloadSources;

    private const string FILE = 'a prepared download file';

    private Connection $connection;
    private OfflineDownloadRepositoryInterface $downloads;

    /** @var list<string> */
    private array $downloadDirectories = [];

    /** @var array<string, string> the access token ID each transfer URL was read with */
    private array $readBy = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->entityManager->getConnection();
        $this->downloads = self::getContainer()->get(OfflineDownloadRepositoryInterface::class);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->downloadDirectories);
        parent::tearDown();
    }

    public function testARangedTransferResumesAndIfRangeKeepsTheRangeOnlyForTheSameFile(): void
    {
        [$member, $download] = $this->readyConversion();
        $url = $this->transferUrl($member, $download, $this->signIn($member));
        $etag = '"' . hash('sha256', self::FILE) . '"';

        $whole = $this->transfer($url);
        $wholeBody = $this->body();
        $resumed = $this->transfer($url, ['HTTP_RANGE' => 'bytes=2-8']);
        $resumedBody = $this->body();
        $sameFile = $this->transfer($url, ['HTTP_RANGE' => 'bytes=2-', 'HTTP_IF_RANGE' => $etag]);
        $sameFileBody = $this->body();
        $otherFile = $this->transfer($url, ['HTTP_RANGE' => 'bytes=2-', 'HTTP_IF_RANGE' => '"' . str_repeat('0', 64) . '"']);
        $otherFileBody = $this->body();
        $outside = $this->transfer($url, ['HTTP_RANGE' => 'bytes=4096-']);

        self::assertSame([200, self::FILE], [$whole->getStatusCode(), $wholeBody]);
        self::assertSame([206, 'bytes 2-8/' . strlen(self::FILE), substr(self::FILE, 2, 7)], [$resumed->getStatusCode(), $resumed->headers->get('Content-Range'), $resumedBody]);
        self::assertSame([206, substr(self::FILE, 2)], [$sameFile->getStatusCode(), $sameFileBody]);
        self::assertSame([200, self::FILE], [$otherFile->getStatusCode(), $otherFileBody], 'A stale validator answers the whole file.');
        self::assertSame([416, 'bytes */' . strlen(self::FILE)], [$outside->getStatusCode(), $outside->headers->get('Content-Range')]);
    }

    public function testHeadAnswersTheTransfersHeadersWithoutTheFile(): void
    {
        [$member, $download, $video] = $this->readyConversion();
        $this->entitle($video, 'Amélie', 2001);
        $url = $this->transferUrl($member, $download, $this->signIn($member));

        $head = $this->transfer($url, method: 'HEAD');

        self::assertSame(200, $head->getStatusCode());
        self::assertSame('', $this->body());
        self::assertSame('bytes', $head->headers->get('Accept-Ranges'));
        self::assertSame('"' . hash('sha256', self::FILE) . '"', $head->headers->get('ETag'));
        self::assertSame('Mon, 14 Dec 2026 10:00:00 GMT', $head->headers->get('Last-Modified'));
        self::assertSame('sha-256=:' . base64_encode(hash('sha256', self::FILE, true)) . ':', $head->headers->get('Repr-Digest'));
        self::assertSame('video/mp4', $head->headers->get('Content-Type'));
        self::assertTrue($head->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($head->headers->hasCacheControlDirective('private'));
        self::assertSame((string) strlen(self::FILE), $head->headers->get('Content-Length'));
        self::assertSame('attachment; filename="Amelie (2001).mp4"; filename*=utf-8\'\'Am%C3%A9lie%20%282001%29.mp4', $head->headers->get('Content-Disposition'));
    }

    public function testATitleWithPathSeparatorsAndAPercentSignIsNamedSafely(): void
    {
        [$member, $download, $video] = $this->readyConversion();
        $this->entitle($video, 'AC/DC: 100% Live\\Loud', null);
        $url = $this->transferUrl($member, $download, $this->signIn($member));

        $head = $this->transfer($url, method: 'HEAD');

        self::assertSame(200, $head->getStatusCode());
        self::assertSame('attachment; filename="AC-DC: 100 Live-Loud.mp4"; filename*=utf-8\'\'AC-DC%3A%20100%25%20Live-Loud.mp4', $head->headers->get('Content-Disposition'));
    }

    public function testAWrongTokenOrOneOfAnEarlierTransferGenerationIsForbiddenAndAnEndedDownloadIsGone(): void
    {
        [$member, $download] = $this->readyConversion();
        $session = $this->signIn($member);
        $url = $this->transferUrl($member, $download, $session);
        $wrongToken = preg_replace('/token=[0-9a-f]{64}/', 'token=' . str_repeat('a', 64), $url);
        $unknown = preg_replace('#/api/downloads/[^/]+/#', '/api/downloads/' . new PublicId()->toString() . '/', $url);

        self::assertSame(403, $this->transfer((string) $wrongToken)->getStatusCode());
        self::assertSame(403, $this->transfer((string) $unknown)->getStatusCode());
        self::assertSame(403, $this->transfer('/api/downloads/' . $download . '/file')->getStatusCode(), 'A URL without its capability is refused like a wrong one.');
        $this->connection->executeStatement('UPDATE offline_downloads SET transfer_generation = transfer_generation + 1 WHERE public_id = ?', [$download]);
        self::assertSame(403, $this->transfer($url)->getStatusCode(), 'A new transfer generation revokes the earlier URL.');
        $current = $this->transferUrl($member, $download, $session);
        self::assertNotSame($url, $current);
        self::assertSame(200, $this->transfer($current)->getStatusCode());

        foreach (['expired', 'released', 'cancelled'] as $state) {
            $this->connection->executeStatement('UPDATE offline_downloads SET state = ?, reason = ? WHERE public_id = ?', [$state, $state === 'cancelled' ? 'member' : null, $download]);
            self::assertSame(410, $this->transfer($current)->getStatusCode(), $state);
        }
    }

    public function testTheUrlStopsWorkingWhenItsSessionEndsAndANewSessionReadsAWorkingOne(): void
    {
        [$member, $download] = $this->readyConversion();
        $client = $this->spaClient();
        $loggedOut = $this->transferUrl($member, $download, $this->signIn($member, $client));
        $revoked = $this->transferUrl($member, $download, $this->signIn($member, $revokedClient = $this->spaClient()));
        $passwordChanged = $this->transferUrl($member, $download, $this->signIn($member, $client));

        self::assertSame(200, $this->transfer($loggedOut)->getStatusCode());
        $this->logout($member, $this->sessionOf($loggedOut));
        self::assertSame(403, $this->transfer($loggedOut)->getStatusCode(), 'Logout ends the session.');
        self::assertSame(200, $this->transfer($revoked)->getStatusCode());
        self::getContainer()->get(ClientRevoker::class)->revoke($revokedClient);
        self::assertSame(403, $this->transfer($revoked)->getStatusCode(), 'Revoking the client ends its sessions.');
        self::assertSame(200, $this->transfer($passwordChanged)->getStatusCode());
        $this->bus()->dispatch(new SetUserPasswordCommand($member->getPublicId()->toString(), 'a-new-password-for-the-transfer'));
        self::assertSame(403, $this->transfer($passwordChanged)->getStatusCode(), 'A credential change ends every session.');

        $fresh = $this->transferUrl($member, $download, $this->signIn($member, $client));
        self::assertSame(200, $this->transfer($fresh)->getStatusCode(), 'The session signed in after the change reads a working URL.');
    }

    public function testARequestWithoutASignInSessionReadsNoTransferUrl(): void
    {
        [$member, $download] = $this->readyConversion();

        $shown = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/downloads/' . $download, $member), 200, 'data')['data'];

        self::assertSame('ready', $shown['state']);
        self::assertNull($shown['transferUrl']);
    }

    public function testATransferIsForbiddenOnceTheMemberLostTheLibraryUntilTheDownloadIsReleased(): void
    {
        [$member, $revoked, , $library] = $this->readyConversion();
        [, $deleted, $video] = $this->readyConversion($member);
        $session = $this->signIn($member);
        $revokedUrl = $this->transferUrl($member, $revoked, $session);
        $deletedUrl = $this->transferUrl($member, $deleted, $session);
        self::assertSame([206, 206], [$this->transfer($revokedUrl, ['HTTP_RANGE' => 'bytes=0-3'])->getStatusCode(), $this->transfer($deletedUrl, ['HTTP_RANGE' => 'bytes=0-3'])->getStatusCode()]);

        self::getContainer()->get(LibraryAccessPortInterface::class)->revoke($member->getId(), $library->getId());
        foreach (['DELETE FROM video_placements WHERE video_id = ?', 'DELETE FROM movie_video WHERE video_id = ?', 'DELETE FROM videos WHERE id = ?'] as $removal) {
            $this->connection->executeStatement($removal, [$video->getId()->toString()]);
        }

        self::assertSame([403, 403], [$this->transfer($revokedUrl, ['HTTP_RANGE' => 'bytes=4-'])->getStatusCode(), $this->transfer($deletedUrl, ['HTTP_RANGE' => 'bytes=4-'])->getStatusCode()]);
        self::assertSame(['ready', 'ready'], [$this->state($revoked), $this->state($deleted)], 'The transfer refuses; the download keeps its file until the purge revisits it.');
        self::getContainer()->get(PurgeDownloadsHandler::class)(new PurgeDownloadsCommand());
        self::assertSame(['released', 'released'], [$this->state($revoked), $this->state($deleted)], 'The purge releases a file whose owner lost the library or whose video is gone.');
        self::assertSame([410, 410], [$this->transfer($revokedUrl)->getStatusCode(), $this->transfer($deletedUrl)->getStatusCode()]);
    }

    public function testAnOriginalIsPreparedByItsChecksumAndStreamsTheLibraryFileUntilItChanges(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library, filename: 'film.mp4', containerFormat: 'mov,mp4,m4a,3gp,3g2,mj2');
        $this->entitle($video, 'Metropolis', 1927);
        $original = $this->add($member, $video, DownloadSelection::original());

        $this->checksum($original);

        $prepared = $this->downloads->findByPublicId($original);
        self::assertNotNull($prepared);
        $bytes = (string) file_get_contents($video->getPath());
        self::assertSame(['ready', hash('sha256', $bytes), strlen($bytes), 0], [$prepared->getDownloadState()->value, $prepared->getState()->sha256, $prepared->getState()->fileBytes, $prepared->getReservedBytes()]);
        $url = $this->transferUrl($member, $original->toString(), $this->signIn($member));
        $served = $this->transfer($url);
        self::assertSame([200, $bytes], [$served->getStatusCode(), $this->body()]);
        self::assertInstanceOf(SwooleBinaryFileResponse::class, $served);
        self::assertInstanceOf(OpenFile::class, $served->getFile(), 'A library file is sent from the descriptor that was checked.');
        self::assertStringStartsWith('attachment; filename="Metropolis (1927).mp4"', (string) $served->headers->get('Content-Disposition'));

        file_put_contents($video->getPath(), 'appended', FILE_APPEND);
        $changed = $this->transfer($url);

        self::assertSame(409, $changed->getStatusCode());
        self::assertSame('source_changed', json_decode((string) $changed->getContent(), true)['error']['details']['reason'] ?? null);
    }

    public function testAnOriginalWhoseFileChangedOrWentFailsItsChecksum(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $changedVideo = $this->video($library, filename: 'film.mp4', containerFormat: 'mov,mp4,m4a,3gp,3g2,mj2');
        $goneVideo = $this->video($library, filename: 'film.mp4', containerFormat: 'mov,mp4,m4a,3gp,3g2,mj2');
        $changed = $this->add($member, $changedVideo, DownloadSelection::original());
        $gone = $this->add($member, $goneVideo, DownloadSelection::original());
        file_put_contents($changedVideo->getPath(), 'appended', FILE_APPEND);
        unlink($goneVideo->getPath());

        $this->checksum($changed);
        $this->checksum($gone);
        $this->checksum($changed);

        self::assertSame(['failed', 'source_changed'], $this->stateAndReason($changed->toString()));
        self::assertSame(['failed', 'source_unavailable'], $this->stateAndReason($gone->toString()));
    }

    public function testOneOriginalIsReadAtATimeAndItsEndQueuesTheNext(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $originals = array_map(
            fn (): PublicId => $this->add($member, $this->video($library, filename: 'film.mp4', containerFormat: 'mov,mp4,m4a,3gp,3g2,mj2'), DownloadSelection::original()),
            range(0, 2),
        );
        foreach ($originals as $age => $original) {
            $this->assign($original, sprintf("updated_at = clock_timestamp() - interval '%d minutes'", 30 - $age));
        }
        [$running, $next, $last] = $originals;
        $this->assign($running, "lease_holder = 'checksum:worker-baander:1', lease_expires_at = clock_timestamp() + interval '30 seconds'");
        $this->asyncTransport()->reset();

        $this->checksum($next);
        self::assertSame('preparing', $this->state($next->toString()), 'A second message returns while a checksum runs.');
        self::assertSame([], $this->queuedChecksums());

        $this->assign($running, 'lease_holder = NULL, lease_expires_at = NULL');
        $this->checksum($running);
        self::assertSame(['ready', 'preparing', 'preparing'], array_map(fn (PublicId $original): string => $this->state($original->toString()), $originals));
        self::assertSame([$this->rowId($next)], $this->queuedChecksums());

        $this->checksum($next);
        self::assertSame([$this->rowId($next), $this->rowId($last)], $this->queuedChecksums());
        $this->checksum($last);
        self::assertSame([$this->rowId($next), $this->rowId($last)], $this->queuedChecksums(), 'Nothing waits any longer.');
    }

    public function testRetryingAFailedOriginalQueuesItsChecksumOnceTheRetryCommitted(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library, filename: 'film.mp4', containerFormat: 'mov,mp4,m4a,3gp,3g2,mj2');
        $original = $this->add($member, $video, DownloadSelection::original());
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'failed', reason = 'source_unavailable' WHERE public_id = ?", [$original->toString()]);
        $this->asyncTransport()->reset();

        $retried = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads/' . $original->toString() . '/retry', $member), 200, 'data')['data'];

        self::assertSame(['preparing', 'checksum', null], [$retried['state'], $retried['stage'], $retried['queuePosition']]);
        self::assertSame([$this->rowId($original)], $this->queuedChecksums());
        $this->checksum($original);
        self::assertSame('ready', $this->state($original->toString()));
    }

    public function testConfirmingAFetchStartsTheGracePeriodOnceAndAWrongChecksumKeepsTheDownloadReady(): void
    {
        [$member, $download] = $this->readyConversion();
        $uri = '/api/downloads/' . $download . '/fetched';

        $wrong = $this->authenticatedRequest('POST', $uri, $member, ['sha256' => str_repeat('0', 64)]);
        self::assertSame('checksum_mismatch', $this->assertJsonResponse($wrong, 422, 'error')['error']['details']['reason']);
        self::assertSame('ready', $this->state($download));
        $confirmed = $this->assertJsonResponse($this->authenticatedRequest('POST', $uri, $member, ['sha256' => strtoupper(hash('sha256', self::FILE))]), 200, 'data')['data'];
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => ['download.grace_hours' => 48]]), 200);
        $repeated = $this->assertJsonResponse($this->authenticatedRequest('POST', $uri, $member, ['sha256' => hash('sha256', self::FILE)]), 200, 'data')['data'];

        self::assertSame('fetched', $confirmed['state']);
        self::assertEquals(new \DateTimeImmutable($confirmed['fetchedAt'])->modify('+24 hours'), new \DateTimeImmutable($confirmed['purgeAfter']));
        self::assertSame([$confirmed['fetchedAt'], $confirmed['purgeAfter']], [$repeated['fetchedAt'], $repeated['purgeAfter']]);
        $url = $this->transferUrl($member, $download, $this->signIn($member));
        self::assertSame(200, $this->transfer($url)->getStatusCode(), 'A device that lost the file fetches it again within the grace period.');
    }

    public function testOnlyADownloadThatHoldsItsFileIsConfirmed(): void
    {
        [$member, $cancelled] = $this->readyConversion();
        [, $queued] = $this->readyConversion($member);
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'cancelled', reason = 'member' WHERE public_id = ?", [$cancelled]);
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'queued', reason = 'slot', sha256 = NULL, file_bytes = NULL, ready_at = NULL WHERE public_id = ?", [$queued]);
        $body = ['sha256' => hash('sha256', self::FILE)];

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads/' . $cancelled . '/fetched', $member, $body), 410, 'error');
        self::assertSame('not_ready', $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads/' . $queued . '/fetched', $member, $body), 409, 'error')['error']['details']['reason']);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads/' . $cancelled . '/fetched', $this->createTestUser(), $body), 404, 'error');
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads/' . $cancelled . '/fetched', $member, ['sha256' => 'not-a-checksum']), 422, 'error');
        self::assertSame(['cancelled', 'queued'], [$this->state($cancelled), $this->state($queued)]);
    }

    /**
     * A conversion made ready on the server with its file, as a finished encode leaves it.
     *
     * @return array{User, string, VideoEntity, LibraryEntity}
     */
    private function readyConversion(?User $member = null): array
    {
        $library = $this->library();
        if ($member === null) {
            $member = $this->viewer($library);
        } else {
            self::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $library->getId());
        }
        $video = $this->video($library);
        $download = $this->add($member, $video, DownloadSelection::converted('source', 'h264', RateMode::Bitrate, 4_000_000, [1]))->toString();
        $this->connection->executeStatement(
            "UPDATE offline_downloads SET state = 'ready', stage = NULL, reason = NULL, progress_percent = 100, file_bytes = ?, sha256 = ?, ready_at = '2026-12-14 10:00:00+00' WHERE public_id = ?",
            [strlen(self::FILE), hash('sha256', self::FILE), $download],
        );
        $directory = (string) $_SERVER['CONVERT_STORAGE_PATH'] . '/downloads/' . $download;
        $this->downloadDirectories[] = $directory;
        new Filesystem()->dumpFile($directory . '/file.mp4', self::FILE);

        return [$member, $download, $video, $library];
    }

    private function add(User $member, VideoEntity $video, DownloadSelection $selection): PublicId
    {
        clearstatcache(true, $video->getPath());
        $download = OfflineDownload::request(
            $member->getId(),
            $this->device($member),
            $video->getId(),
            $selection,
            new SourcePin($video->getHash(), (int) filesize($video->getPath()), (int) filemtime($video->getPath())),
            Uuid::v4()->toString(),
        );
        $this->downloads->add($download);

        return $download->getPublicId();
    }

    /** Names the movie the video plays as. */
    private function entitle(VideoEntity $video, string $title, ?int $year): void
    {
        $this->connection->executeStatement(
            'UPDATE movies SET title = ?, year = ? WHERE id IN (SELECT movie_id FROM movie_video WHERE video_id = ?)',
            [$title, $year, $video->getId()->toString()],
        );
    }

    private function checksum(PublicId $download): void
    {
        self::getContainer()->get(ComputeOriginalChecksumHandler::class)(new ComputeOriginalChecksum(Uuid::fromString($this->rowId($download))));
    }

    /** @return list<string> the downloads whose checksum the async transport holds */
    private function queuedChecksums(): array
    {
        $queued = [];
        foreach ($this->asyncTransport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof ComputeOriginalChecksum) {
                $queued[] = $message->download->toString();
            }
        }

        return $queued;
    }

    private function asyncTransport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function spaClient(): Client
    {
        $client = Client::create('Transfer test player', ['https://player.baander.app/callback']);
        self::getContainer()->get(ClientRepositoryInterface::class)->saveClient($client);

        return $client;
    }

    /** Signs the member in on the client and answers the access token's ID, which the production authenticator puts on the request. */
    private function signIn(User $member, ?Client $client = null): string
    {
        $client ??= $this->spaClient();
        $epoch = (int) $this->connection->fetchOne('SELECT credential_epoch FROM users WHERE id = ?', [$member->getId()->toString()]);
        $tokens = $this->bus()
            ->dispatch(new IssueTokenCommand($client->getId(), $member->getId(), 'transfer-test-jkt', $epoch, SignInGrant::AuthorizationCode))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(TokenResponseDTO::class, $tokens);
        $claims = json_decode(base64_decode(strtr(explode('.', (string) $tokens->getAccessToken())[1], '-_', '+/'), true) ?: '', true, 512, JSON_THROW_ON_ERROR);
        self::assertIsString($claims['jti'] ?? null);

        return $claims['jti'];
    }

    /** The access token ID the URL was read with. */
    private function sessionOf(string $url): string
    {
        return $this->readBy[$url];
    }

    /** Reads the download as the session of the access token, and answers its transfer URL. */
    private function transferUrl(User $member, string $download, string $accessTokenId): string
    {
        $shown = $this->asSession($accessTokenId, fn (): Response => $this->authenticatedRequest('GET', '/api/downloads/' . $download, $member));
        $url = $this->assertJsonResponse($shown, 200, 'data')['data']['transferUrl'] ?? null;
        self::assertIsString($url);
        self::assertMatchesRegularExpression('#^/api/downloads/' . preg_quote($download, '#') . '/file\?chain=[0-9a-f-]{36}&token=[0-9a-f]{64}$#D', $url);
        $this->readBy[$url] = $accessTokenId;

        return $url;
    }

    private function logout(User $member, string $accessTokenId): void
    {
        $this->assertJsonResponse($this->asSession($accessTokenId, fn (): Response => $this->authenticatedRequest('POST', '/api/auth/logout', $member)), 200);
    }

    /** @param Closure(): Response $request */
    private function asSession(string $accessTokenId, Closure $request): Response
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $listener = static function (RequestEvent $event) use ($accessTokenId): void {
            $event->getRequest()->attributes->set('oauth_access_token_id', $accessTokenId);
        };
        $dispatcher->addListener(KernelEvents::REQUEST, $listener, 1024);
        try {
            return $request();
        } finally {
            $dispatcher->removeListener(KernelEvents::REQUEST, $listener);
        }
    }

    /** @param array<string, string> $server */
    private function transfer(string $url, array $server = [], string $method = 'GET'): Response
    {
        $this->client->request($method, $url, server: $server);

        return $this->client->getResponse();
    }

    /** The body the last transfer sent. */
    private function body(): string
    {
        return (string) $this->client->getInternalResponse()->getContent();
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function rowId(PublicId $download): string
    {
        return (string) $this->connection->fetchOne('SELECT id FROM offline_downloads WHERE public_id = ?', [$download->toString()]);
    }

    private function state(string $download): string
    {
        return (string) $this->connection->fetchOne('SELECT state FROM offline_downloads WHERE public_id = ?', [$download]);
    }

    /** @return array{string, ?string} */
    private function stateAndReason(string $download): array
    {
        $row = $this->connection->fetchAssociative('SELECT state, reason FROM offline_downloads WHERE public_id = ?', [$download]);
        self::assertIsArray($row);

        return [(string) $row['state'], $row['reason'] === null ? null : (string) $row['reason']];
    }
}

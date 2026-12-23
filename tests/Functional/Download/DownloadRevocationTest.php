<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Download\Application\Command\PurgeDownloadsCommand;
use App\Download\Application\CommandHandler\PurgeDownloadsHandler;
use App\Download\Application\Port\DownloadStorageSpaceInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Download\StubDownloadStorageSpace;
use App\Tests\Fixtures\Download\StubOfflineEncode;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Revoking a member's download permission or a library access cancels their downloads in work and
 * releases the files the server holds for them inside the change's transaction; a repository
 * purge catches access lost through a deleted library or another change that has no participant.
 */
final class DownloadRevocationTest extends TestCase
{
    use DownloadSources;

    private const string DOWNLOADS = '/api/downloads';

    private Connection $connection;
    private string $storageRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->entityManager->getConnection();
        $this->storageRoot = (string) $_SERVER['CONVERT_STORAGE_PATH'];
        $container = self::getContainer();
        $container->set(OfflineEncodeInterface::class, new StubOfflineEncode());
        $container->set(DownloadStorageSpaceInterface::class, new StubDownloadStorageSpace());
    }

    public function testRevokingTheDownloadPermissionCancelsWorkReleasesPreparedFilesAndRefusesNewRequests(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $queued = [$this->download($member, $video, $device), $this->download($member, $video, $device)];
        $paused = $this->download($member, $video, $device);
        $this->assign($paused, "state = 'paused', stage = 'video', reason = 'live_playback'");
        $preparing = $this->download($member, $video, $device);
        $this->assign($preparing, "state = 'preparing', stage = 'video', reason = NULL, lease_holder = 'media-child', lease_expires_at = clock_timestamp() + interval '1 minute'");
        $fetched = [];
        for ($i = 0; $i < 3; ++$i) {
            $id = $this->download($member, $video, $device);
            $this->assign($id, "state = 'fetched', stage = NULL, reason = NULL, progress_percent = 100, file_bytes = 24, sha256 = '" . str_repeat('a', 64) . "', ready_at = clock_timestamp(), fetched_at = clock_timestamp(), purge_after = clock_timestamp() + interval '12 hours'");
            $fetched[] = $id;
        }

        $superAdmin = $this->createSuperAdminUser();
        $endpoint = '/api/admin/users/' . $member->getPublicId()->toString() . '/settings/download.allowed';
        $this->assertJsonResponse($this->authenticatedRequest('PUT', $endpoint, $superAdmin, ['value' => false]), 200);

        foreach ([...$queued, $paused, $preparing] as $id) {
            self::assertSame(['cancelled', 'permission_revoked'], $this->stateAndReason($id));
        }
        foreach ($fetched as $id) {
            self::assertSame(['released', null], $this->stateAndReason($id), 'A prepared server copy is released, not cancelled.');
        }
        $refused = $this->authenticatedRequest('POST', self::DOWNLOADS, $member, $this->requestBody($video, $device));
        self::assertSame('downloads_disabled', $this->assertJsonResponse($refused, 403, 'error')['error']['details']['reason']);
        self::assertSame(7, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM offline_downloads WHERE user_id = ?', [$member->getId()->toString()]));

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $endpoint, $superAdmin), 200);
        $created = $this->authenticatedRequest('POST', self::DOWNLOADS, $member, $this->requestBody($video, $device));
        $download = $this->assertJsonResponse($created, 201, 'data')['data'];
        self::assertSame(['queued', 'slot'], [$download['state'], $download['reason']]);
        foreach ([...$queued, $paused, $preparing] as $id) {
            self::assertSame(['cancelled', 'permission_revoked'], $this->stateAndReason($id), 'Reset keeps cancelled rows cancelled.');
        }
        foreach ($fetched as $id) {
            self::assertSame(['released', null], $this->stateAndReason($id), 'Reset keeps released rows released.');
        }
    }

    public function testTheConsoleWithdrawsThePermissionLikeTheApi(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $queued = $this->download($member, $video, $device);
        $fetched = $this->download($member, $video, $device);
        $this->assign($fetched, "state = 'fetched', stage = NULL, reason = NULL, progress_percent = 100, file_bytes = 24, sha256 = '" . str_repeat('b', 64) . "', ready_at = clock_timestamp(), fetched_at = clock_timestamp(), purge_after = clock_timestamp() + interval '12 hours'");

        $command = new CommandTester((new Application($this->client->getKernel()))->find('app:user:setting'));
        $exitCode = $command->execute([
            'action' => 'set',
            'identifier' => $member->getPublicId()->toString(),
            'key' => 'download.allowed',
            'value' => 'false',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode, $command->getDisplay());
        self::assertSame(['cancelled', 'permission_revoked'], $this->stateAndReason($queued));
        self::assertSame(['released', null], $this->stateAndReason($fetched));
        $refused = $this->authenticatedRequest('POST', self::DOWNLOADS, $member, $this->requestBody($video, $device));
        self::assertSame('downloads_disabled', $this->assertJsonResponse($refused, 403, 'error')['error']['details']['reason']);
    }

    public function testRevokingALibraryKeepsADownloadReachableThroughAnotherLibraryAndStopsTheRest(): void
    {
        $first = $this->library();
        $second = $this->library();
        $member = $this->viewer($first);
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $second->getId());
        $shared = $this->video($first);
        $this->placeInSecondLibrary($shared, $second);
        $exclusive = $this->video($first);
        $device = $this->device($member);
        $sharedDownload = $this->download($member, $shared, $device);
        $exclusiveQueued = $this->download($member, $exclusive, $device);
        $exclusiveFetched = $this->download($member, $exclusive, $device);
        $this->assign($exclusiveFetched, "state = 'fetched', stage = NULL, reason = NULL, progress_percent = 100, file_bytes = 24, sha256 = '" . str_repeat('c', 64) . "', ready_at = clock_timestamp(), fetched_at = clock_timestamp(), purge_after = clock_timestamp() + interval '12 hours'");

        $superAdmin = $this->createSuperAdminUser();
        $uri = '/api/admin/users/' . $member->getPublicId()->toString() . '/libraries/' . $first->getPublicId()->toString();
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $uri, $superAdmin), 200);

        self::assertSame(['queued', 'slot'], $this->stateAndReason($sharedDownload), 'The same video stays reachable through the second library.');
        self::assertSame(['cancelled', 'access_revoked'], $this->stateAndReason($exclusiveQueued));
        self::assertSame(['released', null], $this->stateAndReason($exclusiveFetched));
    }

    public function testDeletingALibraryReleasesItsReadyDownloadsAtTheNextPurge(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $ready = $this->download($member, $video, $device);
        $this->assign($ready, "state = 'ready', stage = NULL, reason = NULL, progress_percent = 100, file_bytes = 24, sha256 = '" . str_repeat('d', 64) . "', ready_at = clock_timestamp()");
        $directory = $this->directory($ready);
        file_put_contents($directory . '/file.mp4', 'prepared download');

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/libraries/' . $library->getPublicId()->toString(), $this->createAdminUser()), 200);
        self::assertSame(['ready', null], $this->stateAndReason($ready), 'A library delete has no revocation participant; the purge revisits its ready rows.');

        self::getContainer()->get(PurgeDownloadsHandler::class)(new PurgeDownloadsCommand());

        self::assertSame(['released', null], $this->stateAndReason($ready));
        self::assertDirectoryDoesNotExist($directory);
    }

    /** Adds a second placement of the same movie video to another library the member can see. */
    private function placeInSecondLibrary(VideoEntity $video, LibraryEntity $library): void
    {
        $movieId = (string) $this->connection->fetchOne(
            'SELECT movie_id FROM video_placements WHERE video_id = ? LIMIT 1',
            [$video->getId()->toString()],
        );
        $this->connection->executeStatement(
            "INSERT INTO video_placements (id, public_id, library_id, video_id, movie_id, relative_path, raw_parse, created_at)
             VALUES (?, ?, ?, ?, ?, ?, '[]'::jsonb, now())",
            [
                Uuid::v7()->toString(),
                new PublicId()->toString(),
                $library->getId()->toString(),
                $video->getId()->toString(),
                $movieId,
                'film.mkv',
            ],
        );
    }

    /** @return array{string, ?string} */
    private function stateAndReason(PublicId $download): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT state, reason FROM offline_downloads WHERE public_id = ?',
            [$download->toString()],
        );
        self::assertIsArray($row);

        return [(string) $row['state'], $row['reason'] === null ? null : (string) $row['reason']];
    }

    private function directory(PublicId $download): string
    {
        $directory = $this->storageRoot . '/downloads/' . $download->toString();
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $this->directories[] = $directory;

        return $directory;
    }
}

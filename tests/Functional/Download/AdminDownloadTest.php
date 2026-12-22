<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Download\Application\Port\DownloadStorageSpaceInterface;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\OfflineEstimate;
use App\Transcode\Application\DTO\OfflineEstimateRequest;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\DTO\ScoreBasis;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Administrators see every member's downloads with the storage they account for, discard a
 * download to cancel its work or release the server's copy, and keep files already on devices.
 */
final class AdminDownloadTest extends TestCase
{
    use DownloadSources;

    private const string DOWNLOADS = '/api/admin/downloads';
    private const int GB = 1024 ** 3;

    private Connection $connection;
    private OfflineDownloadRepositoryInterface $downloads;

    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->entityManager->getConnection();
        $this->downloads = self::getContainer()->get(OfflineDownloadRepositoryInterface::class);
        $container = self::getContainer();
        $container->set(OfflineEncodeInterface::class, new class implements OfflineEncodeInterface {
            public function qualifiedDownloadEncoders(): QualifiedDownloadEncoders
            {
                $everyMode = ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'];

                return new QualifiedDownloadEncoders(str_repeat('a', 32), [
                    new DownloadEncoder('libx264', 'h264', HardwareAccelerator::None, '', [8 => $everyMode]),
                ]);
            }

            public function sampleIdentity(string $videoCodec, bool $keepHdr): string
            {
                return $videoCodec . ' ' . str_repeat('a', 32) . ' software';
            }

            public function encode(OfflineEncodeRequest $request, OfflineEncodeMonitorInterface $monitor): int
            {
                $monitor->encoderChosen('libx264', str_repeat('a', 32));
                new Filesystem()->dumpFile($request->output, 'prepared download');

                return strlen('prepared download');
            }

            public function estimate(OfflineEstimateRequest $request, OfflineEncodeMonitorInterface $monitor): OfflineEstimate
            {
                return new OfflineEstimate(612_345_678, 10, $request->model, 94.25, 88.5, ScoreBasis::Sdr);
            }
        });
        $container->set(DownloadStorageSpaceInterface::class, new class implements DownloadStorageSpaceInterface {
            public function freeBytes(): int
            {
                return PHP_INT_MAX;
            }
        });
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directories);
        parent::tearDown();
    }

    public function testAPlainAdminListsEveryMembersDownloadsWithStorageUseAndTheConsolePrintsTheApiData(): void
    {
        $library = $this->library();
        $member = $this->createTestUser(name: 'Alice');
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $library->getId());
        $video = $this->video($library);
        $device = $this->device($member);
        $created = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads', $member, $this->body($video, $device)), 201, 'data')['data'];

        $admin = $this->createAdminUser();
        $response = $this->authenticatedRequest('GET', self::DOWNLOADS, $admin);
        $body = $this->assertJsonResponse($response, 200, 'data');
        $row = $body['data'][0];
        $reserved = (int) $this->connection->fetchOne('SELECT reserved_bytes FROM offline_downloads WHERE public_id = ?', [$created['id']]);

        self::assertGreaterThan(0, $reserved);
        self::assertSame(
            [
                $created['id'],
                $member->getPublicId()->toString(),
                'Alice',
                $video->getPublicId()->toString(),
                'Download test film',
                $device->toString(),
                'queued',
                'slot',
                $reserved,
            ],
            [
                $row['id'],
                $row['userId'],
                $row['userName'],
                $row['video'],
                $row['title'],
                $row['device'],
                $row['state'],
                $row['reason'],
                $row['sizeBytes'],
            ],
        );
        self::assertGreaterThanOrEqual(0, $row['ageSeconds']);
        self::assertSame(
            ['storageInUseBytes' => $reserved, 'storageLimitBytes' => 100 * self::GB],
            $body['meta'],
        );
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        self::assertSame(403, $this->authenticatedRequest('GET', self::DOWNLOADS, $member)->getStatusCode());

        $json = $this->atConsole('app:download:list', ['--json' => true]);
        $payload = $this->decoded($json);
        self::assertSame(self::withoutAge($body['data']), self::withoutAge($payload), 'The console prints the route\'s downloads; only the age moves with the clock.');
        self::assertSame($row['id'], $payload[0]['id']);
        $table = $this->atConsole('app:download:list', []);
        self::assertStringContainsString('Download storage:', $table->getDisplay());
        self::assertStringContainsString($created['id'], $table->getDisplay());
        self::assertStringContainsString('Alice', $table->getDisplay());
        self::assertStringContainsString('Download test film', $table->getDisplay());
    }

    public function testOnlyASuperAdminChangesDownloadPermissionAndCaps(): void
    {
        $member = $this->createTestUser();
        $uri = '/api/admin/users/' . $member->getPublicId()->toString() . '/settings/';
        $admin = $this->createAdminUser();
        $superAdmin = $this->createSuperAdminUser();

        foreach (['download.allowed' => false, 'download.max_quality' => '720p', 'download.max_active' => 2] as $key => $value) {
            self::assertSame(403, $this->authenticatedRequest('PUT', $uri . $key, $admin, ['value' => $value])->getStatusCode(), $key);
            self::assertSame($value, $this->assertJsonResponse($this->authenticatedRequest('PUT', $uri . $key, $superAdmin, ['value' => $value]), 200, 'data')['data']['value'], $key);
        }
    }

    public function testDiscardingAReadyDownloadFreesItsStorageAndAdmitsTheWaitingConversion(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => ['download.storage_limit_gb' => 1]]), 200);
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $ready = $this->download($member, $video, $device);
        $this->assign($ready, "state = 'ready', stage = NULL, reason = NULL, progress_percent = 100, file_bytes = " . (int) (0.6 * self::GB) . ", sha256 = '" . str_repeat('a', 64) . "', ready_at = clock_timestamp()");
        $waiting = $this->download($member, $video, $device);
        $this->assign($waiting, "state = 'queued', stage = NULL, reason = 'storage', reserved_bytes = " . (int) (0.6 * self::GB));

        $admin = $this->createAdminUser();
        $before = $this->assertJsonResponse($this->authenticatedRequest('GET', self::DOWNLOADS, $admin), 200, 'data');
        self::assertSame((int) (0.6 * self::GB), $before['meta']['storageInUseBytes']);

        $discarded = $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::DOWNLOADS . '/' . $ready->toString(), $admin), 200, 'data')['data'];

        self::assertSame(['released', null], [$discarded['state'], $discarded['reason']]);
        self::assertSame(['released', null], $this->discardedState($ready));
        self::assertSame('slot', $this->connection->fetchOne('SELECT reason FROM offline_downloads WHERE public_id = ?', [$waiting->toString()]));
        $after = $this->assertJsonResponse($this->authenticatedRequest('GET', self::DOWNLOADS, $admin), 200, 'data');
        self::assertSame((int) (0.6 * self::GB), $after['meta']['storageInUseBytes'], 'The admitted waiting conversion now counts its reservation.');
    }

    public function testDiscardCancelsWorkWithAdminReasonReleasesPreparedFilesAndLeavesEndedRowsAlone(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $admin = $this->createAdminUser();

        $queued = $this->download($member, $video, $device);
        $paused = $this->download($member, $video, $device);
        $this->assign($paused, "state = 'paused', stage = 'video', reason = 'live_playback'");
        $preparing = $this->download($member, $video, $device);
        $this->assign($preparing, "state = 'preparing', stage = 'video', reason = NULL, lease_holder = 'media-child', lease_expires_at = clock_timestamp() + interval '1 minute'");
        $fetched = $this->download($member, $video, $device);
        $this->assign($fetched, "state = 'fetched', stage = NULL, reason = NULL, progress_percent = 100, file_bytes = 24, sha256 = '" . str_repeat('b', 64) . "', ready_at = clock_timestamp(), fetched_at = clock_timestamp(), purge_after = clock_timestamp() + interval '12 hours'");
        $failed = $this->download($member, $video, $device);
        $this->assign($failed, "state = 'failed', reason = 'encode_failed'");

        self::assertSame(403, $this->authenticatedRequest('DELETE', self::DOWNLOADS . '/' . $queued->toString(), $member)->getStatusCode());
        foreach ([$queued, $paused, $preparing] as $download) {
            $data = $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::DOWNLOADS . '/' . $download->toString(), $admin), 200, 'data')['data'];
            self::assertSame(['cancelled', 'admin'], [$data['state'], $data['reason']]);
        }
        $released = $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::DOWNLOADS . '/' . $fetched->toString(), $admin), 200, 'data')['data'];
        self::assertSame(['released', null], [$released['state'], $released['reason']]);
        $ended = $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::DOWNLOADS . '/' . $failed->toString(), $admin), 200, 'data')['data'];
        self::assertSame(['failed', 'encode_failed'], [$ended['state'], $ended['reason']]);
        self::assertSame(404, $this->authenticatedRequest('DELETE', self::DOWNLOADS . '/' . new PublicId()->toString(), $admin)->getStatusCode());
    }

    public function testTheConsoleDiscardsInlineAfterConfirmationAndPrintsTheApiPayload(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $download = $this->download($member, $video, $device);
        $refused = $this->discard($download, []);
        self::assertSame(Command::INVALID, $refused->getStatusCode());
        self::assertSame(['queued', 'slot'], $this->discardedState($download));

        $discarded = $this->discard($download, ['--force' => true, '--json' => true]);
        self::assertSame(Command::SUCCESS, $discarded->getStatusCode(), $discarded->getDisplay());
        $row = $this->decoded($discarded);
        self::assertSame([$download->toString(), 'cancelled', 'admin'], [$row['id'], $row['state'], $row['reason']]);
        self::assertSame(['cancelled', 'admin'], $this->discardedState($download));

        $missing = $this->discard(new PublicId(), ['--force' => true]);
        self::assertSame(Command::FAILURE, $missing->getStatusCode());
    }

    /** @param array<string, bool> $options */
    private function discard(PublicId $download, array $options): CommandTester
    {
        $command = new CommandTester(new Application($this->client->getKernel())->find('app:download:discard'));
        $command->execute(['download' => $download->toString(), ...$options], ['interactive' => false]);

        return $command;
    }

    private function download(User $member, VideoEntity $video, PublicId $device): PublicId
    {
        $download = OfflineDownload::request(
            $member->getId(),
            $device,
            $video->getId(),
            DownloadSelection::converted('source', 'h264', RateMode::Bitrate, 4_000_000, [1]),
            new SourcePin($video->getHash(), 4096, 1_765_000_000),
            Uuid::v4()->toString(),
        );
        $this->downloads->add($download);

        return $download->getPublicId();
    }

    private function assign(PublicId $download, string $assignments): void
    {
        $this->connection->executeStatement(
            'UPDATE offline_downloads SET ' . $assignments . ' WHERE public_id = ?',
            [$download->toString()],
        );
    }

    /** @return array{string, ?string} */
    private function discardedState(PublicId $download): array
    {
        $row = $this->connection->fetchAssociative('SELECT state, reason FROM offline_downloads WHERE public_id = ?', [$download->toString()]);
        self::assertIsArray($row);

        return [(string) $row['state'], $row['reason'] === null ? null : (string) $row['reason']];
    }

    private function device(User $member): PublicId
    {
        $device = new PublicId();
        $this->connection->insert('devices', [
            'id' => Uuid::v7()->toString(),
            'public_id' => $device->toString(),
            'user_id' => $member->getId()->toString(),
            'device_id' => Uuid::v4()->toString(),
            'created_at' => '2026-12-17 12:00:00+00',
        ]);

        return $device;
    }

    /** @return array<string, mixed> */
    private function body(VideoEntity $video, PublicId $device): array
    {
        return [
            'requestId' => Uuid::v4()->toString(),
            'video' => $video->getPublicId()->toString(),
            'deviceId' => $device->toString(),
            'device' => ['containers' => ['mp4'], 'videoCodecs' => ['h264'], 'audioCodecs' => ['aac'], 'screenClass' => 'desktop'],
            'selection' => [
                'resolution' => 'source',
                'videoCodec' => 'h264',
                'audioStreams' => [1],
                'rateMode' => 'bitrate',
                'rateValue' => 4_000_000,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function atConsole(string $name, array $arguments): CommandTester
    {
        $command = new CommandTester(new Application($this->client->getKernel())->find($name));
        $command->execute($arguments, ['interactive' => false]);

        return $command;
    }

    /**
     * @param list<array<string, mixed>> $downloads
     * @return list<array<string, mixed>>
     */
    private static function withoutAge(array $downloads): array
    {
        return array_map(static function (array $download): array {
            unset($download['ageSeconds']);

            return $download;
        }, $downloads);
    }

    /** @return array<array-key, mixed> */
    private function decoded(CommandTester $command): array
    {
        self::assertSame(Command::SUCCESS, $command->getStatusCode(), $command->getDisplay());
        $decoded = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}

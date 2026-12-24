<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Download\Application\Port\DownloadStorageSpaceInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Download\StubDownloadStorageSpace;
use App\Tests\Fixtures\Download\StubOfflineEncode;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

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

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->entityManager->getConnection();
        $container = self::getContainer();
        $container->set(OfflineEncodeInterface::class, new StubOfflineEncode());
        $container->set(DownloadStorageSpaceInterface::class, new StubDownloadStorageSpace());
    }

    public function testAPlainAdminListsEveryMembersDownloadsWithStorageUseAndTheConsolePrintsTheApiData(): void
    {
        $library = $this->library();
        $member = $this->createTestUser(name: 'Alice');
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $library->getId());
        $video = $this->video($library);
        $device = $this->device($member);
        $created = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads', $member, $this->requestBody($video, $device)), 201, 'data')['data'];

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
            ['nextCursor' => null, 'storageInUseBytes' => $reserved, 'storageLimitBytes' => 100 * self::GB],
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

    public function testTheListComesInPagesAndTheConsoleReadsTheSameOnes(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $newestFirst = range(1, 5)
            |> (fn (array $downloads): array => array_map(fn (): string => $this->download($member, $video, $device)->toString(), $downloads))
            |> array_reverse(...);
        $admin = $this->createAdminUser();
        $page = fn (array $query): array => $this->assertJsonResponse($this->authenticatedRequest('GET', self::DOWNLOADS . '?' . http_build_query($query), $admin), 200, 'data');

        $pages = [$page(['limit' => 2])];
        while (($cursor = end($pages)['meta']['nextCursor']) !== null) {
            $pages[] = $page(['limit' => 2, 'cursor' => $cursor]);
        }

        self::assertSame(array_chunk($newestFirst, 2), array_map(static fn (array $page): array => array_column($page['data'], 'id'), $pages));
        self::assertSame([$newestFirst, null], [array_column($page([])['data'], 'id'), $page(['limit' => 5])['meta']['nextCursor']]);
        foreach ($pages as $each) {
            self::assertSame($pages[0]['meta']['storageInUseBytes'], $each['meta']['storageInUseBytes'], 'Every page tells the storage of all downloads.');
        }
        self::assertSame(
            array_column($pages[1]['data'], 'id'),
            array_column($this->decoded($this->atConsole('app:download:list', ['--json' => true, '--limit' => '2', '--cursor' => $newestFirst[1]])), 'id'),
        );
        self::assertStringContainsString('--cursor=' . $newestFirst[1], $this->atConsole('app:download:list', ['--limit' => '2'])->getDisplay());
        self::assertStringNotContainsString('--cursor=', $this->atConsole('app:download:list', ['--limit' => '5'])->getDisplay());
    }

    public function testAPageOutOfRangeOrAfterNoDownloadIsRefused(): void
    {
        $admin = $this->createAdminUser();
        $status = fn (string $query): int => $this->authenticatedRequest('GET', self::DOWNLOADS . $query, $admin)->getStatusCode();

        self::assertSame([400, 400, 400, 422], array_map($status, ['?limit=0', '?limit=101', '?cursor=1', '?cursor=' . new PublicId()->toString()]));
        self::assertSame(Command::INVALID, $this->atConsole('app:download:list', ['--limit' => '101'])->getStatusCode());
        self::assertSame(Command::INVALID, $this->atConsole('app:download:list', ['--cursor' => new PublicId()->toString()])->getStatusCode());
    }

    public function testAnEndedDownloadTakesNoSpaceAndOneThatHoldsItsFileTakesTheFiles(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $file = 'file_bytes = 24, reserved_bytes = 4096, sha256 = \'' . str_repeat('b', 64) . '\', ready_at = clock_timestamp()';
        foreach (["state = 'released', reason = NULL, " . $file, "state = 'failed', reason = 'encode_failed', reserved_bytes = 4096", "state = 'ready', reason = NULL, " . $file, "state = 'preparing', reason = NULL, stage = 'video', reserved_bytes = 4096"] as $assignments) {
            $this->assign($this->download($member, $video, $device), $assignments);
        }

        $rows = $this->assertJsonResponse($this->authenticatedRequest('GET', self::DOWNLOADS, $this->createAdminUser()), 200, 'data')['data'];

        self::assertEqualsCanonicalizing(['released' => 0, 'failed' => 0, 'ready' => 24, 'preparing' => 4096], array_column($rows, 'sizeBytes', 'state'));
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

    /** @return array{string, ?string} */
    private function discardedState(PublicId $download): array
    {
        $row = $this->connection->fetchAssociative('SELECT state, reason FROM offline_downloads WHERE public_id = ?', [$download->toString()]);
        self::assertIsArray($row);

        return [(string) $row['state'], $row['reason'] === null ? null : (string) $row['reason']];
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

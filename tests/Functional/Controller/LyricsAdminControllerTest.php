<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Lyrics\Application\Command\FetchLyricsCommand;
use App\Lyrics\Application\DTO\LrclibResult;
use App\Lyrics\Application\Port\LrclibClientInterface;
use App\Lyrics\Application\Port\QueuedLyricsFetchesInterface;
use App\Lyrics\Domain\Model\Lyrics;
use App\Lyrics\Domain\Repository\LyricsRepositoryInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class LyricsAdminControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        // The queued marks and the run tallies live in Redis, outside the test's database transaction.
        $this->forgetQueuedFetches();
        $this->forgetRunTallies();

        parent::tearDown();
    }

    // --- Coverage ---

    public function testCoverageReturns200ForSuperAdmin(): void
    {
        $user = $this->createSuperAdminUser();
        $response = $this->authenticatedRequest('GET', '/api/admin/lyrics/coverage', $user);

        $data = $this->assertJsonResponse($response, 200, 'data');

        $this->assertArrayHasKey('totalTracks', $data['data']);
        $this->assertArrayHasKey('tracksWithLyrics', $data['data']);
        $this->assertArrayHasKey('tracksWithoutLyrics', $data['data']);
        $this->assertArrayHasKey('coveragePercentage', $data['data']);
        $this->assertArrayHasKey('bySource', $data['data']);
        $this->assertIsInt($data['data']['totalTracks']);
        $this->assertIsInt($data['data']['tracksWithLyrics']);
        $this->assertIsNumeric($data['data']['coveragePercentage']);
        $this->assertIsArray($data['data']['bySource']);
    }

    public function testCoverageCommandJsonMatchesTheEndpoint(): void
    {
        $songs = $this->createSongs(2);
        static::getContainer()->get(LyricsRepositoryInterface::class)->save(Lyrics::create($songs[0], 'Stored lyrics', 'embedded'));

        $endpoint = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/admin/lyrics/coverage', $this->createAdminUser()),
            200,
            'data',
        )['data'];

        $tester = new CommandTester(new Application(static::$kernel)->find('app:lyrics:coverage'));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));

        $this->assertSame($endpoint, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertGreaterThanOrEqual(1, $endpoint['bySource']['embedded'] ?? 0);
    }

    public function testCoverageCountsASongOnceUnderTheSourceItShows(): void
    {
        $admin = $this->createAdminUser();
        $coverage = fn (): array => $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/admin/lyrics/coverage', $admin), 200, 'data')['data'];
        $before = $coverage();
        $songs = $this->createSongs(4);
        $lyrics = static::getContainer()->get(LyricsRepositoryInterface::class);
        $lyrics->save(Lyrics::create($songs[0], 'Stored lyrics', 'lrclib'));
        $lyrics->save(Lyrics::create($songs[1], 'Stored lyrics', 'lrclib'));
        $this->giveOwnLyrics($songs[1], 'From the file');
        $this->giveOwnLyrics($songs[2], 'From the file');
        $this->giveOwnLyrics($songs[3], '');

        $after = $coverage();

        $this->assertSame(4, $after['totalTracks'] - $before['totalTracks']);
        $this->assertSame(3, $after['tracksWithLyrics'] - $before['tracksWithLyrics']);
        $this->assertSame(1, $after['tracksWithoutLyrics'] - $before['tracksWithoutLyrics']);
        $this->assertSame(1, $after['bySource']['lrclib'] - ($before['bySource']['lrclib'] ?? 0));
        $this->assertSame(2, $after['bySource']['library'] - ($before['bySource']['library'] ?? 0));
    }

    public function testCoverageReturns200ForAdmin(): void
    {
        $user = $this->createAdminUser();
        $response = $this->authenticatedRequest('GET', '/api/admin/lyrics/coverage', $user);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testCoverageReturns403ForUser(): void
    {
        $user = $this->createTestUser();
        $response = $this->authenticatedRequest('GET', '/api/admin/lyrics/coverage', $user);

        $this->assertSame(403, $response->getStatusCode());
    }

    // --- Bulk Fetch ---

    public function testBulkFetchReturns200ForSuperAdmin(): void
    {
        $user = $this->createSuperAdminUser();
        $response = $this->authenticatedRequest('POST', '/api/admin/lyrics/bulk-fetch', $user, [
            'limit' => 10,
        ]);

        $data = $this->assertJsonResponse($response, 200, 'data');
        $this->assertArrayHasKey('jobsEnqueued', $data['data']);
        $this->assertIsInt($data['data']['jobsEnqueued']);
    }

    public function testBulkFetchWithoutABodyQueuesEverySongWithoutLyrics(): void
    {
        $songs = $this->createSongs(4);
        static::getContainer()->get(LyricsRepositoryInterface::class)->save(Lyrics::create($songs[1], 'Stored lyrics', 'embedded'));
        $this->giveOwnLyrics($songs[3], 'From the file');
        // Every song without lyrics that a lookup can be made for: it has a primary artist credit and a length.
        $missing = (int) $this->entityManager->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM songs s
             WHERE NOT EXISTS (SELECT 1 FROM lyrics l WHERE l.song_id = s.id)
               AND COALESCE(s.lyrics, '') = ''
               AND s.length > 0
               AND EXISTS (SELECT 1 FROM artist_song a WHERE a.song_id = s.id AND a.role = 'primary')",
        );

        // The admin page's button posts no request body.
        $response = $this->authenticatedRequest('POST', '/api/admin/lyrics/bulk-fetch', $this->createSuperAdminUser());

        $data = $this->assertJsonResponse($response, 200, 'data');
        $this->assertSame($missing, $data['data']['jobsEnqueued']);
        $queued = $this->queuedFetches();
        $this->assertCount($missing, $queued);
        $this->assertContains($songs[0]->toString(), $queued);
        $this->assertNotContains($songs[1]->toString(), $queued);
        $this->assertContains($songs[2]->toString(), $queued);
        $this->assertNotContains($songs[3]->toString(), $queued);
    }

    public function testTheWebAndTheConsoleQueueTheSameSongsForTheSameLimit(): void
    {
        $this->createSongs(12);

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', '/api/admin/lyrics/bulk-fetch', $this->createSuperAdminUser(), ['limit' => 10]),
            200,
            'data',
        );
        $this->assertSame(10, $data['data']['jobsEnqueued']);
        $web = $this->queuedFetches();
        $this->assertCount(10, $web);
        $this->forgetQueuedFetches();
        $this->asyncTransport()->reset();

        $tester = new CommandTester(new Application(static::$kernel)->find('app:lyrics:fetch'));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--limit' => '10']), $tester->getDisplay());

        $this->assertSame($web, $this->queuedFetches());
        $firstDelays = array_slice(array_map(
            static fn (Envelope $envelope): ?int => $envelope->last(DelayStamp::class)?->getDelay(),
            $this->asyncTransport()->getSent(),
        ), 0, 3);
        $this->assertSame([0, 3000, 6000], $firstDelays);
        $this->assertSame(1, preg_match('/Job ID: (\S+)/', $tester->getDisplay(), $match));
        $this->assertSame(
            ['name' => 'BulkFetchLyricsCommand', 'status' => 'finished'],
            $this->entityManager->getConnection()->fetchAssociative('SELECT name, status FROM job_monitors WHERE job_id = ?', [$match[1]]),
        );
    }

    public function testARunThatOverlapsAnEarlierOneSkipsTheSongsItQueued(): void
    {
        $songs = array_map(static fn (Uuid $id): string => $id->toString(), $this->createSongs(3));

        $this->assertJsonResponse(
            $this->authenticatedRequest('POST', '/api/admin/lyrics/bulk-fetch', $this->createSuperAdminUser(), ['limit' => 2]),
            200,
            'data',
        );
        $first = $this->queuedFetches();
        $this->assertCount(2, $first);

        // The fetches of the first run have not run yet when the console run starts.
        $tester = new CommandTester(new Application(static::$kernel)->find('app:lyrics:fetch'));
        $this->assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        $all = $this->queuedFetches();
        $this->assertSame(array_unique($all) |> array_values(...), $all, 'No song is queued twice.');
        $this->assertSame(1, preg_match('/Queued (\d+) lyrics fetch/', $tester->getDisplay(), $queued), $tester->getDisplay());
        $this->assertSame(count($all) - 2, (int) $queued[1]);
        foreach ($songs as $songId) {
            $this->assertContains($songId, $all);
        }
    }

    public function testCancellingAFinishedRunInTheJobMonitorSkipsTheFetchesItQueuedOnBothPaths(): void
    {
        /** @var list<string> $lrclibRequests the titles LRCLIB was asked for */
        $lrclibRequests = [];
        $lrclib = $this->createStub(LrclibClientInterface::class);
        $lrclib->method('getBySignature')->willReturnCallback(static function (string $title) use (&$lrclibRequests): null {
            $lrclibRequests[] = $title;

            return null;
        });
        static::getContainer()->set(LrclibClientInterface::class, $lrclib);
        $this->createSongs(2);
        $admin = $this->createSuperAdminUser();

        // A run from the admin page, cancelled in the web job monitor after it finished queueing.
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/admin/lyrics/bulk-fetch', $admin), 200, 'data');
        $webJob = $this->latestBulkFetchJob();
        $detail = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/monitor/jobs/' . $webJob, $admin), 200, 'data')['data'];
        $this->assertSame('finished', $detail['status']);
        $this->assertTrue($detail['cancellable']);
        $this->assertSame(
            ['cancelled' => true],
            $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/monitor/jobs/' . $webJob . '/cancel', $admin), 200, 'data')['data'],
        );
        // The cancel updates the row in SQL; the requests here share one entity manager.
        $this->entityManager->clear();
        $detail = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/monitor/jobs/' . $webJob, $admin), 200, 'data')['data'];
        $this->assertSame('cancelled', $detail['status']);
        $this->assertFalse($detail['cancellable']);
        $this->assertSame(2, $this->handleQueuedFetches());
        $this->assertSame([], $lrclibRequests, 'The fetches of the cancelled run do not call LRCLIB.');
        $tally = $this->latestRun($admin);
        $this->assertSame($webJob, $tally['jobId']);
        $this->assertSame(2, $tally['queued']);
        $this->assertSame([0, 0], [$tally['found'], $tally['noMatch']], 'A fetch skipped because its run was cancelled is not counted.');

        // A run from the console, cancelled with app:monitor:job:cancel.
        $consoleJob = $this->consoleRun();
        $show = new CommandTester(new Application(static::$kernel)->find('app:monitor:job:show'));
        $this->assertSame(Command::SUCCESS, $show->execute(['jobId' => $consoleJob, '--json' => true]));
        $this->assertTrue(json_decode($show->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['cancellable']);
        $cancel = new CommandTester(new Application(static::$kernel)->find('app:monitor:job:cancel'));
        $this->assertSame(Command::SUCCESS, $cancel->execute(['jobId' => $consoleJob]), $cancel->getDisplay());
        $this->assertStringContainsString('skipped', $cancel->getDisplay());
        $this->assertSame('cancelled', $this->jobStatus($consoleJob));
        $this->assertSame(2, $this->handleQueuedFetches());
        $this->assertSame([], $lrclibRequests, 'The fetches of the cancelled run do not call LRCLIB.');

        // Cancelling again changes nothing; a run nobody cancels calls LRCLIB for each song.
        $this->assertSame(Command::SUCCESS, $cancel->execute(['jobId' => $consoleJob]), $cancel->getDisplay());
        $lastJob = $this->consoleRun();
        $this->assertSame(2, $this->handleQueuedFetches());
        $this->assertSame(['Track 0', 'Track 1'], $lrclibRequests);
        $tally = $this->latestRun($admin);
        $this->assertSame($lastJob, $tally['jobId']);
        $this->assertSame(2, $tally['noMatch']);
    }

    /** A song without an artist tag is skipped for that cause, apart from what the other fetches found. */
    public function testABulkRunReportsTheSongsItSkippedAndWhatItsFetchesFound(): void
    {
        $lrclib = $this->createStub(LrclibClientInterface::class);
        $lrclib->method('getBySignature')->willReturnCallback(
            static fn (string $title): ?LrclibResult => $title === 'Track 0'
                ? new LrclibResult(912345, 'Track 0', 'Lyrics admin artist', 'Lyrics admin album', 180.0, false, 'Found lyrics', null)
                : null,
        );
        static::getContainer()->set(LrclibClientInterface::class, $lrclib);
        $this->createSongs(1);
        $this->createSongs(1, credited: false);
        $uncredited = $this->uncreditedSongsWithoutLyrics();
        $admin = $this->createSuperAdminUser();

        $data = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/admin/lyrics/bulk-fetch', $admin), 200, 'data')['data'];
        $this->assertSame(['jobsEnqueued' => 1, 'skippedNoArtist' => $uncredited, 'skippedNoLength' => 0], $data);
        $this->assertGreaterThanOrEqual(1, $uncredited);

        // A worker handles the fetch, and the transport delivers it a second time.
        $sent = $this->asyncTransport()->getSent();
        $this->assertSame(1, $this->handleQueuedFetches());
        $bus = static::getContainer()->get(MessageBusInterface::class);
        foreach ($sent as $envelope) {
            if ($envelope->getMessage() instanceof FetchLyricsCommand) {
                $bus->dispatch(new Envelope($envelope->getMessage(), [new ReceivedStamp('async')]));
            }
        }

        $status = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/admin/lyrics/sync-status', $admin), 200, 'data')['data'];
        $tally = $status['latestRun'];
        $this->assertSame($this->latestBulkFetchJob(), $tally['jobId']);
        $counts = array_intersect_key($tally, array_flip(['queued', 'found', 'noMatch', 'skippedNoArtist', 'skippedNoLength', 'rejected', 'unavailable']));
        $this->assertSame(
            ['queued' => 1, 'found' => 1, 'noMatch' => 0, 'skippedNoArtist' => $uncredited, 'skippedNoLength' => 0, 'rejected' => 0, 'unavailable' => 0],
            $counts,
        );

        $tester = new CommandTester(new Application(static::$kernel)->find('app:lyrics:status'));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $this->assertSame($status, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testARunOverSongsThatAllLackAnArtistQueuesNothingAndStillReportsItsSkippedCounts(): void
    {
        $this->createSongs(2, credited: false);
        $uncredited = $this->uncreditedSongsWithoutLyrics();

        $fetch = new CommandTester(new Application(static::$kernel)->find('app:lyrics:fetch'));
        $this->assertSame(Command::SUCCESS, $fetch->execute(['--json' => true]), $fetch->getDisplay());
        $run = json_decode($fetch->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $run['jobsEnqueued']);
        $this->assertSame($uncredited, $run['skippedNoArtist']);
        $this->assertSame([], $this->queuedFetches());

        $status = new CommandTester(new Application(static::$kernel)->find('app:lyrics:status'));
        $this->assertSame(Command::SUCCESS, $status->execute(['--json' => true]));
        $tally = json_decode($status->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['latestRun'];
        $this->assertSame($run['jobId'], $tally['jobId']);
        $this->assertSame(0, $tally['queued']);
        $this->assertSame($uncredited, $tally['skippedNoArtist']);

        // Nothing waits, so the finished job has nothing to cancel.
        $show = new CommandTester(new Application(static::$kernel)->find('app:monitor:job:show'));
        $this->assertSame(Command::SUCCESS, $show->execute(['jobId' => $run['jobId'], '--json' => true]));
        $this->assertFalse(json_decode($show->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['cancellable']);
    }

    public function testBulkFetchRejectsALimitBelowOne(): void
    {
        $response = $this->authenticatedRequest('POST', '/api/admin/lyrics/bulk-fetch', $this->createSuperAdminUser(), ['limit' => 0]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame([], $this->queuedFetches());
    }

    public function testBulkFetchReturns403ForAdmin(): void
    {
        $user = $this->createAdminUser();
        $response = $this->authenticatedRequest('POST', '/api/admin/lyrics/bulk-fetch', $user);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testBulkFetchReturns403ForUser(): void
    {
        $user = $this->createTestUser();
        $response = $this->authenticatedRequest('POST', '/api/admin/lyrics/bulk-fetch', $user);

        $this->assertSame(403, $response->getStatusCode());
    }

    // --- Sync Status ---

    public function testSyncStatusReturns200ForSuperAdmin(): void
    {
        $user = $this->createSuperAdminUser();
        $response = $this->authenticatedRequest('GET', '/api/admin/lyrics/sync-status', $user);

        $data = $this->assertJsonResponse($response, 200, 'data');

        $this->assertArrayHasKey('lastSyncAt', $data['data']);
        $this->assertArrayHasKey('recentJobs', $data['data']);
        $this->assertArrayHasKey('failedJobs', $data['data']);
        $this->assertArrayHasKey('completedJobs', $data['data']);
        $this->assertIsInt($data['data']['recentJobs']);
        $this->assertIsInt($data['data']['failedJobs']);
        $this->assertIsInt($data['data']['completedJobs']);
    }

    public function testSyncStatusReportsNoRunOnceTheLatestRunsTallyIsGone(): void
    {
        $admin = $this->createAdminUser();
        $this->createSongs(1, credited: false);
        $tester = new CommandTester(new Application(static::$kernel)->find('app:lyrics:fetch'));
        $this->assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());
        $this->assertNotNull($this->latestRun($admin));

        // What expiry does after a day: the tally and the latest-run key are gone.
        $this->forgetRunTallies();

        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/admin/lyrics/sync-status', $admin), 200, 'data')['data'];
        $this->assertArrayHasKey('latestRun', $data);
        $this->assertNull($data['latestRun']);
    }

    public function testSyncStatusCountsTheLyricsJobsTheMonitorRecords(): void
    {
        $admin = $this->createAdminUser();
        $before = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/admin/lyrics/sync-status', $admin), 200, 'data')['data'];
        $this->insertJob('FetchLyricsCommand', 'finished', '2099-01-02 03:04:05');
        $this->insertJob('FetchLyricsCommand', 'failed', new \DateTimeImmutable('-1 day')->format('Y-m-d H:i:s'));
        $this->insertJob('BulkFetchLyricsCommand', 'finished', new \DateTimeImmutable('-30 days')->format('Y-m-d H:i:s'));
        $this->insertJob('SyncAlbumMessage', 'failed', new \DateTimeImmutable('-1 day')->format('Y-m-d H:i:s'));

        $after = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/admin/lyrics/sync-status', $admin), 200, 'data')['data'];

        $this->assertSame($before['recentJobs'] + 2, $after['recentJobs']);
        $this->assertSame($before['completedJobs'] + 2, $after['completedJobs']);
        $this->assertSame($before['failedJobs'] + 1, $after['failedJobs']);
        $this->assertSame(new \DateTimeImmutable('2099-01-02 03:04:05')->format(\DateTimeInterface::ATOM), $after['lastSyncAt']);

        $tester = new CommandTester(new Application(static::$kernel)->find('app:lyrics:status'));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $this->assertSame($after, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testSyncStatusReturns200ForAdmin(): void
    {
        $user = $this->createAdminUser();
        $response = $this->authenticatedRequest('GET', '/api/admin/lyrics/sync-status', $user);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSyncStatusReturns403ForUser(): void
    {
        $user = $this->createTestUser();
        $response = $this->authenticatedRequest('GET', '/api/admin/lyrics/sync-status', $user);

        $this->assertSame(403, $response->getStatusCode());
    }

    /** Runs app:lyrics:fetch and returns its job ID. */
    private function consoleRun(): string
    {
        $tester = new CommandTester(new Application(static::$kernel)->find('app:lyrics:fetch'));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--json' => true]), $tester->getDisplay());

        return json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['jobId'];
    }

    /**
     * Handles the queued lyrics fetches as a worker does once they are due, and empties the queue.
     *
     * @return int the fetches handled
     */
    private function handleQueuedFetches(): int
    {
        $bus = static::getContainer()->get(MessageBusInterface::class);
        $handled = 0;
        foreach ($this->asyncTransport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if (!$message instanceof FetchLyricsCommand) {
                continue;
            }
            $bus->dispatch(new Envelope($message, [new ReceivedStamp('async')]));
            ++$handled;
        }
        $this->asyncTransport()->reset();

        return $handled;
    }

    /** @return array<string, mixed>|null the `latestRun` of the sync status */
    private function latestRun(User $admin): ?array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/admin/lyrics/sync-status', $admin), 200, 'data')['data']['latestRun'];
    }

    /** Songs without lyrics and without a primary artist credit, which a bulk run skips for a missing artist. */
    private function uncreditedSongsWithoutLyrics(): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM songs s
             WHERE NOT EXISTS (SELECT 1 FROM lyrics l WHERE l.song_id = s.id)
               AND NOT EXISTS (SELECT 1 FROM artist_song a WHERE a.song_id = s.id AND a.role = 'primary')",
        );
    }

    /** The job ID of the latest bulk fetch the job monitor recorded. */
    private function latestBulkFetchJob(): string
    {
        $jobId = $this->entityManager->getConnection()->fetchOne(
            "SELECT job_id FROM job_monitors WHERE name = 'BulkFetchLyricsCommand' ORDER BY created_at DESC, id DESC LIMIT 1",
        );
        $this->assertIsString($jobId, 'The run is recorded in the job monitor.');

        return $jobId;
    }

    private function jobStatus(string $jobId): string|false
    {
        return $this->entityManager->getConnection()->fetchOne('SELECT status FROM job_monitors WHERE job_id = ?', [$jobId]);
    }

    /** @param list<Uuid> $songs */
    private function giveArtist(array $songs): void
    {
        $conn = $this->entityManager->getConnection();
        $now = new \DateTimeImmutable()->format('Y-m-d H:i:s');
        $artistId = Uuid::v7()->toString();
        $conn->executeStatement(
            'INSERT INTO artists (id, public_id, name, locked_fields, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$artistId, new PublicId()->toString(), 'Lyrics admin artist', '{}', $now, $now],
        );
        foreach ($songs as $songId) {
            $conn->executeStatement(
                "INSERT INTO artist_song (id, artist_id, song_id, role, credited_name) VALUES (?, ?, ?, 'primary', 'Lyrics admin artist')",
                [Uuid::v7()->toString(), $artistId, $songId->toString()],
            );
        }
    }

    private function asyncTransport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        $this->assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /** Removes every bulk run's tally and the latest-run key. */
    private function forgetRunTallies(): void
    {
        static::getContainer()->get(RedisClientFactory::class)->borrow(static function (\Redis $redis): void {
            $keys = [];
            $cursor = null;
            // SCAN, not KEYS: KEYS is outside the application user's ACL.
            while (($batch = $redis->scan($cursor, 'lyrics:fetch:run:*', 1000)) !== false) {
                $keys = [...$keys, ...$batch];
            }
            $redis->del(['lyrics:fetch:latest_run', ...$keys]);
        });
    }

    /** Removes the queued marks of the fetches this test queued. */
    private function forgetQueuedFetches(): void
    {
        $marks = static::getContainer()->get(QueuedLyricsFetchesInterface::class);
        foreach ($this->queuedFetches() as $songId) {
            $marks->clearQueued(Uuid::fromString($songId));
        }
    }

    /** @return list<string> the song IDs of the queued lyrics fetches, in queue order */
    private function queuedFetches(): array
    {
        $songIds = [];
        foreach ($this->asyncTransport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof FetchLyricsCommand) {
                $songIds[] = $message->getSongId()->toString();
            }
        }

        return $songIds;
    }

    private function insertJob(string $name, string $status, string $createdAt): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO job_monitors (id, job_id, name, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)',
            [Uuid::v7()->toString(), new PublicId()->toString(), $name, $status, $createdAt, $createdAt],
        );
    }

    private function giveOwnLyrics(Uuid $songId, string $lyrics): void
    {
        $this->entityManager->getConnection()->executeStatement('UPDATE songs SET lyrics = ? WHERE id = ?', [$lyrics, $songId->toString()]);
        $this->entityManager->clear();
    }

    /**
     * Songs of 180 s, credited to one artist unless $credited is false.
     *
     * @return list<Uuid>
     */
    private function createSongs(int $count, bool $credited = true): array
    {
        $conn = $this->entityManager->getConnection();
        $now = new \DateTimeImmutable()->format('Y-m-d H:i:s');
        $libraryId = Uuid::v7();
        $albumId = Uuid::v7();
        $conn->executeStatement(
            'INSERT INTO libraries (id, public_id, slug, name, path, type, sort_order, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$libraryId->toString(), new PublicId()->toString(), 'lyrics-admin-' . (random_bytes(4) |> bin2hex(...)), 'Lyrics admin', '/music/lyrics-admin', 'music', 0, $now, $now],
        );
        $conn->executeStatement(
            'INSERT INTO albums (id, public_id, library_id, title, type, locked_fields, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$albumId->toString(), new PublicId()->toString(), $libraryId->toString(), 'Lyrics admin album', 'studio', '{}', $now, $now],
        );

        $songs = [];
        for ($i = 0; $i < $count; ++$i) {
            $songId = Uuid::v7();
            $songs[] = $songId;
            $conn->executeStatement(
                'INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, length, locked_fields, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$songId->toString(), new PublicId()->toString(), $albumId->toString(), 'Track ' . $i, '/music/lyrics-admin/' . $i . '.flac', 1000, 'audio/flac', 180.0, '{}', $now, $now],
            );
        }
        if ($credited) {
            $this->giveArtist($songs);
        }
        $this->entityManager->clear();

        return $songs;
    }
}

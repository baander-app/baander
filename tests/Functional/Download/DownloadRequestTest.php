<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Auth\Domain\Model\User;
use App\Download\Application\Port\DownloadFilesInterface;
use App\Download\Application\Port\DownloadStorageSpaceInterface;
use App\Download\Domain\Model\OfflineDownload;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Download\StubDownloadStorageSpace;
use App\Tests\Fixtures\Download\StubOfflineEncode;
use App\Tests\Functional\Auth\SetsUpGuests;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The download routes over the real choices, queue, admission and work source. The media worker's
 * encode is a stand-in: it measures every quality level at one size, runs a hook the test sets
 * during the encode, and writes a small file.
 */
final class DownloadRequestTest extends TestCase
{
    use DownloadSources;
    use SetsUpGuests;

    private const string URI = '/api/downloads';

    /** The source's duration in DownloadSources, in seconds. */
    private const int DURATION = 1500;

    private StubOfflineEncode $encode;
    private StubDownloadStorageSpace $space;

    private Connection $connection;

    /** @var list<string> */
    private array $downloadDirectories = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->entityManager->getConnection();
        $this->encode = new StubOfflineEncode();
        $this->space = new StubDownloadStorageSpace();
        $container = self::getContainer();
        $container->set(OfflineEncodeInterface::class, $this->encode);
        $container->set(DownloadStorageSpaceInterface::class, $this->space);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->downloadDirectories);
        parent::tearDown();
    }

    public function testAnOfflineReportObservedBeforeANewerOnlineViewingLeavesTheNewerResumePoint(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $movie = $this->connection->fetchOne(
            'SELECT movie.public_id FROM movie_video link JOIN movies movie ON movie.id = link.movie_id WHERE link.video_id = :video',
            ['video' => $video->getId()->toString()],
        );
        self::assertIsString($movie);
        $uri = '/api/activity/videos/' . $video->getPublicId()->toString() . '/progress';
        $online = (new DateTimeImmutable('-2 days'))->setTime(12, 0, 0);
        $offline = $online->modify('-1 day');
        $report = fn (float $position, string $action, DateTimeImmutable $at): array => $this->assertJsonResponse(
            $this->authenticatedRequest('POST', $uri, $member, [
                'titleKind' => 'movie',
                'titleId' => $movie,
                'positionSeconds' => $position,
                'action' => $action,
                'reportedAt' => $at->format(DateTimeInterface::ATOM),
            ]),
            200,
            'data',
        )['data'];

        self::assertSame(['recorded' => true], $report(12.0, 'pause', $online));
        self::assertSame(['recorded' => false], $report(40.0, 'pause', $offline));

        $resume = $this->connection->fetchAssociative(
            'SELECT position_seconds, reported_at FROM resume_positions WHERE user_id = :user AND video_id = :video',
            ['user' => $member->getId()->toString(), 'video' => $video->getId()->toString()],
        );
        self::assertIsArray($resume);
        self::assertSame(12.0, (float) $resume['position_seconds']);
        self::assertEquals($online, new DateTimeImmutable($resume['reported_at']));
    }

    public function testCreatingADownloadAnswers201AndARepeatOfItsRequestIdAnswersTheSameDownload(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $body = $this->requestBody($video, $device, ['rateMode' => 'bitrate', 'rateValue' => 4_000_000]);

        $response = $this->authenticatedRequest('POST', self::URI, $member, $body);
        $created = $this->assertJsonResponse($response, 201, 'data')['data'];
        $repeat = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $member, $body), 200, 'data')['data'];

        self::assertSame(self::URI . '/' . $created['id'], $response->headers->get('Location'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame(
            [$video->getPublicId()->toString(), $device->toString(), 'queued', null, 'slot', 0, 1, null],
            [$created['video'], $created['device'], $created['state'], $created['stage'], $created['reason'], $created['progressPercent'], $created['queuePosition'], $created['estimate']],
        );
        self::assertSame(['original' => false, 'resolution' => 'source', 'videoCodec' => 'h264', 'rateMode' => 'bitrate', 'rateValue' => 4_000_000, 'audioStreams' => [1], 'subtitles' => [], 'burnInSubtitle' => null, 'keepHdr' => false], $created['selection']);
        self::assertSame($created, $repeat);
        self::assertSame(1, $this->countDownloads($member));
        self::assertSame(
            OfflineDownload::reservationFor(4_000_000 * self::DURATION / 8),
            $this->reservedBytes($created['id']),
            'Four megabits a second over the source\'s 1,500 seconds, reserved 2.2 times before the first encode.',
        );
    }

    public function testAQualityLevelReservesFromAFreshEstimateOrFromItsOwnSamples(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $estimated = $this->video($library);
        $unmeasured = $this->video($library);
        $device = $this->device($member);
        $quality = ['rateMode' => 'quality', 'rateValue' => 3];
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . '/estimates', $member, [
            'video' => $estimated->getPublicId()->toString(),
            'device' => [...self::capabilities(), 'screenClass' => 'phone'],
            'selection' => ['resolution' => 'source', 'videoCodec' => 'h264', 'audioStreams' => [1], ...$quality],
        ]), 202);
        $this->work();

        $fromEstimate = $this->create($member, $estimated, $device, $quality);
        $fromSamples = $this->create($member, $unmeasured, $device, $quality);

        self::assertSame(['queued', 'slot', StubOfflineEncode::MEASURED_BYTES], [$fromEstimate['state'], $fromEstimate['reason'], $fromEstimate['estimate']['estimatedBytes'] ?? null]);
        self::assertSame(OfflineDownload::reservationFor(StubOfflineEncode::MEASURED_BYTES), $this->reservedBytes($fromEstimate['id']));
        self::assertSame(['queued', 'slot', null, 0], [$fromSamples['state'], $fromSamples['reason'], $fromSamples['estimate'], $this->reservedBytes($fromSamples['id'])]);

        $this->work();

        $this->downloadDirectory($fromEstimate['id']);
        $this->downloadDirectory($fromSamples['id']);
        $prepared = $this->show($member, $fromSamples['id']);
        self::assertSame(['ready', StubOfflineEncode::MEASURED_BYTES, strlen('prepared download')], [$prepared['state'], $prepared['estimate']['estimatedBytes'] ?? null, $prepared['fileBytes']]);
        self::assertSame(OfflineDownload::reservationFor(StubOfflineEncode::MEASURED_BYTES), $this->reservedBytes($fromSamples['id']));
        self::assertSame(hash('sha256', 'prepared download'), $prepared['sha256']);
    }

    public function testAnOriginalIsPreparedByItsChecksumWithoutASlotOrAReservation(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library, filename: 'film.mp4', containerFormat: 'mov,mp4,m4a,3gp,3g2,mj2');

        $original = $this->create($member, $video, $this->device($member), ['original' => true]);

        self::assertSame(['preparing', 'checksum', null, null], [$original['state'], $original['stage'], $original['reason'], $original['queuePosition']]);
        self::assertSame(0, $this->reservedBytes($original['id']));
        self::assertSame([], $this->claimable());
    }

    public function testAMemberAtTheirLimitOfDownloadsAtOnceIsRefusedUntilOneEnds(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $this->setUserSetting($member, 'download.max_active', 1);
        $first = $this->requestBody($video, $device, ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $created = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $member, $first), 201, 'data')['data'];

        $second = $this->authenticatedRequest('POST', self::URI, $member, $this->requestBody($video, $device, ['rateMode' => 'size', 'rateValue' => 200_000_000]));
        $repeat = $this->authenticatedRequest('POST', self::URI, $member, $first);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . '/' . $created['id'], $member), 200);
        $afterCancel = $this->authenticatedRequest('POST', self::URI, $member, $this->requestBody($video, $device, ['rateMode' => 'size', 'rateValue' => 200_000_000]));

        self::assertSame('active_limit', $this->assertJsonResponse($second, 409, 'error')['error']['details']['reason']);
        $this->assertJsonResponse($repeat, 200);
        $this->assertJsonResponse($afterCancel, 201);
    }

    public function testAMemberWhoMayNotDownloadIsRefusedWithTheReason(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $this->setUserSetting($member, 'download.allowed', false);
        $guest = $this->createGuest(GuestAccountExpiry::Never, [$library->getSlug()])->user;

        $disabled = $this->authenticatedRequest('POST', self::URI, $member, $this->requestBody($video, $this->device($member)));
        $guestRequest = $this->authenticatedRequest('POST', self::URI, $guest, $this->requestBody($video, $this->device($guest)));

        self::assertSame('downloads_disabled', $this->assertJsonResponse($disabled, 403, 'error')['error']['details']['reason']);
        self::assertSame('guest_account', $this->assertJsonResponse($guestRequest, 403, 'error')['error']['details']['reason']);
        self::assertSame(0, $this->countDownloads($member) + $this->countDownloads($guest));
    }

    public function testARequestIsCheckedAgainstTheMembersDevicesAndTheChoices(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);

        $theirDevice = $this->authenticatedRequest('POST', self::URI, $member, $this->requestBody($video, $this->device($this->viewer($library))));
        $unknownDevice = $this->authenticatedRequest('POST', self::URI, $member, $this->requestBody($video, new PublicId()));
        $aboveSource = $this->authenticatedRequest('POST', self::URI, $member, $this->requestBody($video, $device, ['resolution' => '4K']));
        $noTrack = $this->authenticatedRequest('POST', self::URI, $member, $this->requestBody($video, $device, ['audioStreams' => [7]]));
        $outside = $this->authenticatedRequest('POST', self::URI, $member, $this->requestBody($this->video($this->library()), $device));
        $noRequestId = $this->authenticatedRequest('POST', self::URI, $member, ['requestId' => 'again', ...array_diff_key($this->requestBody($video, $device), ['requestId' => true])]);

        self::assertSame('unknown_device', $this->assertJsonResponse($theirDevice, 422, 'error')['error']['details']['reason']);
        self::assertSame('unknown_device', $this->assertJsonResponse($unknownDevice, 422, 'error')['error']['details']['reason']);
        self::assertSame('above_source', $this->assertJsonResponse($aboveSource, 422, 'error')['error']['details']['reason']);
        $this->assertJsonResponse($noTrack, 400, 'error');
        $this->assertJsonResponse($outside, 404, 'error');
        $this->assertJsonResponse($noRequestId, 422, 'error');
        self::assertSame(0, $this->countDownloads($member));
    }

    public function testWithTheStorageFullANewDownloadWaitsAndNoPreparedFileIsRemoved(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $this->setStorageLimit(1);
        $reserved = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $unfetched = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 300_000_000]);
        $this->prepare($unfetched['id'], 600_000_000);

        $waiting = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 200_000_000]);
        $behind = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 40_000_000]);

        self::assertSame(['queued', 'storage', 1], [$waiting['state'], $waiting['reason'], $waiting['queuePosition']], '220 MB reserved and a 600 MB file leave no room for 440 MB under 1 GiB.');
        self::assertSame(['queued', 'storage', 2], [$behind['state'], $behind['reason'], $behind['queuePosition']], 'A download that fits waits behind the one queued before it.');
        self::assertSame(['queued', 'slot'], [$this->show($member, $reserved['id'])['state'], $this->show($member, $reserved['id'])['reason']]);
        self::assertSame('ready', $this->show($member, $unfetched['id'])['state']);
        self::assertFileExists($this->downloadDirectory($unfetched['id']) . '/file.mp4');
        self::assertNotContains($this->rowId($waiting['id']), $this->claimable());

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . '/' . $unfetched['id'], $member), 200);

        self::assertSame(['queued', 'slot'], [$this->show($member, $waiting['id'])['state'], $this->show($member, $waiting['id'])['reason']], 'The freed storage admits the waiting downloads in order.');
        self::assertSame('slot', $this->show($member, $behind['id'])['reason']);
    }

    public function testAReservationTheStorageLimitCanNeverHoldFailsAtOnce(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $this->setStorageLimit(1);

        $tooLarge = $this->create($member, $video, $this->device($member), ['rateMode' => 'bitrate', 'rateValue' => 4_000_000]);

        self::assertSame(['failed', 'server_storage_full', null], [$tooLarge['state'], $tooLarge['reason'], $tooLarge['queuePosition']]);
        self::assertSame([], $this->claimable());
    }

    public function testADownloadWaitsWhileTheFileSystemCannotHoldItsReservation(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $this->space->free = 400_000_000;

        $waiting = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 200_000_000]);
        $this->space->free = 500_000_000;
        $second = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 100_000_000]);

        self::assertSame('storage', $waiting['reason'], '440 MB do not fit in 400 MB free.');
        self::assertSame('slot', $this->show($member, $waiting['id'])['reason'], 'The next request admits the download that waited first.');
        self::assertSame('storage', $second['reason'], 'The 440 MB just admitted leave 60 MB of the free space.');

        $this->space->free = 661_000_000;
        $third = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 40_000_000]);
        self::assertSame('slot', $this->show($member, $second['id'])['reason']);
        self::assertSame('storage', $third['reason']);
    }

    public function testADownloadTheFileSystemCouldNeverHoldHoldsNoOtherOneBack(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $this->space->free = 100_000_000;
        $tooLarge = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 400_000_000]);
        $smaller = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 100_000_000]);

        self::assertSame(['storage', 'storage'], [$tooLarge['reason'], $smaller['reason']], 'Neither 880 MB nor 220 MB fit in 100 MB free.');

        $this->space->free = 320_000_000;
        $next = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 40_000_000]);

        self::assertSame('storage', $this->show($member, $tooLarge['id'])['reason'], 'It waits until someone makes room on the disk.');
        self::assertSame('slot', $this->show($member, $smaller['id'])['reason']);
        self::assertSame('slot', $next['reason'], 'The 220 MB just admitted leave 100 MB for its 88 MB.');
    }

    public function testADownloadThatOthersCanStillMakeRoomForKeepsItsTurn(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $prepared = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 300_000_000]);
        $this->prepare($prepared['id'], 700_000_000);
        $file = fopen($this->downloadDirectory($prepared['id']) . '/file.mp4', 'r+');
        self::assertIsResource($file);
        ftruncate($file, 700_000_000);
        fclose($file);
        $this->space->free = 300_000_000;

        $waiting = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 400_000_000]);
        $behind = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 40_000_000]);

        self::assertSame(['storage', 'storage'], [$waiting['reason'], $behind['reason']], 'Without the 700 MB file the disk holds 880 MB.');
    }

    /** Every request for a download waits for the admission lock, and a slow disk takes long to read all directories. */
    public function testTheStorageIsMeasuredBeforeTheTransactionWithTheAdmissionLock(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $outside = $this->connection->getTransactionNestingLevel();
        $measured = [];
        $files = self::createStub(DownloadFilesInterface::class);
        $files->method('storedBytes')->willReturnCallback(function () use (&$measured): int {
            $measured[] = $this->connection->getTransactionNestingLevel();

            return 700_000_000;
        });
        self::getContainer()->set(DownloadFilesInterface::class, $files);
        $this->space->free = 300_000_000;

        $waiting = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 400_000_000]);
        $behind = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 40_000_000]);

        self::assertSame(['storage', 'storage'], [$waiting['reason'], $behind['reason']]);
        self::assertSame([$outside], $measured, 'Once, for the second request, which another one waits before.');
    }

    public function testTheListShowsQueuePositionsPausedFirstThenInOrderOfCreation(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $other = $this->viewer($library);
        $this->create($other, $video, $this->device($other), ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $first = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $paused = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $last = $this->create($member, $this->video($library), $this->device($member), ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'paused', reason = 'live_playback', stage = 'video' WHERE public_id = ?", [$paused['id']]);

        $list = $this->list($member);
        $toDevice = $this->list($member, '?device=' . $device->toString());

        self::assertSame([$last['id'], $paused['id'], $first['id']], array_column($list, 'id'), 'Newest first.');
        self::assertSame([4, 1, 3], array_column($list, 'queuePosition'), 'The paused download first, then the other member\'s and the member\'s own by creation.');
        self::assertSame(['paused', 'live_playback', 'video'], [$list[1]['state'], $list[1]['reason'], $list[1]['stage']]);
        self::assertSame([$paused['id'], $first['id']], array_column($toDevice, 'id'));
        $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . '?device=not-a-public-id', $member), 400);
    }

    public function testCancellingAPreparingDownloadStopsItsMediaWorker(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $download = $this->create($member, $this->video($library), $this->device($member), ['rateMode' => 'bitrate', 'rateValue' => 400_000]);
        $during = null;
        $this->encode->duringEncode = function () use ($member, $download, &$during): void {
            $during = $this->show($member, $download['id'])['state'];
            $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . '/' . $download['id'], $member), 200);
        };

        $this->work();

        $cancelled = $this->show($member, $download['id']);
        self::assertSame('preparing', $during);
        self::assertFalse($this->encode->proceeded, 'The work child finds its download cancelled at its next write.');
        self::assertSame(['cancelled', 'member', null], [$cancelled['state'], $cancelled['reason'], $cancelled['stage']]);
        self::assertFileDoesNotExist($this->downloadDirectory($download['id']) . '/file.mp4');
    }

    public function testDeletingADownloadThatEndedAnswersItAsItEnded(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $download = $this->create($member, $this->video($library), $this->device($member), ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'failed', reason = 'encode_failed' WHERE public_id = ?", [$download['id']]);

        $deleted = $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . '/' . $download['id'], $member), 200, 'data')['data'];

        self::assertSame(['failed', 'encode_failed'], [$deleted['state'], $deleted['reason']]);
    }

    public function testRetryingAFailedDownloadWhoseSourceHoldsQueuesTheSameDownloadAgain(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $download = $this->create($member, $this->video($library), $this->device($member), ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $this->connection->executeStatement(
            "UPDATE offline_downloads SET state = 'failed', reason = 'encoder_unavailable', stage = 'video', progress_percent = 40, queued_at = queued_at - interval '1 hour' WHERE public_id = ?",
            [$download['id']],
        );
        $failedAt = $this->show($member, $download['id'])['queuedAt'];

        $retried = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . '/' . $download['id'] . '/retry', $member), 200, 'data')['data'];
        $again = $this->authenticatedRequest('POST', self::URI . '/' . $download['id'] . '/retry', $member);

        self::assertSame([$download['id'], 'queued', 'slot', null, 0, 1], [$retried['id'], $retried['state'], $retried['reason'], $retried['stage'], $retried['progressPercent'], $retried['queuePosition']]);
        self::assertGreaterThan($failedAt, $retried['queuedAt'], 'A retry joins the back of the queue.');
        self::assertSame('not_retryable', $this->assertJsonResponse($again, 409, 'error')['error']['details']['reason']);
        self::assertSame(1, $this->countDownloads($member));
    }

    public function testRetryingAFailedDownloadOfAChangedSourceStartsANewDownloadOnce(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $download = $this->create($member, $video, $this->device($member), ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'failed', reason = 'source_changed' WHERE public_id = ?", [$download['id']]);
        file_put_contents($video->getPath(), random_bytes(8192));

        $response = $this->authenticatedRequest('POST', self::URI . '/' . $download['id'] . '/retry', $member);
        $replacement = $this->assertJsonResponse($response, 201, 'data')['data'];
        $repeat = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . '/' . $download['id'] . '/retry', $member), 200, 'data')['data'];

        self::assertNotSame($download['id'], $replacement['id']);
        self::assertSame(self::URI . '/' . $replacement['id'], $response->headers->get('Location'));
        self::assertSame([$download['selection'], $download['device'], 'queued', 'slot'], [$replacement['selection'], $replacement['device'], $replacement['state'], $replacement['reason']]);
        self::assertSame($replacement['id'], $repeat['id']);
        self::assertSame('failed', $this->show($member, $download['id'])['state']);
        self::assertSame(2, $this->countDownloads($member));
    }

    public function testRetryingAChangedSourceIsOfferedAfreshToTheDeviceAsItsRequestDeclaredIt(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $device = $this->device($member);
        $plays = ['containers' => ['matroska'], 'audioCodecs' => ['aac']];
        $video = $this->video($library, width: 1280, height: 720);
        $failed = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', self::URI, $member, array_replace_recursive($this->requestBody($video, $device, ['original' => true]), ['device' => $plays])),
            201,
            'data',
        )['data']['id'];
        $converted = $this->create($member, $video, $device, ['rateMode' => 'size', 'rateValue' => 100_000_000])['id'];
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'failed', reason = 'source_changed' WHERE user_id = ?", [$member->getId()->toString()]);
        $this->setUserSetting($member, 'download.max_quality', '720p');
        file_put_contents($video->getPath(), random_bytes(8192));
        $this->connection->executeStatement(
            "UPDATE videos SET width = 1920, height = 1080, probe = probe::jsonb || '{\"width\": 1920, \"height\": 1080}' || jsonb_build_object('audioStreams', jsonb_set((probe::jsonb)->'audioStreams', '{0,streamIndex}', '2')) WHERE id = ?",
            [$video->getId()->toString()],
        );
        $this->entityManager->clear();

        $overTheCap = $this->authenticatedRequest('POST', self::URI . '/' . $failed . '/retry', $member);

        self::assertSame('user_cap', $this->assertJsonResponse($overTheCap, 409, 'error')['error']['details']['reason']);
        self::assertSame(2, $this->countDownloads($member));

        $this->setUserSetting($member, 'download.max_quality', 'unlimited');
        $replacement = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . '/' . $failed . '/retry', $member), 201, 'data')['data'];
        $withoutItsTrack = $this->authenticatedRequest('POST', self::URI . '/' . $converted . '/retry', $member);
        self::assertSame('source_changed', $this->assertJsonResponse($withoutItsTrack, 409, 'error')['error']['details']['reason']);
        self::assertSame([true, 'preparing', 'checksum'], [$replacement['selection']['original'], $replacement['state'], $replacement['stage']], 'The device plays Matroska, as the failed download\'s request said.');
    }

    public function testRetryingADownloadThatKeptNoDeviceDoesNotReplaceAChangedSource(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $download = $this->create($member, $video, $this->device($member), ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $this->assign($download['id'], "state = 'failed', reason = 'source_changed', device_capabilities = '{}'");
        file_put_contents($video->getPath(), random_bytes(8192));

        $retry = $this->authenticatedRequest('POST', self::URI . '/' . $download['id'] . '/retry', $member);

        self::assertSame('source_changed', $this->assertJsonResponse($retry, 409, 'error')['error']['details']['reason']);
        self::assertSame(1, $this->countDownloads($member));
    }

    public function testRetryingWithTheStorageFullWaitsForStorage(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => ['download.storage_limit_gb' => 1]]), 200);
        $size = ['rateMode' => 'size', 'rateValue' => 300_000_000];
        $failed = $this->create($member, $video, $device, $size)['id'];
        $this->assign($failed, "state = 'failed', reason = 'encode_failed'");
        $holding = $this->create($member, $video, $device, $size);

        $retried = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . '/' . $failed . '/retry', $member), 200, 'data')['data'];

        self::assertSame('slot', $holding['reason']);
        self::assertSame(['queued', 'storage'], [$retried['state'], $retried['reason']]);
    }

    public function testRetryingAtTheMembersLimitOfDownloadsAtOnceIsRefused(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $device = $this->device($member);
        $size = ['rateMode' => 'size', 'rateValue' => 100_000_000];
        $failed = $this->create($member, $video, $device, $size)['id'];
        $this->assign($failed, "state = 'failed', reason = 'encode_failed'");
        $this->setUserSetting($member, 'download.max_active', 1);
        $this->create($member, $video, $device, $size);

        $retry = $this->authenticatedRequest('POST', self::URI . '/' . $failed . '/retry', $member);

        self::assertSame('active_limit', $this->assertJsonResponse($retry, 409, 'error')['error']['details']['reason']);
        self::assertSame('failed', $this->show($member, $failed)['state']);
    }

    public function testRetryingIsRefusedOnceTheMemberMayNoLongerDownload(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $download = $this->create($member, $this->video($library), $this->device($member), ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'failed', reason = 'encode_failed' WHERE public_id = ?", [$download['id']]);
        $this->setUserSetting($member, 'download.allowed', false);

        $retry = $this->authenticatedRequest('POST', self::URI . '/' . $download['id'] . '/retry', $member);

        self::assertSame('downloads_disabled', $this->assertJsonResponse($retry, 403, 'error')['error']['details']['reason']);
        self::assertSame('failed', $this->show($member, $download['id'])['state']);
    }

    public function testAnotherMembersDownloadIsNotFound(): void
    {
        $library = $this->library();
        $owner = $this->viewer($library);
        $download = $this->create($owner, $this->video($library), $this->device($owner), ['rateMode' => 'size', 'rateValue' => 100_000_000]);
        $stranger = $this->viewer($library);

        foreach ([['GET', ''], ['DELETE', ''], ['POST', '/retry']] as [$method, $suffix]) {
            $this->assertJsonResponse($this->authenticatedRequest($method, self::URI . '/' . $download['id'] . $suffix, $stranger), 404, 'error');
        }
        self::assertSame([], $this->list($stranger));
        self::assertSame('queued', $this->show($owner, $download['id'])['state']);
    }

    public function testADelegatedTokenReachesEveryDownloadRouteWithTheLibraryScopeOnly(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $body = $this->requestBody($video, $this->device($member), ['rateMode' => 'size', 'rateValue' => 100_000_000]);

        $created = $this->assertJsonResponse($this->delegatedRequest('POST', self::URI, $member, ['library'], $body), 201, 'data')['data'];
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'failed', reason = 'encode_failed' WHERE public_id = ?", [$created['id']]);
        $listed = $this->delegatedRequest('GET', self::URI, $member, ['library']);
        $shown = $this->delegatedRequest('GET', self::URI . '/' . $created['id'], $member, ['library']);
        $retried = $this->delegatedRequest('POST', self::URI . '/' . $created['id'] . '/retry', $member, ['library']);
        $deleted = $this->delegatedRequest('DELETE', self::URI . '/' . $created['id'], $member, ['library']);
        $withProfile = $this->delegatedRequest('GET', self::URI, $member, ['profile']);

        $this->assertJsonResponse($listed, 200);
        $this->assertJsonResponse($shown, 200);
        $this->assertJsonResponse($retried, 200);
        self::assertSame('cancelled', $this->assertJsonResponse($deleted, 200, 'data')['data']['state']);
        self::assertSame(403, $withProfile->getStatusCode(), (string) $withProfile->getContent());
    }

    /** @return list<array<string, mixed>> */
    private function list(User $member, string $query = ''): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $query, $member), 200, 'data')['data'];
    }

    /** Marks the download ready with a file of the size on the server, as a finished encode leaves it. */
    private function prepare(string $download, int $fileBytes): void
    {
        $this->connection->executeStatement(
            "UPDATE offline_downloads SET state = 'ready', stage = NULL, reason = NULL, file_bytes = ?, sha256 = ?, ready_at = CURRENT_TIMESTAMP WHERE public_id = ?",
            [$fileBytes, str_repeat('ab', 32), $download],
        );
        $directory = $this->downloadDirectory($download);
        mkdir($directory, 0700, true);
        file_put_contents($directory . '/file.mp4', 'prepared download');
    }

    private function downloadDirectory(string $download): string
    {
        $directory = (string) $_SERVER['CONVERT_STORAGE_PATH'] . '/downloads/' . $download;
        $this->downloadDirectories[] = $directory;

        return $directory;
    }

    private function rowId(string $download): string
    {
        return (string) $this->connection->fetchOne('SELECT id FROM offline_downloads WHERE public_id = ?', [$download]);
    }

    private function reservedBytes(string $download): int
    {
        return (int) $this->connection->fetchOne('SELECT reserved_bytes FROM offline_downloads WHERE public_id = ?', [$download]);
    }

    private function countDownloads(User $member): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM offline_downloads WHERE user_id = ?', [$member->getId()->toString()]);
    }

    private function setStorageLimit(int $gigabytes): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => ['download.storage_limit_gb' => $gigabytes]]), 200);
    }
}

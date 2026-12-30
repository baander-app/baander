<?php

declare(strict_types=1);

namespace Tests\Unit\Transcode\Application\CommandHandler;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Command\SweepTranscodeCacheCommand;
use App\Transcode\Application\CommandHandler\SweepTranscodeCacheHandler;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\Model\TranscodeSessionState;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SessionPriority;
use App\Transcode\Domain\ValueObject\SessionState;
use App\Transcode\Domain\ValueObject\TranscodeStatus;
use App\Transcode\Infrastructure\Storage\DiscMenuFiles;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
use App\Transcode\Interface\Console\SweepTranscodeCacheCommand as SweepTranscodeCacheConsoleCommand;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * Unit tests for SweepTranscodeCacheHandler.
 *
 * Covers the six sweep-policy scenarios:
 * TTL eviction, active-job protection, active-session protection, TTL
 * retention, LRU size-budget eviction, and dry-run reporting. Uses a real
 * temp filesystem so file mtimes drive the TTL and LRU decisions exactly as
 * they do in production.
 */
final class SweepTranscodeCacheHandlerTest extends TestCase
{
    private string $cacheRoot;
    private TranscodeJobPortInterface $jobPort;
    private TranscodeSessionPortInterface $sessionPort;
    private TranscodeStoragePortInterface $storage;
    /** @var array<string, list<TranscodeJob>> */
    private array $jobsByVideo = [];
    /** @var array<string, list<TranscodeSession>> */
    private array $sessionsByJob = [];
    private DiscMenuFiles $discMenuFiles;
    private DiscMenuSessionStoreInterface $discMenuSessions;
    /** @var list<string> disc menu sessions a worker may still write files for */
    private array $retainingDiscMenus = [];
    /** @var list<list<string>> the sessions of each lookup */
    private array $discMenuLookups = [];
    /** @var list<int> what each failure of lapsed disc menu sessions fails, in order; later ones fail none */
    private array $lapsedDiscMenuBatches = [];
    /** @var list<int> what each purge of final disc menu sessions deletes, in order; later purges delete none */
    private array $finalDiscMenuBatches = [];
    /** @var list<array{string, int}> each statement on disc menu sessions, in order, with its limit */
    private array $discMenuSessionStatements = [];
    /** @var list<int> the limit of each purge of final disc menu sessions */
    private array $finalDiscMenuPurges = [];
    /** What the purge of final disc menu sessions throws, if anything. */
    private ?RuntimeException $finalDiscMenuFailure = null;

    protected function setUp(): void
    {
        $this->cacheRoot = sys_get_temp_dir() . '/baander_sweep_' . bin2hex(random_bytes(8));
        @mkdir($this->cacheRoot, recursive: true);

        // Real storage implementation bound to the temp cache root so file
        // mtimes, directory sizes, and deletions behave exactly as in prod.
        $this->storage = $this->buildRealStorage();

        $this->jobPort = $this->createStub(TranscodeJobPortInterface::class);
        $this->sessionPort = $this->createStub(TranscodeSessionPortInterface::class);

        $this->jobPort->method('findActiveByVideo')->willReturnCallback(fn (Uuid $v) => $this->jobsByVideo[$v->toString()] ?? []);
        $this->sessionPort->method('findByJob')->willReturnCallback(function (Uuid $jobId) {
            return $this->sessionsByJob[$jobId->toString()] ?? [];
        });

        $this->discMenuFiles = new DiscMenuFiles($this->cacheRoot);
        $this->discMenuSessions = $this->createStub(DiscMenuSessionStoreInterface::class);
        $this->discMenuSessions->method('retainingFiles')->willReturnCallback(function (array $ids): array {
            $this->discMenuLookups[] = array_map(static fn (Uuid $id): string => $id->toString(), $ids);

            return array_values(array_filter($ids, fn (Uuid $id): bool => in_array($id->toString(), $this->retainingDiscMenus, true)));
        });
        $this->discMenuSessions->method('failLapsedSessions')->willReturnCallback(function (int $limit): int {
            $this->discMenuSessionStatements[] = ['fail lapsed', $limit];

            return array_shift($this->lapsedDiscMenuBatches) ?? 0;
        });
        $this->discMenuSessions->method('deleteFinal')->willReturnCallback(function (int $limit): int {
            $this->discMenuSessionStatements[] = ['delete final', $limit];
            $this->finalDiscMenuPurges[] = $limit;
            if ($this->finalDiscMenuFailure !== null) {
                throw $this->finalDiscMenuFailure;
            }

            return array_shift($this->finalDiscMenuBatches) ?? 0;
        });
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->cacheRoot);
    }

    public function testRetainedCompletedOutputSurvivesTtlAndSizeEviction(): void
    {
        $video = Uuid::v7()->toString();
        $directory = $this->cacheRoot . '/' . $video;
        $this->writeSegment($directory . '/copy', 'segment.m4s', 'media', 3600 * 26);
        self::assertTrue($this->storage->retainUntil($directory . '/copy', time() + 3600));

        $result = $this->buildHandler()->sweep(['ttl_hours' => 24, 'max_gb' => 0.0]);

        self::assertSame([], $result->deletedDirectories);
        self::assertContains($video, $result->skippedActive);
        self::assertSame(0, $result->bytesFreed);
        self::assertSame(5, $result->totalCacheBytesAfter);
        self::assertFileExists($directory . '/copy/segment.m4s');
    }

    public function testRetentionGrantedAfterClassificationDoesNotReportEviction(): void
    {
        $video = Uuid::v7()->toString();
        $directory = $this->cacheRoot . '/' . $video;
        $this->writeSegment($directory . '/copy', 'segment.m4s', 'media', 3600 * 26);
        $storage = $this->createMock(TranscodeStoragePortInterface::class);
        $storage->method('getBasePath')->willReturn($this->cacheRoot);
        $storage->method('getVideoDirectories')->willReturn([$video]);
        $storage->method('getAudioRenditionDirectories')->willReturn([]);
        $storage->method('getDirectorySize')->willReturn(5);
        $storage->method('hasUnexpiredRetention')->willReturn(false);
        $storage->expects(self::atLeastOnce())->method('deleteIfUnretained')->with($directory)->willReturn(false);
        $storage->expects(self::never())->method('deleteDirectory');

        $result = new SweepTranscodeCacheHandler($storage, $this->jobPort, $this->sessionPort, $this->discMenuFiles, $this->discMenuSessions)
            ->sweep(['ttl_hours' => 24, 'max_gb' => 0.0]);

        self::assertSame([], $result->deletedDirectories);
        self::assertSame([$video], $result->retainedDirectories);
        self::assertSame(0, $result->bytesFreed);
        self::assertSame(5, $result->totalCacheBytesAfter);
    }

    public function testDeletesVideoDirectoryOlderThanTtl(): void
    {
        $videoId = Uuid::v7();
        $dir = $this->cacheRoot . '/' . $videoId->toString();
        $this->writeSegment($dir . '/p1080', 'v0_a0_p1080_0.m4s', "data", 3600 * 26); // 26h old

        $handler = $this->buildHandler();
        $result = $handler->sweep(['ttl_hours' => 24]);

        $this->assertContains($videoId->toString(), $result->deletedDirectories);
        $this->assertFileDoesNotExist($dir);
        $this->assertSame(4, $result->bytesFreed);
        $this->assertFalse($result->dryRun);
    }

    public function testLinkedOutsideFileDoesNotExtendCacheLifetimeOrContributeBytes(): void
    {
        $videoId = Uuid::v7();
        $dir = $this->cacheRoot . '/' . $videoId->toString();
        $this->writeSegment($dir . '/p1080', 'old.m4s', 'data', 3600 * 26);
        $outside = $this->cacheRoot . '-outside';
        file_put_contents($outside, 'outside content');
        $link = $dir . '/p1080/recent.m4s';
        symlink($outside, $link);

        try {
            $result = $this->buildHandler()->sweep(['ttl_hours' => 24]);

            self::assertContains($videoId->toString(), $result->deletedDirectories);
            self::assertSame(4, $result->bytesFreed);
            self::assertDirectoryDoesNotExist($dir);
            self::assertSame('outside content', file_get_contents($outside));
        } finally {
            if (is_link($link)) {
                unlink($link);
            }
            unlink($outside);
        }
    }

    public function testDoesNotDeleteVideoDirectoryWithActiveJob(): void
    {
        $videoId = Uuid::v7();
        $dir = $this->cacheRoot . '/' . $videoId->toString();
        $this->writeSegment($dir . '/p1080', 'v0_a0_p1080_0.m4s', "data", 3600 * 26);

        $job = TranscodeJob::create($videoId, QualityTier::p1080(), $dir, Uuid::v7());
        $job->markInProgress(); // still encoding -> active
        $this->jobsByVideo[$videoId->toString()] = [$job];

        $handler = $this->buildHandler();
        $result = $handler->sweep(['ttl_hours' => 24]);

        $this->assertNotContains($videoId->toString(), $result->deletedDirectories);
        $this->assertContains($videoId->toString(), $result->skippedActive);
        $this->assertDirectoryExists($dir);
    }

    public function testDoesNotDeleteVideoDirectoryWithRecentlyActiveSession(): void
    {
        $videoId = Uuid::v7();
        $dir = $this->cacheRoot . '/' . $videoId->toString();
        $this->writeSegment($dir . '/p1080', 'v0_a0_p1080_0.m4s', "data", 3600 * 26);

        // Completed job (not encoding) but a viewer is actively watching.
        $job = TranscodeJob::create($videoId, QualityTier::p1080(), $dir, Uuid::v7());
        $job->markInProgress();
        $job->markCompleted();
        $session = TranscodeSession::create(
            Uuid::v7(),
            $job->getId(),
            $videoId,
            AudioProfile::mobileStereo(),
            SessionPriority::Normal,
        );
        $session->markPreparing();
        $session->markActive(); // updatedAt = now -> within active window
        $this->sessionsByJob[$job->getId()->toString()] = [$session];
        $this->jobsByVideo[$videoId->toString()] = [$job];

        $handler = $this->buildHandler();
        $result = $handler->sweep(['ttl_hours' => 24]);

        $this->assertNotContains($videoId->toString(), $result->deletedDirectories);
        $this->assertContains($videoId->toString(), $result->skippedActive);
        $this->assertDirectoryExists($dir);
    }

    public function testDoesNotDeleteVideoDirectoryNewerThanTtl(): void
    {
        $videoId = Uuid::v7();
        $dir = $this->cacheRoot . '/' . $videoId->toString();
        $this->writeSegment($dir . '/p1080', 'v0_a0_p1080_0.m4s', "data", 60); // 1 min old, no job/session

        $handler = $this->buildHandler();
        $result = $handler->sweep(['ttl_hours' => 24]);

        $this->assertNotContains($videoId->toString(), $result->deletedDirectories);
        $this->assertDirectoryExists($dir);
    }

    public function testEvictsOldestDirectoriesFirstWhenOverSizeBudget(): void
    {
        $old = Uuid::v7();
        $mid = Uuid::v7();
        $new = Uuid::v7();

        // All three are newer than TTL (10 min old) so the TTL pass keeps them.
        // Budget is tiny (a few bytes) so LRU must evict oldest-first.
        $this->writeSegment($this->cacheRoot . '/' . $old->toString() . '/p1080', 'a.m4s', "old", 600);
        $this->writeSegment($this->cacheRoot . '/' . $mid->toString() . '/p1080', 'a.m4s', "mid", 300);
        $this->writeSegment($this->cacheRoot . '/' . $new->toString() . '/p1080', 'a.m4s', "new", 60);

        $handler = $this->buildHandler();
        // max_gb that resolves to ~0 bytes so LRU evicts everything oldest-first.
        $result = $handler->sweep(['ttl_hours' => 24, 'max_gb' => 0.0]);

        // Oldest (old) must be deleted before newest (new).
        $posOld = array_search($old->toString(), $result->deletedDirectories, true);
        $posNew = array_search($new->toString(), $result->deletedDirectories, true);
        $this->assertNotFalse($posOld);
        $this->assertNotFalse($posNew);
        $this->assertLessThan($posNew, $posOld, 'oldest video should be evicted before newest');
        $this->assertContains($old->toString(), $result->deletedDirectories);
    }

    public function testDirectoriesOtherServicesKeepInTheStorageRootAreNeitherCountedNorSwept(): void
    {
        $large = str_repeat('x', 65536);
        $day = 3600 * 26;
        $download = (new PublicId())->toString();
        $foreign = [
            'downloads/' . $download . '/file.mp4',
            'downloads/sources/0123456789abcdef.index',
            'downloads/estimates/' . (new PublicId())->toString() . '/sample.mp4',
            'encoder-qualification/probe.mp4',
            'page-pictures/01/0123456789abcdef/1600/1.jpg',
            'qol-state/governor_state.json',
            'subtitle-assets/0123456789abcdef/subtitles.ass',
            'timeline-previews/0123456789abcdef/sprite.jpg',
        ];
        foreach ($foreign as $path) {
            $this->writeSegment($this->cacheRoot . '/' . dirname($path), basename($path), $large, $day);
        }
        $expired = Uuid::v7()->toString();
        $older = Uuid::v7()->toString();
        $newer = Uuid::v7()->toString();
        $this->writeSegment($this->cacheRoot . '/' . $expired . '/p1080', 'a.m4s', 'data', $day);
        $this->writeSegment($this->cacheRoot . '/' . $older . '/p1080', 'a.m4s', 'old', 600);
        $this->writeSegment($this->cacheRoot . '/' . $newer . '/p1080', 'a.m4s', 'new', 60);

        // A budget of 4 bytes: the age limit takes the expired unit, the budget only the older idle one.
        $result = $this->buildHandler()->sweep(['ttl_hours' => 24, 'max_gb' => 4 / 1024 ** 3]);

        self::assertSame([$expired, $older], $result->deletedDirectories);
        self::assertSame([$newer], $result->retainedDirectories);
        self::assertSame([], $result->skippedActive);
        self::assertSame([10, 3], [$result->totalCacheBytesBefore, $result->totalCacheBytesAfter]);
        self::assertSame(7, $result->bytesFreed);
        foreach (['downloads', 'encoder-qualification', 'page-pictures', 'qol-state', 'subtitle-assets', 'timeline-previews'] as $directory) {
            self::assertNotContains($directory, [...$result->deletedDirectories, ...$result->retainedDirectories, ...$result->skippedActive]);
        }
        foreach ($foreign as $path) {
            self::assertSame($large, file_get_contents($this->cacheRoot . '/' . $path), $path . ' stays.');
        }
        self::assertFileExists($this->cacheRoot . '/' . $newer . '/p1080/a.m4s');
    }

    public function testSizeBudgetDoesNotEvictActiveDirectories(): void
    {
        $active = Uuid::v7();
        $idle = Uuid::v7();

        // Both newer than TTL; idle is newer but the active one must still survive budget pressure.
        $this->writeSegment($this->cacheRoot . '/' . $active->toString() . '/p1080', 'a.m4s', "activedata", 60);
        $this->writeSegment($this->cacheRoot . '/' . $idle->toString() . '/p1080', 'a.m4s', "idle", 600);

        $job = TranscodeJob::create($active, QualityTier::p1080(), $this->cacheRoot . '/' . $active->toString(), Uuid::v7());
        $job->markInProgress();
        $this->jobsByVideo[$active->toString()] = [$job];

        $handler = $this->buildHandler();
        $result = $handler->sweep(['ttl_hours' => 24, 'max_gb' => 0.0]);

        $this->assertNotContains($active->toString(), $result->deletedDirectories, 'active dir must survive budget pressure');
        $this->assertContains($idle->toString(), $result->deletedDirectories);
    }

    public function testDryRunReportsDeletionsWithoutDeleting(): void
    {
        $videoId = Uuid::v7();
        $dir = $this->cacheRoot . '/' . $videoId->toString();
        $this->writeSegment($dir . '/p1080', 'v0_a0_p1080_0.m4s', "data", 3600 * 26);

        $handler = $this->buildHandler();
        $result = $handler->sweep(['ttl_hours' => 24, 'dry_run' => true]);

        $this->assertTrue($result->dryRun);
        $this->assertContains($videoId->toString(), $result->deletedDirectories);
        $this->assertDirectoryExists($dir, 'dry-run must not delete anything');
    }

    public function testAudioRenditionsStayForTwoWeeksAfterTheirLastUse(): void
    {
        $idle = $this->cacheRoot . '/audio-renditions/idleTrackPublicId001';
        $recent = $this->cacheRoot . '/audio-renditions/recentTrackPublicId01';
        $heard = $this->cacheRoot . '/audio-renditions/heardFilePublicId001';
        $this->writeSegment($idle . '/mp3-192k-0123456789abcdef.mp3/generation-1', 'mp3-192k-0123456789abcdef.mp3', 'idle', 86400 * 15);
        $this->writeSegment($recent . '/opus-128k-0123456789abcdef.opus/generation-2', 'opus-128k-0123456789abcdef.opus', 'recent', 86400 * 13);
        $part = $heard . '/opus-128k-0123456789abcdef.opus/generation-1';
        $this->writeSegment($part, 'opus-128k-0123456789abcdef.opus', 'converted long ago', 86400 * 40);
        touch($part . '/opus-128k-0123456789abcdef.opus', time() - 86400 * 40, time() - 86400 * 3);

        $result = $this->buildHandler()->sweep(['ttl_hours' => 24]);

        self::assertSame(['audio-renditions/idleTrackPublicId001'], $result->deletedDirectories);
        self::assertContains('audio-renditions/recentTrackPublicId01', $result->retainedDirectories);
        self::assertContains('audio-renditions/heardFilePublicId001', $result->retainedDirectories);
        self::assertNotContains('audio-renditions', $result->retainedDirectories);
        self::assertSame([], $result->skippedActive);
        self::assertDirectoryDoesNotExist($idle);
        self::assertDirectoryExists($recent);
    }

    public function testTrackAudioRenditionsBeingEncodedSurviveTtlAndSizeBudget(): void
    {
        $encoding = $this->cacheRoot . '/audio-renditions/encodingTrackId000001';
        $abandoned = $this->cacheRoot . '/audio-renditions/abandonedTrackId00001';
        $this->writeSegment($encoding . '/mp3-320k-0123456789abcdef.mp3/generation-1', 'mp3-320k-0123456789abcdef.mp3', 'old rendition', 3600 * 26);
        $this->writeSegment($encoding . '/aac-192k-0123456789abcdef.aac/generation-2', 'aac-192k-0123456789abcdef.aac.part', 'growing', 5);
        // A partial file nobody has written to for longer than the active window.
        $this->writeSegment($abandoned . '/aac-192k-0123456789abcdef.aac/generation-1', 'aac-192k-0123456789abcdef.aac.part', 'stale', 3600 * 2);

        $result = $this->buildHandler()->sweep(['ttl_hours' => 24, 'max_gb' => 0.0]);

        self::assertSame(['audio-renditions/encodingTrackId000001'], $result->skippedActive);
        self::assertSame(['audio-renditions/abandonedTrackId00001'], $result->deletedDirectories);
        self::assertDirectoryExists($encoding);
        self::assertDirectoryDoesNotExist($abandoned);
    }

    public function testTheSizeBudgetTakesTheAudioThatWasUnusedForLongest(): void
    {
        $signature = 'opus-128k-0123456789abcdef.opus';
        foreach (['madeLastTrackId000001' => 2, 'heardLastTrackId00001' => 1] as $file => $usedDaysAgo) {
            $directory = $this->cacheRoot . '/audio-renditions/' . $file . '/' . $signature . '/generation-1';
            $this->writeSegment($directory, $signature, str_repeat('x', 1024), 86400);
            $made = $usedDaysAgo === 1 ? 10 : 2;
            touch($directory . '/' . $signature, time() - 86400 * $made, time() - 86400 * $usedDaysAgo);
        }

        $result = $this->buildHandler()->sweep(['max_gb' => 1024 / 1024 ** 3]);

        self::assertSame(['audio-renditions/madeLastTrackId000001'], $result->deletedDirectories);
    }

    public function testACopyThatIsStillWrittenSurvivesTheSizeBudget(): void
    {
        $signature = 'copy-mp3-mp4-0-0123456789abcdef0123456789abcdef.m4a';
        $directory = $this->cacheRoot . '/audio-renditions/copiedFilePublicId01/' . $signature . '/generation-1';
        $this->writeSegment($directory, $signature . '.part', 'growing', 5);

        self::assertSame(['audio-renditions/copiedFilePublicId01'], $this->buildHandler()->sweep(['max_gb' => 0.0])->skippedActive);
    }

    public function testCompletedNestedAudioBecomesEvictableAfterItsPartialIsPublished(): void
    {
        $track = $this->cacheRoot . '/audio-renditions/encodingTrackId000001';
        $signature = 'mp3-192k-0123456789abcdef.mp3';
        $directory = $track . '/' . $signature . '/generation-1';
        $this->writeSegment($directory, $signature . '.part', 'encoded', 5);
        $handler = $this->buildHandler();
        self::assertSame(['audio-renditions/encodingTrackId000001'], $handler->sweep(['max_gb' => 0.0])->skippedActive);
        rename($directory . '/' . $signature . '.part', $directory . '/' . $signature);
        $result = $handler->sweep(['max_gb' => 0.0]);
        self::assertSame(['audio-renditions/encodingTrackId000001'], $result->deletedDirectories);
        self::assertDirectoryDoesNotExist($track);
    }

    public function testDiscMenuFilesGoOnceNoWorkerCanRunTheirSessionWhateverTheirAge(): void
    {
        $left = Uuid::v7();
        $running = Uuid::v7();
        $this->writeSegment($this->discMenuFiles->directory($left), 'cell-1.mpg', 'capture', 0);
        $this->writeSegment($this->discMenuFiles->scratchDirectory($left), 'class-cache', 'bdj', 0);
        $this->writeSegment($this->discMenuFiles->directory($running), 'presentation-1.mp4', 'menu', 3600 * 48);
        $this->retainingDiscMenus = [$running->toString()];

        $result = $this->buildHandler()->sweep(['ttl_hours' => 24, 'max_gb' => 0.0]);

        self::assertSame(['disc-menus/' . $left->toString()], $result->deletedDirectories);
        self::assertSame(['disc-menus/' . $running->toString()], $result->skippedActive);
        self::assertSame(10, $result->bytesFreed);
        self::assertSame([14, 4], [$result->totalCacheBytesBefore, $result->totalCacheBytesAfter]);
        self::assertDirectoryDoesNotExist($this->cacheRoot . '/disc-menus/' . $left->toString());
        self::assertDirectoryDoesNotExist($this->cacheRoot . '/disc-menu-scratch/' . $left->toString());
        self::assertFileExists($this->discMenuFiles->presentationPath($running, 1), 'The size budget never evicts a running session.');
        self::assertCount(1, $this->discMenuLookups);
        self::assertEqualsCanonicalizing([$left->toString(), $running->toString()], $this->discMenuLookups[0]);
    }

    public function testDryRunReportsDiscMenuFilesWithoutDeletingThem(): void
    {
        $left = Uuid::v7();
        $this->writeSegment($this->discMenuFiles->directory($left), 'cell-1.mpg', 'capture', 0);

        $result = $this->buildHandler()->sweep(['dry_run' => true]);

        self::assertSame(['disc-menus/' . $left->toString()], $result->deletedDirectories);
        self::assertSame(7, $result->bytesFreed);
        self::assertFileExists($this->discMenuFiles->cellPath($left, 1));
    }

    public function testADiscMenuSessionThatCannotBeMeasuredIsKeptAndTheOthersGo(): void
    {
        [$first, $second, $third] = [Uuid::v7(), Uuid::v7(), Uuid::v7()];
        foreach ([$first, $second, $third] as $session) {
            $this->writeSegment($this->discMenuFiles->directory($session), 'cell-1.mpg', 'capture', 0);
        }
        $logger = new BufferingLogger();

        $result = $this->buildHandler($this->failingDiscMenuFiles(measure: $second), $logger)->sweep();

        self::assertEqualsCanonicalizing(['disc-menus/' . $first->toString(), 'disc-menus/' . $third->toString()], $result->deletedDirectories);
        self::assertContains('disc-menus/' . $second->toString(), $result->retainedDirectories);
        self::assertSame(['disc-menus/' . $second->toString()], $result->failedDirectories);
        self::assertDirectoryDoesNotExist($this->cacheRoot . '/disc-menus/' . $first->toString());
        self::assertDirectoryExists($this->cacheRoot . '/disc-menus/' . $second->toString());
        self::assertDirectoryDoesNotExist($this->cacheRoot . '/disc-menus/' . $third->toString());
        $errors = self::errors($logger);
        self::assertCount(1, $errors);
        self::assertSame(['disc-menus/' . $second->toString(), 'measure'], [$errors[0]['directory'] ?? null, $errors[0]['step'] ?? null]);
    }

    public function testADiscMenuSessionThatCannotBeRemovedIsReportedAndTheOthersGo(): void
    {
        [$first, $second] = [Uuid::v7(), Uuid::v7()];
        foreach ([$first, $second] as $session) {
            $this->writeSegment($this->discMenuFiles->directory($session), 'cell-1.mpg', 'capture', 0);
        }
        $logger = new BufferingLogger();
        $handler = $this->buildHandler($this->failingDiscMenuFiles(remove: $first), $logger);

        $result = $handler->sweep();

        $stayed = 'disc-menus/' . $first->toString();
        self::assertSame(['disc-menus/' . $second->toString()], $result->deletedDirectories);
        self::assertSame([$stayed], $result->failedDirectories);
        self::assertContains($stayed, $result->retainedDirectories);
        self::assertSame(7, $result->totalCacheBytesAfter, 'The files left behind still count.');
        self::assertDirectoryExists($this->cacheRoot . '/' . $stayed);
        $errors = self::errors($logger);
        self::assertCount(1, $errors);
        self::assertSame([$stayed, 'remove'], [$errors[0]['directory'] ?? null, $errors[0]['step'] ?? null]);
        self::assertStringContainsString($stayed, $handler(new SweepTranscodeCacheCommand()), 'The scheduled run names it.');

        $console = new CommandTester(new SweepTranscodeCacheConsoleCommand($handler));
        self::assertSame(Command::FAILURE, $console->execute([]));
        self::assertStringContainsString($stayed, $console->getDisplay());
        self::assertCount(2, self::errors($logger), 'Each later run logs the directory again.');
    }

    public function testNoDiscMenuFilesMeansNoSessionLookup(): void
    {
        $this->buildHandler()->sweep();

        self::assertSame([], $this->discMenuLookups);
    }

    public function testAPausedPlayerBetweenItsHourlyRenewalsKeepsItsFinishedPresentation(): void
    {
        $videoId = Uuid::v7();
        $dir = $this->cacheRoot . '/' . $videoId->toString();
        $this->writeSegment($dir . '/p1080', 'v0_a0_p1080_0.m4s', 'data', 3600 * 26);
        $job = TranscodeJob::create($videoId, QualityTier::p1080(), $dir, Uuid::v7());
        $job->markInProgress();
        $job->markCompleted();
        $template = TranscodeSession::create(Uuid::v7(), $job->getId(), $videoId, AudioProfile::mobileStereo());
        $renewed = new DateTimeImmutable('-45 minutes');
        $session = TranscodeSession::reconstitute(new TranscodeSessionState(
            id: $template->getId(),
            publicId: new PublicId(),
            userId: $template->getUserId(),
            jobId: $job->getId(),
            videoId: $videoId,
            state: SessionState::Paused,
            priority: SessionPriority::Normal,
            audioProfile: AudioProfile::mobileStereo(),
            currentSegmentIndex: 0,
            wallClockOffset: 0.0,
            metrics: [],
            createdAt: $renewed,
            updatedAt: $renewed,
        ));
        $this->sessionsByJob[$job->getId()->toString()] = [$session];
        $this->jobsByVideo[$videoId->toString()] = [$job];

        $result = ($this->buildHandler())(new SweepTranscodeCacheCommand());

        self::assertStringStartsWith('Deleted 0 cache units', $result);
        self::assertDirectoryExists($dir);
    }

    public function testTheScheduledSweepAppliesItsAgeAndBudgetAndDescribesTheRun(): void
    {
        $idle = Uuid::v7()->toString();
        $recent = Uuid::v7()->toString();
        $this->writeSegment($this->cacheRoot . '/' . $idle . '/p1080', 'a.m4s', 'idle', 3600 * 3);
        $this->writeSegment($this->cacheRoot . '/' . $recent . '/p1080', 'a.m4s', 'recent', 60);

        $outcome = ($this->buildHandler())(new SweepTranscodeCacheCommand(ttlHours: 2, maxGb: 1));

        self::assertSame('Deleted 1 cache units and freed 4 bytes; kept 1, 0 of them in use; 6 bytes remain.', $outcome);
        self::assertDirectoryDoesNotExist($this->cacheRoot . '/' . $idle);
        self::assertFileExists($this->cacheRoot . '/' . $recent . '/p1080/a.m4s');
    }

    public function testFinalDiscMenuSessionsAreDeletedABatchAtATimeUntilABatchComesUpShort(): void
    {
        $batch = SweepTranscodeCacheHandler::DISC_MENU_SESSION_BATCH;
        $this->finalDiscMenuBatches = [$batch, $batch, 7];

        $outcome = ($this->buildHandler())(new SweepTranscodeCacheCommand());

        self::assertSame([$batch, $batch, $batch], $this->finalDiscMenuPurges);
        self::assertSame(
            sprintf(
                'Deleted 0 cache units and freed 0 bytes; kept 0, 0 of them in use; 0 bytes remain. Deleted %d disc menu sessions that ended more than a day ago.',
                2 * $batch + 7,
            ),
            $outcome,
        );
    }

    public function testLapsedDiscMenuSessionsFailABatchAtATimeBeforeTheEndedOnesAreDeleted(): void
    {
        $batch = SweepTranscodeCacheHandler::DISC_MENU_SESSION_BATCH;
        $this->lapsedDiscMenuBatches = [$batch, 3];
        $this->finalDiscMenuBatches = [2];

        $result = $this->buildHandler()->sweep();

        self::assertSame([['fail lapsed', $batch], ['fail lapsed', $batch], ['delete final', $batch]], $this->discMenuSessionStatements);
        self::assertSame(2, $result->deletedDiscMenuSessions);
    }

    public function testAFailedPurgeOfDiscMenuSessionsLeavesTheCacheFilesSweptAndReachesTheCaller(): void
    {
        $dir = $this->cacheRoot . '/' . Uuid::v7()->toString();
        $this->writeSegment($dir . '/p1080', 'v0_a0_p1080_0.m4s', 'data', 3600 * 26);
        $this->finalDiscMenuFailure = new RuntimeException('The database refused the purge.');

        try {
            $this->buildHandler()->sweep(['ttl_hours' => 24]);
            self::fail('The purge failure must reach the caller.');
        } catch (RuntimeException $failure) {
            self::assertSame('The database refused the purge.', $failure->getMessage());
        }
        self::assertDirectoryDoesNotExist($dir);
    }

    public function testADryRunFailsAndDeletesNoDiscMenuSession(): void
    {
        $this->lapsedDiscMenuBatches = [4];
        $this->finalDiscMenuBatches = [5];

        $result = $this->buildHandler()->sweep(['dry_run' => true]);
        $console = new CommandTester(new SweepTranscodeCacheConsoleCommand($this->buildHandler()));
        $console->execute(['--dry-run' => true]);

        self::assertSame([], $this->discMenuSessionStatements);
        self::assertSame(0, $result->deletedDiscMenuSessions);
        self::assertStringNotContainsString('disc menu session', $console->getDisplay());
    }

    public function testTheConsoleSweepReportsTheDiscMenuSessionsItDeleted(): void
    {
        $this->finalDiscMenuBatches = [3];

        $console = new CommandTester(new SweepTranscodeCacheConsoleCommand($this->buildHandler()));

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertStringContainsString('Deleted 3 disc menu sessions that ended more than a day ago.', $console->getDisplay());
    }

    public function testTheScheduledSweepDefaultsToTheConsoleCommandsAgeAndBudget(): void
    {
        $command = new SweepTranscodeCacheCommand();

        self::assertSame(SweepTranscodeCacheHandler::DEFAULT_TTL_HOURS, $command->ttlHours);
        self::assertSame(SweepTranscodeCacheHandler::DEFAULT_MAX_GB, (float) $command->maxGb);
        self::assertSame(['ttlHours' => 24, 'maxGb' => 50], array_map(
            static fn (array $parameter): mixed => $parameter['default'],
            SweepTranscodeCacheCommand::schedulerParameters(),
        ));
    }

    // --- helpers -----------------------------------------------------------

    private function buildHandler(?DiscMenuFilesInterface $discMenuFiles = null, LoggerInterface $logger = new NullLogger()): SweepTranscodeCacheHandler
    {
        return new SweepTranscodeCacheHandler(
            $this->storage,
            $this->jobPort,
            $this->sessionPort,
            $discMenuFiles ?? $this->discMenuFiles,
            $this->discMenuSessions,
            $logger,
        );
    }

    /** The disc menu files, with the measurement or the removal of one session failing. */
    private function failingDiscMenuFiles(?Uuid $measure = null, ?Uuid $remove = null): DiscMenuFilesInterface
    {
        return new readonly class($this->discMenuFiles, $measure, $remove) implements DiscMenuFilesInterface {
            public function __construct(private DiscMenuFiles $files, private ?Uuid $measure, private ?Uuid $remove)
            {
            }

            public function directory(Uuid $sessionId): string
            {
                return $this->files->directory($sessionId);
            }

            public function cellPath(Uuid $sessionId, int $cell): string
            {
                return $this->files->cellPath($sessionId, $cell);
            }

            public function presentationPath(Uuid $sessionId, int $sequence): string
            {
                return $this->files->presentationPath($sessionId, $sequence);
            }

            public function overlayPath(Uuid $sessionId, int $revision): string
            {
                return $this->files->overlayPath($sessionId, $revision);
            }

            public function actionOverlayPath(Uuid $sessionId, int $revision): string
            {
                return $this->files->actionOverlayPath($sessionId, $revision);
            }

            public function scratchDirectory(Uuid $sessionId): string
            {
                return $this->files->scratchDirectory($sessionId);
            }

            public function remove(Uuid $sessionId): void
            {
                if ($this->remove?->equals($sessionId) === true) {
                    throw new RuntimeException('The directory could not be removed.');
                }
                $this->files->remove($sessionId);
            }

            public function sessionIds(): array
            {
                return $this->files->sessionIds();
            }

            public function bytes(Uuid $sessionId): int
            {
                if ($this->measure?->equals($sessionId) === true) {
                    throw new RuntimeException('The directory could not be measured.');
                }

                return $this->files->bytes($sessionId);
            }
        };
    }

    /** @return list<array<string, mixed>> the context of each error the logger holds */
    private static function errors(BufferingLogger $logger): array
    {
        return array_filter($logger->cleanLogs(), static fn (array $log): bool => $log[0] === 'error')
            |> (static fn (array $errors): array => array_map(static fn (array $log): array => $log[2], $errors))
            |> array_values(...);
    }

    private function buildRealStorage(): TranscodeStoragePortInterface
    {
        return new TranscodeFileStorage(new SegmentFileResolver($this->cacheRoot));
    }

    private function rmrf(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        $it = new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS);
        $files = new \RecursiveIteratorIterator($it, \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            !$file->isLink() && $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($path);
    }

    /**
     * Create a segment file with $content and backdate its mtime by
     * $ageSeconds to simulate idle cache content.
     */
    private function writeSegment(string $dir, string $name, string $content, int $ageSeconds): void
    {
        @mkdir($dir, recursive: true);
        $path = $dir . '/' . $name;
        file_put_contents($path, $content);
        $mtime = time() - $ageSeconds;
        touch($path, $mtime);
    }
}

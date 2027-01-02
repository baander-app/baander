<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\DTO\AudioRenditionRuntimeSnapshot;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Infrastructure\Worker\MediaWorkerAuthorityInterface;
use App\Transcode\Infrastructure\Worker\MediaWorkerFailure;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MediaWorkerRunnerTest extends TestCase
{
    /** @param list<string> $expectedIds */
    #[DataProvider('deploymentCapacities')]
    public function testFreshChildrenRespectCapacityAndAreReapedOnDrain(DeploymentProfile $profile, int $count, array $expectedIds, int $videoCount): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-test-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        $log = $directory . '/launches';
        file_put_contents($script, '<?php file_put_contents(__DIR__."/launches", json_encode([$argv[1], $argv[2], getmypid(), getenv("BAANDER_NATIVE_CLIENT_ID"), getenv("BAANDER_NATIVE_CLIENT_GENERATION")])."\n", FILE_APPEND | LOCK_EX); sleep(10);');
        $video = $this->createMock(TranscodeExecutionOwnershipPort::class);
        $video->expects(self::never())->method('claim');
        $jobs = [];
        for ($index = 0; $index < 4; ++$index) {
            $jobs[] = new TranscodeRuntimeSnapshot(Uuid::generate(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 0, 'pending', null, null);
        }
        $video->expects(self::exactly(2))->method('pending')->willReturn($jobs);
        $audio = $this->createMock(AudioRenditionRuntimePort::class);
        $audio->expects(self::never())->method('claim');
        $audioJobs = [];
        foreach (['one', 'two'] as $track) {
            $input = new AudioRenditionInput($track, 'source.flac', '/media/source.flac', AudioRenditionFormat::Opus, 128000, '/media/derived');
            $audioJobs[] = new AudioRenditionRuntimeSnapshot($input->key(), $input, 'pending', 0, null, null, null);
        }
        $audio->expects(self::exactly(2))->method('pending')->willReturn($audioJobs);
        $authority = $this->createMock(MediaWorkerAuthorityInterface::class);
        $authority->expects(self::atLeastOnce())->method('assertActive');
        $ready = false;
        $deadline = microtime(true) + 3;
        $fullAt = null;
        try {
            (new MediaWorkerRunner($video, $audio, $this->noDiscMenus(), $this->noDownloads(), $this->noPages(), $authority, new InMemoryMediaSlotRecord(), $profile, $script))->run(
                static function () use ($log, $deadline, &$fullAt, $count): bool {
                    if (is_file($log) && count(file($log)) >= $count) {
                        $fullAt ??= microtime(true);
                    }
                    return ($fullAt !== null && microtime(true) - $fullAt >= 0.15) || microtime(true) >= $deadline;
                },
                static function () use (&$ready): void {
                    $ready = true;
                },
            );
            self::assertTrue($ready);
            $launches = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($log));
            self::assertCount($count, $launches);
            $clientIds = array_column($launches, 3);
            sort($clientIds);
            self::assertSame($expectedIds, $clientIds);
            self::assertSame(['1'], array_column($launches, 4) |> array_unique(...) |> array_values(...));
            $jobKeys = array_column($launches, 1);
            self::assertCount($count, array_unique($jobKeys));
            $videoLaunches = array_filter($launches, static fn(array $launch): bool => $launch[0] === 'video');
            self::assertSame($videoCount, count($videoLaunches));
            $audioLaunches = array_filter($launches, static fn(array $launch): bool => $launch[0] === 'audio');
            self::assertSame(1, count($audioLaunches));
            foreach ($launches as $launch) {
                self::assertDirectoryDoesNotExist('/proc/' . $launch[2], 'A drained child must be reaped.');
            }
        } finally {
            @unlink($log);
            unlink($script);
            rmdir($directory);
        }
    }

    /** @return iterable<string, array{DeploymentProfile,int,list<string>,int}> */
    public static function deploymentCapacities(): iterable
    {
        yield 'transcode' => [new DeploymentProfile(videoEncoderSlots: 3, audioEncoderSlots: 1), 4, ['media-audio-0', 'media-video-0', 'media-video-1', 'media-video-2'], 3];
        yield 'remux' => [new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2), 2, ['media-copy-0', 'media-copy-1'], 1];
    }

    public function testEveryConfiguredVideoSlotLaunchesAndNoneBeyondIt(): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-slots-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        $log = $directory . '/launches';
        file_put_contents($script, '<?php file_put_contents(__DIR__."/launches", json_encode([$argv[1], getenv("BAANDER_NATIVE_CLIENT_ID")])."\n", FILE_APPEND | LOCK_EX); sleep(10);');
        $jobs = [];
        for ($index = 0; $index < 9; ++$index) {
            $jobs[] = new TranscodeRuntimeSnapshot(Uuid::generate(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 0, 'pending', null, null);
        }
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturn($jobs);
        $audio = $this->createMock(AudioRenditionRuntimePort::class);
        $audio->expects(self::once())->method('pending')->willReturn([]);
        $authority = $this->createStub(MediaWorkerAuthorityInterface::class);
        $deadline = microtime(true) + 5;
        $fullAt = null;
        try {
            (new MediaWorkerRunner($video, $audio, $this->noDiscMenus(), $this->noDownloads(), $this->noPages(), $authority, new InMemoryMediaSlotRecord(), new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 0), $script))->run(
                static function () use ($log, $deadline, &$fullAt): bool {
                    if (is_file($log) && count(file($log)) >= 8) {
                        $fullAt ??= microtime(true);
                    }
                    return ($fullAt !== null && microtime(true) - $fullAt >= 0.2) || microtime(true) >= $deadline;
                },
            );
            $launches = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($log));
            $clientIds = array_column($launches, 1);
            sort($clientIds, SORT_NATURAL);
            $indexes = range(0, 7);
            self::assertSame(array_map(static fn(int $index): string => 'media-video-' . $index, $indexes), $clientIds);
            self::assertSame(['video'], array_column($launches, 0) |> array_unique(...) |> array_values(...));
        } finally {
            @unlink($log);
            unlink($script);
            rmdir($directory);
        }
    }

    public function testOneVideoSlotWaitsForThePreviousChildToReleaseBeforeStartingItsReplacement(): void
    {
        $directory = sys_get_temp_dir() . '/baander-video-handoff-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        $log = $directory . '/events';
        $release = $directory . '/release';
        file_put_contents($script, <<<'PHP'
<?php
$event = [$argv[2], 'start', getenv('BAANDER_NATIVE_CLIENT_ID'), getenv('BAANDER_NATIVE_CLIENT_GENERATION')];
file_put_contents(__DIR__ . '/events', json_encode($event) . "\n", FILE_APPEND | LOCK_EX);
while (!is_file(__DIR__ . '/release')) {
    usleep(10000);
}
file_put_contents(__DIR__ . '/events', json_encode([$argv[2], 'exit']) . "\n", FILE_APPEND | LOCK_EX);
PHP);
        $jobs = [];
        for ($index = 0; $index < 2; ++$index) {
            $jobs[] = new TranscodeRuntimeSnapshot(
                Uuid::generate(),
                Uuid::generate(),
                'request',
                new DesiredTranscodeState(AudioProfile::streamingStereo()),
                1,
                0,
                0,
                'pending',
                null,
                null,
            );
        }
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturnCallback(static function () use ($log, $jobs): array {
            return is_file($log) ? [$jobs[1]] : $jobs;
        });
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturn([]);
        $authority = $this->createStub(MediaWorkerAuthorityInterface::class);
        $deadline = microtime(true) + 5;
        $startedAt = null;
        try {
            $runner = new MediaWorkerRunner(
                $video,
                $audio,
                $this->noDiscMenus(),
                $this->noDownloads(),
                $this->noPages(),
                $authority,
                new InMemoryMediaSlotRecord(),
                new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
                $script,
            );
            $runner->run(static function () use ($log, $release, $deadline, &$startedAt): bool {
                $events = is_file($log) ? file($log) : [];
                if (count($events) === 1) {
                    $startedAt ??= microtime(true);
                    if (microtime(true) - $startedAt >= 0.2) {
                        file_put_contents($release, 'release');
                    }
                }
                return count($events) >= 3 || microtime(true) >= $deadline;
            });
            $events = array_map(
                static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
                file($log),
            );
            self::assertSame(
                [
                    [$jobs[0]->jobId->toString(), 'start', 'media-video-0', '1'],
                    [$jobs[0]->jobId->toString(), 'exit'],
                    [$jobs[1]->jobId->toString(), 'start', 'media-video-0', '2'],
                ],
                array_slice($events, 0, 3),
            );
        } finally {
            @unlink($release);
            @unlink($log);
            unlink($script);
            rmdir($directory);
        }
    }

    public function testSharedSlotGenerationFollowsTheSlotAcrossJobKinds(): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-shared-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        $log = $directory . '/launches';
        file_put_contents($script, '<?php file_put_contents(__DIR__."/launches", json_encode([$argv[1], getenv("BAANDER_NATIVE_CLIENT_ID"), getenv("BAANDER_NATIVE_CLIENT_GENERATION"), getmypid()])."\n", FILE_APPEND | LOCK_EX);');
        $runtime = new TranscodeRuntimeSnapshot(Uuid::generate(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 0, 'pending', null, null);
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturnCallback(static fn(): array => is_file($log) ? [] : [$runtime]);
        $input = new AudioRenditionInput('track', 'source.flac', '/media/source.flac', AudioRenditionFormat::Opus, 128000, '/media/derived');
        $audioRuntime = new AudioRenditionRuntimeSnapshot($input->key(), $input, 'pending', 0, null, null, null);
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturnCallback(static function () use ($log, $audioRuntime): array {
            if (!is_file($log)) {
                return [];
            }
            $first = json_decode(file($log)[0], true, flags: JSON_THROW_ON_ERROR);
            return is_dir('/proc/' . $first[3]) ? [] : [$audioRuntime];
        });
        $authority = $this->createStub(MediaWorkerAuthorityInterface::class);
        $deadline = hrtime(true) + 3_000_000_000;
        try {
            (new MediaWorkerRunner($video, $audio, $this->noDiscMenus(), $this->noDownloads(), $this->noPages(), $authority, new InMemoryMediaSlotRecord(), new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2), $script))->run(
                static fn(): bool => (is_file($log) && count(file($log)) >= 2) || hrtime(true) >= $deadline,
            );
            $launches = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($log));
            self::assertSame([['video', 'media-copy-0', '1'], ['audio', 'media-copy-0', '2']], array_map(static fn(array $launch): array => array_slice($launch, 0, 3), $launches));
        } finally {
            @unlink($log);
            unlink($script);
            rmdir($directory);
        }
    }

    /** @param list<string> $launched the tracks of the jobs that run at once */
    #[DataProvider('longConversions')]
    public function testALongConversionLeavesTheLastFreeAudioSlotToASong(int $slots, array $launched): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-long-' . bin2hex(random_bytes(8));
        mkdir($directory);
        file_put_contents($directory . '/child.php', <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/launches', $argv[2] . "\n", FILE_APPEND | LOCK_EX);
            while (!is_file(__DIR__ . '/release')) {
                usleep(10000);
            }
            PHP);
        $minute = 60_000;
        $jobs = [];
        foreach (['book 1' => 600 * $minute, 'book 2' => 11 * $minute, 'episode' => 10 * $minute, 'song' => null] as $track => $lengthMs) {
            $input = new AudioRenditionInput($track, 'source.flac', '/media/source.flac', AudioRenditionFormat::Opus, 128000, '/media/derived', lengthMs: $lengthMs);
            $jobs[$input->key()] = new AudioRenditionRuntimeSnapshot($input->key(), $input, 'pending', 0, null, null, null);
        }
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturn(array_values($jobs));
        $runner = new MediaWorkerRunner(
            $this->createStub(TranscodeExecutionOwnershipPort::class),
            $audio,
            $this->noDiscMenus(),
            $this->noDownloads(),
            $this->noPages(),
            $this->createStub(MediaWorkerAuthorityInterface::class),
            new InMemoryMediaSlotRecord(),
            new DeploymentProfile(videoEncoderSlots: 0, audioEncoderSlots: $slots),
            $directory . '/child.php',
            pendingCadenceSeconds: 0.0,
        );
        $running = static fn (): array => is_file($directory . '/launches') ? file($directory . '/launches', FILE_IGNORE_NEW_LINES) : [];
        try {
            $deadline = microtime(true) + 5;
            for ($steps = 0; $steps < 5 || (count($running()) < count($launched) && microtime(true) < $deadline); ++$steps) {
                $runner->step(static fn (): bool => false);
                usleep(10000);
            }

            self::assertEqualsCanonicalizing($launched, array_map(static fn (string $key): string => $jobs[$key]->input->trackKey, $running()));
        } finally {
            touch($directory . '/release');
            $runner->drain();
            new Filesystem()->remove($directory);
        }
    }

    /** @return iterable<string, array{int, list<string>}> */
    public static function longConversions(): iterable
    {
        yield 'three slots' => [3, ['book 1', 'book 2', 'episode']];
        yield 'two slots, as the smallest presets have' => [2, ['book 1', 'episode']];
        yield 'one slot, which a book has to take' => [1, ['book 1']];
    }

    public function testSerialAudioJobsReuseOneSlotWithIncreasingLaunchGenerations(): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-generations-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        $log = $directory . '/launches';
        file_put_contents($script, '<?php file_put_contents(__DIR__."/launches", json_encode([getenv("BAANDER_NATIVE_CLIENT_ID"), getenv("BAANDER_NATIVE_CLIENT_GENERATION")])."\n", FILE_APPEND | LOCK_EX);');
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturn([]);
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $input = new AudioRenditionInput('track', 'source.flac', '/media/source.flac', AudioRenditionFormat::Opus, 128000, '/media/derived');
        $audio->method('pending')->willReturn([new AudioRenditionRuntimeSnapshot($input->key(), $input, 'pending', 0, null, null, null)]);
        $authority = $this->createStub(MediaWorkerAuthorityInterface::class);
        $deadline = hrtime(true) + 60_000_000_000;
        try {
            (new MediaWorkerRunner($video, $audio, $this->noDiscMenus(), $this->noDownloads(), $this->noPages(), $authority, new InMemoryMediaSlotRecord(), new DeploymentProfile(), $script))->run(static function () use ($log, $deadline): bool {
                return (is_file($log) && count(file($log)) >= 65) || hrtime(true) >= $deadline;
            });
            $launches = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($log));
            self::assertCount(65, $launches);
            self::assertSame(['media-audio-0'], array_column($launches, 0) |> array_unique(...) |> array_values(...));
            self::assertSame(array_map(strval(...), range(1, 65)), array_column($launches, 1));
        } finally {
            @unlink($log);
            unlink($script);
            rmdir($directory);
        }
    }

    #[DataProvider('fatalConditions')]
    public function testAuthorityLossAndFatalChildCloseAdmissionAndReap(bool $loseAuthority): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-failure-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        $pidFile = $directory . '/pid';
        file_put_contents($script, '<?php file_put_contents(__DIR__."/pid", (string) getmypid()); ' . ($loseAuthority ? 'sleep(10);' : 'exit(23);'));
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturn([new TranscodeRuntimeSnapshot(Uuid::generate(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 0, 'pending', null, null)]);
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturn([]);
        $authority = $this->createStub(MediaWorkerAuthorityInterface::class);
        $checks = 0;
        $authority->method('assertActive')->willReturnCallback(static function () use (&$checks, $loseAuthority, $pidFile): void {
            if (++$checks >= 4 && $loseAuthority && is_file($pidFile)) {
                throw new \RuntimeException('authority lost during work');
            }
        });
        $deadline = microtime(true) + 3;
        try {
            try {
                (new MediaWorkerRunner($video, $audio, $this->noDiscMenus(), $this->noDownloads(), $this->noPages(), $authority, new InMemoryMediaSlotRecord(), new DeploymentProfile(), $script))->run(static fn(): bool => microtime(true) >= $deadline);
                self::fail('Role continued after execution authority became uncertain.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString($loseAuthority ? 'authority lost' : 'exited unexpectedly', $error->getMessage());
            }
            self::assertFileExists($pidFile);
            self::assertDirectoryDoesNotExist('/proc/' . trim(file_get_contents($pidFile)));
        } finally {
            @unlink($pidFile);
            unlink($script);
            rmdir($directory);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function fatalConditions(): iterable
    {
        yield 'authority lost after launch' => [true];
        yield 'nonzero execution exit' => [false];
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function queueFailures(): iterable
    {
        yield 'no answer within the time limit' => ['57014', null];
        yield 'a wait for a lock that was given up' => ['55P03', null];
        yield 'a query that is wrong' => ['42P01', 'The queue could not be read.'];
    }

    /** One slow answer must not end media control, which would take the whole worker pair with it. */
    #[DataProvider('queueFailures')]
    public function testAQueueWithoutAnAnswerIsReadAgainAndAWrongQueryIsNot(string $sqlState, ?string $expected): void
    {
        $reads = 0;
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturnCallback(static function () use (&$reads, $sqlState): array {
            if (++$reads === 2) {
                throw new \RuntimeException('The queue could not be read.', 0, new DriverException(new class ('The fixture failed.', $sqlState) extends AbstractException {}, null));
            }
            return [];
        });
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturn([]);
        $runner = new MediaWorkerRunner($video, $audio, $this->noDiscMenus(), $this->noDownloads(), $this->noPages(), $this->createStub(MediaWorkerAuthorityInterface::class),
            new InMemoryMediaSlotRecord(), new DeploymentProfile(), authorityCadenceSeconds: 0.3);
        $deadline = microtime(true) + 5;
        try {
            $runner->run(static function () use (&$reads, $deadline): bool { return $reads >= 4 || microtime(true) >= $deadline; });
            self::assertNull($expected);
            self::assertGreaterThanOrEqual(4, $reads);
        } catch (\RuntimeException $error) {
            self::assertSame($expected, $error->getMessage());
        }
    }

    /** The lease check opens connections of its own, so it can hold while the queues stay silent. */
    public function testQueuesThatStaySilentEndMediaControlWithAReason(): void
    {
        $reads = 0;
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturnCallback(static function () use (&$reads): array {
            // Silent, one answer, and silent for good.
            return ++$reads === 1 || $reads === 5 ? [] : throw new DriverException(new class ('The fixture failed.', '57014') extends AbstractException {}, null);
        });
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturn([]);
        $runner = new MediaWorkerRunner($video, $audio, $this->noDiscMenus(), $this->noDownloads(), $this->noPages(), $this->createStub(MediaWorkerAuthorityInterface::class),
            new InMemoryMediaSlotRecord(), new DeploymentProfile(), authorityCadenceSeconds: 0.3, queueSilenceSeconds: 1.2);
        $started = microtime(true);
        try {
            $runner->run(static fn (): bool => microtime(true) >= $started + 10);
            self::fail('Media control went on without its queues.');
        } catch (\RuntimeException $error) {
            self::assertSame('The queues of media work got no answer for 1 seconds.', $error->getMessage());
            self::assertInstanceOf(DriverException::class, $error->getPrevious());
            self::assertSame(['reason' => 'media_queues_silent', 'detail' => 'The queues of media work got no answer for 1 seconds.'], MediaWorkerFailure::reason($error));
            self::assertGreaterThan(2.0, microtime(true) - $started, 'An answer in between starts the time again.');
        }
    }

    /** A child that was deferred after its claim leaves the claim behind, and no other child can take the job until it lapsed. */
    public function testAJobWhoseClaimIsStillHeldStartsNoChild(): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-owned-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        file_put_contents($script, '<?php file_put_contents(__DIR__."/launches", ".", FILE_APPEND);');
        $owned = true;
        $job = static fn (bool $owned): TranscodeRuntimeSnapshot => new TranscodeRuntimeSnapshot(Uuid::fromString('019a9e53-8192-72dd-a50a-9f15553cecaf'), Uuid::fromString('019a9e53-8192-72dd-a50a-9f15553cecb0'),
            'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 1, 'ready', null, null, $owned);
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturnCallback(static function () use (&$owned, $job): array { return [$job($owned)]; });
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturn([]);
        $began = microtime(true);
        try {
            (new MediaWorkerRunner($video, $audio, $this->noDiscMenus(), $this->noDownloads(), $this->noPages(), $this->createStub(MediaWorkerAuthorityInterface::class),
                new InMemoryMediaSlotRecord(), new DeploymentProfile(), $script))->run(static function () use (&$owned, $began, $directory): bool {
                    if (is_file($directory . '/launches')) {
                        self::assertFalse($owned, 'A child was started for a job that somebody still holds.');
                    }
                    $owned = microtime(true) - $began < 1.5;

                    return is_file($directory . '/launches') || microtime(true) - $began > 10;
                });
            self::assertFileExists($directory . '/launches', 'A claim that lapsed makes the job free again.');
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }

    public function testAJobWhoseProcessGotNoAnswerRunsAgainInANewProcess(): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-deferred-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        file_put_contents($script, '<?php file_put_contents(__DIR__."/launches", microtime(true)."\n", FILE_APPEND); exit(count(file(__DIR__."/launches")) <= 3 ? ' . MediaWorkerRunner::DEFERRED_EXIT . ' : 0);');
        $launches = static fn (): array => is_file($directory . '/launches') ? array_map(floatval(...), file($directory . '/launches') ?: []) : [];
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturn([new TranscodeRuntimeSnapshot(Uuid::generate(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 0, 'pending', null, null)]);
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturn([]);
        $deadline = microtime(true) + 20;
        try {
            (new MediaWorkerRunner($video, $audio, $this->noDiscMenus(), $this->noDownloads(), $this->noPages(), $this->createStub(MediaWorkerAuthorityInterface::class),
                new InMemoryMediaSlotRecord(), new DeploymentProfile(), $script))->run(static fn (): bool => count($launches()) >= 4 || microtime(true) >= $deadline);
            self::assertCount(4, $launches());
            $pauses = array_map(static fn (float $next, float $launch): float => $next - $launch, array_slice($launches(), 1), array_slice($launches(), 0, 3));
            self::assertLessThan(2.0, $pauses[0], 'A live start waits for five seconds at most.');
            self::assertGreaterThan(0.5, $pauses[1]);
            self::assertGreaterThan(1.0, $pauses[2], 'A job that gets no answer is not started in a loop.');
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }

    public function testDiscMenuSessionsLaunchOnceEachOnlyOnAFreeVideoSlot(): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-disc-menu-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        $log = $directory . '/launches';
        file_put_contents($script, '<?php file_put_contents(__DIR__."/launches", json_encode([$argv[1], $argv[2], getenv("BAANDER_NATIVE_CLIENT_ID")])."\n", FILE_APPEND | LOCK_EX); sleep(10);');
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturn([]);
        $input = new AudioRenditionInput('track', 'source.flac', '/media/source.flac', AudioRenditionFormat::Opus, 128000, '/media/derived');
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturn([new AudioRenditionRuntimeSnapshot($input->key(), $input, 'pending', 0, null, null, null)]);
        $sessions = [Uuid::generate(), Uuid::generate()];
        $menus = $this->createStub(DiscMenuSessionStoreInterface::class);
        // Both sessions stay pending until a child claims them, so every poll returns them again.
        $menus->method('pending')->willReturn($sessions);
        $authority = $this->createStub(MediaWorkerAuthorityInterface::class);
        $deadline = microtime(true) + 3;
        $fullAt = null;
        try {
            (new MediaWorkerRunner($video, $audio, $menus, $this->noDownloads(), $this->noPages(), $authority, new InMemoryMediaSlotRecord(), new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 1), $script))->run(
                static function () use ($log, $deadline, &$fullAt): bool {
                    if (is_file($log) && count(file($log)) >= 2) {
                        $fullAt ??= microtime(true);
                    }
                    return ($fullAt !== null && microtime(true) - $fullAt >= 0.3) || microtime(true) >= $deadline;
                },
            );
            $launches = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($log));
            usort($launches, static fn(array $left, array $right): int => $left[0] <=> $right[0]);
            self::assertSame(
                [['audio', $input->key(), 'media-audio-0'], ['disc-menu', $sessions[0]->toString(), 'media-video-0']],
                $launches,
            );
        } finally {
            @unlink($log);
            unlink($script);
            rmdir($directory);
        }
    }

    public function testADiscMenuSessionWaitsWhileVideoJobsHoldEveryVideoSlot(): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-disc-menu-busy-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        $log = $directory . '/launches';
        file_put_contents($script, '<?php file_put_contents(__DIR__."/launches", json_encode([$argv[1], getenv("BAANDER_NATIVE_CLIENT_ID")])."\n", FILE_APPEND | LOCK_EX); sleep(10);');
        $job = new TranscodeRuntimeSnapshot(Uuid::generate(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 0, 'pending', null, null);
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturn([$job]);
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturn([]);
        $menus = $this->createStub(DiscMenuSessionStoreInterface::class);
        $menus->method('pending')->willReturn([Uuid::generate()]);
        $authority = $this->createStub(MediaWorkerAuthorityInterface::class);
        $deadline = microtime(true) + 3;
        $fullAt = null;
        try {
            (new MediaWorkerRunner($video, $audio, $menus, $this->noDownloads(), $this->noPages(), $authority, new InMemoryMediaSlotRecord(), new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0), $script))->run(
                static function () use ($log, $deadline, &$fullAt): bool {
                    if (is_file($log)) {
                        $fullAt ??= microtime(true);
                    }
                    return ($fullAt !== null && microtime(true) - $fullAt >= 0.3) || microtime(true) >= $deadline;
                },
            );
            $launches = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($log));
            self::assertSame([['video', 'media-video-0']], $launches);
        } finally {
            @unlink($log);
            unlink($script);
            rmdir($directory);
        }
    }

    public function testAuthorityFailureNeverReportsReadinessOrLaunches(): void
    {
        $video = $this->createMock(TranscodeExecutionOwnershipPort::class);
        $video->expects(self::never())->method('pending');
        $audio = $this->createMock(AudioRenditionRuntimePort::class);
        $authority = $this->createMock(MediaWorkerAuthorityInterface::class);
        $audio->expects(self::never())->method('pending');
        $authority->expects(self::once())->method('assertActive')->willThrowException(new \RuntimeException('authority lost'));
        $menus = $this->createMock(DiscMenuSessionStoreInterface::class);
        $menus->expects(self::never())->method('pending');
        $this->expectExceptionMessage('authority lost');
        (new MediaWorkerRunner($video, $audio, $menus, $this->noDownloads(), $this->noPages(), $authority, new InMemoryMediaSlotRecord(), new DeploymentProfile()))->run(static fn(): bool => false, static function (): void {
            self::fail('Uninitialized role reported readiness.');
        });
    }

    /** A child's log records and failure lines reach the worker's error stream instead of being discarded. */
    public function testAChildsStandardOutputAndErrorReachTheWorkersErrorStream(): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-output-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        file_put_contents($script, <<<'PHP'
            <?php
            fwrite(STDOUT, "output of {$argv[1]} {$argv[2]}\n");
            fwrite(STDERR, "error of {$argv[1]} {$argv[2]}\n");
            PHP);
        $captured = $directory . '/worker-errors';
        $errors = fopen($captured, 'w');
        $job = new TranscodeRuntimeSnapshot(Uuid::generate(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 0, 'pending', null, null);
        $launched = false;
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        // The first poll checks the connection; the job is pending until its child launched once.
        $video->method('pending')->willReturnCallback(static function (int $limit) use ($job, &$launched): array {
            if ($limit === 1 || $launched) {
                return [];
            }
            $launched = true;

            return [$job];
        });
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturn([]);
        $expected = sprintf("output of video %1\$s\nerror of video %1\$s\n", $job->jobId->toString());
        $deadline = microtime(true) + 5;
        try {
            (new MediaWorkerRunner(
                $video,
                $audio,
                $this->noDiscMenus(),
                $this->noDownloads(),
                $this->noPages(),
                $this->createStub(MediaWorkerAuthorityInterface::class),
                new InMemoryMediaSlotRecord(),
                new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
                $script,
                childOutput: $errors,
            ))->run(static fn(): bool => file_get_contents($captured) === $expected || microtime(true) >= $deadline);

            self::assertSame($expected, file_get_contents($captured));
        } finally {
            fclose($errors);
            new Filesystem()->remove($directory);
        }
    }

    /** A host's planned recycle closes admission and waits for the running job instead of stopping it. */
    public function testClosedAdmissionLaunchesNothingNewAndKeepsReapingTheRunningChild(): void
    {
        $directory = sys_get_temp_dir() . '/baander-media-closed-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $script = $directory . '/child.php';
        file_put_contents($script, <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/launches', $argv[2] . "\n", FILE_APPEND | LOCK_EX);
            while (!is_file(__DIR__ . '/release')) {
                usleep(10000);
            }
            PHP);
        $input = new AudioRenditionInput('track', 'source.flac', '/media/source.flac', AudioRenditionFormat::Opus, 128000, '/media/derived');
        $queries = 0;
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturnCallback(static function (int $limit) use (&$queries, $input): array {
            if ($limit === 1) {
                return [];
            }
            ++$queries;
            $other = new AudioRenditionInput('track-' . $queries, 'source.flac', '/media/source.flac', AudioRenditionFormat::Opus, 128000, '/media/derived');

            return [new AudioRenditionRuntimeSnapshot(($queries === 1 ? $input : $other)->key(), $queries === 1 ? $input : $other, 'pending', 0, null, null, null)];
        });
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturn([]);
        $runner = new MediaWorkerRunner(
            $video,
            $audio,
            $this->noDiscMenus(),
            $this->noDownloads(),
            $this->noPages(),
            $this->createStub(MediaWorkerAuthorityInterface::class),
            new InMemoryMediaSlotRecord(),
            new DeploymentProfile(videoEncoderSlots: 0, audioEncoderSlots: 1),
            $script,
        );
        $running = static fn (): bool => false;
        $deadline = microtime(true) + 5;
        try {
            $runner->prepare();
            while (!is_file($directory . '/launches') && microtime(true) < $deadline) {
                $before = hrtime(true) / 1e9;
                self::assertEqualsWithDelta($before + MediaWorkerRunner::REAP_INTERVAL_SECONDS, $runner->step($running), 0.05);
                usleep(10000);
            }
            self::assertTrue($runner->holdsDescendants());
            $runner->closeAdmission();
            $queriesWhenClosed = $queries;
            file_put_contents($directory . '/release', 'release');
            while ($runner->holdsDescendants() && microtime(true) < $deadline) {
                $runner->step($running);
                usleep(10000);
            }
            self::assertFalse($runner->holdsDescendants(), 'The released child is reaped after admission closed.');
            for ($pass = 0; $pass < 5; ++$pass) {
                $runner->step($running);
            }
            self::assertSame($queriesWhenClosed, $queries, 'Closed admission asks for no pending work.');
            self::assertSame([$input->key()], file($directory . '/launches', FILE_IGNORE_NEW_LINES));
        } finally {
            $runner->drain();
            new Filesystem()->remove($directory);
        }
    }

    private function noDiscMenus(): DiscMenuSessionStoreInterface
    {
        return $this->createStub(DiscMenuSessionStoreInterface::class);
    }

    private function noDownloads(): DownloadWorkSourceInterface
    {
        return $this->createStub(DownloadWorkSourceInterface::class);
    }

    private function noPages(): PagePictureBatchesInterface
    {
        return $this->createStub(PagePictureBatchesInterface::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\MediaSlotBounds;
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
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use Closure;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A disc menu session runs in a media child on a video slot, because the session encodes its
 * menu videos; a session parked in a title gives the slot back over its slot channel and asks for
 * one again; beyond the cap of parked menus, the runner ends the longest-parked one. The children
 * here record their launch and either wait or exit on a release file, or follow a plan of slot
 * channel lines and mark their exit.
 */
final class MediaWorkerRunnerDiscMenuTest extends TestCase
{
    private const float SETTLE_SECONDS = 0.3;

    private string $directory;
    private InMemoryMediaSlotRecord $record;

    protected function setUp(): void
    {
        $this->record = new InMemoryMediaSlotRecord();
        $this->directory = sys_get_temp_dir() . '/baander-media-disc-menu-slots-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        file_put_contents($this->directory . '/child.php', <<<'PHP'
            <?php
            $launch = [$argv[1], $argv[2], getenv('BAANDER_NATIVE_CLIENT_ID'), getenv('BAANDER_NATIVE_CLIENT_GENERATION')];
            file_put_contents(__DIR__ . '/channels', $argv[1] . ' ' . var_export(getenv('BAANDER_MEDIA_SLOT_CHANNEL'), true) . "\n", FILE_APPEND | LOCK_EX);
            file_put_contents(__DIR__ . '/launches', json_encode($launch) . "\n", FILE_APPEND | LOCK_EX);
            $deadline = microtime(true) + 10;
            $plan = __DIR__ . '/plan-' . $argv[2];
            if (is_file($plan)) {
                $channel = fopen('php://fd/4', 'r+');
                foreach (json_decode(file_get_contents($plan), true) as $step) {
                    if (isset($step['say'])) {
                        fwrite($channel, $step['say'] . "\n");
                        file_put_contents(__DIR__ . '/said-' . $argv[2], $step['say'] . "\n", FILE_APPEND | LOCK_EX);
                    } elseif (isset($step['grant'])) {
                        $grant = fgets($channel);
                        file_put_contents(__DIR__ . '/grants-' . $argv[2], $grant === false ? "closed\n" : $grant, FILE_APPEND | LOCK_EX);
                    } else {
                        while (!is_file(__DIR__ . '/release-' . $argv[2] . '-' . $step['await']) && microtime(true) < $deadline) {
                            usleep(10000);
                        }
                    }
                }
                touch(__DIR__ . '/exited-' . $argv[2]);
                exit(0);
            }
            while (!is_file(__DIR__ . '/release-' . $argv[2]) && microtime(true) < $deadline) {
                usleep(10000);
            }
            PHP);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testADiscMenuHoldingTheOnlyVideoSlotKeepsAVideoJobWaiting(): void
    {
        $menu = Uuid::generate();
        $job = self::videoJob();
        // The video job becomes pending only after the menu took the slot.
        $video = $this->videoJobs(fn (): array => $this->launches() === [] ? [] : [$job]);
        $menus = $this->menus(fn (): array => [$menu]);

        $this->runUntilSettled(new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0), $video, $menus, 1);

        self::assertSame([['disc-menu', $menu->toString(), 'media-video-0', '1']], $this->launches());
    }

    public function testVideoAndMenuBacklogsShareTheVideoSlots(): void
    {
        $jobs = [self::videoJob(), self::videoJob(), self::videoJob()];
        $menus = [Uuid::generate(), Uuid::generate()];

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 2, audioEncoderSlots: 0),
            $this->videoJobs(static fn (): array => $jobs),
            $this->menus(static fn (): array => $menus),
            2,
        );

        $launches = $this->launches();
        usort($launches, static fn (array $left, array $right): int => $left[2] <=> $right[2]);
        self::assertSame(
            [['video', $jobs[0]->jobId->toString(), 'media-video-0', '1'], ['disc-menu', $menus[0]->toString(), 'media-video-1', '1']],
            $launches,
        );
    }

    public function testAVideoSlotFreedByAFinishedMenuGoesToTheNextMenuUnderANewGeneration(): void
    {
        $menus = [Uuid::generate(), Uuid::generate()];
        // A session that a child claimed is no longer pending.
        $pending = fn (): array => array_values(array_filter(
            $menus,
            fn (Uuid $menu): bool => !in_array($menu->toString(), array_column($this->launches(), 1), true),
        ));
        $releasedFirst = false;

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            $this->videoJobs(static fn (): array => []),
            $this->menus($pending),
            2,
            function () use ($menus, &$releasedFirst): void {
                if (!$releasedFirst && count($this->launches()) === 1) {
                    self::assertSame([['disc-menu', $menus[0]->toString(), 'media-video-0', '1']], $this->launches(), 'The second menu waits for the slot.');
                    touch($this->directory . '/release-' . $menus[0]->toString());
                    $releasedFirst = true;
                }
            },
        );

        self::assertSame(
            [['disc-menu', $menus[0]->toString(), 'media-video-0', '1'], ['disc-menu', $menus[1]->toString(), 'media-video-0', '2']],
            $this->launches(),
        );
    }

    public function testWithoutVideoSlotsDiscMenusAreNeitherPolledNorLaunched(): void
    {
        $input = new AudioRenditionInput('track', 'source.flac', '/media/source.flac', AudioRenditionFormat::Opus, 128000, '/media/derived');
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturn([new AudioRenditionRuntimeSnapshot($input->key(), $input, 'pending', 0, null, null, null)]);
        $menus = $this->createMock(DiscMenuSessionStoreInterface::class);
        // Only the readiness probe reads the queue.
        $menus->expects(self::once())->method('pending')->with(1)->willReturn([Uuid::generate()]);

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 0, audioEncoderSlots: 1),
            $this->videoJobs(static fn (): array => [self::videoJob()]),
            $menus,
            1,
            audio: $audio,
        );

        self::assertSame([['audio', $input->key(), 'media-audio-0', '1']], $this->launches());
    }

    public function testARemuxDeploymentNeverRunsADiscMenuOnItsCopySlots(): void
    {
        $menu = Uuid::generate();
        $job = self::videoJob();

        $this->runUntilSettled(
            new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 1),
            $this->videoJobs(static fn (): array => [$job]),
            $this->menus(static fn (): array => [$menu]),
            1,
        );

        // A remux deployment encodes no video, so the copy slot goes to the copy job.
        self::assertSame([['video', $job->jobId->toString(), 'media-copy-0', '1']], $this->launches());
    }

    public function testAParkedMenuFreesItsSlotForAVideoJobAndResumesOnTheNextFreeSlot(): void
    {
        $menu = Uuid::generate();
        $job = self::videoJob();
        $this->plan($menu, [['say' => 'park'], ['await' => 'job-ran'], ['say' => 'resume'], ['grant' => true], ['await' => 'done']]);
        $jobLaunched = false;

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            // The video job waits for the slot the parked menu gave back.
            $this->videoJobs(function () use ($job): array {
                return $this->said($this->launches()[0][1] ?? '', 'park') ? [$job] : [];
            }),
            $this->menus(fn (): array => $this->launches() === [] ? [$menu] : []),
            2,
            function () use ($job, $menu, &$jobLaunched): void {
                if (!$jobLaunched && count($this->launches()) === 2) {
                    $jobLaunched = true;
                    self::assertSame(['video', $job->jobId->toString(), 'media-video-0', '2'], $this->launches()[1], 'The parked menu holds no slot.');
                    self::assertSame([], $this->grants($menu), 'A slot in use is not granted.');
                    touch($this->directory . '/release-' . $job->jobId->toString());
                    touch($this->directory . '/release-' . $menu->toString() . '-job-ran');
                }
            },
            settleUntil: fn (): bool => $this->grants($menu) !== [],
        );

        self::assertSame(['slot media-video-0 3'], $this->grants($menu), 'The finished job\'s slot goes to the waiting menu under a new generation.');
    }

    public function testTheSlotRecordFollowsAMenuThatParksAndIsGrantedASlotAgain(): void
    {
        $menu = Uuid::generate();
        $this->plan($menu, [['say' => 'park'], ['await' => 'parked'], ['say' => 'resume'], ['grant' => true], ['await' => 'done']]);
        $held = fn (): array => array_map(
            static fn (array $holder): array => [$holder[3], $holder[4]],
            $this->record->writes === [] ? [] : $this->record->write(count($this->record->writes) - 1),
        );

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            $this->videoJobs(static fn (): array => []),
            $this->menus(fn (): array => $this->launches() === [] ? [$menu] : []),
            1,
            function () use ($menu, $held): void {
                if ($held() === [[null, null]]) {
                    touch($this->directory . '/release-' . $menu->toString() . '-parked');
                }
            },
            settleUntil: fn (): bool => $this->grants($menu) !== [],
        );

        $states = array_map(
            fn (int $index): array => array_map(static fn (array $holder): array => [$holder[0], $holder[3], $holder[4]], $this->record->write($index)),
            array_keys($this->record->writes),
        );
        self::assertSame([
            [['disc-menu', 'media-video-0', 1]],
            [['disc-menu', null, null]],
            [['disc-menu', 'media-video-0', 2]],
            [],
        ], $states, 'Launched on the slot, parked without one, granted it under a new generation, drained.');
    }

    public function testAWaitingMenuTakesAFreeSlotBeforeAnyNewJob(): void
    {
        $menu = Uuid::generate();
        $jobs = [self::videoJob(), self::videoJob()];
        $this->plan($menu, [['say' => 'park'], ['say' => 'resume'], ['grant' => true], ['await' => 'done']]);

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 2, audioEncoderSlots: 0),
            $this->videoJobs(fn (): array => $this->grants($menu) === [] ? [] : $jobs),
            $this->menus(fn (): array => $this->launches() === [] ? [$menu] : []),
            2,
            settleUntil: fn (): bool => $this->grants($menu) !== [],
        );

        self::assertSame(['slot media-video-0 2'], $this->grants($menu));
        self::assertSame(
            [['disc-menu', $menu->toString(), 'media-video-0', '1'], ['video', $jobs[0]->jobId->toString(), 'media-video-1', '1']],
            $this->launches(),
            'Only one slot was left for new jobs.',
        );
    }

    public function testAMenuThatExitsWhileWaitingForAFullSlotLeaksNoSlot(): void
    {
        $menu = Uuid::generate();
        $jobs = [self::videoJob(), self::videoJob()];
        $this->plan($menu, [['say' => 'park'], ['await' => 'job-ran'], ['say' => 'resume']]);
        $released = false;

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            // The first job takes the parked menu's slot; the second waits until it is free again.
            $this->videoJobs(function () use ($jobs): array {
                return match (count($this->launches())) {
                    0 => [],
                    1 => $this->said($this->launches()[0][1], 'park') ? [$jobs[0]] : [],
                    default => [$jobs[1]],
                };
            }),
            $this->menus(fn (): array => $this->launches() === [] ? [$menu] : []),
            3,
            function () use ($jobs, $menu, &$released): void {
                if (!$released && count($this->launches()) === 2) {
                    $released = true;
                    // The menu asks while the slot is full, then exits before the slot frees.
                    touch($this->directory . '/release-' . $menu->toString() . '-job-ran');
                    $deadline = microtime(true) + 2;
                    while (!$this->said($menu->toString(), 'resume') && microtime(true) < $deadline) {
                        usleep(10_000);
                    }
                    usleep(200_000);
                    touch($this->directory . '/release-' . $jobs[0]->jobId->toString());
                }
            },
        );

        self::assertSame([], $this->grants($menu), 'A menu that left is granted nothing.');
        self::assertSame(['video', $jobs[1]->jobId->toString(), 'media-video-0', '3'], $this->launches()[2] ?? null);
    }

    public function testAParkBeyondTheCapEndsTheLongestParkedMenuAndNoOther(): void
    {
        $menus = self::menuKeys(MediaSlotBounds::PARKED_DISC_MENUS + 1);
        foreach ($menus as $menu) {
            $this->plan($menu, [['say' => 'park'], ['grant' => true]]);
        }

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            $this->videoJobs(static fn (): array => []),
            $this->menusParkingInTurn($menus),
            count($menus),
            settleUntil: fn (): bool => $this->grants($menus[0]) !== [],
        );

        self::assertSame(['end'], $this->grants($menus[0]), 'The menu parked longest is told to end.');
        foreach (array_slice($menus, 1) as $menu) {
            self::assertSame([], $this->grants($menu), 'Every other parked menu runs on.');
        }
    }

    public function testAMenuThatResumedOntoASlotLeavesTheParkedCount(): void
    {
        $menus = self::menuKeys(MediaSlotBounds::PARKED_DISC_MENUS + 1);
        $first = $menus[0];
        // After its grant the first menu keeps its slot and reads what the runner says next.
        $this->plan($first, [['say' => 'park'], ['await' => 'again'], ['say' => 'resume'], ['grant' => true], ['grant' => true]]);
        foreach (array_slice($menus, 1) as $menu) {
            $this->plan($menu, [['say' => 'park'], ['grant' => true]]);
        }
        $last = count($menus) - 1;

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 2, audioEncoderSlots: 0),
            $this->videoJobs(static fn (): array => []),
            // The last menu comes once the first holds a slot again, and parks on the other one.
            $this->menusParkingInTurn($menus, fn (int $index): bool => $index < $last || $this->grants($first) !== []),
            count($menus),
            function () use ($menus, $first, $last): void {
                if ($this->said($menus[$last - 1]->toString(), 'park')) {
                    touch($this->directory . '/release-' . $first->toString() . '-again');
                }
            },
            settleUntil: fn (): bool => $this->said($menus[$last]->toString(), 'park'),
        );

        // The launches of the four menus before the last took the first slot's first four generations.
        self::assertSame(['slot media-video-0 5'], $this->grants($first), 'The resumed menu holds its slot and is not ended.');
        foreach (array_slice($menus, 1) as $menu) {
            self::assertSame([], $this->grants($menu), 'Four parked menus are within the cap.');
        }
    }

    public function testAMenuThatExitedLeavesTheParkedCount(): void
    {
        $menus = self::menuKeys(MediaSlotBounds::PARKED_DISC_MENUS + 1);
        $first = $menus[0];
        $this->plan($first, [['say' => 'park'], ['await' => 'leave']]);
        foreach (array_slice($menus, 1) as $menu) {
            $this->plan($menu, [['say' => 'park'], ['grant' => true]]);
        }
        $last = count($menus) - 1;

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            $this->videoJobs(static fn (): array => []),
            $this->menusParkingInTurn($menus, fn (int $index): bool => $index < $last || is_file($this->directory . '/exited-' . $first->toString())),
            count($menus),
            function () use ($menus, $first, $last): void {
                if ($this->said($menus[$last - 1]->toString(), 'park')) {
                    touch($this->directory . '/release-' . $first->toString() . '-leave');
                }
            },
            settleUntil: fn (): bool => $this->said($menus[$last]->toString(), 'park'),
        );

        foreach ($menus as $menu) {
            self::assertSame([], $this->grants($menu), 'No menu is ended while the parked count stays within the cap.');
        }
    }

    public function testAWaitingMenuTakesTheSlotOfAMenuParkingBeyondTheCapAndNoMenuIsEnded(): void
    {
        $menus = self::menuKeys(MediaSlotBounds::PARKED_DISC_MENUS + 1);
        $first = $menus[0];
        $last = count($menus) - 1;
        $this->plan($first, [['say' => 'park'], ['await' => 'again'], ['say' => 'resume'], ['grant' => true]]);
        foreach (array_slice($menus, 1, $last - 1) as $menu) {
            $this->plan($menu, [['say' => 'park'], ['grant' => true]]);
        }
        // The last menu holds the only slot while the first asks for it, then parks.
        $this->plan($menus[$last], [['await' => 'park'], ['say' => 'park'], ['grant' => true]]);
        $resumedAt = null;

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            $this->videoJobs(static fn (): array => []),
            $this->menusParkingInTurn($menus),
            count($menus),
            function () use ($menus, $first, $last, &$resumedAt): void {
                if (count($this->launches()) === count($menus)) {
                    touch($this->directory . '/release-' . $first->toString() . '-again');
                }
                if (!$this->said($first->toString(), 'resume')) {
                    return;
                }
                // Four steps, so the runner has read the resume before the last menu parks.
                $resumedAt ??= microtime(true);
                if (microtime(true) - $resumedAt >= 4 * MediaWorkerRunner::REAP_INTERVAL_SECONDS) {
                    touch($this->directory . '/release-' . $menus[$last]->toString() . '-park');
                }
            },
            settleUntil: fn (): bool => $this->grants($first) !== [],
        );

        // The five launches took the slot's first five generations.
        self::assertSame(['slot media-video-0 6'], $this->grants($first), 'The waiting menu takes the slot the park freed.');
        foreach (array_slice($menus, 1) as $menu) {
            self::assertSame([], $this->grants($menu), 'Four menus stay parked, within the cap.');
        }
    }

    public function testAMenuThatParksAgainIsNoLongerTheLongestParked(): void
    {
        $menus = self::menuKeys(MediaSlotBounds::PARKED_DISC_MENUS + 1);
        $first = $menus[0];
        $last = count($menus) - 1;
        // The first menu resumes onto the slot after the others parked, parks again and reads what the runner says next.
        $this->plan($first, [['say' => 'park'], ['await' => 'again'], ['say' => 'resume'], ['grant' => true], ['say' => 'park'], ['grant' => true]]);
        foreach (array_slice($menus, 1) as $menu) {
            $this->plan($menu, [['say' => 'park'], ['grant' => true]]);
        }

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            $this->videoJobs(static fn (): array => []),
            // The last menu comes once the first has parked again.
            $this->menusParkingInTurn($menus, fn (int $index): bool => $index < $last || $this->saidCount($first->toString(), 'park') === 2),
            count($menus),
            function () use ($menus, $first, $last): void {
                if ($this->said($menus[$last - 1]->toString(), 'park')) {
                    touch($this->directory . '/release-' . $first->toString() . '-again');
                }
            },
            settleUntil: fn (): bool => $this->grants($menus[1]) !== [],
        );

        // The launches of the four menus before the last took the slot's first four generations.
        self::assertSame(['slot media-video-0 5'], $this->grants($first), 'The menu that parked again runs on.');
        self::assertSame(['end'], $this->grants($menus[1]), 'The menu parked longest is now the second.');
        foreach (array_slice($menus, 2) as $menu) {
            self::assertSame([], $this->grants($menu));
        }
    }

    public function testAnEndedMenuKeepsAVideoSlotFromAdmissionUntilItExits(): void
    {
        $menus = self::menuKeys(MediaSlotBounds::PARKED_DISC_MENUS + 1);
        $first = $menus[0];
        $job = self::videoJob();
        // The ended menu holds its pooled connections while it fails its session.
        $this->plan($first, [['say' => 'park'], ['grant' => true], ['await' => 'leave']]);
        foreach (array_slice($menus, 1) as $menu) {
            $this->plan($menu, [['say' => 'park'], ['grant' => true]]);
        }
        $endedAt = null;
        $admittedWhileEnded = null;

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            $this->videoJobs(fn (): array => count($this->launches()) >= count($menus) ? [$job] : []),
            $this->menusParkingInTurn($menus),
            count($menus) + 1,
            function () use ($menus, $first, &$endedAt, &$admittedWhileEnded): void {
                if ($admittedWhileEnded !== null || $this->grants($first) !== ['end']) {
                    return;
                }
                $endedAt ??= microtime(true);
                // Past the pending cadence, so a job admitted onto the parked slot has launched.
                if (microtime(true) - $endedAt >= 0.6) {
                    $admittedWhileEnded = count($this->launches()) > count($menus);
                    touch($this->directory . '/release-' . $first->toString() . '-leave');
                }
            },
            settleUntil: fn (): bool => is_file($this->directory . '/release-' . $first->toString() . '-leave'),
        );

        self::assertFalse($admittedWhileEnded, 'The ended menu still holds its connections, so no job takes the slot.');
        self::assertSame(['video', $job->jobId->toString(), 'media-video-0', '6'], $this->launches()[count($menus)] ?? null, 'Its exit admits the job.');
        foreach (array_slice($menus, 1) as $menu) {
            self::assertSame([], $this->grants($menu), 'A menu ended and not yet exited ends no other.');
        }
    }

    public function testOnlyADiscMenuChildIsToldOfItsSlotChannel(): void
    {
        $menu = Uuid::generate();
        $job = self::videoJob();

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 2, audioEncoderSlots: 0),
            $this->videoJobs(static fn (): array => [$job]),
            $this->menus(static fn (): array => [$menu]),
            2,
        );

        $channels = file($this->directory . '/channels', FILE_IGNORE_NEW_LINES) ?: [];
        sort($channels);
        self::assertSame(["disc-menu '4'", 'video false'], $channels);
    }

    /**
     * Runs until the expected launches were recorded and stayed unchanged for the settle period.
     *
     * @param Closure(): void|null $onPoll
     */
    private function runUntilSettled(
        DeploymentProfile $profile,
        TranscodeExecutionOwnershipPort $video,
        DiscMenuSessionStoreInterface $menus,
        int $expectedLaunches,
        ?Closure $onPoll = null,
        ?AudioRenditionRuntimePort $audio = null,
        ?Closure $settleUntil = null,
    ): void {
        if ($audio === null) {
            $audio = $this->createStub(AudioRenditionRuntimePort::class);
            $audio->method('pending')->willReturn([]);
        }
        $deadline = microtime(true) + 5;
        $settledFrom = null;
        new MediaWorkerRunner($video, $audio, $menus, $this->createStub(DownloadWorkSourceInterface::class), $this->createStub(PagePictureBatchesInterface::class), $this->createStub(MediaWorkerAuthorityInterface::class), $this->record, $profile, $this->directory . '/child.php')->run(
            function () use ($onPoll, $expectedLaunches, $deadline, $settleUntil, &$settledFrom): bool {
                $onPoll?->__invoke();
                if (count($this->launches()) >= $expectedLaunches && ($settleUntil?->__invoke() ?? true)) {
                    $settledFrom ??= microtime(true);
                }

                return ($settledFrom !== null && microtime(true) - $settledFrom >= self::SETTLE_SECONDS) || microtime(true) >= $deadline;
            },
        );
        foreach ($this->launches() as $launch) {
            foreach (['', '-done', '-job-ran'] as $suffix) {
                touch($this->directory . '/release-' . $launch[1] . $suffix);
            }
        }
    }

    /** @param list<array<string, mixed>> $steps what the menu child says, reads and awaits on its slot channel */
    private function plan(Uuid $menu, array $steps): void
    {
        file_put_contents($this->directory . '/plan-' . $menu->toString(), json_encode($steps, JSON_THROW_ON_ERROR));
    }

    /** Whether the child of the session has said the slot channel line. */
    private function said(string $key, string $line): bool
    {
        return $this->saidCount($key, $line) > 0;
    }

    private function saidCount(string $key, string $line): int
    {
        $said = $this->directory . '/said-' . $key;
        $lines = is_file($said) ? (file($said, FILE_IGNORE_NEW_LINES) ?: []) : [];

        return count(array_keys($lines, $line, true));
    }

    /**
     * Each menu is pending once every menu launched before it has parked, so the menus park in
     * order on one video slot.
     *
     * @param list<Uuid>                  $menus
     * @param (Closure(int): bool)|null   $admits whether the menu at an index may be pending yet
     */
    private function menusParkingInTurn(array $menus, ?Closure $admits = null): DiscMenuSessionStoreInterface
    {
        return $this->menus(function () use ($menus, $admits): array {
            $launched = array_column($this->launches(), 1);
            if (array_any($launched, fn (string $key): bool => !$this->said($key, 'park'))) {
                return [];
            }
            $index = count($launched);
            if (!isset($menus[$index]) || !($admits?->__invoke($index) ?? true)) {
                return [];
            }

            return [$menus[$index]];
        });
    }

    /** @return list<Uuid> */
    private static function menuKeys(int $count): array
    {
        return array_map(static fn (): Uuid => Uuid::generate(), range(1, $count));
    }

    /** @return list<string> the slot grants the menu child read */
    private function grants(Uuid $menu): array
    {
        $grants = $this->directory . '/grants-' . $menu->toString();

        return is_file($grants) ? (file($grants, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    /** @param Closure(): list<TranscodeRuntimeSnapshot> $pending */
    private function videoJobs(Closure $pending): TranscodeExecutionOwnershipPort
    {
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturnCallback(static fn (): array => $pending());

        return $video;
    }

    /** @param Closure(): list<Uuid> $pending */
    private function menus(Closure $pending): DiscMenuSessionStoreInterface
    {
        $menus = $this->createStub(DiscMenuSessionStoreInterface::class);
        $menus->method('pending')->willReturnCallback(static fn (): array => $pending());

        return $menus;
    }

    /** @return list<array{string, string, string, string}> kind, key, native client and generation of each launch, in order */
    private function launches(): array
    {
        $log = $this->directory . '/launches';
        if (!is_file($log)) {
            return [];
        }

        return array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($log, FILE_IGNORE_NEW_LINES) ?: []);
    }

    private static function videoJob(): TranscodeRuntimeSnapshot
    {
        return new TranscodeRuntimeSnapshot(Uuid::generate(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 0, 'pending', null, null);
    }
}

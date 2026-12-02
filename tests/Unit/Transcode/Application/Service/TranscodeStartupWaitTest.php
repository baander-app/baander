<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\Service;

use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Service\TranscodeStartupWait;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AudioProfile;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class TranscodeStartupWaitTest extends TestCase
{
    private const string REQUEST = 'player-request';

    private TranscodeExecutionOwnershipPort&MockObject $ownership;
    /** @var array<string, string> each job's outcome, as workers record it */
    private array $outcomes = [];
    /** @var array<string, array{int, string}> per job: the sleep after which a worker records an outcome */
    private array $workers = [];
    /** @var array<string, TranscodeSession> */
    private array $sessions = [];
    private int $sleeps = 0;
    private TranscodeStartupWait $wait;

    protected function setUp(): void
    {
        $this->ownership = $this->createMock(TranscodeExecutionOwnershipPort::class);
        $sleeper = $this->createStub(SleeperInterface::class);
        $sleeper->method('sleep')->willReturnCallback(function (float $seconds): void {
            self::assertSame(0.1, $seconds);
            ++$this->sleeps;
            foreach ($this->workers as $job => [$after, $outcome]) {
                if ($this->sleeps === $after) {
                    $this->outcomes[$job] = $outcome;
                }
            }
        });
        $this->ownership->method('find')->willReturnCallback(fn (Uuid $job): TranscodeRuntimeSnapshot => new TranscodeRuntimeSnapshot(
            $job,
            $this->sessions[$job->toString()]->getId(),
            self::REQUEST,
            new DesiredTranscodeState(AudioProfile::streamingStereo()),
            1,
            0,
            1,
            $this->outcomes[$job->toString()],
            null,
            null,
            $this->outcomes[$job->toString()] === 'accepted',
        ));
        $this->wait = new TranscodeStartupWait($this->ownership, $sleeper);
    }

    public function testTiersAcceptedInParallelShareOneWait(): void
    {
        $tiers = [$this->session(acceptedAfter: 3), $this->session(acceptedAfter: 3), $this->session(acceptedAfter: 2)];
        $this->ownership->expects(self::never())->method('expireAdmission');

        $this->wait->await($tiers, self::REQUEST);

        self::assertSame(3, $this->sleeps, 'Tiers accepted after three, three and two polls wait three polls, not eight.');
    }

    public function testARefusedTierEndsTheWaitAndRefusesTheTiersStillPending(): void
    {
        $accepted = $this->session(acceptedAfter: 1);
        $refused = $this->session(acceptedAfter: 2, outcome: 'refused');
        $pending = $this->session(acceptedAfter: null);
        $this->ownership->expects(self::once())->method('expireAdmission')
            ->with($pending->getJobId(), $pending->getId(), self::REQUEST)->willReturn(true);

        try {
            $this->wait->await([$accepted, $refused, $pending], self::REQUEST);
            self::fail('A refused tier fails the start.');
        } catch (TranscodeStartupUnavailableException) {
            self::assertSame(2, $this->sleeps);
        }
    }

    public function testTheDeadlineRefusesTheTiersNoWorkerAcceptedAndKeepsOneAcceptedMeanwhile(): void
    {
        $late = $this->session(acceptedAfter: null);
        $never = $this->session(acceptedAfter: null);
        $this->ownership->expects(self::exactly(2))->method('expireAdmission')->willReturnCallback(
            function (Uuid $job) use ($late): bool {
                if ($job->equals($late->getJobId())) {
                    // A worker accepted it between the last poll and its refusal.
                    $this->outcomes[$job->toString()] = 'accepted';

                    return false;
                }

                return true;
            },
        );

        $this->expectException(TranscodeStartupUnavailableException::class);
        try {
            $this->wait->await([$late, $never], self::REQUEST);
        } finally {
            self::assertSame(50, $this->sleeps, 'The tiers share the five-second admission deadline.');
        }
    }

    public function testATierAcceptedAsTheDeadlinePassesCompletesTheStart(): void
    {
        $late = $this->session(acceptedAfter: null);
        $this->ownership->expects(self::once())->method('expireAdmission')->willReturnCallback(function (Uuid $job): bool {
            $this->outcomes[$job->toString()] = 'accepted';

            return false;
        });

        $this->wait->await([$late], self::REQUEST);

        self::assertSame(50, $this->sleeps);
    }

    /** A session whose job a worker records after the given sleep; null records nothing. */
    private function session(?int $acceptedAfter, string $outcome = 'accepted'): TranscodeSession
    {
        $session = TranscodeSession::create(Uuid::generate(), Uuid::generate(), Uuid::generate(), AudioProfile::streamingStereo());
        $job = $session->getJobId()->toString();
        $this->sessions[$job] = $session;
        $this->outcomes[$job] = 'pending';
        if ($acceptedAfter !== null) {
            $this->workers[$job] = [$acceptedAfter, $outcome];
        }

        return $session;
    }
}

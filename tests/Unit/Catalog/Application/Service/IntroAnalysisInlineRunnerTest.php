<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Service;

use App\Catalog\Application\Port\IntroAnalysisRequestPort;
use App\Catalog\Application\Port\IntroAnalysisRunStoreInterface;
use App\Catalog\Application\Service\IntroAnalysisInlineRunner;
use App\Shared\Application\DTO\InlineJobRun;
use App\Shared\Application\Port\JobMonitorAdministrationInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;

final class IntroAnalysisInlineRunnerTest extends TestCase
{
    public function testInlineWaitsForDelayedOrClaimedWorkRatherThanReportingCompletion(): void
    {
        $library = Uuid::v7();
        $season = Uuid::v7();
        $requests = $this->createMock(IntroAnalysisRequestPort::class);
        $requests->expects(self::once())->method('requestSeason')->with($library, $season);
        $jobs = $this->createMock(JobMonitorAdministrationInterface::class);
        $jobs->expects(self::exactly(2))->method('runInline')->willReturnOnConsecutiveCalls(
            new InlineJobRun('first-turn', false),
            new InlineJobRun('completed-turn', true),
        );
        $runs = $this->createMock(IntroAnalysisRunStoreInterface::class);
        $runs->expects(self::exactly(3))->method('status')->with($library->toString(), $season->toString())->willReturnOnConsecutiveCalls(
            ['pending' => true, 'ready' => false],
            ['pending' => true, 'ready' => true],
            ['pending' => false, 'ready' => false],
        );
        $sleeper = $this->createMock(SleeperInterface::class);
        $sleeper->expects(self::once())->method('sleep')->with(0.25);

        self::assertSame('completed-turn', new IntroAnalysisInlineRunner($requests, $jobs, $runs, $sleeper)->run($library, $season));
    }
}

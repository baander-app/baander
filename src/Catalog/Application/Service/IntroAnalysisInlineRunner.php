<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Catalog\Application\Command\RunIntroAnalysisInlineCommand;
use App\Catalog\Application\Port\IntroAnalysisRequestPort;
use App\Catalog\Application\Port\IntroAnalysisRunStoreInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\JobMonitorAdministrationInterface;
use App\Shared\Domain\Model\Uuid;

final readonly class IntroAnalysisInlineRunner
{
    public function __construct(
        private IntroAnalysisRequestPort $requests,
        private JobMonitorAdministrationInterface $jobs,
        private IntroAnalysisRunStoreInterface $runs,
        private SleeperInterface $sleeper,
    ) {
    }
    public function run(Uuid $libraryId, Uuid $seasonId): string
    {
        $this->requests->requestSeason($libraryId, $seasonId);
        $message = new RunIntroAnalysisInlineCommand($libraryId, $seasonId);
        $run = $this->jobs->runInline($message);
        while (($status = $this->runs->status($libraryId->toString(), $seasonId->toString()))['pending']) {
            if ($status['ready']) {
                $run = $this->jobs->runInline($message);
            } else {
                $this->sleeper->sleep(0.25);
            }
        }

        return $run->jobId;
    }
}

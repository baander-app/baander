<?php

declare(strict_types=1);

namespace App\Catalog\Application\MessageHandler;

use App\Catalog\Application\Command\RunIntroAnalysisInlineCommand;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(sign: true)]
final readonly class RunIntroAnalysisInlineHandler
{
    public function __construct(private DrainIntroAnalysisHandler $runner)
    {
    }
    public function __invoke(RunIntroAnalysisInlineCommand $command): bool
    {
        return $this->runner->runTurn($command->libraryId->toString(), $command->seasonId->toString());
    }
}

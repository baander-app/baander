<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\JoinIssuesCommand;
use App\Reading\Application\Exception\InvalidIssueCorrectionException;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\ReadingPositionStoreInterface;
use App\Reading\Application\Service\IssueFiling;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class JoinIssuesHandler
{
    public function __construct(
        private IssueCorrection $correction,
        private PublicationRepositoryInterface $publications,
        private ReadingPositionStoreInterface $positions,
        private IssueFiling $filing,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(JoinIssuesCommand $command): void
    {
        if ($command->issue->equals($command->joined)) {
            throw InvalidIssueCorrectionException::because('same_issue');
        }

        $this->correction->of($command->issue, function (Issue $issue) use ($command): void {
            $joined = $this->publications->findIssueByPublicId($command->joined)
                ?? throw ReadingNotFoundException::issue($command->joined);
            if (!$joined->getLibraryId()->equals($issue->getLibraryId())) {
                throw InvalidIssueCorrectionException::because('other_library');
            }
            // First, because it locks both issues before any row below them.
            $this->positions->join($joined->getId(), $issue->getId());
            foreach ($this->publications->findCopiesOfIssue($joined->getId()) as $copy) {
                $copy->moveTo($issue->getId());
                $this->publications->saveCopy($copy);
            }
            $this->publications->removeIssue($joined);
            $this->filing->designate($issue);
        });
    }
}

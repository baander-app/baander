<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\SeparateIssueCopyCommand;
use App\Reading\Application\Exception\LastIssueCopyException;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Service\IssueFiling;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SeparateIssueCopyHandler
{
    public function __construct(
        private IssueCorrection $correction,
        private PublicationRepositoryInterface $publications,
        private IssueFiling $filing,
    ) {
    }

    /** @return PublicId of the issue that the copy became */
    #[AsMessageHandler]
    public function __invoke(SeparateIssueCopyCommand $command): PublicId
    {
        return $this->correction->of($command->issue, function (Issue $issue) use ($command): PublicId {
            $copies = $this->publications->findCopiesOfIssue($issue->getId());
            $copy = array_find($copies, static fn (IssueCopy $copy): bool => $copy->getPublicId()->equals($command->copy))
                ?? throw ReadingNotFoundException::copy($command->copy);
            if (count($copies) === 1) {
                throw new LastIssueCopyException();
            }
            $publication = $this->publications->find($issue->getPublicationId())
                ?? throw ReadingNotFoundException::issue($command->issue);

            $separated = Issue::create($publication, $this->filing->nameOf($copy)->designation, $issue->getKind());
            if ($issue->getState()->publicationLocked) {
                $separated->placeUnder($publication);
            }
            $this->publications->addIssue($separated);
            $copy->moveTo($separated->getId());
            $this->publications->saveCopy($copy);
            $this->filing->designate($issue);

            return $separated->getPublicId();
        });
    }
}

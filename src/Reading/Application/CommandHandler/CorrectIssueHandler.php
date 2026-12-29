<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\CorrectIssueCommand;
use App\Reading\Application\Exception\InvalidIssueCorrectionException;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Service\IssueFiling;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class CorrectIssueHandler
{
    public function __construct(
        private IssueCorrection $correction,
        private PublicationRepositoryInterface $publications,
        private IssueFiling $filing,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(CorrectIssueCommand $command): void
    {
        if ($command->publication !== null && $command->newPublicationTitle !== null) {
            throw InvalidIssueCorrectionException::because('two_titles');
        }
        if ($command->newPublicationTitle !== null && trim($command->newPublicationTitle) === '') {
            throw InvalidIssueCorrectionException::because('title');
        }

        $this->correction->of($command->issue, function (Issue $issue) use ($command): void {
            // Without any change an administrator confirms the designation as it is, also an empty one.
            if (!$command->designation->isEmpty() || $command->publication === null && $command->newPublicationTitle === null) {
                $issue->correct($command->designation->applyTo($issue->getDesignation()));
            }
            $publication = match (true) {
                $command->publication !== null => $this->existing($command->publication, $issue->getLibraryId()),
                $command->newPublicationTitle !== null => $this->filing->publicationTitled($issue->getLibraryId(), $command->newPublicationTitle),
                default => null,
            };
            if ($publication !== null) {
                $issue->placeUnder($publication);
            }
            $this->publications->saveIssue($issue);
        });
    }

    private function existing(PublicId $id, Uuid $libraryId): Publication
    {
        $publication = $this->publications->findByPublicId($id) ?? throw ReadingNotFoundException::publication($id);

        return $publication->getLibraryId()->equals($libraryId)
            ? $publication
            : throw InvalidIssueCorrectionException::because('other_library');
    }
}

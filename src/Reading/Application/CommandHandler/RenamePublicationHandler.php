<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\RenamePublicationCommand;
use App\Reading\Application\Exception\InvalidIssueCorrectionException;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Reading\Domain\Service\GivenName;
use App\Shared\Application\Port\TransactionPortInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class RenamePublicationHandler
{
    public function __construct(
        private PublicationRepositoryInterface $publications,
        private TransactionPortInterface $transaction,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(RenamePublicationCommand $command): void
    {
        if ($command->title === null && $command->rightToLeft === null) {
            throw InvalidIssueCorrectionException::because('nothing');
        }
        $title = $command->title === null ? null : GivenName::of($command->title);
        if ($command->title !== null && $title === null) {
            throw InvalidIssueCorrectionException::because('title');
        }
        $found = $this->publications->findByPublicId($command->publication)
            ?? throw ReadingNotFoundException::publication($command->publication);

        $this->transaction->run(function () use ($command, $title, $found): void {
            $this->publications->lockLibrary($found->getLibraryId());
            $publication = $this->publications->find($found->getId())
                ?? throw ReadingNotFoundException::publication($command->publication);
            if ($title !== null) {
                $publication->rename($title);
            }
            if ($command->rightToLeft !== null) {
                $publication->setDirection($command->rightToLeft);
            }
            $this->publications->save($publication);
        });
    }
}

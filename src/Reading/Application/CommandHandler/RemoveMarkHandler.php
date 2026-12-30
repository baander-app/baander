<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\RemoveMarkCommand;
use App\Reading\Application\Port\PageMarkStoreInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class RemoveMarkHandler
{
    public function __construct(
        private MemberIssueWrite $write,
        private PageMarkStoreInterface $marks,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(RemoveMarkCommand $command): void
    {
        $this->write->ofMark($command->member, $command->mark, $command->scope, function () use ($command): void {
            $this->marks->remove($command->member, $command->mark);
        });
    }
}

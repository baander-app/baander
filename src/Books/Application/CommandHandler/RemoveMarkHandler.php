<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Books\Application\Command\RemoveMarkCommand;
use App\Books\Application\Port\BookMarkStoreInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class RemoveMarkHandler
{
    public function __construct(
        private MemberBookWrite $write,
        private BookMarkStoreInterface $marks,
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

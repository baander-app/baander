<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\RemoveBookmarkCommand;
use App\Reading\Application\Port\PageMarkStoreInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Also removes one from a page that the issue no longer has. */
final readonly class RemoveBookmarkHandler
{
    public function __construct(
        private MemberIssueWrite $write,
        private PageMarkStoreInterface $marks,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(RemoveBookmarkCommand $command): void
    {
        $this->write->of(
            $command->member,
            $command->issue,
            $command->scope,
            function (Uuid $issue) use ($command): void {
                $this->marks->removeBookmark($command->member, $issue, $command->page);
            },
        );
    }
}

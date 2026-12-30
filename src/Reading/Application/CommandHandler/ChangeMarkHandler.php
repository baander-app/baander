<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\ChangeMarkCommand;
use App\Reading\Application\Exception\BookmarkHasNoColorException;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\PageMarkStoreInterface;
use App\Reading\Domain\Model\PageMark;
use App\Reading\Domain\ValueObject\MarkColor;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ChangeMarkHandler
{
    public function __construct(
        private MemberIssueWrite $write,
        private PageMarkStoreInterface $marks,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(ChangeMarkCommand $command): PageMark
    {
        $color = $command->color === null ? null : MarkColor::from($command->color);
        $changed = $this->write->ofMark($command->member, $command->mark, $command->scope, function () use ($command, $color): ?PageMark {
            if ($color !== null && $this->marks->find($command->member, $command->mark)?->passage === null) {
                throw new BookmarkHasNoColorException();
            }

            return $this->marks->change($command->member, $command->mark, $command->note, $color, $this->clock->now());
        });

        return $changed ?? throw ReadingNotFoundException::mark($command->mark);
    }
}

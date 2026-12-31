<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Books\Application\Command\SetBookReadCommand;
use App\Books\Application\Port\BookPositionStoreInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Application\Query\ReadingState;
use App\Books\Application\Service\MemberReading;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetBookReadHandler
{
    public function __construct(
        private MemberBookWrite $write,
        private BookPositionStoreInterface $positions,
        private MemberReading $reading,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(SetBookReadCommand $command): ReadingState
    {
        return $this->write->of($command->member, $command->book, $command->scope, function (Uuid $book, ResolvedBookFile $file) use ($command): ReadingState {
            if ($command->read) {
                $this->positions->recordRead($command->member, $book, $this->clock->now());
            } else {
                $this->positions->markUnread($command->member, $book, $this->clock->now());
            }

            return $this->reading->state($this->positions->find($command->member, $book), $file);
        });
    }
}

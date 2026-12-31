<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Books\Application\Command\SetBookLoveCommand;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetBookLoveHandler
{
    public function __construct(
        private MemberBookWrite $write,
        private LovePortInterface $loves,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(SetBookLoveCommand $command): void
    {
        $this->write->of($command->member, $command->book, $command->scope, function (Uuid $book) use ($command): void {
            if ($command->loved) {
                $this->loves->set($command->member, LoveKind::Book, $book);
            } else {
                $this->loves->unset($command->member, LoveKind::Book, $book);
            }
        });
    }
}

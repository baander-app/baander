<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Reading\Application\Command\SetPublicationLoveCommand;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetPublicationLoveHandler
{
    public function __construct(
        private MemberPublicationWrite $write,
        private LovePortInterface $loves,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(SetPublicationLoveCommand $command): void
    {
        $this->write->of($command->member, $command->publication, $command->scope, function (Uuid $publication) use ($command): void {
            if ($command->loved) {
                $this->loves->set($command->member, LoveKind::Publication, $publication);
            } else {
                $this->loves->unset($command->member, LoveKind::Publication, $publication);
            }
        });
    }
}

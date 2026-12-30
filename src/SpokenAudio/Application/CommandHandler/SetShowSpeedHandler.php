<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Command\SetShowSpeedCommand;
use App\SpokenAudio\Application\Port\ShowChoiceStoreInterface;
use App\SpokenAudio\Application\Query\ShowChoice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetShowSpeedHandler
{
    public function __construct(
        private ShowChoiceChange $change,
        private ShowChoiceStoreInterface $choices,
    ) {}

    #[AsMessageHandler]
    public function __invoke(SetShowSpeedCommand $command): ShowChoice
    {
        $speed = SetListeningSpeedHandler::speed($command->speed);

        return $this->change->of(
            $command->member,
            $command->show,
            $command->scope,
            fn (Uuid $show) => $this->choices->setSpeed($command->member, $show, $speed),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Command\SetListeningSpeedCommand;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;
use InvalidArgumentException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetListeningSpeedHandler
{
    public function __construct(
        private ListeningChange $change,
        private ListeningPositionStoreInterface $positions,
    ) {}

    #[AsMessageHandler]
    public function __invoke(SetListeningSpeedCommand $command): ListeningState
    {
        try {
            $speed = $command->speed === null ? null : ListeningSpeed::ofFactor($command->speed);
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException($error->getMessage(), ['speed' => [$error->getMessage()]], $error);
        }

        return $this->change->of(
            $command->member,
            $command->book,
            $command->scope,
            fn (Uuid $book) => $this->positions->setSpeed($command->member, $book, $speed),
        );
    }
}

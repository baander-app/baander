<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Exception\InvalidInputException;
use App\SpokenAudio\Application\Command\SetListeningSpeedCommand;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\ValueObject\ListenedItem;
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
        $speed = self::speed($command->speed);

        return $this->change->ofBook(
            $command->member,
            $command->book,
            $command->scope,
            fn (ListenedItem $book) => $this->positions->setSpeed($command->member, $book->id, $speed),
        );
    }

    /** @throws InvalidInputException for a factor that is no speed */
    public static function speed(?float $factor): ?ListeningSpeed
    {
        try {
            return $factor === null ? null : ListeningSpeed::ofFactor($factor);
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException($error->getMessage(), ['speed' => [$error->getMessage()]], $error);
        }
    }
}

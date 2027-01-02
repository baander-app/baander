<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Books\Application\Command\ReportBookPlaceCommand;
use App\Books\Application\Exception\PlaceOutsideBookException;
use App\Books\Application\Port\BookPositionStoreInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Application\Query\ReadingState;
use App\Books\Application\Service\BookPlaces;
use App\Books\Application\Service\MemberReading;
use App\Books\Domain\ValueObject\Place;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ReportBookPlaceHandler
{
    public function __construct(
        private MemberBookWrite $write,
        private BookPositionStoreInterface $positions,
        private BookPlaces $places,
        private MemberReading $reading,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(ReportBookPlaceCommand $command): ReadingState
    {
        // A device whose clock runs ahead would otherwise outdo every later report of the others.
        $observedAt = min($command->observedAt, $this->clock->now());

        return $this->write->atPlace($command->member, $command->book, $command->scope, $command->revision, function (Uuid $book, ResolvedBookFile $file) use ($command, $observedAt): ReadingState {
            $place = new Place($command->section, $command->character);
            $end = new Place($command->endSection, $command->endCharacter);
            foreach ([$place, $end] as $edge) {
                if (!$file->layout->has($edge) || $edge->isBefore($place)) {
                    throw new PlaceOutsideBookException($edge->section, $edge->character);
                }
            }
            if ($file->layout->isReadAt($end)) {
                $this->positions->recordRead($command->member, $book, $observedAt);
            } else {
                $before = $file->layout->charactersBefore($place);
                $inSight = $file->layout->charactersBefore($end) - $before;
                $this->positions->recordPlace($command->member, $book, $this->places->anchor($file, $place), $before, $inSight, $observedAt);
            }

            return $this->reading->state($this->positions->find($command->member, $book), $file);
        });
    }
}

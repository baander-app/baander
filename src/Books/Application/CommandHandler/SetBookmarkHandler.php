<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Books\Application\Command\SetBookmarkCommand;
use App\Books\Application\Exception\PlaceOutsideBookException;
use App\Books\Application\Exception\TooManyMarksException;
use App\Books\Application\Port\BookMarkStoreInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Application\Query\PlacedMark;
use App\Books\Application\Service\BookPlaces;
use App\Books\Domain\Model\BookMark;
use App\Books\Domain\ValueObject\Place;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\MarkText;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetBookmarkHandler
{
    public function __construct(
        private MemberBookWrite $write,
        private BookMarkStoreInterface $marks,
        private BookPlaces $places,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(SetBookmarkCommand $command): PlacedMark
    {
        return $this->write->atPlace($command->member, $command->book, $command->scope, $command->revision, function (Uuid $book, ResolvedBookFile $file) use ($command): PlacedMark {
            $place = new Place($command->section, $command->character);
            if (!$file->layout->has($place)) {
                throw new PlaceOutsideBookException($place->section, $place->character);
            }
            $marks = $this->marks->inBook($command->member, $book);
            $bookmarks = array_filter($marks, static fn (BookMark $mark): bool => $mark->highlight === null) |> array_values(...);
            // One that was set in a former text stands at the same words, whatever number it has there.
            $stored = array_find($this->places->marks($file, $bookmarks), static fn (PlacedMark $mark): bool => $mark->place == $place);
            // The devices of one member share the lock on the account, so together they can pass the limit by a few.
            if ($stored === null && count($marks) >= MarkText::MAX_MARKS) {
                throw new TooManyMarksException();
            }
            $mark = match (true) {
                $stored === null => $this->marks->addBookmark($command->member, $book, $this->places->anchor($file, $place), (string) $command->note, $this->clock->now()),
                $command->note === null => $stored->mark,
                default => $this->marks->change($command->member, $stored->mark->publicId, $command->note, null, $this->clock->now()) ?? $stored->mark,
            };

            return $this->places->marks($file, [$mark])[0];
        });
    }
}

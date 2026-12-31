<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Books\Application\Command\AddHighlightCommand;
use App\Books\Application\Exception\InvalidBookMarkException;
use App\Books\Application\Exception\PlaceOutsideBookException;
use App\Books\Application\Exception\TooManyMarksException;
use App\Books\Application\Port\BookMarkStoreInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Application\Query\PlacedMark;
use App\Books\Application\Service\BookPlaces;
use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\Highlight;
use App\Books\Domain\ValueObject\Place;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\MarkText;
use App\Shared\Domain\ValueObject\MarkColor;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class AddHighlightHandler
{
    public function __construct(
        private MemberBookWrite $write,
        private BookMarkStoreInterface $marks,
        private BookPlaces $places,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(AddHighlightCommand $command): PlacedMark
    {
        $color = MarkColor::from($command->color);
        $length = $command->end - $command->start;
        if ($length > MarkText::MAX_PASSAGE_LENGTH) {
            throw InvalidBookMarkException::because('passage_too_long');
        }

        return $this->write->atPlace($command->member, $command->book, $command->scope, $command->revision, function (Uuid $book, ResolvedBookFile $file) use ($command, $color, $length): PlacedMark {
            $place = new Place($command->section, $command->start);
            $end = new Place($command->section, $command->end);
            if (!$file->layout->has($place) || !$file->layout->has($end) || $length < 1) {
                throw new PlaceOutsideBookException($end->section, $end->character);
            }
            if (count($this->marks->inBook($command->member, $book)) >= MarkText::MAX_MARKS) {
                throw new TooManyMarksException();
            }
            $section = $this->places->section($file, $command->section);
            $passage = $section->slice($command->start, $command->end);
            $highlight = new Highlight($passage->text, $passage->prose() ?? throw InvalidBookMarkException::because('passage_without_text'), $color);
            $mark = $this->marks->addHighlight(
                $command->member,
                $book,
                Anchor::in($section, $place, (string) $file->numbering, $length, $file->layout->shareOfAll($place)),
                $highlight,
                $command->note,
                $this->clock->now(),
            );

            return $this->places->marks($file, [$mark])[0];
        });
    }
}

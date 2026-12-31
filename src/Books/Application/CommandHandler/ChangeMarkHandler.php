<?php

declare(strict_types=1);

namespace App\Books\Application\CommandHandler;

use App\Books\Application\Command\ChangeMarkCommand;
use App\Books\Application\Exception\BooksNotFoundException;
use App\Books\Application\Exception\InvalidBookMarkException;
use App\Books\Application\Port\BookMarkStoreInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Application\Query\PlacedMark;
use App\Books\Application\Service\BookPlaces;
use App\Shared\Domain\ValueObject\MarkColor;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ChangeMarkHandler
{
    public function __construct(
        private MemberBookWrite $write,
        private BookMarkStoreInterface $marks,
        private BookPlaces $places,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(ChangeMarkCommand $command): PlacedMark
    {
        $color = $command->color === null ? null : MarkColor::from($command->color);
        $changed = $this->write->ofMark($command->member, $command->mark, $command->scope, function (ResolvedBookFile $file) use ($command, $color): ?PlacedMark {
            if ($color !== null && $this->marks->find($command->member, $command->mark)?->highlight === null) {
                throw InvalidBookMarkException::because('bookmark_has_no_color');
            }
            $mark = $this->marks->change($command->member, $command->mark, $command->note, $color, $this->clock->now());

            return $mark === null ? null : $this->places->marks($file, [$mark])[0];
        });

        return $changed ?? throw BooksNotFoundException::mark($command->mark);
    }
}

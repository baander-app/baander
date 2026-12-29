<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Port\BookTimelinesInterface;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;

/** Changes what is stored of a member and a book in one transaction that holds the member first and then the book. */
final readonly class ListeningChange
{
    public function __construct(
        private ListeningPositionStoreInterface $positions,
        private BookTimelinesInterface $timelines,
        private TransactionPortInterface $transaction,
    ) {}

    /**
     * @param callable(Uuid, BookTimeline): void $change gets the book
     *
     * @throws AudiobookNotFoundException when nothing of the book can be played, or not by this member
     */
    public function of(Uuid $member, PublicId $book, LibraryReadScope $scope, callable $change): ListeningState
    {
        return $this->transaction->run(function () use ($member, $book, $scope, $change): ListeningState {
            if (!$this->positions->holdMember($member)) {
                throw new NotFoundException('The member no longer exists.');
            }
            $id = $this->positions->holdBook($book, $scope);
            $timeline = $id === null ? null : $this->timelines->of([$id->toString()])[$id->toString()] ?? null;
            if ($id === null || $timeline === null) {
                throw AudiobookNotFoundException::book($book);
            }
            $change($id, $timeline);

            return $this->positions->find($member, $id, $timeline);
        });
    }
}

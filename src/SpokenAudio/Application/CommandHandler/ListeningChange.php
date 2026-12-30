<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Port\BookTimelinesInterface;
use App\SpokenAudio\Application\Port\EpisodeTimelinesInterface;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListenedItem;

/** Changes what is stored of a member and a book or an episode in one transaction that holds the member first and then the item. */
final readonly class ListeningChange
{
    public function __construct(
        private ListeningPositionStoreInterface $positions,
        private BookTimelinesInterface $timelines,
        private EpisodeTimelinesInterface $episodes,
        private TransactionPortInterface $transaction,
    ) {}

    /**
     * @param callable(ListenedItem, BookTimeline): void $change
     *
     * @throws AudiobookNotFoundException when nothing of the book can be played, or not by this member
     */
    public function ofBook(Uuid $member, PublicId $book, LibraryReadScope $scope, callable $change): ListeningState
    {
        return $this->run($member, function () use ($book, $scope): array {
            $id = $this->positions->holdBook($book, $scope);
            $timeline = $id === null ? null : $this->timelines->of([$id->toString()])[$id->toString()] ?? null;

            return $id === null || $timeline === null ? throw AudiobookNotFoundException::book($book) : [ListenedItem::book($id), $timeline];
        }, $change);
    }

    /**
     * @param callable(ListenedItem, BookTimeline): void $change
     *
     * @throws PodcastNotFoundException when the episode cannot be played, or not by this member
     */
    public function ofEpisode(Uuid $member, PublicId $episode, LibraryReadScope $scope, callable $change): ListeningState
    {
        return $this->run($member, function () use ($episode, $scope): array {
            $id = $this->positions->holdEpisode($episode, $scope);
            $timeline = $id === null ? null : $this->episodes->of($id);

            return $id === null || $timeline === null ? throw PodcastNotFoundException::episode($episode) : [ListenedItem::episode($id), $timeline];
        }, $change);
    }

    /**
     * @param callable(): array{ListenedItem, BookTimeline} $hold
     * @param callable(ListenedItem, BookTimeline): void    $change
     */
    private function run(Uuid $member, callable $hold, callable $change): ListeningState
    {
        return $this->transaction->run(function () use ($member, $hold, $change): ListeningState {
            if (!$this->positions->holdMember($member)) {
                throw new NotFoundException('The member no longer exists.');
            }
            [$item, $timeline] = $hold();
            $change($item, $timeline);

            return $this->positions->find($member, $item, $timeline);
        });
    }
}

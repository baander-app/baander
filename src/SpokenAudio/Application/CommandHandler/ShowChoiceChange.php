<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Port\ShowChoiceStoreInterface;
use App\SpokenAudio\Application\Query\ShowChoice;

/** Changes how a member hears a show in one transaction that holds the member first and then the show. */
final readonly class ShowChoiceChange
{
    public function __construct(
        private ListeningPositionStoreInterface $positions,
        private ShowChoiceStoreInterface $choices,
        private TransactionPortInterface $transaction,
    ) {}

    /**
     * @param callable(Uuid): void $change gets the show
     *
     * @throws PodcastNotFoundException
     */
    public function of(Uuid $member, PublicId $show, LibraryReadScope $scope, callable $change): ShowChoice
    {
        return $this->transaction->run(function () use ($member, $show, $scope, $change): ShowChoice {
            if (!$this->positions->holdMember($member)) {
                throw new NotFoundException('The member no longer exists.');
            }
            $id = $this->choices->holdShow($show, $scope) ?? throw PodcastNotFoundException::show($show);
            $change($id);

            return $this->choices->find($member, $id);
        });
    }
}

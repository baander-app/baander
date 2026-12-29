<?php

declare(strict_types=1);

namespace App\Recommendation\Application\CommandHandler;

use App\Recommendation\Application\Command\DeleteGeneratedRecommendationsOfSongsCommand;
use App\Recommendation\Domain\Repository\RecommendationRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\RepeatedTransaction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class DeleteGeneratedRecommendationsOfSongsHandler
{
    public function __construct(
        private RecommendationRepositoryInterface $recommendations,
        private TransactionPortInterface $transaction,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(DeleteGeneratedRecommendationsOfSongsCommand $command): void
    {
        // An album merge locks rows of several songs in another order. A deadlock must not end the run.
        RepeatedTransaction::run($this->transaction, fn () => $this->recommendations->deleteGeneratedOfSongs($command->songs));
    }
}

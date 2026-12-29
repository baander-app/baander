<?php

declare(strict_types=1);

namespace App\Recommendation\Application\CommandHandler;

use App\Recommendation\Application\Command\DeleteGeneratedRecommendationsBySourceCommand;
use App\Recommendation\Domain\Repository\RecommendationRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\RepeatedTransaction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final class DeleteGeneratedRecommendationsBySourceHandler
{
    public function __construct(
        private readonly RecommendationRepositoryInterface $recommendationRepository,
        private readonly TransactionPortInterface $transaction,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(DeleteGeneratedRecommendationsBySourceCommand $command): void
    {
        // An album merge locks rows of several songs in another order. A deadlock must not end the run.
        RepeatedTransaction::run($this->transaction, fn () => $this->recommendationRepository->deleteGeneratedBySource($command->sourceType, $command->sourceId, $command->userId, $command->sharedNames));
    }
}

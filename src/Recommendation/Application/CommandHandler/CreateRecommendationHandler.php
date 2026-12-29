<?php

declare(strict_types=1);

namespace App\Recommendation\Application\CommandHandler;

use App\Recommendation\Application\Command\CreateRecommendationCommand;
use App\Recommendation\Application\Exception\RecommendationConflictException;
use App\Recommendation\Application\RecommendationLimits;
use App\Recommendation\Domain\Model\Recommendation;
use App\Recommendation\Domain\Repository\RecommendationRepositoryInterface;
use App\Recommendation\Domain\ValueObject\RecommendationOrigin;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\RepeatedTransaction;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final class CreateRecommendationHandler
{
    public function __construct(
        private readonly RecommendationRepositoryInterface $recommendations,
        private readonly TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @throws RecommendationConflictException when the user already keeps the most member rows
     *                                         allowed, or a row with the same source, target,
     *                                         name and user is stored, whoever wrote it
     * @throws NotFoundException               when the source or the target was deleted or merged
     *                                         since the caller looked it up
     */
    #[AsMessageHandler]
    public function __invoke(CreateRecommendationCommand $command): Recommendation
    {
        $recommendation = Recommendation::create(
            sourceType: $command->sourceType,
            sourceId: $command->sourceId,
            targetType: $command->targetType,
            targetId: $command->targetId,
            score: $command->score,
            userId: $command->userId,
            name: $command->name,
            position: $command->position,
            origin: RecommendationOrigin::Member,
        );

        // The user's lock makes the user's API writes take turns, so each counts what the previous
        // one committed and none passes the cap. Generation runs write without the lock; the
        // insert stores nothing when a run's row holds the key, including one that commits while
        // the insert waits for it on the unique index.
        // At the limit it also deletes rows, which a merge may want in another order.
        RepeatedTransaction::run($this->transaction, function () use ($recommendation, $command): void {
            $this->recommendations->lockMemberRecommendations($command->userId);
            if (!$this->recommendations->holdItems($recommendation)) {
                throw new NotFoundException('Recommended entity not found.');
            }
            if (!$this->hasRoom($command->userId)) {
                throw RecommendationConflictException::limitReached();
            }
            if (!$this->recommendations->insertUnlessStored($recommendation)) {
                throw RecommendationConflictException::alreadyStored();
            }
        });

        return $recommendation;
    }

    /** Rows of items that are gone count until the user has no room left. */
    private function hasRoom(Uuid $userId): bool
    {
        $written = $this->recommendations->countWrittenByMember($userId);

        return $written < RecommendationLimits::MEMBER_ROWS_PER_USER
            || $written - $this->recommendations->deleteMemberRowsOfMissingItems($userId) < RecommendationLimits::MEMBER_ROWS_PER_USER;
    }
}

<?php

declare(strict_types=1);

namespace App\Activity\Application\CommandHandler;

use App\Activity\Application\Command\ToggleLoveCommand;
use App\Activity\Application\Port\MovieActivityWritePortInterface;
use App\Activity\Domain\Model\MediaActivity;
use App\Activity\Domain\Repository\MediaActivityRepositoryInterface;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Handler for toggling the love flag on a media activity.
 */
final class ToggleLoveHandler
{
    public function __construct(
        private readonly MediaActivityRepositoryInterface $activityRepository,
        private readonly MovieActivityWritePortInterface $movieWrites,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(ToggleLoveCommand $command): MediaActivity
    {
        $activity = $this->activityRepository->findByUuid($command->getActivityId());

        if ($activity === null) {
            throw new RuntimeException('Activity not found.');
        }

        if ($activity->getMovieId() !== null) {
            return $this->movieWrites->run($activity->getUserId(), $activity->getMovieId(), function () use ($command): MediaActivity {
                $current = $this->activityRepository->findByUuid($command->getActivityId());
                if ($current === null) {
                    throw new RuntimeException('Activity not found.');
                }
                return $this->toggle($current);
            });
        }
        return $this->toggle($activity);
    }

    private function toggle(MediaActivity $activity): MediaActivity
    {
        $activity->toggleLove();
        $this->activityRepository->save($activity);
        return $activity;
    }
}

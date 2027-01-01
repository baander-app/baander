<?php

declare(strict_types=1);

namespace App\Notification\Application\Handler;

use App\Notification\Application\DTO\SeedDefaultPreferencesCommand;
use App\Notification\Domain\Model\NotificationPreference;
use App\Notification\Domain\Repository\NotificationPreferenceRepositoryInterface;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Domain\ValueObject\NotificationChannel;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final class SeedDefaultPreferencesHandler
{
    public function __construct(
        private readonly NotificationPreferenceRepositoryInterface $preferenceRepository,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(SeedDefaultPreferencesCommand $command): void
    {
        // Admin alerts are stored in the app only and never consult preferences, so their category gets no rows.
        $categories = [
            NotificationCategory::Security,
            NotificationCategory::BackgroundJobs,
            NotificationCategory::MediaChanges,
            NotificationCategory::Party,
            NotificationCategory::Podcasts,
        ];

        foreach ($categories as $category) {
            foreach (NotificationChannel::cases() as $channel) {
                $this->preferenceRepository->save(
                    NotificationPreference::create(
                        userId: $command->userId,
                        category: $category,
                        channel: $channel,
                        enabled: $category->enabledByDefault($channel),
                    ),
                );
            }
        }
    }
}

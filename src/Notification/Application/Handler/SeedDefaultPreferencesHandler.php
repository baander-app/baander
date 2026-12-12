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
        // Defaults: every category enabled in-app; security also by email, and party invitations by push.
        $defaults = [
            [NotificationCategory::Security, NotificationChannel::InApp, true],
            [NotificationCategory::Security, NotificationChannel::Email, true],
            [NotificationCategory::Security, NotificationChannel::Push, false],
            [NotificationCategory::Security, NotificationChannel::Webhook, false],
            [NotificationCategory::BackgroundJobs, NotificationChannel::InApp, true],
            [NotificationCategory::BackgroundJobs, NotificationChannel::Email, false],
            [NotificationCategory::BackgroundJobs, NotificationChannel::Push, false],
            [NotificationCategory::BackgroundJobs, NotificationChannel::Webhook, false],
            [NotificationCategory::MediaChanges, NotificationChannel::InApp, true],
            [NotificationCategory::MediaChanges, NotificationChannel::Email, false],
            [NotificationCategory::MediaChanges, NotificationChannel::Push, false],
            [NotificationCategory::MediaChanges, NotificationChannel::Webhook, false],
            [NotificationCategory::Party, NotificationChannel::InApp, true],
            [NotificationCategory::Party, NotificationChannel::Email, false],
            [NotificationCategory::Party, NotificationChannel::Push, true],
            [NotificationCategory::Party, NotificationChannel::Webhook, false],
        ];

        foreach ($defaults as [$category, $channel, $enabled]) {
            $this->preferenceRepository->save(
                NotificationPreference::create(
                    userId: $command->userId,
                    category: $category,
                    channel: $channel,
                    enabled: $enabled,
                ),
            );
        }
    }
}

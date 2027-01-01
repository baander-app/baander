<?php

declare(strict_types=1);

namespace App\Notification\Application\Service;

use App\Auth\Application\Port\EmailReachInterface;
use App\Notification\Application\Settings\NotificationSettingDefinitions;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Domain\ValueObject\NotificationChannel;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\Uuid;

/** Which choices of a member do something, so that an app shows no switch without an effect. */
final readonly class OfferedChoices
{
    public function __construct(
        private EmailReachInterface $emailReach,
        private SystemSettingsPortInterface $settings,
    ) {}

    /** @return \Closure(NotificationCategory, NotificationChannel): bool */
    public function of(Uuid $userId): \Closure
    {
        $getsEmail = $this->emailReach->isReachable($userId);
        $isPushOn = $this->settings->get(NotificationSettingDefinitions::PUSH_ENABLED) === true;

        return static fn (NotificationCategory $category, NotificationChannel $channel): bool => $category->isOffered($channel) && match ($channel) {
            NotificationChannel::Email => $getsEmail,
            NotificationChannel::Push => $isPushOn,
            default => true,
        };
    }
}

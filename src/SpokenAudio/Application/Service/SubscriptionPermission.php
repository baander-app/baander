<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Auth\Application\Port\GuestAccountsInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Settings\SpokenAudioSettingDefinitions;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use App\UserPreference\Application\Port\UserSettingsContractInterface;

/** Whether an account may subscribe to podcasts at all. */
final readonly class SubscriptionPermission
{
    public function __construct(
        private GuestAccountsInterface $guests,
        private UserSettingsContractInterface $settings,
    ) {}

    /** Null when it may. */
    public function refusal(Uuid $member): ?SubscriptionRefusal
    {
        return match (true) {
            $this->guests->isGuest($member) => SubscriptionRefusal::Guest,
            $this->settings->setting($member->toString(), SpokenAudioSettingDefinitions::SUBSCRIBE)->value !== true => SubscriptionRefusal::NotAllowed,
            default => null,
        };
    }
}

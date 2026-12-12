<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\Settings\PartySettingDefinitions;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\UserSettingsContractInterface;

/**
 * Whether a user may host a party. The "May host parties" setting is on for a new account, and
 * a super admin turns it off per user; a guest account never hosts, whatever the setting says.
 * The setting is read afresh each time, so a change applies from the next creation.
 */
final readonly class HostingEligibility
{
    public function __construct(
        private UserSettingsContractInterface $settings,
    ) {
    }

    public function mayHost(Uuid $userId): bool
    {
        if ($this->isGuest($userId)) {
            return false;
        }

        return $this->settings->setting($userId->toString(), PartySettingDefinitions::MAY_HOST)->value === true;
    }

    /** Auth marks no account as a guest account yet, so no user is one. */
    private function isGuest(Uuid $userId): bool
    {
        return false;
    }
}

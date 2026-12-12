<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Settings\PartySettingDefinitions;
use App\Shared\Application\Port\SystemSettingsPortInterface;

/**
 * The server-wide party switch and limits a super admin sets. Each read reaches the settings
 * store, so a change applies from the next command that reads it.
 */
final readonly class PartyLimits
{
    public function __construct(
        private SystemSettingsPortInterface $settings,
    ) {
    }

    /**
     * Refuses what switched-off parties do not allow: a new party, a join. Commands of a party
     * that is already running do not ask, so it continues until it ends.
     *
     * @throws PartyRefusedException when parties are switched off
     */
    public function requirePartiesOn(): void
    {
        if ($this->settings->get(PartySettingDefinitions::ENABLED) !== true) {
            throw new PartyRefusedException(PartyRefusal::SwitchedOff);
        }
    }

    /** The most people one party admits, its host included. */
    public function memberLimit(): int
    {
        return (int) $this->settings->get(PartySettingDefinitions::MAX_MEMBERS);
    }

    /** The most parties that may run at the same time. */
    public function concurrentLimit(): int
    {
        return (int) $this->settings->get(PartySettingDefinitions::MAX_CONCURRENT);
    }
}

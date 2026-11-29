<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure;

use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\AccentColorPortInterface;
use App\UserPreference\Application\Port\UserSettingStoreInterface;
use App\UserPreference\Application\Settings\AccountPreferenceDefinitions;

final readonly class AccentColorAdapter implements AccentColorPortInterface
{
    public function __construct(
        private UserSettingStoreInterface $store,
        private SettingDefinitionRegistry $definitions,
    ) {
    }

    public function getAccentColor(Uuid $userId): string
    {
        $definition = $this->definitions->require(AccountPreferenceDefinitions::ACCENT_COLOR, SettingScope::User);
        $value = $definition->valueOrNull($this->store->find($userId, $definition->key)) ?? $definition->default;
        if (!is_string($value)) {
            throw new \LogicException(sprintf('Setting "%s" requires a string default.', $definition->key));
        }

        return $value;
    }

    public function setAccentColor(Uuid $userId, string $color): void
    {
        $definition = $this->definitions->require(AccountPreferenceDefinitions::ACCENT_COLOR, SettingScope::User);
        if (!$definition->allows($color)) {
            throw new \InvalidArgumentException(sprintf('Invalid value for setting "%s".', $definition->key));
        }

        $this->store->save($userId, $definition->key, $color);
    }
}

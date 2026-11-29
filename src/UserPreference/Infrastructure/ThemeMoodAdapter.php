<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure;

use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\ThemeMoodPortInterface;
use App\UserPreference\Application\Port\UserSettingStoreInterface;
use App\UserPreference\Application\Settings\AccountPreferenceDefinitions;

final readonly class ThemeMoodAdapter implements ThemeMoodPortInterface
{
    public function __construct(
        private UserSettingStoreInterface $store,
        private SettingDefinitionRegistry $definitions,
    ) {
    }

    public function getThemeMood(Uuid $userId): string
    {
        $definition = $this->definitions->require(AccountPreferenceDefinitions::THEME_MOOD, SettingScope::User);
        $value = $definition->valueOrNull($this->store->find($userId, $definition->key)) ?? $definition->default;
        if (!is_string($value)) {
            throw new \LogicException(sprintf('Setting "%s" requires a string default.', $definition->key));
        }

        return $value;
    }

    public function setThemeMood(Uuid $userId, string $mood): void
    {
        $definition = $this->definitions->require(AccountPreferenceDefinitions::THEME_MOOD, SettingScope::User);
        if (!$definition->allows($mood)) {
            throw new \InvalidArgumentException(sprintf('Invalid value for setting "%s".', $definition->key));
        }

        $this->store->save($userId, $definition->key, $mood);
    }
}

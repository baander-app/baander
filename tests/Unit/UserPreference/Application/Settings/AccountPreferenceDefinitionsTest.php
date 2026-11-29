<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Application\Settings;

use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;
use App\UserPreference\Application\Settings\AccountPreferenceDefinitions;
use App\UserPreference\Application\Settings\VersionedPreference;
use App\UserPreference\Interface\Request\UpdateAccentColorRequest;
use App\UserPreference\Interface\Request\UpdateThemeMoodRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class AccountPreferenceDefinitionsTest extends TestCase
{
    public function testDefinitionsAreFeatureManagedAndRemainInternallyDiscoverable(): void
    {
        $registry = new SettingDefinitionRegistry([new AccountPreferenceDefinitions()]);
        $this->assertCount(5, $registry->all());
        foreach ($registry->all() as $definition) {
            $this->assertSame(SettingScope::User, $definition->scope);
            $this->assertSame(SettingDefinition::ROLE_USER, $definition->editRole);
            $this->assertTrue($definition->featureManaged);
        }
        foreach (VersionedPreference::cases() as $preference) {
            $definition = $registry->require($preference->key(), SettingScope::User);
            $this->assertSame(SettingValueType::Document, $definition->type);
            $this->assertNull($definition->default);
            $this->assertNull($definition->fallbackKey);
            $this->assertTrue($definition->allows([]));
            $this->assertTrue($definition->allows(['enabled' => true]));
            $this->assertNull($definition->valueOrNull(['enabled' => true]));
        }
        $this->assertSame('dark', $registry->get(AccountPreferenceDefinitions::THEME_MOOD)?->default);
        $this->assertSame('violet', $registry->get(AccountPreferenceDefinitions::ACCENT_COLOR)?->default);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function accentColors(): iterable
    {
        yield 'arbitrary color' => ['#3b82f6', true];
        yield 'whitespace remains valid' => [' ', true];
        yield 'zero remains valid' => ['0', true];
        yield 'empty' => ['', false];
        yield 'maximum length' => [str_repeat('a', 32), true];
        yield 'too long' => [str_repeat('a', 33), false];
        yield 'multibyte maximum' => [str_repeat('ø', 32), true];
        yield 'multibyte too long' => [str_repeat('ø', 33), false];
        yield 'invalid utf8' => ["\xFF", false];
    }

    #[DataProvider('accentColors')]
    public function testAccentDefinitionPreservesRequestValidation(string $color, bool $valid): void
    {
        $definition = (new SettingDefinitionRegistry([new AccountPreferenceDefinitions()]))->get(AccountPreferenceDefinitions::ACCENT_COLOR);
        $this->assertNotNull($definition);
        $this->assertSame($valid, $definition->allows($color));
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $this->assertSame($valid, count($validator->validate(new UpdateAccentColorRequest($color))) === 0);
    }

    public function testThemeDefinitionPreservesRequestChoices(): void
    {
        $definition = (new SettingDefinitionRegistry([new AccountPreferenceDefinitions()]))->get(AccountPreferenceDefinitions::THEME_MOOD);
        $this->assertNotNull($definition);
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        foreach ([...AccountPreferenceDefinitions::THEME_MOODS, '', 'violet'] as $mood) {
            $this->assertSame(count($validator->validate(new UpdateThemeMoodRequest($mood))) === 0, $definition->allows($mood));
        }
    }
}

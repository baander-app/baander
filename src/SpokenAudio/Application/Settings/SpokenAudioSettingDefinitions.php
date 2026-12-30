<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Settings;

use App\Shared\Application\Port\SettingDefinitionProviderInterface;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;
use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;

final class SpokenAudioSettingDefinitions implements SettingDefinitionProviderInterface
{
    public function definitions(): iterable
    {
        $speeds = range(ListeningSpeed::MIN, ListeningSpeed::MAX, ListeningSpeed::STEP);

        yield new SettingDefinition(
            key: 'spoken_audio.speed_percent',
            type: SettingValueType::Enum,
            scope: SettingScope::User,
            label: 'Playback speed of audiobooks and podcasts',
            description: 'How fast books and shows play that have no speed of their own.',
            group: 'Audiobooks',
            default: 100,
            allowedValues: $speeds,
            valueLabels: array_combine($speeds, array_map(static fn (int $speed): string => new ListeningSpeed($speed)->factor() . '×', $speeds)),
            editRole: SettingDefinition::ROLE_USER,
        );
    }
}

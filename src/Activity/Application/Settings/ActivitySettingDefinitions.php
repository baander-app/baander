<?php

declare(strict_types=1);

namespace App\Activity\Application\Settings;

use App\Activity\Application\Port\ViewingHistoryReadInterface;
use App\Shared\Application\Port\SettingDefinitionProviderInterface;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;

final class ActivitySettingDefinitions implements SettingDefinitionProviderInterface
{
    public const string UP_NEXT_EXPIRY_DAYS = ViewingHistoryReadInterface::UP_NEXT_EXPIRY_DAYS;

    public const string PROGRESS_CLOCK_SKEW_SECONDS = 'activity.progress_clock_skew_seconds';

    public function definitions(): iterable
    {
        yield new SettingDefinition(
            key: self::UP_NEXT_EXPIRY_DAYS,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Up Next inactivity window',
            description: 'Days after personal playback before a series disappears from Up Next.',
            group: 'Media',
            default: 30,
            min: 1,
        );

        yield new SettingDefinition(
            key: self::PROGRESS_CLOCK_SKEW_SECONDS,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Video progress clock tolerance',
            description: 'How many seconds older a video progress report may be than the saved observation when updating a resume position.',
            group: 'Media',
            default: 0,
            min: 0,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Download\Application\Settings;

use App\Shared\Application\Port\SettingDefinitionProviderInterface;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;
use App\Transcode\Application\DTO\RequestedQuality;

/**
 * A setting nothing reads yet is marked not enforced, so the admin page does not promise a limit
 * that is not applied.
 */
final class DownloadSettingDefinitions implements SettingDefinitionProviderInterface
{
    public const string ALLOWED = 'download.allowed';
    public const string MAX_QUALITY = 'download.max_quality';
    public const string MAX_ACTIVE = 'download.max_active';
    public const string SLOTS = 'download.slots';
    public const string STORAGE_LIMIT_GB = 'download.storage_limit_gb';
    public const string GRACE_HOURS = 'download.grace_hours';
    public const string UNFETCHED_DAYS = 'download.unfetched_days';

    public const string MAX_QUALITY_UNLIMITED = 'unlimited';

    private const string GROUP = 'Downloads';

    public function definitions(): iterable
    {
        yield new SettingDefinition(
            key: self::ALLOWED,
            type: SettingValueType::Boolean,
            scope: SettingScope::User,
            label: 'May download',
            description: 'Let this user download movies, episodes and disc titles to their devices. Only a super admin changes it.',
            group: self::GROUP,
            default: true,
        );

        yield new SettingDefinition(
            key: self::MAX_QUALITY,
            type: SettingValueType::Enum,
            scope: SettingScope::User,
            label: 'Highest download resolution',
            description: 'The largest resolution this user may choose for a download. Only a super admin changes it.',
            group: self::GROUP,
            default: self::MAX_QUALITY_UNLIMITED,
            allowedValues: [self::MAX_QUALITY_UNLIMITED, ...RequestedQuality::TIERS],
            valueLabels: [self::MAX_QUALITY_UNLIMITED => 'No limit'],
            enforced: false,
        );

        yield new SettingDefinition(
            key: self::MAX_ACTIVE,
            type: SettingValueType::Integer,
            scope: SettingScope::User,
            label: 'Downloads at once',
            description: 'How many downloads this user may have queued, preparing or paused at once; 0 sets no limit. Only a super admin changes it.',
            group: self::GROUP,
            default: 0,
            min: 0,
            enforced: false,
        );

        yield new SettingDefinition(
            key: self::SLOTS,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Download encodes at once',
            description: 'How many downloads may encode at once, each on a video slot that no live playback needs. 0 stops download encodes; a value above the server\'s video slots counts as all of them.',
            group: self::GROUP,
            default: 1,
            min: 0,
            enforced: false,
        );

        yield new SettingDefinition(
            key: self::STORAGE_LIMIT_GB,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Download storage',
            description: 'How many gigabytes prepared downloads may take on the server, apart from the streaming cache. New downloads wait while it is full; a lowered limit removes nothing.',
            group: self::GROUP,
            default: 100,
            min: 1,
            enforced: false,
        );

        yield new SettingDefinition(
            key: self::GRACE_HOURS,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Keep fetched downloads',
            description: 'How many hours the server keeps a download\'s file after its device fetched it.',
            group: self::GROUP,
            default: 24,
            min: 1,
            enforced: false,
        );

        yield new SettingDefinition(
            key: self::UNFETCHED_DAYS,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Keep unfetched downloads',
            description: 'How many days the server keeps a prepared download that its device has not fetched, before it releases the file.',
            group: self::GROUP,
            default: 30,
            min: 1,
            enforced: false,
        );
    }
}

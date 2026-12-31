<?php

declare(strict_types=1);

namespace App\Transcode\Application\Settings;

use App\Shared\Application\Port\SettingDefinitionProviderInterface;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;

final class TranscodeSettingDefinitions implements SettingDefinitionProviderInterface
{
    public const string ENABLED = 'transcode.enabled';
    public const string MAX_BITRATE = 'transcode.max_bitrate';
    public const string AAC_IMPLEMENTATION = 'transcode.aac_implementation';
    public const string SESSIONS_PER_USER = 'transcode.sessions_per_user';
    public const string PAGE_CACHE_GIB = 'reading.page_cache_gib';
    public const string BOOK_CACHE_GIB = 'reading.book_cache_gib';

    public function definitions(): iterable
    {
        yield new SettingDefinition(
            key: self::ENABLED,
            type: SettingValueType::Boolean,
            scope: SettingScope::System,
            label: 'Enable transcoding',
            description: 'Allow on-the-fly transcoding of audio tracks',
            group: 'Media',
            default: false,
        );

        yield new SettingDefinition(
            key: self::MAX_BITRATE,
            type: SettingValueType::Enum,
            scope: SettingScope::System,
            label: 'Max transcode bitrate',
            description: 'Maximum bitrate for transcoded audio streams',
            group: 'Media',
            default: 320,
            allowedValues: [128, 192, 256, 320],
            valueLabels: [128 => '128 kbps', 192 => '192 kbps', 256 => '256 kbps', 320 => '320 kbps'],
        );

        // The values stay literal here: this class may not import the Transcode
        // Domain enum that maps them to FFmpeg codec names.
        yield new SettingDefinition(
            key: self::AAC_IMPLEMENTATION,
            type: SettingValueType::Enum,
            scope: SettingScope::System,
            label: 'AAC implementation',
            description: 'Which codec implementation FFmpeg uses to encode AAC renditions and decode AAC sources for them',
            group: 'Media',
            default: 'bac',
            allowedValues: ['bac', 'fdk_aac', 'ffmpeg'],
            valueLabels: ['bac' => 'Bånder Audio Core', 'fdk_aac' => 'Fraunhofer fdk-aac', 'ffmpeg' => 'FFmpeg built-in'],
        );

        // Six is two automatic starts of three quality tiers.
        yield new SettingDefinition(
            key: self::SESSIONS_PER_USER,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Video sessions per user',
            description: 'How many video transcode sessions one account holds at once, admins included. A start past it ends that account\'s session that has reported no playback for the longest, after two minutes of silence, or is refused.',
            group: 'Media',
            default: 6,
            min: 1,
        );

        yield new SettingDefinition(
            key: self::PAGE_CACHE_GIB,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Page pictures',
            description: 'How many gibibytes the pictures of magazine pages may take on the server. Beyond it, the pages unread for longest are deleted; a page is drawn again when somebody opens it.',
            group: 'Reading',
            default: 5,
            min: 1,
        );

        yield new SettingDefinition(
            key: self::BOOK_CACHE_GIB,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Prepared books',
            description: 'How many gibibytes the books that are prepared for reading may take on the server. Beyond it, the books unread for longest are deleted; a book is prepared again when somebody opens it.',
            group: 'Reading',
            default: 5,
            min: 1,
        );
    }
}

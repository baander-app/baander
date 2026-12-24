<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Download\Application\DTO\DownloadChoiceFacts;
use App\Download\Application\DTO\DownloadChoiceList;
use App\Download\Application\DTO\DownloadDevice;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\OriginalPlayabilityInterface;
use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\RequestedQuality;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use App\UserPreference\Application\Port\UserSettingsContractInterface;

/**
 * The download choices one of a member's videos offers a device, read afresh on every question
 * from the stored probe, the subtitle inventory, the media workers' download encoders, the
 * quality policy and the download settings.
 *
 * A member whose download permission is off is answered with every choice refused for that
 * reason; any other refusal of eligibility answers no choices. The source's Dolby Vision profile
 * comes from the library probe, and is unknown for a video probed before the probe read it.
 */
final readonly class DownloadChoices
{
    public function __construct(
        private DownloadEligibility $eligibility,
        private MediaReadScopeProviderInterface $scopes,
        private VideoPortInterface $videos,
        private VideoSubtitleInventoryPort $subtitles,
        private OriginalPlayabilityInterface $originals,
        private OfflineEncodeInterface $encode,
        private AllowedQualityTiersPortInterface $qualityPolicy,
        private UserSettingsContractInterface $userSettings,
        private SystemSettingsPortInterface $systemSettings,
        private DownloadChoiceRules $rules,
    ) {
    }

    public function choices(Uuid $member, PublicId $video, DownloadDevice $device): DownloadChoiceList|DownloadRefusal
    {
        $refusal = $this->eligibility->refusal($member, $video);
        if ($refusal !== null && $refusal !== DownloadRefusal::DownloadsDisabled) {
            return $refusal;
        }
        $scope = $this->scopes->forUser($member)->getLibraries();
        $source = $this->videos->getSourceMetadata($video, $scope);
        if ($source === null) {
            return DownloadRefusal::MediaUnavailable;
        }

        return $this->rules->choices(new DownloadChoiceFacts(
            video: $video,
            width: $source->width,
            height: $source->height,
            sampleAspectRatio: $source->sampleAspectRatio,
            duration: $source->duration,
            videoCodec: $source->videoCodec,
            hdr: self::hdr($source),
            dolbyVisionProfile: $source->dolbyVisionProfile,
            discTitle: $source->discTitle !== null,
            playsWhole: $source->playsWhole,
            audioStreams: self::audioStreams($source),
            subtitleTracks: self::subtitleTracks($this->subtitles->tracks($video, $scope) ?? []),
            device: $device,
            encoders: $this->encode->qualifiedDownloadEncoders(),
            policyTiers: $this->qualityPolicy->qualifiedTierNames(),
            userCap: $this->userCap($member),
            downloadsAllowed: $refusal === null,
            downloadSlots: (int) $this->systemSettings->get(DownloadSettingDefinitions::SLOTS),
            originalPlays: $this->originals->playsOriginal($source, $device->destination),
        ));
    }

    private function userCap(Uuid $member): ?string
    {
        $cap = $this->userSettings->setting($member->toString(), DownloadSettingDefinitions::MAX_QUALITY)->value;

        return in_array($cap, RequestedQuality::TIERS, true) ? $cap : null;
    }

    private static function hdr(VideoSourceMetadata $source): ?string
    {
        return match ($source->colorSpace['transfer'] ?? null) {
            'smpte2084', 'pq' => 'pq',
            'arib-std-b67', 'hlg' => 'hlg',
            default => null,
        };
    }

    /** @return list<array{streamIndex: int, codec: ?string, channels: ?int, language: ?string, title: ?string, default: bool}> */
    private static function audioStreams(VideoSourceMetadata $source): array
    {
        $streams = [];
        foreach ($source->audioStreams as $stream) {
            if (!is_int($stream['streamIndex'] ?? null)) {
                continue;
            }
            $streams[] = [
                'streamIndex' => $stream['streamIndex'],
                'codec' => is_string($stream['codec'] ?? null) ? $stream['codec'] : null,
                'channels' => is_int($stream['channels'] ?? null) ? $stream['channels'] : null,
                'language' => is_string($stream['language'] ?? null) ? $stream['language'] : null,
                'title' => is_string($stream['title'] ?? null) ? $stream['title'] : null,
                'default' => ($stream['isDefault'] ?? false) === true,
            ];
        }

        return $streams;
    }

    /**
     * @param list<array<string, mixed>> $tracks
     * @return list<array{key: string, codec: string, language: string, title: string, default: bool, forced: bool, sdh: bool, text: bool}>
     */
    private static function subtitleTracks(array $tracks): array
    {
        $choices = [];
        foreach ($tracks as $track) {
            if (!is_string($track['key'] ?? null) || !is_string($track['codec'] ?? null)) {
                continue;
            }
            $choices[] = [
                'key' => $track['key'],
                'codec' => $track['codec'],
                'language' => is_string($track['language'] ?? null) ? $track['language'] : '',
                'title' => is_string($track['title'] ?? null) ? $track['title'] : '',
                'default' => ($track['isDefault'] ?? false) === true,
                'forced' => ($track['isForced'] ?? false) === true,
                'sdh' => ($track['isSdh'] ?? false) === true,
                'text' => ($track['isText'] ?? false) === true,
            ];
        }

        return $choices;
    }
}

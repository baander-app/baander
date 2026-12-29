<?php

declare(strict_types=1);

namespace App\Media\Application\Service;

use App\Media\Application\DTO\DeliveryDecision;
use App\Media\Application\DTO\DeliveryDestination;
use App\Media\Application\DTO\DeliveryKind;
use App\Media\Application\DTO\DeliverySelection;
use App\Media\Application\DTO\DeliverySource;
use App\Media\Application\DTO\SpokenSource;
use App\Media\Application\Port\Mp3PlacesInterface;
use App\Media\Application\Port\SpokenDeliveryPortInterface;
use App\Media\Application\Port\SpokenSourcePortInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Exception\AudioRenditionFailedException;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;

final readonly class SpokenDelivery implements SpokenDeliveryPortInterface
{
    public const string PATH = '/api/stream/original/spoken';

    /**
     * The longest file that is converted, by format. The worker breaks a conversion off after an hour,
     * and the server of a household can be several times slower than the one that was measured.
     */
    private const array LONGEST_HOURS = ['opus' => 20, 'aac' => 10, 'mp3' => 10];

    /** Speech gains nothing from more, and a book of twenty hours takes 1.2 GB at it. */
    private const int BITRATE = 128_000;

    public function __construct(
        private SpokenSourcePortInterface $sources,
        private DeliveryCompatibility $compatibility,
        private Mp3PlacesInterface $mp3Places,
        private AudioRenditionPortInterface $audio,
        private MediaExecutionPolicyInterface $policy,
        private SystemSettingsPortInterface $settings,
    ) {}

    public function decide(Uuid $owner, PublicId $file, DeliveryDestination $destination): DeliveryDecision
    {
        $source = $this->sources->source($owner, $file);
        $decision = $this->compatibility->decide(new DeliverySource(
            DeliverySource::containerName($source->container),
            null,
            null,
            $source->file->codec,
            $source->file->streamIndex,
            $source->file->channels,
            video: false,
        ), $destination);

        return match ($decision->kind) {
            DeliveryKind::Original => $this->losesPlaces($source, $destination)
                ? $this->copy($owner, $source, new DeliverySelection('mp4', null, $source->file->streamIndex))
                : $decision->withUrl(self::url($owner, $source)),
            DeliveryKind::Copy => $this->copy($owner, $source, $decision->selection ?? throw new \LogicException('A copy names what it selects.')),
            DeliveryKind::Encoded => $this->conversion($owner, $source, $destination, $decision),
            default => $decision,
        };
    }

    private function losesPlaces(SpokenSource $source, DeliveryDestination $destination): bool
    {
        return $source->container === MediaContainer::Mp3
            && $source->file->codec === AudioRenditionFormat::Mp3->value
            && $source->file->streamIndex !== null
            && $source->file->sourceHash !== null
            && !$destination->findsPlacesInMp3
            && in_array('mp4', $destination->containers, true)
            && $this->policy->permits(MediaOperation::AudioStreamCopy)
            && $this->mp3Places->areInexact($source->path);
    }

    private function copy(Uuid $owner, SpokenSource $source, DeliverySelection $selection): DeliveryDecision
    {
        $file = $source->file;
        $codec = AudioRenditionFormat::from((string) $file->codec);
        if ($file->sourceHash === null || $file->streamIndex === null) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'source_stream_metadata_unavailable');
        }
        $complete = $this->audio->findCompleteCopy($file->publicId->toString(), $source->path, $file->sourceHash, $file->streamIndex, $codec);

        return new DeliveryDecision(
            $complete === null ? DeliveryKind::Copy : DeliveryKind::Cached,
            selection: $complete === null ? $selection : null,
            url: self::url($owner, $source, ['mode' => 'copy']),
        );
    }

    private function conversion(Uuid $owner, SpokenSource $source, DeliveryDestination $destination, DeliveryDecision $decision): DeliveryDecision
    {
        if ($this->settings->get(TranscodeSettingDefinitions::ENABLED) !== true) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'audio_transcoding_disabled');
        }
        $format = array_find(AudioRenditionFormat::cases(), fn (AudioRenditionFormat $format): bool => $this->plays($format, $source, $destination));
        if ($format === null) {
            return new DeliveryDecision(DeliveryKind::Incompatible, $decision->reason);
        }
        if ($source->file->lengthMs > self::LONGEST_HOURS[$format->value] * 3_600_000) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'audio_too_long_to_convert');
        }
        $bitrate = min(self::BITRATE, (int) $this->settings->get(TranscodeSettingDefinitions::MAX_BITRATE) * 1000);
        try {
            $complete = $this->audio->prepare($source->file->publicId->toString(), $source->path, $format, $bitrate);
        } catch (AudioRenditionFailedException) {
            return new DeliveryDecision(DeliveryKind::Incompatible, $decision->reason);
        }

        return new DeliveryDecision(
            $complete === null ? DeliveryKind::Encoded : DeliveryKind::Cached,
            $complete === null ? $decision->reason : null,
            url: self::url($owner, $source, ['format' => $format->value, 'bitrate' => $bitrate]),
        );
    }

    /** A converted file is judged as any original is. */
    private function plays(AudioRenditionFormat $format, SpokenSource $source, DeliveryDestination $destination): bool
    {
        $container = match ($format) {
            AudioRenditionFormat::Opus => 'ogg',
            AudioRenditionFormat::Aac => 'aac',
            AudioRenditionFormat::Mp3 => 'mp3',
        };

        return $this->compatibility->isCompatible(
            new DeliverySource($container, null, null, $format->value, null, $source->file->channels, video: false),
            $destination,
        );
    }

    /** @param array<string, int|string> $rendition */
    private static function url(Uuid $owner, SpokenSource $source, array $rendition = []): string
    {
        return self::PATH . '?' . http_build_query(['id' => $source->file->publicId->toString(), 'owner' => $owner->toString()] + $rendition);
    }
}

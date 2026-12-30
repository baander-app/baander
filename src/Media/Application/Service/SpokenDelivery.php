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
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Exception\AudioRenditionFailedException;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;

final readonly class SpokenDelivery implements SpokenDeliveryPortInterface
{
    public const string PATH = '/api/stream/original/spoken';

    public function __construct(
        private SpokenSourcePortInterface $sources,
        private DeliveryCompatibility $compatibility,
        private Mp3PlacesInterface $mp3Places,
        private AudioRenditionPortInterface $audio,
        private MediaExecutionPolicyInterface $policy,
        private SystemSettingsPortInterface $settings,
        private SpokenConversion $conversions,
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
            // Without its copy the file plays, and the player misses the places in it by some seconds.
            DeliveryKind::Original => ($this->losesPlaces($source, $destination)
                ? $this->copy($owner, $source, new DeliverySelection('mp4', null, $source->file->streamIndex))
                : null) ?? $decision->withUrl(self::url($owner, $source)),
            DeliveryKind::Copy => $this->copy($owner, $source, $decision->selection ?? throw new \LogicException('A copy names what it selects.'))
                ?? $this->conversionInPlaceOfCopy($owner, $source, $destination),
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

    /** Null when the copy of this file has failed. */
    private function copy(Uuid $owner, SpokenSource $source, DeliverySelection $selection): ?DeliveryDecision
    {
        $file = $source->file;
        $codec = AudioRenditionFormat::from((string) $file->codec);
        if ($file->sourceHash === null || $file->streamIndex === null) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'source_stream_metadata_unavailable');
        }
        try {
            $complete = $this->audio->prepareCopy($file->publicId->toString(), $source->path, $file->sourceHash, $file->streamIndex, $codec);
        } catch (AudioRenditionFailedException) {
            return null;
        }

        return new DeliveryDecision(
            $complete === null ? DeliveryKind::Copy : DeliveryKind::Cached,
            selection: $complete === null ? $selection : null,
            url: self::url($owner, $source, ['mode' => 'copy']),
        );
    }

    /** A copy is only made where the destination cannot open the file's container, so the original is no way out. */
    private function conversionInPlaceOfCopy(Uuid $owner, SpokenSource $source, DeliveryDestination $destination): DeliveryDecision
    {
        $unplayable = new DeliveryDecision(DeliveryKind::Incompatible, 'container_unsupported');

        return $this->policy->permits(MediaOperation::AudioEncode) ? $this->conversion($owner, $source, $destination, $unplayable) : $unplayable;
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
        if (!$this->conversions->isInTime($source, $format)) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'audio_too_long_to_convert');
        }
        try {
            $complete = $this->conversions->prepare($owner, $source, $format);
        } catch (AudioRenditionBusyException) {
            // Without a URL: the client asks again, and the conversion begins once another one of the member is done.
            return new DeliveryDecision(DeliveryKind::Encoded, $decision->reason);
        } catch (AudioRenditionFailedException) {
            return new DeliveryDecision(DeliveryKind::Incompatible, $decision->reason);
        }

        return new DeliveryDecision(
            $complete === null ? DeliveryKind::Encoded : DeliveryKind::Cached,
            $complete === null ? $decision->reason : null,
            url: self::url($owner, $source, ['format' => $format->value]),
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

<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Transcode;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Party\Application\Port\PartyPlaybackGrantPortInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Application\Port\EncodePresentationPort;
use App\Transcode\Application\Port\FFmpegPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\EncodePresentationIdentity;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class EncodePresentationAdapter implements EncodePresentationPort
{
    public function __construct(
        private VideoPortInterface $videos,
        private WorkerEncoderCapabilitiesSnapshotStore $snapshots,
        private MediaExecutionPolicy $policy,
        #[Autowire(lazy: true)]
        private FFmpegPortInterface $ffmpeg,
        private TranscodeStoragePortInterface $storage,
        private ?SubtitleBurnInResolver $subtitleBurnIn = null,
        private ?MediaReadScopeProviderInterface $scopes = null,
        private ?PartyPlaybackGrantPortInterface $parties = null,
    ) {
    }

    public function select(CreateTranscodeSessionCommand $command): PresentationSelection
    {
        $video = $this->videos->findByUuid($command->getVideoId())
            ?? throw new TranscodeStartupUnavailableException();
        // Every session start selects its presentation here, before anything is admitted. A file
        // that no longer resolves inside one of the video's libraries, such as a link retargeted
        // after import, is refused as delivery refuses it; the caller checked the viewer's access.
        $source = $this->videos->getSourceMetadata($video->getPublicId(), LibraryReadScope::unrestricted())
            ?? throw new ConflictException('Playback media is unavailable.');
        $snapshot = $this->snapshots->read();
        if ($snapshot === null || $video->getProbe() === []) {
            throw new TranscodeStartupUnavailableException();
        }
        try {
            $probe = VideoProbeResult::fromSerialized($video->getProbe())->withSelectedAudioStream($command->audioStreamIndex);
        } catch (\InvalidArgumentException $error) {
            throw new InvalidInputException($error->getMessage(), previous: $error);
        }
        if (!$probe->hasAudio() && $command->audioOffsetMs !== 0) {
            throw new InvalidInputException('Audio correction requires an audio stream.');
        }
        $encoder = new SegmentEncoder(
            $this->policy,
            $this->ffmpeg,
            $this->storage,
            $snapshot->profile,
            $snapshot->bitrateMultiplier,
        );
        $subtitle = $command->selectedSubtitleKey === null ? null : $this->subtitleBurnIn?->resolve(
            $video->getPublicId(),
            $this->subtitleScope($command, $video->getPublicId()),
            $command->selectedSubtitleKey,
            $command->selectedSubtitleRevision,
            offsetMs: $command->subtitleOffsetMs,
        );
        if ($command->selectedSubtitleKey !== null && $subtitle === null) {
            throw new TranscodeStartupUnavailableException();
        }
        $tier = $command->getQualityTier();
        // Every start passes here, including one that names a tier directly: a frame larger than the
        // worker's encoder takes would fail each of its segment encodes.
        if (!$snapshot->profile->encodesFrame($tier->width, $tier->height)) {
            throw new TranscodeStartupUnavailableException();
        }
        // The source's own identity, not the stored video hash: a disc title keeps its video while a
        // changed disc revision must not reuse what an earlier revision produced.
        return EncodePresentationIdentity::derive(
            VideoSourceInput::of($source),
            $source->hash,
            $probe,
            QualityTier::named($tier->name, $tier->width, $tier->height),
            $command->getAudioProfile(),
            array_values($command->getAudioLanguages()),
            $encoder,
            $command->audioOffsetMs,
            $subtitle['burnIn'] ?? null,
            $command->selectedSubtitleKey,
            $subtitle['revision'] ?? null,
        );
    }

    /**
     * The member's own libraries; for a start under a party's grant whose video those do not show,
     * the libraries the grant opens.
     */
    private function subtitleScope(CreateTranscodeSessionCommand $command, PublicId $video): LibraryReadScope
    {
        $own = $this->scopes?->forUser($command->getUserId())->getLibraries() ?? LibraryReadScope::none();
        if ($command->party === null || $this->parties === null || $this->videos->isVisibleByPublicId($video, $own)) {
            return $own;
        }

        return $this->parties->videoScope($command->party);
    }
}

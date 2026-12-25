<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Transcode;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Transcode\Application\Port\SubtitleAssetPreparationPort;
use App\Transcode\Infrastructure\HLS\WebVttTimeline;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\Service\PartyTranscodeSlots;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\Exception\SubtitleAssetPending;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\DTO\TranscodeRenditionSet;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Port\TranscodeStreamingPortInterface;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Repository\TranscodeJobRepositoryInterface;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\AudioStreamInfo;
use App\Transcode\Domain\ValueObject\PreparationStage;
use App\Transcode\Domain\ValueObject\SubtitleTrackInfo;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\DASH\DashManifestGenerator;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\HLS\ManifestGenerator;
use App\Transcode\Infrastructure\HLS\QualityLadderRenderer;
use App\Transcode\Infrastructure\Packaging\PublishedPresentation;
use App\Transcode\Infrastructure\Packaging\PublishedPresentationReader;
use App\Transcode\Infrastructure\Packaging\PublishedTrack;
use App\Catalog\Application\Dto\VideoSubtitleAsset;

/**
 * @phpstan-type GenerationMetadata array{audioCodec: ?string, audioProfile: array<string, mixed>, duration: float, startTime: float, hlsTargetDuration: float, nativeAvailabilityStartTime: ?string}
 * @phpstan-type Context array{runtime: TranscodeRuntimeSnapshot, storage: TranscodeStoragePortInterface, directory: string, metadata: GenerationMetadata, presentation: PublishedPresentation}
 */
final class TranscodeStreamingService implements TranscodeStreamingPortInterface
{
    /**
     * Published segments a growing sibling must lead the cursor by before it is offered. Three
     * segments stay below the lead at which a throttled encoder resumes, so a healthy encoder
     * always qualifies, and two segments above the stay lead, because the lead of an encoder
     * running at real time swings by one segment with every publication.
     */
    public const int JOIN_LEAD_SEGMENTS = 3;
    /** Lead, in published segments, at which an attached sibling is withdrawn. */
    public const int STAY_LEAD_SEGMENTS = 1;
    private const float SOURCE_END_TOLERANCE_SECONDS = 0.1;
    private const float CONTAINER_OVERHEAD = 1.05;

    public function __construct(
        private readonly TranscodeJobRepositoryInterface $jobRepository,
        private readonly TranscodeStoragePortInterface $storage,
        private readonly ManifestGenerator $manifestGenerator,
        private readonly DashManifestGenerator $dashManifestGenerator,
        private readonly QualityLadderRenderer $qualityLadderRenderer,
        private readonly StreamAuthPortInterface $streamAuth,
        private readonly TranscodeExecutionOwnershipPort $ownership,
        private readonly PublishedPresentationReader $presentationReader,
        private readonly ?VideoPortInterface $videos = null,
        private readonly ?VideoSubtitleInventoryPort $subtitleInventory = null,
        private readonly ?LibraryReadScopeProviderInterface $subtitleScopes = null,
        private readonly ?SubtitleAssetPreparationPort $subtitlePreparation = null,
        private readonly ?PartyTranscodeSlots $partySlots = null,
    ) {}

    public function getPlaybackState(Uuid $videoId, array $allowedJobPublicIds, array $attachedRenditions = []): ?array
    {
        $jobs = $this->allowedJobs($videoId, $allowedJobPublicIds);
        if ($jobs === []) {
            return null;
        }
        $primary = $jobs[0];
        $key = $primary->getId()->toString();
        $siblings = array_slice($jobs, 1);
        $admitted = $this->ownership->findGroup($this->ids($jobs));
        $runtime = $admitted[$key] ?? null;
        if ($runtime === null) {
            return null;
        }
        // Siblings are offered only beside a primary that covers the cursor. A signing polls once
        // a second while a start or a seek warms up; until the primary covers, it reads no sibling index.
        $published = $this->published([$primary], $admitted);
        $withSiblings = $published[$key] !== null && $this->coversCursor($published[$key]);
        $contexts = $this->fenced($jobs, $published + ($withSiblings ? $this->published($siblings, $admitted) : []));
        if (!$withSiblings && $siblings !== [] && $contexts[$key] !== null && $this->coversCursor($contexts[$key])) {
            // The cursor moved into the primary's coverage between the two reads: the siblings count after all.
            $admitted = $this->ownership->findGroup($this->ids($jobs));
            $runtime = $admitted[$key] ?? null;
            if ($runtime === null) {
                return null;
            }
            $contexts = $this->fenced($jobs, $this->published($jobs, $admitted));
        }
        $canonical = $contexts[$key] ?? null;
        $pairs = [];
        // The session's primary rendition alone decides readiness, by covering the cursor.
        if ($canonical !== null && $this->coversCursor($canonical)) {
            $pairs[] = [
                'jobId' => $primary->getPublicId()->toString(),
                'generation' => $canonical['runtime']->generation,
            ];
            $attached = array_column($attachedRenditions, 'generation', 'jobId');
            foreach ($siblings as $job) {
                $context = $contexts[$job->getId()->toString()] ?? null;
                if (
                    $context === null
                    || !$this->compatible($canonical, $context)
                    || !$this->canMerge(
                        $canonical,
                        $context,
                    )
                ) {
                    continue;
                }
                $generation = $context['runtime']->generation;
                if ($this->offersSibling($context, ($attached[$job->getPublicId()->toString()] ?? null) === $generation)) {
                    $pairs[] = ['jobId' => $job->getPublicId()->toString(), 'generation' => $generation];
                }
            }
        }
        $runtime = $canonical['runtime'] ?? $runtime;
        $ready = $pairs !== [];
        return [
            'jobId' => $primary->getPublicId()->toString(), 'generation' => $runtime->generation,
            'revision' => $runtime->desiredRevision, 'ready' => $ready,
            'position' => $runtime->desired->position, 'status' => $runtime->desired->status,
            'startTime' => $canonical['metadata']['startTime'] ?? null,
            'duration' => $canonical['metadata']['duration'] ?? null,
            'renditionSet' => $ready ? TranscodeRenditionSet::encode($pairs) : '',
            'preparationStage' => $ready ? null : $this->preparationStage($primary, $runtime, $canonical !== null)?->value,
        ];
    }

    /**
     * The stage of the runtime's generation while its primary rendition does not cover the cursor.
     *
     * A worker resets the job record's output directory and segment count when it spawns a
     * generation and counts each segment it publishes, both under the ownership fence, so only a
     * record naming this generation's directory counts toward it. The record is read before the
     * runtime and can predate segments the runtime already reports readable.
     */
    private function preparationStage(TranscodeJob $primary, TranscodeRuntimeSnapshot $runtime, bool $readable): ?PreparationStage
    {
        if (in_array($runtime->outcome, ['complete', 'failed', 'refused', 'cancelled'], true)) {
            return null;
        }
        if (!$runtime->ownershipLive) {
            return PreparationStage::AwaitingVideoSlot;
        }

        return $readable || $this->holdsSegmentsOf($primary, $runtime->generation)
            ? PreparationStage::Producing
            : PreparationStage::Starting;
    }

    private function holdsSegmentsOf(TranscodeJob $job, int $generation): bool
    {
        if ($job->getCompletedSegments() < 1) {
            return false;
        }
        try {
            $directory = $this->storage
                ->forGeneration($job->getVideoId(), $job->getQualityTierName(), $generation, $job->getId())
                ->resolveJobDirectory($job->getVideoId(), $job->getQualityTierName());
        } catch (\InvalidArgumentException) {
            return false;
        }

        return $job->getOutputDirectory() === $directory;
    }

    /**
     * @param list<array{jobId: string, generation: int}> $renditions
     * @param array{base:string, token:string}|null $receiver
     */
    public function getMasterManifest(Uuid $videoId, array $renditions, int $expiresAt, ?array $receiver = null): string
    {
        $contexts = $this->renditions($videoId, $renditions);
        if ($contexts === null || $contexts === []) {
            return $this->manifestGenerator->generateMasterManifest([]);
        }
        $primary = $contexts[0];
        $primaryJob = $primary['job'];
        $primaryContext = $primary['context'];
        $audio = $primaryContext['presentation']->track(MediaTrack::Audio);
        $audioGroups = $audio === null ? [] : [[
            'language' => $this->selectedAudio($primaryJob)->language ?? 'und',
            'name' => 'Audio', 'groupId' => 'audio', 'isDefault' => true,
            'channels' => (string) ($primaryJob->getPresentationSelection()?->mode === 'copy'
                ? ($this->selectedAudio($primaryJob) === null ? 2 : $this->selectedAudio($primaryJob)->channels) : $primaryContext['runtime']->desired->audioProfile->channelCount),
            'uri' => $this->trackUrl(
                $primaryJob,
                MediaTrack::Audio,
                'media.m3u8',
                $primaryContext['runtime']->generation,
                $expiresAt,
                receiver: $receiver,
            ),
        ]];
        $urls = $codecs = $bandwidths = $dimensions = [];
        foreach ($contexts as $entry) {
            $job = $entry['job'];
            $context = $entry['context'];
            $tier = $job->getPresentationSelection()?->mode === 'copy' ? null : $job->getQualityTier();
            $video = $context['presentation']->track(MediaTrack::Video);
            if ($video === null) {
                return $this->manifestGenerator->generateMasterManifest([]);
            }
            $name = $job->getQualityTierName();
            $urls[$name] = $this->trackUrl(
                $job,
                MediaTrack::Video,
                'media.m3u8',
                $context['runtime']->generation,
                $expiresAt,
                ['tier' => $name],
                $receiver,
            );
            $codecs[$name] = $video->codec . ($audio === null ? '' : ',' . $audio->codec);
            $audioBitrate = $audio === null ? 0 : $context['runtime']->desired->audioProfile->bitrate;
            $bandwidths[$name] = $tier === null
                ? $this->copyBandwidth($context)
                : self::bandwidth(self::peakRate($video, $tier) + $audioBitrate);
            $dimensions[$name] = [
                'width' => $tier === null ? $job->getWidth() : $tier->width,
                'height' => $tier === null ? $job->getHeight() : $tier->height,
            ];
        }
        return $this->manifestGenerator->generateMasterManifest(
            $urls,
            $audioGroups,
            $this->subtitleGroups(
                $primaryJob,
                $primaryContext,
                $expiresAt,
                $receiver,
            ),
            $codecs,
            $bandwidths,
            $dimensions,
        );
    }

    /** @param array{base:string, token:string}|null $receiver */
    public function getMediaManifest(PublicId $jobPublicId, MediaTrack $track, int $generation, int $expiresAt, ?array $receiver = null): string
    {
        $job = $this->jobRepository->findByPublicId($jobPublicId);
        $context = $job === null ? null : $this->context($job, $generation);
        $published = $context === null ? null : $context['presentation']->track($track);
        if ($published === null) {
            return $this->manifestGenerator->generateMediaManifest('', [], false);
        }
        $segments = [];
        foreach ($published->listedSegments($context['presentation']->complete) as $segment) {
            $segments[$segment->ordinal] = ['duration' => $segment->duration / $published->timescale,
                'url' => $this->trackUrl(
                    $job,
                    $track,
                    'segment.m4s',
                    $generation,
                    $expiresAt,
                    ['index' => $segment->ordinal],
                    $receiver,
                )];
        }
        return $this->manifestGenerator->generateMediaManifest(
            $this->trackUrl($job, $track, 'init.mp4', $generation, $expiresAt, receiver: $receiver),
            $segments,
            $context['presentation']->complete,
            targetDuration: max(
                $context['metadata']['hlsTargetDuration'],
                ceil(max(array_column($segments, 'duration') ?: [1.0])),
            ),
        );
    }

    public function getSegment(PublicId $jobPublicId, MediaTrack $track, int $segmentIndex, int $generation): ?string
    {
        $path = $this->getSegmentPath($jobPublicId, $track, $segmentIndex, $generation);
        return $path === null ? null : $this->read($path);
    }

    public function getSegmentPath(PublicId $jobPublicId, MediaTrack $track, int $segmentIndex, int $generation): ?string
    {
        $job = $this->jobRepository->findByPublicId($jobPublicId);
        $context = $job === null ? null : $this->context($job, $generation);
        $published = $context === null ? null : $context['presentation']->track($track);
        $segment = $published?->segments[$segmentIndex] ?? null;
        if ($segment === null || $segment->ordinal !== $segmentIndex) {
            return null;
        }
        $path = $context['directory'] . '/' . $segment->file;
        return $this->presentationReader->isCompleteSegment($path) ? $path : null;
    }

    public function getInitSegment(PublicId $jobPublicId, MediaTrack $track, int $generation): ?string
    {
        $path = $this->getInitSegmentPath($jobPublicId, $track, $generation);
        return $path === null ? null : $this->read($path);
    }

    public function getInitSegmentPath(PublicId $jobPublicId, MediaTrack $track, int $generation): ?string
    {
        $job = $this->jobRepository->findByPublicId($jobPublicId);
        $context = $job === null ? null : $this->context($job, $generation);
        $published = $context === null ? null : $context['presentation']->track($track);
        if ($published === null) {
            return null;
        }
        $path = $context['directory'] . '/' . $published->initFile;
        return $this->presentationReader->isCompleteInitialization($path) ? $path : null;
    }

    /**
     * @param list<array{jobId: string, generation: int}> $renditions
     * @param array{base:string, token:string}|null $receiver
     */
    public function getDashManifest(Uuid $videoId, array $renditions, int $expiresAt, ?array $receiver = null): string
    {
        $contexts = $this->renditions($videoId, $renditions);
        if ($contexts === null || $contexts === []) {
            return $this->dashManifestGenerator->generate([]);
        }
        $primary = $contexts[0];
        $representations = [];
        foreach ($contexts as $entry) {
            $job = $entry['job'];
            $context = $entry['context'];
            $track = $context['presentation']->track(MediaTrack::Video);
            if ($track === null) {
                return $this->dashManifestGenerator->generate([]);
            }
            $tier = $job->getPresentationSelection()?->mode === 'copy' ? null : $job->getQualityTier();
            $representations[$job->getQualityTierName()] = $this->dashTrack($job, $context, $track, $expiresAt, $receiver) + [
                'width' => $tier === null ? $job->getWidth() : $tier->width, 'height' => $tier === null ? $job->getHeight() : $tier->height,
                'bandwidth' => $tier === null ? $this->copyBandwidth($context) : self::bandwidth(self::peakRate($track, $tier)),
            ];
        }
        $audioTrack = $primary['context']['presentation']->track(MediaTrack::Audio);
        $audio = $audioTrack === null ? null : $this->dashTrack(
            $primary['job'],
            $primary['context'],
            $audioTrack,
            $expiresAt,
            $receiver,
        ) + [
            'language' => $this->selectedAudio($primary['job'])->language ?? 'und',
            'bandwidth' => $primary['context']['runtime']->desired->audioProfile->bitrate,
            'sample_rate' => $primary['context']['runtime']->desired->audioProfile->sampleRate,
            'channels' => $primary['job']->getPresentationSelection()?->mode === 'copy'
                ? ($this->selectedAudio($primary['job']) === null ? 2 : $this->selectedAudio($primary['job'])->channels) : $primary['context']['runtime']->desired->audioProfile->channelCount,
        ];
        return $this->dashManifestGenerator->generate($representations, $audio, $this->mergedPresentation($contexts));
    }

    /**
     * @param Context $context
     * @param array{base:string, token:string}|null $receiver
     * @return array{track: PublishedTrack, init_url: string, segment_urls: array<int, string>}
     */
    private function dashTrack(TranscodeJob $job, array $context, PublishedTrack $track, int $expiresAt, ?array $receiver = null): array
    {
        $generation = $context['runtime']->generation;
        $urls = [];
        foreach ($track->segments as $segment) {
            $urls[$segment->ordinal] = $this->trackUrl(
                $job,
                $track->kind,
                'segment.m4s',
                $generation,
                $expiresAt,
                ['index' => $segment->ordinal],
                $receiver,
            );
        }
        return [
            'track' => $track,
            'init_url' => $this->trackUrl(
                $job,
                $track->kind,
                'init.mp4',
                $generation,
                $expiresAt,
                receiver: $receiver,
            ),
            'segment_urls' => $urls,
        ];
    }

    public function getQualityLadderForVideo(Uuid $videoId, array $allowedJobPublicIds): array
    {
        $tiers = [];
        foreach ($this->allowedJobs($videoId, $allowedJobPublicIds) as $job) {
            $runtime = $this->ownership->find($job->getId());
            $context = $runtime === null ? null : $this->context($job, $runtime->generation);
            $video = $context === null ? null : $context['presentation']->track(MediaTrack::Video);
            if ($video !== null) {
                $tier = $job->getPresentationSelection()?->mode === 'copy' ? null : $job->getQualityTier();
                $entry = $tier === null
                    ? [
                        'name' => 'copy',
                        'height' => $job->getHeight(),
                        'width' => $job->getWidth(),
                        'bitrate' => $this->copyBandwidth($context),
                    ]
                    : [
                        ...$this->qualityLadderRenderer->renderAvailableTiers([$tier])[0],
                        'bitrate' => $video->encodedBitrate() ?? $tier->videoBitrate,
                    ];
                $tiers[] = [...$entry, 'codec' => $video->codec];
            }
        }
        return $tiers;
    }

    /** @param array{base:string, token:string}|null $receiver */
    public function getSubtitleManifest(PublicId $jobPublicId, string $language, int $generation, int $expiresAt, ?string $revision = null, ?array $receiver = null): string
    {
        $job = $this->jobRepository->findByPublicId($jobPublicId);
        $context = $job === null ? null : $this->context($job, $generation);
        $segments = [];
        $asset = $context === null ? null : $this->subtitleAsset($job, $language);
        $available = $this->subtitleInventory !== null
            ? $asset !== null && $revision !== null && hash_equals($asset->listingRevision ?? $asset->revision, $revision)
            : $context !== null && ($this->hasSubtitle($job, $language, $revision)
                || $this->subtitlePath($job, $context['storage'], $language, 'full') !== null);
        $segmentRevision = $asset->revision ?? $revision;
        if ($context !== null && $available) {
            $segments[] = ['segmentName' => 'full', 'duration' => $context['metadata']['duration'] - $context['metadata']['startTime'],
                'url' => $this->signed(
                    '/api/transcode/' . $jobPublicId . '/subtitles/' . $language . '/full.vtt',
                    $generation,
                    $expiresAt,
                    $segmentRevision === null ? [] : ['revision' => $segmentRevision],
                    $receiver,
                )];
        }
        if ($context !== null) {
            $runtime = $this->ownership->find($job->getId());
            if ($runtime === null || !$this->readable($runtime, $generation, $context['directory'])) {
                $segments = [];
            }
        }
        return $this->manifestGenerator->generateSubtitleManifest($language, $segments, $segments[0]['duration'] ?? 6.0);
    }

    public function getSubtitleSegment(PublicId $jobPublicId, string $language, string $segmentName, int $generation, ?string $revision = null): ?string
    {
        $path = $this->getSubtitleSegmentPath($jobPublicId, $language, $segmentName, $generation, $revision);
        return $path === null ? null : $this->read($path);
    }

    public function getSubtitleSegmentPath(
        PublicId $jobPublicId,
        string $language,
        string $segmentName,
        int $generation,
        ?string $revision = null,
    ): ?string {
        $job = $this->jobRepository->findByPublicId($jobPublicId);
        $context = $job === null ? null : $this->context($job, $generation);
        if ($context === null) {
            return null;
        }
        $asset = $this->subtitleAsset($job, $language);
        if ($this->subtitleInventory !== null && ($asset === null || $revision === null || !hash_equals($asset->revision, $revision))) {
            return null;
        }
        if ($asset !== null && $this->subtitlePreparation !== null) {
            $segmentName .= '-' . hash('xxh128', $asset->revision);
            $source = $this->subtitlePreparation->prepare($asset, 'vtt');
            if ($source === null) {
                throw new SubtitleAssetPending('Subtitle preparation is in progress.');
            }
            $target = $context['storage']->resolveSubtitleSegmentPath($job->getVideoId(), $language, $segmentName);
            if (!is_file($target)) {
                if (!is_dir(dirname($target))) {
                    mkdir(dirname($target), 0700, true);
                }
                $temporary = $target . '.' . bin2hex(random_bytes(8));
                try {
                    new WebVttTimeline()->rebase($source, $temporary, $context['metadata']['startTime']);
                    rename($temporary, $target);
                } finally {
                    @unlink($temporary);
                }
            }
            return $target;
        }
        return $this->subtitlePath($job, $context['storage'], $language, $segmentName);
    }

    /**
     * @param Context $context
     * @param array{base:string, token:string}|null $receiver
     * @return list<array{language: string, name: string, uri: string, isDefault: bool, isForced: bool, groupId: string}>
     */
    private function subtitleGroups(TranscodeJob $job, array $context, int $expiresAt, ?array $receiver = null): array
    {
        $groups = [];
        $hasDefault = false;
        $rows = $job->getProbeData()['subtitleStreams'] ?? [];
        $owner = $job->getOwnerUserId();
        $video = $this->videos?->findByUuid($job->getVideoId());
        if ($this->subtitleInventory !== null) {
            if ($this->subtitleScopes === null || $owner === null || $video === null) {
                return [];
            }
            $rows = $this->subtitleInventory->tracks($video->getPublicId(), $this->subtitleScopes->forUser($owner))
                ?? $this->partyScoped($job, $owner, fn (LibraryReadScope $scope): ?array => $this->subtitleInventory->tracks($video->getPublicId(), $scope))
                ?? [];
        }
        foreach ($rows as $data) {
            $track = SubtitleTrackInfo::fromSerialized($data);
            $key = $data['key'] ?? $track->trackKey();
            if (!$track->isText()) {
                continue;
            }
            $default = $track->isDefault && !$hasDefault;
            $hasDefault = $hasDefault || $default;
            $groups[] = ['language' => $track->language, 'name' => $track->getDisplayName() . ' (' . $key . ')',
                'uri' => $this->signed(
                    '/api/transcode/' . $job->getPublicId() . '/subtitles/' . $key . '/media.m3u8',
                    $context['runtime']->generation,
                    $expiresAt,
                    isset($data['listingRevision']) ? ['revision' => $data['listingRevision']] : [],
                    $receiver,
                ),
                'isDefault' => $default, 'isForced' => $track->isForced, 'groupId' => 'subs'];
        }
        return $groups;
    }

    private function subtitleAsset(TranscodeJob $job, string $key): ?VideoSubtitleAsset
    {
        $owner = $job->getOwnerUserId();
        $video = $this->videos?->findByUuid($job->getVideoId());
        if ($owner === null || $video === null || $this->subtitleScopes === null) {
            return null;
        }
        return $this->subtitleInventory?->resolve($video->getPublicId(), $this->subtitleScopes->forUser($owner), $key)
            ?? $this->partyScoped($job, $owner, fn (LibraryReadScope $scope): ?VideoSubtitleAsset => $this->subtitleInventory?->resolve($video->getPublicId(), $scope, $key));
    }

    /**
     * Reads the job's video again in the libraries its party grant opens, once the owner's own show
     * nothing; null for a job started outside a party or whose grant ended.
     *
     * @template T
     * @param \Closure(LibraryReadScope): ?T $read
     * @return ?T
     */
    private function partyScoped(TranscodeJob $job, Uuid $owner, \Closure $read): mixed
    {
        $scope = $this->partySlots?->jobScope($job->getId(), $owner, $job->getVideoId());

        return $scope === null ? null : $read($scope);
    }

    private function hasSubtitle(TranscodeJob $job, string $key, ?string $revision): bool
    {
        if ($this->subtitleInventory !== null) {
            $asset = $this->subtitleAsset($job, $key);
            return $asset !== null && $revision !== null && hash_equals($asset->revision, $revision);
        }
        foreach ($job->getProbeData()['subtitleStreams'] ?? [] as $data) {
            $track = SubtitleTrackInfo::fromSerialized($data);
            if ($track->trackKey() === $key && $track->isText()) {
                return true;
            }
        }
        return false;
    }

    private function subtitlePath(
        TranscodeJob $job,
        TranscodeStoragePortInterface $storage,
        string $language,
        string $segmentName,
    ): ?string {
        if (preg_match('/^s[0-9]+$/D', $language) !== 1 || $segmentName !== 'full') {
            return null;
        }
        try {
            $path = $storage->resolveSubtitleSegmentPath($job->getVideoId(), $language, $segmentName);
            return $storage->exists($path) && is_file($path) ? $path : null;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function readable(TranscodeRuntimeSnapshot $runtime, int $generation, string $directory): bool
    {
        return $runtime->generation === $generation && $runtime->outputDirectory === $directory
            && in_array($runtime->outcome, ['ready', 'complete'], true)
            && ($runtime->outcome === 'complete' || $runtime->ownershipLive);
    }

    /** @return Context|null */
    private function context(TranscodeJob $job, int $generation): ?array
    {
        $runtime = $generation < 1 ? null : $this->ownership->find($job->getId());
        $published = $runtime === null ? null : $this->publication($job, $generation, $runtime);
        return $published === null ? null : $this->fence($published, $this->ownership->find($job->getId()));
    }

    /**
     * @param list<TranscodeJob> $jobs
     * @return list<Uuid>
     */
    private function ids(array $jobs): array
    {
        return array_map(static fn(TranscodeJob $job): Uuid => $job->getId(), $jobs);
    }

    /**
     * Reads the published index of each job at its admitted generation. Several renditions are
     * resolved against one committed runtime state: the jobs' runtimes are read in one statement
     * before their indexes and in one statement after them ({@see fenced()}), so a control that
     * moves every sibling's cursor together can never be seen for some renditions and not for others.
     *
     * @param list<TranscodeJob> $jobs
     * @param array<string, TranscodeRuntimeSnapshot> $admitted The runtimes of one group read, by job id.
     * @param array<string, int> $generations Pinned generation by job id; the admitted one when absent.
     * @return array<string, Context|null> By job id.
     */
    private function published(array $jobs, array $admitted, array $generations = []): array
    {
        $published = [];
        foreach ($jobs as $job) {
            $key = $job->getId()->toString();
            $runtime = $admitted[$key] ?? null;
            $generation = $generations[$key] ?? ($runtime === null ? 0 : $runtime->generation);
            $published[$key] = $runtime === null || $generation < 1 ? null : $this->publication(
                $job,
                $generation,
                $runtime,
            );
        }
        return $published;
    }

    /**
     * Fences the resolved indexes with one read of the runtimes of all the group's jobs.
     *
     * @param list<TranscodeJob> $jobs
     * @param array<string, Context|null> $published
     * @return array<string, Context|null> By job id, for the jobs that were resolved.
     */
    private function fenced(array $jobs, array $published): array
    {
        $latest = $this->ownership->findGroup($this->ids($jobs));
        $contexts = [];
        foreach ($published as $key => $context) {
            $contexts[$key] = $context === null ? null : $this->fence($context, $latest[$key] ?? null);
        }
        return $contexts;
    }

    /** @return Context|null */
    private function publication(TranscodeJob $job, int $generation, TranscodeRuntimeSnapshot $runtime): ?array
    {
        try {
            $storage = $this->storage->forGeneration(
                $job->getVideoId(),
                $job->getQualityTierName(),
                $generation,
                $job->getId(),
            );
            $directory = $storage->resolveJobDirectory($job->getVideoId(), $job->getQualityTierName());
            if (!$this->readable($runtime, $generation, $directory)) {
                return null;
            }
            $path = $directory . '/generation.json';
            if (!$storage->exists($path) || !is_file($path) || is_link($path)) {
                return null;
            }
            $metadata = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
            if (
                !is_array($metadata) || ($metadata['schemaVersion'] ?? null) !== 2 || ($metadata['generation'] ?? null) !== $generation
                || !in_array($metadata['videoCodec'] ?? null, ['h264', 'hevc', 'av1', 'vvc'], true)
                || !is_string($metadata['videoEncoder'] ?? null) || !array_key_exists('audioCodec', $metadata) || ($metadata['audioCodec'] !== null
                    && !is_string($metadata['audioCodec']))
                || !is_array($metadata['audioProfile'] ?? null) || $metadata['audioProfile'] !== json_decode(
                    json_encode(
                        $runtime->desired->audioProfile,
                        JSON_THROW_ON_ERROR,
                    ),
                    true,
                    32,
                    JSON_THROW_ON_ERROR,
                )
                || (!is_int($metadata['startTime'] ?? null) && !is_float($metadata['startTime'] ?? null)) || !is_finite((float) $metadata['startTime']) || $metadata['startTime'] < 0
                || (!is_int($metadata['duration'] ?? null) && !is_float($metadata['duration'] ?? null)) || !is_finite((float) $metadata['duration']) || $metadata['duration'] <= $metadata['startTime']
            ) {
                return null;
            }
            $presentation = $this->presentationReader->readIndex($directory);
            if (
                $presentation === null || $presentation->track(MediaTrack::Video) === null
                || (($metadata['audioCodec'] !== null) !== ($presentation->track(MediaTrack::Audio) !== null))
            ) {
                return null;
            }
            return ['runtime' => $runtime, 'storage' => $storage, 'directory' => $directory, 'presentation' => $presentation,
                'metadata' => ['audioCodec' => $metadata['audioCodec'], 'audioProfile' => $metadata['audioProfile'],
                    'duration' => (float) $metadata['duration'], 'startTime' => (float) $metadata['startTime'],
                    'hlsTargetDuration' => (float) ($metadata['hlsTargetDuration'] ?? 7.0),
                    'nativeAvailabilityStartTime' => is_string($metadata['nativeAvailabilityStartTime'] ?? null) ? $metadata['nativeAvailabilityStartTime'] : null]];
        } catch (\InvalidArgumentException|\JsonException) {
            return null;
        }
    }

    /**
     * Accepts an index only when the runtime read after it still owns the same generation and audio.
     * The index was read for the generation of the runtime it carries.
     *
     * @param Context $context
     * @return Context|null
     */
    private function fence(array $context, ?TranscodeRuntimeSnapshot $latest): ?array
    {
        // Position telemetry advances revisions without replacing the encoded media.
        if (
            $latest === null || !$this->readable($latest, $context['runtime']->generation, $context['directory'])
            || $latest->desired->audioProfile->jsonSerialize() !== $context['runtime']->desired->audioProfile->jsonSerialize()
        ) {
            return null;
        }
        return ['runtime' => $latest] + $context;
    }

    /** @param list<string> $allowedJobPublicIds
     * @return list<TranscodeJob>
     */
    private function allowedJobs(Uuid $videoId, array $allowedJobPublicIds): array
    {
        if (
            $allowedJobPublicIds === []
            || count($allowedJobPublicIds) > 3
            || count(array_unique($allowedJobPublicIds)) !== count($allowedJobPublicIds)
        ) {
            return [];
        }
        $jobs = [];
        $owner = null;
        foreach ($allowedJobPublicIds as $publicId) {
            $job = $this->jobRepository->findByPublicId(PublicId::fromString($publicId));
            if ($job === null || !$job->getVideoId()->equals($videoId) || $job->getOwnerUserId() === null) {
                return [];
            }
            $owner ??= $job->getOwnerUserId();
            if (!$job->getOwnerUserId()->equals($owner)) {
                return [];
            }
            $jobs[] = $job;
        }
        usort(
            $jobs,
            static fn(TranscodeJob $left, TranscodeJob $right): int => $left->getHeight() <=> $right->getHeight(),
        );
        return $jobs;
    }

    /** @param list<array{jobId: string, generation: int}> $pairs
     * @return list<array{job: TranscodeJob, context: Context}>|null
     */
    private function renditions(Uuid $videoId, array $pairs): ?array
    {
        TranscodeRenditionSet::encode($pairs);
        $jobs = $this->allowedJobs($videoId, array_column($pairs, 'jobId'));
        if (count($jobs) !== count($pairs)) {
            return null;
        }
        $pinned = array_column($pairs, 'generation', 'jobId');
        $generations = [];
        foreach ($jobs as $job) {
            $generations[$job->getId()->toString()] = $pinned[$job->getPublicId()->toString()];
        }
        $contexts = $this->fenced(
            $jobs,
            $this->published(
                $jobs,
                $this->ownership->findGroup($this->ids($jobs)),
                $generations,
            ),
        );
        $entries = [];
        $first = null;
        foreach ($jobs as $job) {
            $context = $contexts[$job->getId()->toString()];
            if (
                $context === null
                || ($first !== null
                && (!$this->compatible($first, $context)
                || !$this->canMerge(
                    $first,
                    $context,
                )))
            ) {
                return null;
            }
            $first ??= $context;
            $entries[] = ['job' => $job, 'context' => $context];
        }
        return $entries;
    }

    /**
     * Decides whether a sibling of the primary rendition belongs to the signed set.
     *
     * A growing sibling is offered once its published end leads the cursor by the join lead, so a
     * player that switches to it does not run into its edge. One the player already has attached
     * stays until that lead has shrunk to the stay lead, and is then withdrawn before the player
     * reaches its edge. A finished presentation, and one published up to the source end, needs no lead.
     *
     * @param Context $context
     */
    private function offersSibling(array $context, bool $attached): bool
    {
        if (!$this->coversCursor($context)) {
            return false;
        }
        if ($context['presentation']->complete) {
            return true;
        }
        $position = $context['runtime']->desired->position - $context['metadata']['startTime'];
        $end = INF;
        foreach ([MediaTrack::Video, ...($context['metadata']['audioCodec'] !== null ? [MediaTrack::Audio] : [])] as $kind) {
            $end = min($end, $context['presentation']->track($kind)?->end() ?? 0.0);
        }
        $lead = $end - $position;
        $remaining = $context['metadata']['duration'] - $context['runtime']->desired->position;
        if ($lead >= $remaining - self::SOURCE_END_TOLERANCE_SECONDS) {
            return true;
        }
        $segment = SegmentEncoder::getSegmentDuration();
        return $attached ? $lead > self::STAY_LEAD_SEGMENTS * $segment : $lead >= self::JOIN_LEAD_SEGMENTS * $segment;
    }

    /** @param Context $context */
    private function coversCursor(array $context): bool
    {
        $position = $context['runtime']->desired->position - $context['metadata']['startTime'];
        return $context['presentation']->covers(
            $position,
            $context['metadata']['audioCodec'] !== null,
            $context['metadata']['duration'] - $context['metadata']['startTime'],
        );
    }

    /**
     * @param Context $left
     * @param Context $right
     */
    private function compatible(array $left, array $right): bool
    {
        return $left['runtime']->desired->position === $right['runtime']->desired->position
            && $left['runtime']->desired->status === $right['runtime']->desired->status
            && $left['metadata']['startTime'] === $right['metadata']['startTime']
            && $left['metadata']['duration'] === $right['metadata']['duration']
            && $left['metadata']['audioCodec'] === $right['metadata']['audioCodec']
            && $left['metadata']['audioProfile'] === $right['metadata']['audioProfile']
            && ($left['presentation']->periodAttributes['start'] ?? 'PT0S') === ($right['presentation']->periodAttributes['start'] ?? 'PT0S')
            && $this->origin($left['presentation']) === $this->origin($right['presentation']);
    }

    /**
     * @param Context $primary
     * @param Context $candidate
     */
    private function canMerge(array $primary, array $candidate): bool
    {
        return !$primary['presentation']->complete || $candidate['presentation']->complete
            || $primary['metadata']['nativeAvailabilityStartTime'] !== null;
    }

    /** @param non-empty-list<array{job: TranscodeJob, context: Context}> $contexts */
    private function mergedPresentation(array $contexts): PublishedPresentation
    {
        $primary = $contexts[0]['context'];
        $complete = true;
        $attributes = $primary['presentation']->mpdAttributes;
        foreach ($contexts as $entry) {
            $presentation = $entry['context']['presentation'];
            $complete = $complete && $presentation->complete;
            $published = $presentation->mpdAttributes['publishTime'] ?? null;
            if ($published !== null && $published > ($attributes['publishTime'] ?? '')) {
                $attributes['publishTime'] = $published;
            }
        }
        if (!$complete) {
            $attributes['availabilityStartTime'] = $primary['metadata']['nativeAvailabilityStartTime']
                ?? $attributes['availabilityStartTime'] ?? '';
            $attributes['minimumUpdatePeriod'] ??= 'PT1S';
            unset($attributes['mediaPresentationDuration']);
        }
        return new PublishedPresentation(
            $complete,
            $attributes,
            $primary['presentation']->periodAttributes,
            $primary['presentation']->tracks,
        );
    }

    private function origin(PublishedPresentation $presentation): ?float
    {
        $track = $presentation->track(MediaTrack::Video);
        return $track === null || $track->segments === [] ? null : ($track->segments[0]->start - $track->presentationTimeOffset) / $track->timescale;
    }

    private function selectedAudio(TranscodeJob $job): ?AudioStreamInfo
    {
        $probe = VideoProbeResult::fromSerialized($job->getProbeData());
        $selection = $job->getPresentationSelection();
        if ($selection === null) {
            return $probe->selectedAudioStream();
        }
        $index = $selection->audioStreamIndex;
        if ($index === null) {
            return null;
        }
        foreach ($probe->audioStreams as $stream) {
            if ($stream->streamIndex === $index) {
                return $stream;
            }
        }
        return null;
    }

    /** @param Context $context */
    private function copyBandwidth(array $context): int
    {
        $bandwidth = 1;
        foreach ($context['presentation']->tracks as $track) {
            $peak = 0;
            foreach ($track->segments as $segment) {
                $duration = $segment->duration / $track->timescale;
                $bytes = @filesize($context['directory'] . '/' . $segment->file);
                if ($duration > 0 && $bytes !== false) {
                    $peak = max($peak, (int) ceil($bytes * 8 / $duration));
                }
            }
            $bandwidth += $peak;
        }
        return $bandwidth;
    }

    private static function peakRate(PublishedTrack $video, QualityTier $tier): int
    {
        $average = $video->encodedBitrate();

        return $average === null ? $tier->maxBitrate : (int) round($average * QualityTier::PEAK_RATIO);
    }

    private static function bandwidth(int $peakRate): int
    {
        return (int) ceil($peakRate * self::CONTAINER_OVERHEAD);
    }

    /** @param array<string, int|string> $query */
    /**
     * @param array<string, int|string> $query
     * @param array{base:string, token:string}|null $receiver
     */
    private function trackUrl(
        TranscodeJob $job,
        MediaTrack $track,
        string $resource,
        int $generation,
        int $expiresAt,
        array $query = [],
        ?array $receiver = null,
    ): string {
        return $this->signed(
            '/api/transcode/' . $job->getPublicId() . '/tracks/' . $track->value . '/' . $resource,
            $generation,
            $expiresAt,
            $query,
            $receiver,
        );
    }

    /**
     * @param array<string, int|string> $query
     * @param array{base:string, token:string}|null $receiver
     */
    private function signed(string $path, int $generation, int $expiresAt, array $query = [], ?array $receiver = null): string
    {
        $query = $query + ['generation' => $generation];
        if ($receiver !== null) {
            $target = str_starts_with($path, '/api/transcode/')
                ? rtrim($receiver['base'], '/') . '/transcode/' . substr($path, strlen('/api/transcode/'))
                : rtrim($receiver['base'], '/') . $path;
            $query['token'] = $receiver['token'];

            return $target . '?' . http_build_query($query);
        }

        return $this->streamAuth->signUrlUntil($path . '?' . http_build_query($query), $expiresAt)['url'];
    }

    private function read(string $path): ?string
    {
        $contents = @file_get_contents($path);
        return $contents === false ? null : $contents;
    }
}

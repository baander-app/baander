<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Storage;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\MediaTrack;
use App\Shared\Infrastructure\Filesystem\StoragePathBoundary;
use InvalidArgumentException;
use App\Transcode\Domain\ValueObject\QualityTier;

final class SegmentFileResolver
{
    /**
     * Cache-root child that holds one directory per track with its audio
     * renditions. Video directories are UUIDs, so this name cannot collide.
     */
    public const string AUDIO_RENDITION_DIRECTORY = 'audio-renditions';

    /**
     * Cache-root child of the offline downloads. The Download context's workers write each download's
     * file and its estimate samples below it, and `SourceVideoBytes` caches its source indexes in `sources/`.
     */
    private const string DOWNLOAD_DIRECTORY = 'downloads';

    /** Cache-root child where the playback and download encoder qualification checks write their clips. */
    private const string ENCODER_QUALIFICATION_DIRECTORY = 'encoder-qualification';

    /** Cache-root child where the QoL context keeps its algorithm profile and learning state. */
    private const string QOL_STATE_DIRECTORY = 'qol-state';

    /** Cache-root child where `SubtitleAssetPreparation` keeps prepared subtitle assets under its own byte budget. */
    private const string SUBTITLE_ASSET_DIRECTORY = 'subtitle-assets';

    /** Cache-root child where `VideoTimelinePreview` keeps its previews. */
    private const string TIMELINE_PREVIEW_DIRECTORY = 'timeline-previews';

    /**
     * Cache-root children that are not video directories. The cache sweep handles audio renditions
     * and disc menu files in passes of their own; the rest belong to other services, so the sweep
     * neither counts nor removes them.
     */
    private const array NON_VIDEO_DIRECTORIES = [
        self::AUDIO_RENDITION_DIRECTORY,
        DiscMenuFiles::DIRECTORY,
        DiscMenuFiles::SCRATCH_DIRECTORY,
        self::DOWNLOAD_DIRECTORY,
        self::ENCODER_QUALIFICATION_DIRECTORY,
        PagePictureFiles::DIRECTORY,
        PreparedBookFiles::DIRECTORY,
        self::QOL_STATE_DIRECTORY,
        self::SUBTITLE_ASSET_DIRECTORY,
        self::TIMELINE_PREVIEW_DIRECTORY,
    ];

    /** Suffix of a rendition that an encoder is still writing. */
    public const string PARTIAL_SUFFIX = '.part';

    public function __construct(
        private readonly string $basePath,
        private readonly ?string $videoIdentity = null,
        private readonly ?string $tierIdentity = null,
        private readonly ?int $generation = null,
        private readonly ?string $jobIdentity = null,
    ) {
    }

    public function forGeneration(Uuid $videoId, QualityTier|string $qualityTier, int $generation, Uuid $jobId): self
    {
        $tierName = is_string($qualityTier) ? $qualityTier : $qualityTier->name;
        self::assertComponent($tierName);
        if ($generation < 1) {
            throw new InvalidArgumentException('Execution generations must be positive.');
        }
        if ($this->generation !== null && ($this->videoIdentity !== $videoId->toString()
            || $this->tierIdentity !== $tierName || $this->generation !== $generation || $this->jobIdentity !== $jobId->toString())) {
            throw new InvalidArgumentException('A generation resolver cannot change execution identity.');
        }
        return new self($this->basePath, $videoId->toString(), $tierName, $generation, $jobId->toString());
    }

    /**
     * Absolute path of the cache root holding one subdir per videoId.
     */
    public function getBasePath(): string
    {
        return $this->basePath;
    }

    /**
     * List the per-video cache directories currently on disk: every child directory of the root
     * except the audio renditions and disc menu files, which the cache sweep lists on its own, and
     * the directories other services keep there (downloads, encoder qualification, page pictures, QoL
     * state, subtitle assets, timeline previews), which are no cache units.
     *
     * @return list<string>
     */
    public function getVideoDirectories(): array
    {
        $this->resolvePath($this->basePath);

        return array_values(array_filter(
            $this->childDirectories($this->basePath),
            static fn (string $entry): bool => !in_array($entry, self::NON_VIDEO_DIRECTORIES, true),
        ));
    }

    /**
     * List the per-track audio rendition directories currently on disk.
     *
     * @return list<string> track keys
     */
    public function getAudioRenditionDirectories(): array
    {
        $root = rtrim($this->basePath, '/') . '/' . self::AUDIO_RENDITION_DIRECTORY;
        $this->resolvePath($root);
        if (is_link($root)) {
            return [];
        }

        return $this->childDirectories($root);
    }

    /** @return list<string> */
    private function childDirectories(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $dirs = [];
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!is_link($directory . '/' . $entry) && is_dir($directory . '/' . $entry)) {
                $dirs[] = $entry;
            }
        }

        return $dirs;
    }

    public function resolveJobDirectory(Uuid $videoId, QualityTier|string $qualityTier): string
    {
        return $this->videoPath($videoId, $qualityTier);
    }

    public function resolveNativeManifestPath(Uuid $videoId, QualityTier|string $qualityTier): string
    {
        return $this->videoPath($videoId, $qualityTier, 'manifest.mpd');
    }

    public function resolveTrackInitSegmentPath(Uuid $videoId, QualityTier|string $qualityTier, MediaTrack $track): string
    {
        return $this->videoPath($videoId, $qualityTier, $track === MediaTrack::Video ? 'init-0.mp4' : 'init-1.mp4');
    }

    public function resolveTrackSegmentPath(Uuid $videoId, QualityTier|string $qualityTier, MediaTrack $track, int $nativeNumber): string
    {
        if ($nativeNumber < 1) {
            throw new InvalidArgumentException('Native segment numbers must be positive.');
        }
        return $this->videoPath($videoId, $qualityTier,
            sprintf('track-%d-seg-%05d.m4s', $track === MediaTrack::Video ? 0 : 1, $nativeNumber));
    }

    // --- Audio Paths ---

    public function resolveAudioDirectory(Uuid $videoId, string $language): string
    {
        return $this->videoPath($videoId, null, 'audio', $language);
    }

    public function resolveAudioInitSegmentPath(Uuid $videoId, string $language): string
    {
        return $this->videoPath($videoId, null, 'audio', $language, 'init.mp4');
    }

    public function resolveAudioSegmentPath(Uuid $videoId, string $language, int $segmentIndex): string
    {
        return $this->videoPath($videoId, null, 'audio', $language, sprintf('seg_%d.m4s', $segmentIndex));
    }

    // --- Track Audio Rendition Paths ---

    public function resolveAudioRenditionDirectory(string $trackKey): string
    {
        return $this->buildPath(self::AUDIO_RENDITION_DIRECTORY, $trackKey);
    }

    public function resolveAudioRenditionPath(string $trackKey, string $fileName): string
    {
        return $this->buildPath(self::AUDIO_RENDITION_DIRECTORY, $trackKey, $fileName);
    }

    // --- Subtitle Paths ---

    public function resolveSubtitleDirectory(Uuid $videoId, string $language): string
    {
        return $this->videoPath($videoId, null, 'subtitles', $language);
    }

    public function resolveSubtitleSegmentPath(Uuid $videoId, string $language, string $segmentName): string
    {
        self::assertComponent($segmentName);
        return $this->videoPath($videoId, null, 'subtitles', $language, $segmentName . '.vtt');
    }

    public function resolvePath(string $path): string
    {
        if (!str_starts_with($path, '/') || str_contains($path, "\0")
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path) === 1) {
            throw new InvalidArgumentException('Transcode paths must be absolute and contain no traversal components.');
        }
        StoragePathBoundary::resolve($this->basePath, $path);
        $this->assertGenerationPath($path);
        if ($this->generation !== null) {
            $scope = rtrim($this->basePath, '/') . '/' . $this->videoIdentity . '/' . $this->tierIdentity . '/job-' . $this->jobIdentity . '/generation-' . $this->generation;
            StoragePathBoundary::resolve($scope, $path);
        }

        // Keep the configured root spelling: deletion walks beneath that root
        // without following links, including when the configured root is an alias.
        return $path;
    }

    public function assertGenerationPath(string $path): void
    {
        if ($this->generation === null) {
            return;
        }
        $scope = rtrim($this->basePath, '/') . '/' . $this->videoIdentity . '/' . $this->tierIdentity . '/job-' . $this->jobIdentity . '/generation-' . $this->generation;
        if ($path !== $scope && !str_starts_with($path, $scope . '/')) {
            throw new InvalidArgumentException('Path belongs to another execution generation.');
        }
    }

    private function videoPath(Uuid $videoId, QualityTier|string|null $tier, string ...$components): string
    {
        $tierName = is_string($tier) ? $tier : $tier?->name;
        if ($this->generation !== null) {
            if ($videoId->toString() !== $this->videoIdentity || ($tierName !== null && $tierName !== $this->tierIdentity)) {
                throw new InvalidArgumentException('Output identity does not match the execution generation.');
            }
            return $this->buildPath($videoId->toString(), $this->tierIdentity ?? '', 'job-' . $this->jobIdentity, 'generation-' . $this->generation, ...$components);
        }
        return $tierName === null
            ? $this->buildPath($videoId->toString(), ...$components)
            : $this->buildPath($videoId->toString(), $tierName, ...$components);
    }

    private function buildPath(string ...$components): string
    {
        foreach ($components as $component) {
            self::assertComponent($component);
        }
        return $this->resolvePath(rtrim($this->basePath, '/') . '/' . implode('/', $components));
    }

    private static function assertComponent(string $component): void
    {
        if ($component === '' || $component === '.' || $component === '..'
            || strpbrk($component, "/\\\0") !== false) {
            throw new InvalidArgumentException('Transcode path components must be nonempty names without separators or null bytes.');
        }
    }
}

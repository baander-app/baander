<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Query;

use App\Activity\Application\DTO\ViewingState;
use App\Activity\Application\Port\ViewingStatePortInterface;
use App\Catalog\Application\Port\MemberVideoCatalogReadInterface;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;

/**
 * @phpstan-import-type FileLink from VideoWorkAvailability
 * @phpstan-import-type Version from MemberVideoCatalogReadInterface
 * @phpstan-import-type VersionSource from MemberVideoCatalogReadInterface
 * @phpstan-import-type Extra from MemberVideoCatalogReadInterface
 * @phpstan-import-type DiscExtra from MemberVideoCatalogReadInterface
 * @phpstan-import-type TitleViewing from MemberVideoCatalogReadInterface
 */
final readonly class VideoViewingProjection
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private ViewingStatePortInterface $viewing,
        private DeploymentProfile $deployment,
    ) {}

    /**
     * @param list<string> $episodeIds
     * @param list<string> $movieIds
     * @param array<string, list<FileLink>> $files
     */
    public function state(?Uuid $memberId, array $episodeIds, array $movieIds, array $files): ViewingState
    {
        if ($memberId === null || ($episodeIds === [] && $movieIds === [] && $files === [])) {
            return new ViewingState([], [], []);
        }
        $videos = [];
        foreach ($files as $links) {
            foreach ($links as $link) {
                $videos[$link['video_id']] = Uuid::fromString($link['video_id']);
            }
        }
        $chunks = array_chunk(array_values($videos), self::BATCH_SIZE);
        $state = $this->viewing->forMember(
            $memberId,
            array_map(Uuid::fromString(...), $episodeIds),
            array_map(Uuid::fromString(...), $movieIds),
            $chunks[0] ?? [],
        );
        $resumes = $state->resumes;
        foreach (array_slice($chunks, 1) as $chunk) {
            $resumes += $this->viewing->forMember($memberId, videoIds: $chunk)->resumes;
        }

        return new ViewingState($state->watchedEpisodeIds, $state->watchedMovieIds, $resumes);
    }

    /**
     * The default version is the most recently played one this server can play, or the first
     * playable one; only a title without a playable version defaults to one it cannot play.
     *
     * @param list<FileLink> $links
     * @return TitleViewing
     */
    public function title(array $links, ViewingState $state, bool $watched): array
    {
        $versions = [];
        $latest = null;
        $default = null;
        foreach ($links as $link) {
            if ($link['extra_kind'] !== null) {
                continue;
            }
            $stateForVideo = $state->resumes[$link['video_id']] ?? null;
            $version = $this->file($link, $state);
            $versions[] = $version;
            $playedAt = $stateForVideo?->lastPlayedAt;
            if ($default === null || self::precedes($version, $playedAt, $default, $latest)) {
                $default = $version;
                $latest = $playedAt;
            }
        }

        $progress = null;
        if ($default !== null && $default['positionSeconds'] !== null && $default['duration'] > 0) {
            $fraction = $default['positionSeconds'] / $default['duration'];
            if ($fraction >= 0.02 && $fraction <= 0.9) {
                $progress = $fraction;
            }
        }

        return [
            'watched' => $watched,
            'progress' => $progress,
            'defaultVideoPublicId' => $default['publicId'] ?? null,
            'videos' => $versions,
        ];
    }

    /**
     * File extras keep their placement order and come first; disc titles follow by disc and title
     * number. A disc title is left out where this server cannot play it, as the disc's version
     * explains in place of its Play action.
     *
     * @param list<FileLink> $links
     * @return list<Extra>
     */
    public function extras(array $links, ViewingState $state): array
    {
        $extras = [];
        foreach ($links as $link) {
            if ($link['extra_kind'] === null) {
                continue;
            }
            $file = $this->file($link, $state);
            if ($file['source']['playable']) {
                $extras[] = $file + [
                    'placementPublicId' => $link['placement_public_id'],
                    'videoPublicId' => $link['public_id'],
                    'kind' => $link['extra_kind'],
                    'disc' => self::disc($link),
                ];
            }
        }
        $order = static fn (array $extra): array => $extra['disc'] === null ? [0, '', 0] : [1, $extra['disc']['name'], $extra['disc']['title']];
        usort($extras, static fn (array $a, array $b): int => $order($a) <=> $order($b));

        return $extras;
    }

    /**
     * @param FileLink $link
     * @return DiscExtra|null
     */
    private static function disc(array $link): ?array
    {
        if ($link['disc_title_key'] === null) {
            return null;
        }
        $title = DiscTitle::fromKey($link['disc_title_key']);

        return ['name' => self::discName($link['relative_path']), 'format' => $title->format->value, 'title' => $title->number];
    }

    /**
     * The name of a disc backup: an ISO image's file name without its extension, or the folder that
     * holds a `VIDEO_TS` or `BDMV` folder.
     */
    private static function discName(string $relativePath): string
    {
        $parts = explode('/', $relativePath);
        $last = array_pop($parts);
        $holder = in_array($last, ['VIDEO_TS', 'BDMV'], true) ? array_pop($parts) : null;

        return $holder ?? (string) preg_replace('/\.iso$/i', '', $last);
    }

    /**
     * @param FileLink $link
     * @return Version
     */
    private function file(array $link, ViewingState $state): array
    {
        $resume = $state->resumes[$link['video_id']] ?? null;

        return [
            'publicId' => $link['public_id'],
            'width' => $link['width'],
            'height' => $link['height'],
            'duration' => $link['duration'],
            'videoBitrate' => $link['video_bitrate'],
            'positionSeconds' => $resume?->positionSeconds,
            'lastPlayedAt' => $resume?->lastPlayedAt?->format(\DateTimeInterface::ATOM),
            'source' => $this->source($link),
        ];
    }

    /**
     * @param Version $candidate
     * @param Version $default
     */
    private static function precedes(array $candidate, ?\DateTimeImmutable $playedAt, array $default, ?\DateTimeImmutable $latest): bool
    {
        if ($candidate['source']['playable'] !== $default['source']['playable']) {
            return $candidate['source']['playable'];
        }

        return $playedAt !== null && ($latest === null || $playedAt > $latest);
    }

    /**
     * A disc title plays encoded, or a Blu-ray title as a copy whose audio is converted on a video
     * slot, and a menu session encodes too, so a server that encodes no video, being a remux
     * deployment or one without video slots, plays no disc title and opens no disc menu.
     *
     * @param FileLink $link
     * @return VersionSource
     */
    private function source(array $link): array
    {
        if ($link['disc_title_key'] === null) {
            return ['kind' => 'file', 'format' => null, 'name' => null, 'menu' => false, 'playable' => true, 'unavailableReason' => null];
        }
        $encodesVideo = !$this->deployment->isRemux() && $this->deployment->videoEncoderSlots > 0;

        return [
            'kind' => 'disc',
            'format' => DiscTitle::fromKey($link['disc_title_key'])->format->value,
            'name' => self::discName($link['relative_path']),
            'menu' => $encodesVideo,
            'playable' => $encodesVideo,
            'unavailableReason' => $encodesVideo ? null : 'disc_title_requires_encoding',
        ];
    }
}

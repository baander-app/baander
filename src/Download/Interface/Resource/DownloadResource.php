<?php

declare(strict_types=1);

namespace App\Download\Interface\Resource;

use App\Download\Application\DTO\DownloadView;
use App\Download\Application\DTO\RequestedRate;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use DateTimeImmutable;
use DateTimeInterface;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'One of the member\'s offline downloads as the server holds it. A conversion is `queued` until a media worker takes it: `reason` `slot` while it waits for a download slot, `storage` while the download storage limit or the server\'s free space cannot hold its reservation yet. It is `preparing` through its `stage`s, `paused` while live playback (`live_playback`) or an estimate (`estimate`) holds its slot, and `ready` once its file is on the server. An Original is the source file itself: it takes no slot and is `preparing` at stage `checksum` until it is `ready`. A device\'s confirmed fetch makes a download `fetched`, and the server removes the file after a grace period, which makes it `expired`. A download ends `failed` or `cancelled` with a `reason`, or `released` when its member can no longer fetch it.',
    type: 'object',
    properties: [
        'id' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'video' => new OA\Schema(description: 'The public ID of the video the download is made from; null once the video is deleted, after which the transfer refuses and the purge releases a prepared file. A file already on a device stays there.', type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN, nullable: true),
        'title' => new OA\Schema(
            description: 'What the video plays as in the libraries the member may read now; null when nothing there does',
            type: 'object',
            properties: [
                'name' => new OA\Schema(description: 'The movie\'s title, the episode\'s name, or an extra\'s kind or disc title number, after its movie\'s title if it has one', type: 'string'),
                'kind' => new OA\Schema(type: 'string', enum: DownloadResource::TITLE_KINDS),
                'id' => new OA\Schema(description: 'The public ID of the movie, the episode or the extra\'s video placement, which the progress route takes as `titleId`', type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
                'year' => new OA\Schema(description: 'The movie\'s year or the year the episode aired', type: 'integer', nullable: true),
                'series' => new OA\Schema(description: 'The series an episode or an extra belongs to', type: 'string', nullable: true),
                'seasonNumber' => new OA\Schema(type: 'integer', nullable: true),
                'episodeNumber' => new OA\Schema(type: 'integer', nullable: true),
            ],
            required: ['name', 'kind', 'id', 'year', 'series', 'seasonNumber', 'episodeNumber'],
            nullable: true,
        ),
        'fileName' => new OA\Schema(description: 'The name the transfer gives the file, with its extension; null when `title` is', type: 'string', nullable: true),
        'device' => new OA\Schema(description: 'The public ID of the member\'s device the download is for', type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'state' => new OA\Schema(type: 'string', enum: DownloadResource::STATES),
        'stage' => new OA\Schema(description: 'The step a preparing or paused download is at, or was at when it failed', type: 'string', enum: DownloadResource::STAGES, nullable: true),
        'reason' => new OA\Schema(
            description: 'What a queued download waits for, what took a paused one\'s slot, why one failed, or who cancelled it',
            type: 'string',
            enum: DownloadResource::REASONS,
            nullable: true,
        ),
        'progressPercent' => new OA\Schema(description: 'The progress of the stage', type: 'integer', maximum: 100, minimum: 0),
        'queuePosition' => new OA\Schema(
            description: 'How many downloads a media worker takes before this waiting one, itself included, counting every member\'s: paused downloads first, then queued ones, each oldest first. A download waiting for storage counts the downloads waiting for storage. It changes as other downloads move, so a client reads the download again while it waits.',
            type: 'integer',
            minimum: 1,
            nullable: true,
        ),
        'selection' => new OA\Schema(
            description: 'What the download was asked to be',
            type: 'object',
            properties: [
                'original' => new OA\Schema(type: 'boolean'),
                'resolution' => new OA\Schema(type: 'string', nullable: true),
                'videoCodec' => new OA\Schema(type: 'string', nullable: true),
                'rateMode' => new OA\Schema(type: 'string', enum: RequestedRate::MODES, nullable: true),
                'rateValue' => new OA\Schema(type: 'integer', format: 'int64', nullable: true),
                'audioStreams' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'integer')),
                'subtitles' => new OA\Schema(description: 'The keys of the subtitle tracks the file carries as soft tracks', type: 'array', items: new OA\Schema(type: 'string')),
                'burnInSubtitle' => new OA\Schema(description: 'The key of the subtitle track drawn into the picture', type: 'string', nullable: true),
                'keepHdr' => new OA\Schema(type: 'boolean'),
            ],
            required: ['original', 'resolution', 'videoCodec', 'rateMode', 'rateValue', 'audioStreams', 'subtitles', 'burnInSubtitle', 'keepHdr'],
        ),
        'estimate' => new OA\Schema(
            description: 'The measured estimate of a quality level: one measured for its samples within 30 days when the download was created, or its own samples\' once they ran',
            type: 'object',
            properties: [
                'estimatedBytes' => new OA\Schema(type: 'integer', format: 'int64'),
                'model' => new OA\Schema(description: 'The VMAF model that scored the samples', type: 'string'),
                'meanScore' => new OA\Schema(type: 'number', format: 'float', maximum: 100, minimum: 0),
                'lowScore' => new OA\Schema(description: 'The 5th percentile of the scored frames', type: 'number', format: 'float', maximum: 100, minimum: 0),
                'samples' => new OA\Schema(type: 'integer'),
                'basis' => new OA\Schema(type: 'string', enum: DownloadEstimateResource::BASES),
            ],
            required: ['estimatedBytes', 'model', 'meanScore', 'lowScore', 'samples', 'basis'],
            nullable: true,
        ),
        'fileBytes' => new OA\Schema(description: 'The prepared file\'s size', type: 'integer', format: 'int64', nullable: true),
        'sha256' => new OA\Schema(description: 'The prepared file\'s SHA-256 in lowercase hex', type: 'string', nullable: true),
        'transferUrl' => new OA\Schema(
            description: 'Where the session that read the download fetches its file, as a path on this server, while the download is `ready` or `fetched`. It needs no authorization header, supports byte ranges and does not expire by time: it works for as long as the file stays and the session that read it lives, so a background transfer can resume it. A session that ended, such as by a logout, a credential change or the revocation of its client, gets `403`; reading the download again gives a working URL. Null in other states and for a request not made with a sign-in session\'s access token.',
            type: 'string',
            nullable: true,
        ),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'queuedAt' => new OA\Schema(description: 'When the download joined the queue last; a retry joins it again', type: 'string', format: 'date-time'),
        'readyAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true),
        'fetchedAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true),
        'purgeAfter' => new OA\Schema(description: 'When the server removes the file', type: 'string', format: 'date-time', nullable: true),
    ],
    required: ['id', 'video', 'title', 'fileName', 'device', 'state', 'stage', 'reason', 'progressPercent', 'queuePosition', 'selection', 'estimate', 'fileBytes', 'sha256', 'transferUrl', 'createdAt', 'queuedAt', 'readyAt', 'fetchedAt', 'purgeAfter'],
    component: 'DownloadResource',
)]
final class DownloadResource extends AbstractResource
{
    public const array STATES = ['queued', 'preparing', 'paused', 'ready', 'fetched', 'expired', 'failed', 'cancelled', 'released'];

    public const array STAGES = ['sampling', 'audio', 'video', 'finishing', 'checksum'];

    public const array TITLE_KINDS = ['movie', 'episode', 'extra'];

    public const array REASONS = [
        'slot',
        'storage',
        'live_playback',
        'estimate',
        'source_unavailable',
        'source_changed',
        'encoder_unavailable',
        'server_storage_full',
        'encode_failed',
        'run_time_exceeded',
        'target_exceeded',
        'member',
        'permission_revoked',
        'access_revoked',
        'account_departed',
        'admin',
    ];

    /** @return array<string, mixed> */
    public static function from(mixed $source): array
    {
        if (!$source instanceof DownloadView) {
            throw new \InvalidArgumentException('Expected a DownloadView.');
        }
        $state = $source->download->getState();
        $selection = $state->selection;
        $estimate = $state->estimate;

        return [
            'id' => $state->publicId->toString(),
            'video' => $source->video?->toString(),
            'title' => self::title($source),
            'fileName' => $source->fileName,
            'device' => $state->devicePublicId->toString(),
            'state' => $state->state->value,
            'stage' => $state->stage?->value,
            'reason' => $state->reason?->value,
            'progressPercent' => $state->progressPercent,
            'queuePosition' => $source->queuePosition,
            'selection' => [
                'original' => $selection->original,
                'resolution' => $selection->resolution,
                'videoCodec' => $selection->videoCodec,
                'rateMode' => $selection->rateMode?->value,
                'rateValue' => $selection->rateValue,
                'audioStreams' => $selection->audioStreams,
                'subtitles' => $selection->subtitles,
                'burnInSubtitle' => $selection->burnInSubtitle,
                'keepHdr' => $selection->keepHdr,
            ],
            'estimate' => $estimate === null ? null : [
                'estimatedBytes' => $estimate->estimatedBytes,
                'model' => $estimate->model,
                'meanScore' => $estimate->meanScore,
                'lowScore' => $estimate->lowScore,
                'samples' => $estimate->samples,
                'basis' => $estimate->basis->value,
            ],
            'fileBytes' => $state->fileBytes,
            'sha256' => $state->sha256,
            'transferUrl' => $source->transferUrl,
            'createdAt' => self::instant($state->createdAt),
            'queuedAt' => self::instant($state->queuedAt),
            'readyAt' => self::instant($state->readyAt),
            'fetchedAt' => self::instant($state->fetchedAt),
            'purgeAfter' => self::instant($state->purgeAfter),
        ];
    }

    /** @return ?array{name: string, kind: string, id: string, year: ?int, series: ?string, seasonNumber: ?int, episodeNumber: ?int} */
    private static function title(DownloadView $source): ?array
    {
        $title = $source->title;

        return $title === null ? null : [
            'name' => $title->title,
            'kind' => $title->kind->value,
            'id' => $title->id->toString(),
            'year' => $title->year,
            'series' => $title->series,
            'seasonNumber' => $title->seasonNumber,
            'episodeNumber' => $title->episodeNumber,
        ];
    }

    private static function instant(?DateTimeImmutable $instant): ?string
    {
        return $instant?->format(DateTimeInterface::ATOM);
    }
}

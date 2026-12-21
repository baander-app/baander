<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Controller;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Transcode\Application\DTO\RequestedQuality;
use App\Transcode\Application\DTO\TranscodeRenditionSet;
use App\Transcode\Application\Port\PlaybackPortInterface;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use App\Transcode\Application\Port\TranscodePublicViewInterface;
use App\Transcode\Application\Port\TranscodeStreamingPortInterface;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Stream', description: 'HLS streaming endpoints')]
#[Route('/api/stream', name: 'stream_signing_')]
#[IsGranted('ROLE_USER')]
final class StreamSigningController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly StreamAuthPortInterface $streamAuth,
        private readonly PlaybackPortInterface $playback,
        private readonly TranscodePublicViewInterface $publicView,
        private readonly TranscodeStreamingPortInterface $streaming,
    ) {}

    #[OA\Operation\Post(
        path: '/api/stream/sign',
        summary: 'Generate a signed URL for a stream resource',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        'path' => new OA\Schema(type: 'string', example: '/api/transcode/0123456789abABCD_-xyz/master.m3u8'),
                        'expiresInSeconds' => new OA\Schema(type: 'integer', example: 86400),
                        'refresh' => new OA\Schema(
                            description: 'Read current playback state without creating another admission',
                            type: 'boolean',
                        ),
                        'audioStreamIndex' => new OA\Schema(
                            description: 'Absolute source audio stream index; null selects the source default',
                            type: 'integer',
                            nullable: true,
                            minimum: 0,
                        ),
                        'audioOffsetMs' => new OA\Schema(
                            description: 'Source audio correction in milliseconds; positive plays later',
                            type: 'integer',
                            minimum: -10000,
                            maximum: 10000,
                            default: 0,
                        ),
                        'subtitleOffsetMs' => new OA\Schema(type: 'integer', minimum: -10000, maximum: 10000, default: 0),
                        'selectedSubtitleRevision' => new OA\Schema(type: 'string', nullable: true, maxLength: 128),
                        'selectedSubtitleKey' => new OA\Schema(type: 'string', nullable: true),
                        'qualityTier' => new OA\Schema(
                            description: 'A manual quality: `source` encodes the source\'s own frame, a tier name that tier; null starts the Auto ladder.',
                            type: 'string',
                            nullable: true,
                            enum: RequestedQuality::CHOICES,
                        ),
                        'position' => new OA\Schema(
                            description: 'The source cursor a start begins at, in seconds; defaults to zero',
                            type: 'number',
                            minimum: 0,
                            default: 0,
                        ),
                        'status' => new OA\Schema(
                            description: 'Whether a start begins playing or paused at its cursor; defaults to running',
                            type: 'string',
                            enum: ['running', 'paused'],
                            default: 'running',
                        ),
                        'requestId' => new OA\Schema(
                            description: 'Stable playback client session identifier, retained across reloads and reconnects',
                            type: 'string',
                            format: 'uuid',
                        ),
                        'jobIds' => new OA\Schema(
                            description: 'Exact admitted jobs; required for refresh and omitted for new admission',
                            type: 'array',
                            items: new OA\Schema(type: 'string'),
                            minItems: 1,
                            maxItems: 3,
                            uniqueItems: true,
                        ),
                        'attachedSet' => new OA\Schema(
                            description: 'Rendition set the player has attached, as returned in renditionSet; refresh only. A rendition named here stays in the signed set on a smaller published lead than one that still has to join',
                            type: 'string',
                            example: '0123456789abABCD_-xyz.3',
                        ),
                        'party' => new OA\Schema(
                            description: 'Public ID of the party this playback follows; omit it outside a party. A start needs the party\'s playback grant: the caller is a live member of the active party who is not barred from it, and the video is its current item or waits in its queue. It takes one of the party\'s transcode slots and plays even from libraries the caller cannot see. A refresh consults the grant only once the caller\'s own libraries refuse the video',
                            type: 'string',
                            nullable: true,
                            minLength: PublicId::LENGTH,
                            maxLength: PublicId::LENGTH,
                            pattern: PublicId::SCHEMA_PATTERN,
                        ),
                    ],
                    required: ['path', 'requestId'],
                ),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Signed URL generated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'jobIds' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(type: 'string'),
                            ),
                            'requestId' => new OA\Schema(type: 'string', format: 'uuid'),
                            'url' => new OA\Schema(type: 'string', nullable: true),
                            'sig' => new OA\Schema(type: 'string'),
                            'exp' => new OA\Schema(type: 'integer'),
                            'generation' => new OA\Schema(type: 'integer'),
                            'jobId' => new OA\Schema(type: 'string'),
                            'sessionId' => new OA\Schema(type: 'string', nullable: true),
                            'revision' => new OA\Schema(type: 'integer'),
                            'ready' => new OA\Schema(type: 'boolean'),
                            'position' => new OA\Schema(type: 'number'),
                            'status' => new OA\Schema(type: 'string'),
                            'startTime' => new OA\Schema(type: 'number', nullable: true),
                            'duration' => new OA\Schema(type: 'number', nullable: true),
                            'renditionSet' => new OA\Schema(type: 'string'),
                            'preparationStage' => new OA\Schema(
                                description: 'What the media of the returned generation waits for while `ready` is false: a free video slot, the start of its production, or production that does not cover the position yet. Null once ready and after the execution has ended; `preparing_subtitles` appears only on a 503 answer',
                                type: 'string',
                                nullable: true,
                                enum: ['awaiting_video_slot', 'starting', 'producing', 'preparing_subtitles'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(response: '400', description: 'Invalid request'),
            new OA\Response(response: '403', description: 'The caller may not play the video: their own libraries do not show it and no party the request names grants it'),
            new OA\Response(
                response: '409',
                description: 'Playback cannot start: the video file no longer resolves inside one of its libraries, the account already holds as many transcode sessions as the server allows and too few have been silent for two minutes to give way (`error.details.reason` is `transcode_session_limit` and `error.details.limit` the limit), or every transcode slot of the named party is taken by other members\' playbacks (`error.details.reason` is `party_no_stream_free`)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '410',
                description: 'A refresh named only sessions that have ended. Sessions that expired may be started again; failed or cancelled ones may not',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'error' => new OA\Schema(type: 'string'),
                            'reason' => new OA\Schema(
                                type: 'string',
                                enum: ['expired', 'failed', 'cancelled'],
                            ),
                        ],
                        required: ['error', 'reason'],
                    ),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'The named quality is not available for this video: a tier the source does not fit, a tier the quality policy does not qualify or whose frame the worker\'s encoder does not take, or a `source` quality that cannot be encoded. The refusal holds until the video, the policy or the worker\'s encoder changes, so a retry gets the same answer (`error.details.reason` is `requested_quality_unavailable` and `error.details.qualityTier` is the canonical quality name)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '503',
                description: 'Transcode startup is temporarily unavailable. When the startup deadline passed with every video slot occupied, `error.details.preparationStage` is `awaiting_video_slot`. While a selected subtitle is being prepared, `error.details.reason` is `subtitle_preparation_pending` and `error.details.preparationStage` is `preparing_subtitles`',
                headers: [
                    new OA\Header(
                        header: 'Retry-After',
                        schema: new OA\Schema(type: 'integer', example: 2),
                    ),
                ],
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/sign', name: 'sign', methods: ['POST'])]
    public function sign(Request $request): JsonResponse
    {
        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->errorResponse('Expected a JSON object.', 400);
        }
        $subtitleOffsetMs = $data['subtitleOffsetMs'] ?? 0;
        if (!is_int($subtitleOffsetMs) || $subtitleOffsetMs < -10000 || $subtitleOffsetMs > 10000) {
            return $this->errorResponse('Invalid subtitle offset.', 400);
        }
        $selectedSubtitleRevision = $data['selectedSubtitleRevision'] ?? null;
        if ($selectedSubtitleRevision !== null && (!is_string($selectedSubtitleRevision) || $selectedSubtitleRevision === '' || strlen($selectedSubtitleRevision) > 128)) {
            return $this->errorResponse('Invalid subtitle revision.', 400);
        }
        $selectedSubtitleKey = $data['selectedSubtitleKey'] ?? null;
        if ($selectedSubtitleKey !== null && (!is_string($selectedSubtitleKey) || preg_match('/^(?:s[0-9]+|x[a-f0-9]+)$/D', $selectedSubtitleKey) !== 1)) {
            return $this->errorResponse('Invalid selected subtitle key.', 400);
        }
        $position = array_key_exists('position', $data) ? $data['position'] : 0;
        if ((!is_int($position) && !is_float($position)) || !is_finite((float) $position) || $position < 0) {
            return $this->errorResponse('Invalid playback start position.', 400);
        }
        $status = array_key_exists('status', $data) ? $data['status'] : 'running';
        if (!is_string($status) || !in_array($status, ['running', 'paused'], true)) {
            return $this->errorResponse('Invalid playback start status.', 400);
        }
        $audioStreamIndex = $data['audioStreamIndex'] ?? null;
        $audioOffsetMs = array_key_exists('audioOffsetMs', $data) ? $data['audioOffsetMs'] : 0;
        if (
            ($audioStreamIndex !== null && (!is_int($audioStreamIndex) || $audioStreamIndex < 0))
            || !is_int($audioOffsetMs) || $audioOffsetMs < -10000 || $audioOffsetMs > 10000
        ) {
            return $this->errorResponse('Invalid source audio selection.', 400);
        }
        try {
            $requestedQuality = $data['qualityTier'] ?? null;
            if ($requestedQuality !== null && !is_string($requestedQuality)) {
                throw new \InvalidArgumentException('Quality tier must be a string.');
            }
            $qualityTier = $requestedQuality === null ? null : RequestedQuality::fromString($requestedQuality)->id;
        } catch (\InvalidArgumentException $error) {
            return $this->errorResponse($error->getMessage(), 400);
        }
        $path = $data['path'] ?? null;
        $requestId = $data['requestId'] ?? null;
        $jobIdentifiers = array_key_exists('jobIds', $data) ? $data['jobIds'] : [];
        $refresh = array_key_exists('refresh', $data) ? $data['refresh'] : false;
        $expiresInSeconds = array_key_exists('expiresInSeconds', $data) ? $data['expiresInSeconds'] : 86400;
        $attachedSet = $data['attachedSet'] ?? null;
        $partyIdentifier = $data['party'] ?? null;
        if (
            !is_string($path) || !preg_match(
                '~^/api/transcode/(' . PublicId::PATTERN . ')/(?:master\.m3u8|manifest\.mpd)$~D',
                $path,
                $matches,
            )
            || !is_string($requestId) || !is_bool($refresh) || !is_int($expiresInSeconds) || $expiresInSeconds < 1 || $expiresInSeconds > 86400
            || !is_array($jobIdentifiers) || !array_is_list($jobIdentifiers) || count($jobIdentifiers) > 3
            || ($refresh && $jobIdentifiers === []) || (!$refresh && $jobIdentifiers !== [])
        ) {
            return $this->errorResponse(
                'Expected a video manifest path, a client session UUID, a lifetime from 1 to 86400 seconds, and exact job IDs when refreshing.',
                400,
            );
        }
        if ($attachedSet !== null && (!is_string($attachedSet) || !$refresh)) {
            return $this->errorResponse('An attached rendition set is a string and belongs to a refresh.', 400);
        }
        try {
            $attached = $attachedSet === null ? [] : TranscodeRenditionSet::parse($attachedSet);
        } catch (\InvalidArgumentException) {
            return $this->errorResponse('Invalid attached rendition set.', 400);
        }
        try {
            $requestId = Uuid::fromString($requestId)->toString();
            $jobIds = array_map(static function (mixed $id): PublicId {
                if (!is_string($id)) {
                    throw new \InvalidArgumentException('Job identifiers must be strings.');
                }
                return PublicId::fromString($id);
            }, $jobIdentifiers);
            if (array_unique($jobIdentifiers) |> count(...) !== count($jobIdentifiers)) {
                throw new \InvalidArgumentException('Job identifiers must be unique.');
            }
            $video = $this->publicView->videoId(PublicId::fromString($matches[1]))
                ?? throw new NotFoundHttpException('Video not found.');
            $videoId = $video;
            $party = $partyIdentifier === null ? null : PublicId::fromString(is_string($partyIdentifier) ? $partyIdentifier : '');
        } catch (\InvalidArgumentException) {
            return $this->errorResponse('Invalid video, client session or party identifier.', 400);
        }
        if ($refresh) {
            $this->playback->assertAccess($videoId, $party);
            $sessions = $this->playback->findSessions($videoId, $requestId, $jobIds);
            if ($sessions === []) {
                // Not a retryable outage: the client holds none of these sessions any more.
                return new JsonResponse([
                    'error' => 'The playback sessions have ended.',
                    'reason' => $this->playback->endReason($videoId, $requestId, $jobIds)->value,
                ], 410, ['Cache-Control' => 'no-store']);
            }
        } else {
            $sessions = $this->playback->start(
                $videoId,
                $requestId,
                $audioStreamIndex,
                $audioOffsetMs,
                $qualityTier,
                $selectedSubtitleKey,
                $subtitleOffsetMs,
                $selectedSubtitleRevision,
                $party,
                (float) $position,
                $status,
            );
        }
        if ($sessions === []) {
            return new JsonResponse(['error' => 'Owned media execution is unavailable'], 503, ['Retry-After' => '2']);
        }
        if ($refresh) {
            $this->playback->touchSessions(
                array_values($sessions),
                PlaybackPortInterface::REFRESH_SIGN_OF_LIFE_SECONDS,
            );
        } else {
            $this->playback->touchSessions(array_values($sessions));
        }
        // The attached set is the client's word; it counts only for jobs its own sessions hold.
        $attached = array_filter(
            $attached,
            static fn(array $pair): bool => isset($sessions[$pair['jobId']]),
        ) |> array_values(...);
        $state = $this->streaming->getPlaybackState($videoId, array_keys($sessions), $attached);
        if ($state === null || !isset($sessions[$state['jobId']])) {
            return new JsonResponse(['error' => 'Media execution is unavailable'], 503, ['Retry-After' => '2']);
        }
        $state['sessionId'] = $sessions[$state['jobId']]->toString();
        $state['requestId'] = $requestId;
        $state['jobIds'] = array_keys($sessions);
        $result = ['url' => null];
        if ($state['ready']) {
            $path .= '?' . http_build_query(['set' => $state['renditionSet']]);
            $result = $this->streamAuth->signUrl($path, $expiresInSeconds);
        }

        return new JsonResponse($result + $state, headers: ['Cache-Control' => 'no-store']);
    }
}

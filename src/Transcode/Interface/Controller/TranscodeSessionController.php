<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Controller;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Attribute\CliCounterpart;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use App\Transcode\Application\Command\CancelTranscodeSessionCommand;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\Command\PauseTranscodeSessionCommand;
use App\Transcode\Application\Command\ResumeTranscodeSessionCommand;
use App\Transcode\Application\Command\UpdateTranscodePositionCommand;
use App\Transcode\Application\Command\UpdateTranscodeSessionCommand;
use App\Transcode\Application\DTO\RequestedQuality;
use App\Transcode\Application\Port\PlaybackPortInterface;
use App\Transcode\Application\Port\TranscodePublicViewInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Query\TranscodeSessionQueryPort;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\SessionPriority;
use App\Transcode\Interface\Request\CreateTranscodeSessionRequest;
use App\Transcode\Interface\Request\UpdateTranscodeSessionRequest;
use App\Transcode\Interface\Resource\TranscodeSessionResource;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[OA\Tag(name: 'Transcode', description: 'Video transcoding management endpoints')]
#[Route('/api/transcode/sessions', name: 'transcode_session_')]
final class TranscodeSessionController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly Security $security,
        private readonly MessageBusInterface $commandBus,
        private readonly TranscodeSessionPortInterface $sessionPort,
        private readonly PlaybackPortInterface $playback,
        private readonly TranscodePublicViewInterface $publicView,
    ) {
    }

    #[OA\Operation\Post(
        path: '/api/transcode/sessions/',
        summary: 'Create a new transcode session',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        'videoId' => new OA\Schema(
                            type: 'string',
                            minLength: PublicId::LENGTH,
                            maxLength: PublicId::LENGTH,
                            pattern: PublicId::SCHEMA_PATTERN,
                        ),
                        'requestId' => new OA\Schema(
                            description: 'Stable playback client session identifier',
                            type: 'string',
                            format: 'uuid',
                        ),
                        'qualityTier' => new OA\Schema(
                            description: 'A manual quality: `source` encodes the source\'s own frame, a tier name that tier.',
                            type: 'string',
                            enum: RequestedQuality::CHOICES,
                        ),
                        'audioProfile' => new OA\Schema(
                            type: 'string',
                            enum: [
                                'mobile_mono',
                                'mobile_stereo',
                                'streaming_stereo',
                                'streaming_5.1',
                                'broadcast_stereo',
                                'broadcast_5.1',
                                'hifi_stereo',
                                'opus_stereo',
                            ],
                        ),
                        'priority' => new OA\Schema(
                            type: 'string',
                            enum: ['critical', 'high', 'normal', 'low', 'bulk'],
                        ),
                        'party' => new OA\Schema(
                            description: 'Public ID of the party this playback follows; omit it outside a party. The start then needs the party\'s playback grant: the caller is a live member of the active party who is not barred from it, and the video is its current item or waits in its queue. It takes one of the party\'s transcode slots and plays even from libraries the caller cannot see',
                            type: 'string',
                            nullable: true,
                            minLength: PublicId::LENGTH,
                            maxLength: PublicId::LENGTH,
                            pattern: PublicId::SCHEMA_PATTERN,
                        ),
                    ],
                    required: ['videoId', 'requestId'],
                ),
            ),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'Created',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: TranscodeSessionResource::class),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The caller may not play the video: their own libraries do not show it, or the named party grants it no playback',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'Playback cannot start: the video file no longer resolves inside one of its libraries, the account already holds as many transcode sessions as the server allows and too few have been silent for two minutes to give way (`error.details.reason` is `transcode_session_limit` and `error.details.limit` the limit), or every transcode slot of the named party is taken by other members\' playbacks (`error.details.reason` is `party_no_stream_free`)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error, or a quality the video cannot get (`error.details.reason` is `requested_quality_unavailable` and `error.details.qualityTier` the quality): a tier the source does not fit or the quality policy does not qualify, or `source` for a frame that is unknown, whose reference tier the policy does not qualify, or that the worker\'s encoder does not take; the lowest tier serves a source shorter than every tier',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(oneOf: [new OA\Schema(ref: ValidationError::class), new OA\Schema(ref: ApiError::class)]),
                ),
            ),
            new OA\Response(
                response: '503',
                description: 'Transcode startup is temporarily unavailable. When the startup deadline passed with every video slot occupied, `error.details.preparationStage` is `awaiting_video_slot`',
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
    #[Route('/', name: 'create', methods: ['POST'])]
    public function create(#[MapRequestPayload] CreateTranscodeSessionRequest $payload): JsonResponse
    {
        $user = $this->security->getUser();
        if ($user === null || !method_exists($user, 'getId')) {
            return $this->unauthorized();
        }

        $video = $this->publicView->videoId(PublicId::fromString($payload->videoId))
            ?? throw new NotFoundHttpException('Video not found.');
        $grant = $payload->party === null ? null : $this->playback->partyGrant($video, PublicId::fromString($payload->party));
        if ($grant === null) {
            $this->playback->assertAccess($video);
        }
        $tier = $this->playback->availableTier($video, $payload->qualityTier);

        $envelope = $this->commandBus->dispatch(new CreateTranscodeSessionCommand(
            userId: Uuid::fromString($user->getId()),
            videoId: $video,
            qualityTier: $tier,
            audioProfile: AudioProfile::fromString($payload->audioProfile),
            priority: SessionPriority::from($payload->priority),
            requestId: Uuid::fromString($payload->requestId)->toString(),
            audioStreamIndex: $payload->audioStreamIndex,
            audioOffsetMs: $payload->audioOffsetMs,
            selectedSubtitleKey: $payload->selectedSubtitleKey,
            subtitleOffsetMs: $payload->subtitleOffsetMs,
            selectedSubtitleRevision: $payload->selectedSubtitleRevision,
            party: $grant,
        ));

        $stamp = $envelope->last(HandledStamp::class);
        $session = $stamp?->getResult();

        return $this->created(TranscodeSessionResource::from($this->publicView->session($session)));
    }

    #[OA\Operation\Get(
        path: '/api/transcode/sessions/',
        summary: 'List active transcode sessions for the authenticated user',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Success',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(
                                    type: 'object',
                                    properties: [
                                        'publicId' => new OA\Schema(type: 'string'),
                                        'status' => new OA\Schema(type: 'string'),
                                    ],
                                ),
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/', name: 'index', methods: ['GET'])]
    #[CliCounterpart('app:transcode:session:list')]
    public function index(): JsonResponse
    {
        $user = $this->security->getUser();
        if ($user === null || !method_exists($user, 'getId')) {
            return $this->unauthorized();
        }

        $sessions = $this->sessionPort->findActiveByUser(Uuid::fromString($user->getId()));

        return $this->successResponse(array_map(
            fn($session) => TranscodeSessionResource::from($this->publicView->session($session)),
            $sessions,
        ));
    }

    #[OA\Operation\Get(
        path: '/api/transcode/sessions/{publicId}',
        summary: 'Get a transcode session by public identifier',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Session public identifier',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Success',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'publicId' => new OA\Schema(type: 'string'),
                                    'status' => new OA\Schema(type: 'string'),
                                    'qualityTier' => new OA\Schema(type: 'string'),
                                ],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'show', methods: ['GET'])]
    public function show(string $publicId): JsonResponse
    {
        $sessionId = $this->requireOwnedSession($publicId);
        $session = $this->sessionPort->findByUuid($sessionId) ?? throw new NotFoundHttpException('Session not found.');

        return $this->successResponse(TranscodeSessionResource::from($this->publicView->session($session)));
    }

    #[OA\Operation\Patch(
        path: '/api/transcode/sessions/{publicId}/pause',
        summary: 'Pause a transcode session',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Session public identifier',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Paused',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'message' => new OA\Schema(type: 'string'),
                                ],
                                required: ['message'],
                            ),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/pause', name: 'pause', methods: ['PATCH'])]
    public function pause(string $publicId): JsonResponse
    {
        $sessionId = $this->requireOwnedSession($publicId);
        $this->commandBus->dispatch(new PauseTranscodeSessionCommand(
            sessionId: $sessionId,
        ));

        return $this->successResponse(['message' => 'Session paused.']);
    }

    #[OA\Operation\Patch(
        path: '/api/transcode/sessions/{publicId}/resume',
        summary: 'Resume a paused transcode session',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Session public identifier',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Resumed',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'message' => new OA\Schema(type: 'string'),
                                ],
                                required: ['message'],
                            ),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/resume', name: 'resume', methods: ['PATCH'])]
    public function resume(string $publicId): JsonResponse
    {
        $sessionId = $this->requireOwnedSession($publicId);
        $this->commandBus->dispatch(new ResumeTranscodeSessionCommand(
            sessionId: $sessionId,
        ));

        return $this->successResponse(['message' => 'Session resumed.']);
    }

    #[OA\Operation\Delete(
        path: '/api/transcode/sessions/{publicId}',
        summary: 'Cancel a transcode session',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Session public identifier',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Cancelled',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'message' => new OA\Schema(type: 'string'),
                                ],
                                required: ['message'],
                            ),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'cancel', methods: ['DELETE'])]
    public function cancel(string $publicId): JsonResponse
    {
        $sessionId = $this->requireOwnedSession($publicId);
        $this->commandBus->dispatch(new CancelTranscodeSessionCommand(
            sessionId: $sessionId,
        ));

        return $this->successResponse(['message' => 'Session cancelled.']);
    }

    #[OA\Operation\Patch(
        path: '/api/transcode/sessions/{publicId}',
        summary: 'Update a transcode session',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Session public identifier',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        'audioProfile' => new OA\Schema(
                            type: 'string',
                            enum: [
                                'mobile_mono',
                                'mobile_stereo',
                                'streaming_stereo',
                                'streaming_5.1',
                                'broadcast_stereo',
                                'broadcast_5.1',
                                'hifi_stereo',
                                'opus_stereo',
                            ],
                        ),
                    ],
                ),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Updated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'status' => new OA\Schema(type: 'string', enum: ['ok']),
                                ],
                                required: ['status'],
                            ),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'update', methods: ['PATCH'])]
    public function update(
        string $publicId,
        #[MapRequestPayload]
        UpdateTranscodeSessionRequest $request,
    ): JsonResponse {
        $sessionId = $this->requireOwnedSession($publicId);
        $session = $this->sessionPort->findByUuid($sessionId) ?? throw new NotFoundHttpException('Session not found.');

        if ($request->audioProfile !== null) {
            $session->updateAudioProfile(AudioProfile::fromString($request->audioProfile));
        }

        $this->sessionPort->save($session);
        return $this->successResponse(['status' => 'ok']);
    }

    #[OA\Operation\Get(
        path: '/api/transcode/sessions/list',
        summary: 'List all transcode sessions for the authenticated user',
        responses: [
            new OA\Response(response: '200', description: 'Success'),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/list', name: 'list', methods: ['GET'], priority: 1)]
    public function listSessions(TranscodeSessionQueryPort $queryPort): JsonResponse
    {
        $user = $this->security->getUser();
        if ($user === null || !method_exists($user, 'getId')) {
            return $this->unauthorized();
        }
        $sessions = $queryPort->findByUser(Uuid::fromString($user->getId()));
        return $this->successResponse(array_map(fn($d) => $d->toArray(), $sessions));
    }

    #[OA\Operation\Post(
        path: '/api/transcode/sessions/{publicId}/position',
        summary: 'Update transcode session playback position',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Session public identifier',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        'position' => new OA\Schema(type: 'number', format: 'float'),
                        'action' => new OA\Schema(
                            type: 'string',
                            enum: ['seek', 'pause', 'resume', 'progress'],
                        ),
                        'generation' => new OA\Schema(
                            description: 'Required for progress; optional for seek to fence native events to the attached generation',
                            type: 'integer',
                            minimum: 1,
                        ),
                        'revision' => new OA\Schema(
                            description: 'Required for progress; desired revision currently attached by the player',
                            type: 'integer',
                            minimum: 1,
                        ),
                        'requestId' => new OA\Schema(
                            description: 'Optional control identity; reuse across retries of the same command',
                            type: 'string',
                            format: 'uuid',
                        ),
                    ],
                ),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Command processed; fences or replay may leave state unchanged. Read current session state separately for execution progress.',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'status' => new OA\Schema(
                                        type: 'string',
                                        enum: ['ok'],
                                    ),
                                    'position' => new OA\Schema(type: 'number'),
                                    'requestId' => new OA\Schema(
                                        description: 'Echoed when supplied in the request',
                                        type: 'string',
                                        format: 'uuid',
                                    ),
                                    'acceptedGeneration' => new OA\Schema(
                                        description: 'Resulting generation of a fresh accepted seek; absent for replayed, stale, terminal or non-seek commands',
                                        type: 'integer',
                                        minimum: 1,
                                    ),
                                ],
                                required: ['status', 'position'],
                            ),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/position', name: 'position', methods: ['POST'])]
    public function updatePosition(
        string $publicId,
        Request $request,
    ): JsonResponse {
        $sessionId = $this->requireOwnedSession($publicId);
        try {
            $payload = $request->toArray();
        } catch (JsonException) {
            return $this->errorResponse('Expected a JSON object.', 400);
        }
        $position = $payload['position'] ?? null;
        $action = $payload['action'] ?? 'seek';
        $generation = $payload['generation'] ?? null;
        $revision = $payload['revision'] ?? null;
        if (
            (!is_int($position) && !is_float($position)) || !is_finite((float) $position) || $position < 0
            || !in_array($action, ['seek', 'pause', 'resume', 'progress'], true)
        ) {
            return $this->errorResponse(
                'Position must be a nonnegative number and action must be seek, pause, resume, or progress.',
                422,
            );
        }
        if ($action === 'seek' && array_key_exists('generation', $payload) && (!is_int($generation) || $generation < 1)) {
            return $this->errorResponse('Seek generation must be a positive integer when provided.', 422);
        }
        if ($action === 'progress' && (!is_int($generation) || $generation < 1 || !is_int($revision) || $revision < 1)) {
            return $this->errorResponse('Progress requires the current positive generation and revision.', 422);
        }
        $requestId = $payload['requestId'] ?? null;
        if (array_key_exists('requestId', $payload)) {
            try {
                if (!is_string($requestId)) {
                    throw new \InvalidArgumentException('Invalid request identity.');
                }
                Uuid::fromString($requestId);
            } catch (\InvalidArgumentException) {
                return $this->errorResponse('Request identity must be a UUID when provided.', 422);
            }
        }
        $position = (float) $position;

        $envelope = $this->commandBus->dispatch(new UpdateTranscodePositionCommand(
            sessionId: $sessionId,
            position: $position,
            action: $action,
            requestId: $requestId,
            expectedGeneration: in_array($action, ['seek', 'progress'], true) ? $generation : null,
            expectedRevision: $action === 'progress' ? $revision : null,
        ));

        $response = ['status' => 'ok', 'position' => $position];
        $acceptedGeneration = $envelope->last(HandledStamp::class)?->getResult();
        if (is_int($acceptedGeneration)) {
            $response['acceptedGeneration'] = $acceptedGeneration;
        }
        if ($requestId !== null) {
            $response['requestId'] = $requestId;
        }

        return $this->successResponse($response);
    }
    private function requireOwnedSession(string $publicId): Uuid
    {
        try {
            $sessionId = PublicId::fromString($publicId);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Session not found.');
        }
        $session = $this->sessionPort->findByPublicId($sessionId);
        if ($session === null) {
            throw new NotFoundHttpException('Session not found.');
        }
        $this->assertSessionOwner($session->getUserId()->toString());

        return $session->getId();
    }

    private function assertSessionOwner(string $ownerId): void
    {
        $user = $this->security->getUser();
        if ($user === null || !method_exists($user, 'getId')) {
            throw new HttpException(401, 'Authentication required.');
        }
        if (!$this->security->isGranted('ROLE_ADMIN') && $ownerId !== $user->getId()) {
            throw new AccessDeniedException('This session belongs to another user.');
        }
    }

}

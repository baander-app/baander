<?php

declare(strict_types=1);

namespace App\Activity\Interface\Controller;

use App\Activity\Application\Command\RecordVideoProgressCommand;
use App\Activity\Application\Command\ReportEpisodeCreditsCommand;
use App\Activity\Application\Command\SetWatchedCommand;
use App\Activity\Application\Command\VideoProgressAction;
use App\Activity\Interface\Request\RecordVideoProgressRequest;
use App\Activity\Interface\Request\ReportEpisodeCreditsRequest;
use App\Activity\Interface\Request\SetWatchedRequest;
use App\Activity\Interface\Resource\VideoProgressResource;
use App\Activity\Interface\Resource\WatchedStateResource;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\DispatchesMessagesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Activity', description: 'User activity tracking endpoints')]
#[Route('/api/activity', name: 'activity_')]
final readonly class WatchedController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;

    public function __construct(private Security $security, private MessageBusInterface $bus) {}

    #[OA\Operation\Post(
        path: '/api/activity/videos/{publicId}/progress',
        summary: 'Report the current member\'s video progress',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                description: 'Video public ID',
                schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: RecordVideoProgressRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Report accepted or ignored',
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: VideoProgressResource::class)])),
            ),
            new OA\Response(
                response: 401,
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 404,
                description: 'Video or title unavailable',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 422,
                description: 'Invalid progress report',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/videos/{publicId}/progress', name: 'video_progress', requirements: ['publicId' => PublicId::PATTERN], methods: ['POST'])]
    public function progress(#[MapRequestPayload] RecordVideoProgressRequest $payload, string $publicId): JsonResponse
    {
        $member = $this->security->getUser();
        if (!$member instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }
        $result = $this->dispatch(new RecordVideoProgressCommand(
            memberId: Uuid::fromString($member->getId()),
            videoPublicId: PublicId::fromString($publicId),
            titleKind: $payload->titleKind,
            titlePublicId: PublicId::fromString($payload->titleId),
            positionSeconds: $payload->positionSeconds,
            action: VideoProgressAction::from($payload->action),
            reportedAt: $payload->reportedTime(),
            sourceGeneration: $payload->sourceGeneration,
        ));

        return new JsonResponse(['data' => VideoProgressResource::from($result)], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[OA\Operation\Post(
        path: '/api/activity/videos/{publicId}/credits',
        summary: 'Report that the current member, watching together with the one who plays the episode, reached its credits',
        description: 'Marks the episode watched for the member, clears its resume position, starts the member\'s own next episode at its saved position and completes the series through the episode, as the advance at the credits does for the one who plays it. A member in a party that plays the episode or the next one is left to the party.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Video public ID',
                required: true,
                schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: ReportEpisodeCreditsRequest::class)),
        ),
        responses: [
            new OA\Response(response: 204, description: 'Credits recorded'),
            new OA\Response(
                response: 401,
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 404,
                description: 'Video or episode unavailable to the member',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 409,
                description: 'The position precedes the credits, the episode has no known credits, or the member has no next episode',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 422,
                description: 'Invalid credits report, or a newer viewing has already updated the member\'s next episode',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/videos/{publicId}/credits', name: 'video_credits', requirements: ['publicId' => PublicId::PATTERN], methods: ['POST'])]
    public function credits(#[MapRequestPayload] ReportEpisodeCreditsRequest $payload, string $publicId): JsonResponse
    {
        $member = $this->security->getUser();
        if (!$member instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }
        $this->dispatch(new ReportEpisodeCreditsCommand(
            memberId: Uuid::fromString($member->getId()),
            videoPublicId: PublicId::fromString($publicId),
            episodePublicId: PublicId::fromString($payload->episodeId),
            positionSeconds: $payload->positionSeconds,
            reportedAt: $payload->reportedTime(),
        ));

        return $this->noContent();
    }

    #[OA\Operation\Put(
        path: '/api/activity/watched/{kind}/{publicId}',
        summary: 'Mark owned video titles watched or unwatched',
        parameters: [
            new OA\Parameter(name: 'kind', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['episode', 'season', 'series', 'movie'])),
            new OA\Parameter(name: 'publicId', in: 'path', required: true, description: 'Episode, season, series or movie public ID', schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SetWatchedRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Updated watched state',
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: WatchedStateResource::class)])),
            ),
            new OA\Response(
                response: 401,
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 404,
                description: 'Title unavailable',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: 422,
                description: 'Invalid watched state',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/watched/{kind}/{publicId}', name: 'watched_update', requirements: ['kind' => 'episode|season|series|movie', 'publicId' => PublicId::PATTERN], methods: ['PUT'])]
    public function watched(#[MapRequestPayload] SetWatchedRequest $payload, string $kind, string $publicId): JsonResponse
    {
        $member = $this->security->getUser();
        if (!$member instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }
        $result = $this->dispatch(new SetWatchedCommand(
            memberId: Uuid::fromString($member->getId()),
            kind: $kind,
            publicId: PublicId::fromString($publicId),
            watched: $payload->watched,
        ));

        return new JsonResponse(['data' => WatchedStateResource::from($result)], headers: ['Cache-Control' => 'private, no-store']);
    }
}

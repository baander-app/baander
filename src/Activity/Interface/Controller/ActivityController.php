<?php

declare(strict_types=1);

namespace App\Activity\Interface\Controller;

use App\Activity\Application\Command\RecordPlayCommand;
use App\Activity\Application\Exception\MemberGoneException;
use App\Activity\Application\Port\ActivityIdentityProjectionPortInterface;
use App\Activity\Application\Port\ActivityPortInterface;
use App\Activity\Domain\Model\MediaActivity;
use App\Activity\Infrastructure\ActivityEnrichmentService;
use App\Activity\Interface\Request\PlayActivityRequest;
use App\Activity\Interface\Resource\ActivityResource;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\ArtistPortInterface;
use App\Catalog\Application\Port\MoviePortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Party\Application\Port\WatchMembershipPortInterface;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Application\Http\PublicOrigins;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use App\Shared\Domain\ValueObject\LibraryReadScope;

#[OA\Tag(name: 'Activity', description: 'User activity tracking endpoints')]
#[Route('/api/activity', name: 'activity_')]
final class ActivityController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly Security $security,
        private readonly ActivityPortInterface $activityService,
        private readonly MessageBusInterface $commandBus,
        private readonly ActivityEnrichmentService $enrichmentService,
        private readonly SongPortInterface $songPort,
        private readonly AlbumPortInterface $albumPort,
        private readonly ArtistPortInterface $artistPort,
        private readonly MoviePortInterface $moviePort,
        private readonly ActivityIdentityProjectionPortInterface $identities,
        private readonly PublicOrigins $publicOrigins,
        private readonly WatchMembershipPortInterface $parties,
    ) {
    }

    /**
     * Get the authenticated user's activity history (paginated).
     */
    #[OA\Operation\Get(
        path: '/api/activity/history',
        summary: "Get the authenticated user's activity history",
        parameters: [
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Maximum number of activities to return',
                required: false,
                schema: new OA\Schema(
                    type: 'integer',
                    minimum: 1,
                    maximum: 100,
                    default: 50,
                ),
            ),
            new OA\Parameter(
                name: 'offset',
                in: 'query',
                description: 'Number of activities to skip',
                required: false,
                schema: new OA\Schema(
                    type: 'integer',
                    minimum: 0,
                    default: 0,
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
                                type: 'array',
                                items: new OA\Schema(ref: ActivityResource::class),
                            ),
                            'meta' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'total' => new OA\Schema(description: 'Played activities the user has', type: 'integer'),
                                    'limit' => new OA\Schema(type: 'integer'),
                                    'offset' => new OA\Schema(type: 'integer'),
                                ],
                                required: ['total', 'limit', 'offset'],
                            ),
                        ],
                        required: ['data', 'meta'],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid query parameter',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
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
    #[Route('/history', name: 'history', methods: ['GET'])]
    public function history(Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $pagination = QueryParameters::pagination($request->query);
        $userId = Uuid::fromString($user->getId());

        $activities = $this->activityService->findByUser(
            $userId,
            $pagination->limit,
            $pagination->offset,
        );

        return new JsonResponse([
            'data' => $this->enrichmentService->enrich($activities, $this->publicOrigins->forRequest($request)),
            'meta' => [
                'total' => $this->activityService->countByUser($userId),
                'limit' => $pagination->limit,
                'offset' => $pagination->offset,
            ],
        ]);
    }

    /**
     * Record a play event for a song.
     */
    #[OA\Operation\Post(
        path: '/api/activity/play',
        summary: 'Record a play event for a song or movie',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        'songId' => new OA\Schema(
                            description: 'Public ID of the song being played',
                            type: 'string',
                            nullable: true,
                            minLength: PublicId::LENGTH,
                            maxLength: PublicId::LENGTH,
                            pattern: PublicId::SCHEMA_PATTERN,
                        ),
                        'albumId' => new OA\Schema(
                            description: 'Public ID of the album. When the user cannot find it any more, as after a merge, the album that has the song now counts.',
                            type: 'string',
                            nullable: true,
                            minLength: PublicId::LENGTH,
                            maxLength: PublicId::LENGTH,
                            pattern: PublicId::SCHEMA_PATTERN,
                        ),
                        'artistId' => new OA\Schema(
                            description: 'Public ID of the artist. The play counts without an artist when the user cannot find this one any more.',
                            type: 'string',
                            nullable: true,
                            minLength: PublicId::LENGTH,
                            maxLength: PublicId::LENGTH,
                            pattern: PublicId::SCHEMA_PATTERN,
                        ),
                        'movieId' => new OA\Schema(
                            description: 'Public ID of the movie',
                            type: 'string',
                            nullable: true,
                            minLength: PublicId::LENGTH,
                            maxLength: PublicId::LENGTH,
                            pattern: PublicId::SCHEMA_PATTERN,
                        ),
                        'platform' => new OA\Schema(
                            description: 'Playback platform (e.g. web, mobile, desktop)',
                            type: 'string',
                            nullable: true,
                            maxLength: PlayActivityRequest::LABEL_LENGTH,
                        ),
                        'player' => new OA\Schema(
                            description: 'Player application name',
                            type: 'string',
                            nullable: true,
                            maxLength: PlayActivityRequest::LABEL_LENGTH,
                        ),
                        'playedAt' => new OA\Schema(
                            description: 'When the play began, with a timezone and at most six fractional digits, for a play that is reported later. Without it, or with a time in the future, the time of the request counts.',
                            type: 'string',
                            format: 'date-time',
                            nullable: true,
                        ),
                        'playId' => new OA\Schema(
                            description: 'An ID that the client makes for this play. A play sent again with the same ID, because its answer was lost, counts once.',
                            type: 'string',
                            format: 'uuid',
                            nullable: true,
                        ),
                    ],
                ),
            ),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'Activity recorded',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: ActivityResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '200',
                description: 'Existing activity updated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: ActivityResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '204',
                description: 'Not recorded: the song is the current item of a party the user takes part in, which records its plays itself',
            ),
            new OA\Response(
                response: '404',
                description: 'The song or movie does not exist or lies outside the libraries of the user',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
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
                response: '422',
                description: 'Validation error',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('/play', name: 'play', methods: ['POST'])]
    public function play(#[MapRequestPayload] PlayActivityRequest $payload): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $playedAt = $payload->playedTime();
        $readsAllLibraries = $this->security->isGranted('ROLE_ADMIN') || $this->security->isGranted(LibraryReadScope::UNRESTRICTED_ROLE);
        $scope = $this->identities->readScope(Uuid::fromString($user->getId()), $readsAllLibraries);

        // Resolve song (optional for movie plays)
        $song = null;
        $songUuid = null;
        if ($payload->songId !== null && $payload->songId !== '') {
            try {
                $songPublicId = PublicId::fromString($payload->songId);
            } catch (\InvalidArgumentException) {
                return $this->errorResponse($this->trans('errors.invalid_song_id_format'));
            }

            $song = $this->songPort->findVisibleByPublicId($songPublicId, $scope);
            if ($song === null) {
                return $this->notFound($this->trans('errors.not_found', domain: 'song'));
            }
            $songUuid = $song->getId();
        }

        // Resolve movie (optional, required if no song)
        $movieUuid = null;
        if ($payload->movieId !== null && $payload->movieId !== '') {
            try {
                $moviePublicId = PublicId::fromString($payload->movieId);
            } catch (\InvalidArgumentException) {
                return $this->errorResponse($this->trans('errors.invalid_movie_id_format'));
            }

            $movie = $this->moviePort->findVisibleByPublicId($moviePublicId, $scope);
            if ($movie === null) {
                return $this->notFound($this->trans('errors.not_found', domain: 'movie'));
            }
            $movieUuid = $movie->getId();
        }

        // At least one media reference required
        if ($songUuid === null && $movieUuid === null) {
            return $this->errorResponse('Either songId or movieId must be provided.');
        }

        if ($songUuid !== null && $this->parties->isWatching(Uuid::fromString($user->getId()), $songUuid)) {
            return $this->noContent();
        }

        // A client may report a play long after it happened, when a merge has taken its album or artist
        // away. Both only describe the play, so neither refuses it.
        $albumUuid = null;
        if ($payload->albumId !== null) {
            try {
                $albumPublicId = PublicId::fromString($payload->albumId);
                $album = $this->albumPort->findVisibleByPublicId($albumPublicId, $scope);
                $albumUuid = $album?->getId() ?? $song?->getAlbumId();
            } catch (\InvalidArgumentException) {
                return $this->errorResponse('Invalid album public ID.');
            }
        }

        $artistUuid = null;
        if ($payload->artistId !== null) {
            try {
                $artistPublicId = PublicId::fromString($payload->artistId);
                $artistUuid = $this->artistPort->findVisibleByPublicId($artistPublicId, $scope)?->getId();
            } catch (\InvalidArgumentException) {
                return $this->errorResponse('Invalid artist public ID.');
            }
        }

        try {
            $envelope = $this->commandBus->dispatch(new RecordPlayCommand(
                userId: Uuid::fromString($user->getId()),
                songId: $songUuid,
                albumId: $albumUuid,
                artistId: $artistUuid,
                movieId: $movieUuid,
                platform: $payload->platform,
                player: $payload->player,
                playedAt: $playedAt,
                playId: $payload->playId === null ? null : Uuid::fromString($payload->playId),
            ));
        } catch (HandlerFailedException $failure) {
            if (HandlerFailure::cause($failure) instanceof MemberGoneException) {
                return $this->unauthorized();
            }

            throw $failure;
        }

        $activity = $envelope->last(HandledStamp::class)?->getResult();

        return $this->successResponse($this->enrichmentService->enrich([$activity], '')[0], Response::HTTP_CREATED);
    }
}

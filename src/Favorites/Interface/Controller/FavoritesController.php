<?php

declare(strict_types=1);

namespace App\Favorites\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Favorites\Application\Command\AddFavoriteCommand;
use App\Favorites\Application\Command\RemoveFavoriteCommand;
use App\Favorites\Application\Port\FavoritesPortInterface;
use App\Favorites\Domain\ValueObject\FavoriteType;
use App\Favorites\Interface\Request\AddFavoriteRequest;
use App\Favorites\Interface\Resource\FavoriteResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Favorites', description: 'User favorites endpoints')]
#[Route('/api/favorites', name: 'favorites_')]
final class FavoritesController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly Security $security,
        private readonly MessageBusInterface $commandBus,
        private readonly FavoritesPortInterface $favoritesPort,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/favorites/',
        summary: 'List user favorites',
        parameters: [
            new OA\Parameter(
                name: 'entityType',
                in: 'query',
                required: false,
                schema: new OA\Schema(
                    type: 'string',
                    enum: ['song', 'album', 'artist'],
                ),
            ),
            new OA\Parameter(
                name: 'page',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1),
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                required: false,
                schema: new OA\Schema(
                    type: 'integer',
                    minimum: 1,
                    maximum: 100,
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
                                items: new OA\Schema(ref: FavoriteResource::class),
                            ),
                            'meta' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'current_page' => new OA\Schema(type: 'integer'),
                                    'last_page' => new OA\Schema(type: 'integer'),
                                    'per_page' => new OA\Schema(type: 'integer'),
                                    'total' => new OA\Schema(type: 'integer'),
                                ],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid page or limit',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $userId = Uuid::fromString($user->getId());
        $entityType = $request->query->get('entityType');
        $pagination = QueryParameters::page($request->query);

        $type = $entityType !== null ? FavoriteType::tryFrom($entityType) : null;
        $favorites = $this->favoritesPort->findByUser($userId, $type, $pagination->limit, $pagination->offset);
        $total = $this->favoritesPort->countByUser($userId, $type);

        return $this->paginatedResponse(new PaginatedResponse(
            data: FavoriteResource::collection($favorites),
            currentPage: $pagination->page,
            lastPage: $pagination->lastPage($total),
            perPage: $pagination->limit,
            total: $total,
        ));
    }

    #[OA\Operation\Post(
        path: '/api/favorites/',
        summary: 'Add a favorite',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        'entityType' => new OA\Schema(
                            type: 'string',
                            enum: ['song', 'album', 'artist'],
                        ),
                        'entityPublicId' => new OA\Schema(type: 'string'),
                    ],
                    required: ['entityType', 'entityPublicId'],
                ),
            ),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'The new favorite, or the one the user already holds of the item, also when another request added it at the same time',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: FavoriteResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The add met a favorite of the item that another request stored or moved at the same time, and that favorite was removed before the add could read it; the add may be retried',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(response: '422', description: 'Invalid favorite payload'),
        ],
    )]
    #[Route('/', name: 'add', methods: ['POST'])]
    public function add(#[MapRequestPayload] AddFavoriteRequest $payload): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $envelope = $this->commandBus->dispatch(new AddFavoriteCommand(
            userId: Uuid::fromString($user->getId()),
            entityType: $payload->entityType,
            entityPublicId: $payload->entityPublicId,
        ));
        $favorite = $envelope->last(HandledStamp::class)?->getResult();

        return $this->created(FavoriteResource::from($favorite));
    }

    #[OA\Operation\Delete(
        path: '/api/favorites/{publicId}',
        summary: 'Remove a favorite',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Removed',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'message' => new OA\Schema(type: 'string'),
                        ],
                    ),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'remove', methods: ['DELETE'])]
    public function remove(string $publicId): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $this->commandBus->dispatch(new RemoveFavoriteCommand(
            userId: Uuid::fromString($user->getId()),
            publicId: PublicId::fromString($publicId),
        ));

        return $this->successResponse(['message' => 'Favorite removed.']);
    }
}

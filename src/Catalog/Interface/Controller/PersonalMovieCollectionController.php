<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\PersonalMovieCollectionPortInterface;
use App\Catalog\Interface\Request\PersonalMovieCollectionNameRequest;
use App\Catalog\Interface\Request\ReorderPersonalMovieCollectionRequest;
use App\Catalog\Interface\Resource\PersonalMovieCollectionResource;
use App\Catalog\Interface\Resource\PersonalMovieCollectionSummaryResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[OA\Tag(name: 'Catalog', description: 'Album, artist, song, movie, and genre management endpoints')]
#[Route(
    '/api/movies/collections',
    name: 'movie_collection_',
    requirements: ['publicId' => PublicId::PATTERN, 'moviePublicId' => PublicId::PATTERN],
    priority: 2,
)]
final class PersonalMovieCollectionController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly PersonalMovieCollectionPortInterface $collections,
        private readonly LibraryReadScopeProviderInterface $scope,
        private readonly Security $security,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/movies/collections',
        summary: 'List personal movie collections',
        responses: [
            new OA\Response(
                response: '200',
                description: 'List personal movie collections',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(ref: PersonalMovieCollectionSummaryResource::class),
                            ),
                            'meta' => new OA\Schema(type: 'object'),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
        ],
    )]
    #[OA\Parameter(name: 'q', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1))]
    #[OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50))]
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $page = QueryParameters::page($request->query);
        $options = SearchOptions::create((string) $request->query->get('q', ''), $page->limit, $page->offset);
        $result = $this->collections->search($this->owner(), $this->scope->current(), $options);
        return $this->privateResponse($this->paginatedResponse(new PaginatedResponse(
            data: PersonalMovieCollectionSummaryResource::collection($result->getItems()),
            currentPage: $page->page,
            lastPage: $page->lastPage($result->getTotal()),
            perPage: $page->limit,
            total: $result->getTotal(),
        )));
    }

    #[OA\Operation\Post(
        path: '/api/movies/collections',
        summary: 'Create a personal movie collection',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: PersonalMovieCollectionNameRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'Create a personal movie collection',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: PersonalMovieCollectionResource::class),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
        ],
    )]
    #[Route('', name: 'create', methods: ['POST'])]
    public function create(#[MapRequestPayload] PersonalMovieCollectionNameRequest $input): JsonResponse
    {
        $view = $this->collections->create($this->owner(), $this->scope->current(), $input->name);
        return $this->privateResponse($this->successResponse(PersonalMovieCollectionResource::from($view), 201));
    }

    #[OA\Operation\Get(
        path: '/api/movies/collections/{publicId}',
        summary: 'Get a personal movie collection',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Get a personal movie collection',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: PersonalMovieCollectionResource::class),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'show', methods: ['GET'])]
    public function show(string $publicId): JsonResponse
    {
        $view = $this->collections->show($this->owner(), $this->scope->current(), PublicId::fromString($publicId));
        return $this->privateResponse($this->successResponse(PersonalMovieCollectionResource::from($view)));
    }

    #[OA\Operation\Patch(
        path: '/api/movies/collections/{publicId}',
        summary: 'Rename a personal movie collection',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: PersonalMovieCollectionNameRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Rename a personal movie collection',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: PersonalMovieCollectionResource::class),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'rename', methods: ['PATCH'])]
    public function rename(string $publicId, #[MapRequestPayload] PersonalMovieCollectionNameRequest $input): JsonResponse
    {
        $view = $this->collections->rename($this->owner(), $this->scope->current(), PublicId::fromString($publicId), $input->name);
        return $this->privateResponse($this->successResponse(PersonalMovieCollectionResource::from($view)));
    }

    #[OA\Operation\Delete(
        path: '/api/movies/collections/{publicId}',
        summary: 'Delete a personal movie collection',
        responses: [
            new OA\Response(
                response: '204',
                description: 'Delete a personal movie collection',
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'delete', methods: ['DELETE'])]
    public function delete(string $publicId): JsonResponse
    {
        $this->collections->delete($this->owner(), PublicId::fromString($publicId));
        return $this->noContent();
    }

    #[OA\Operation\Put(
        path: '/api/movies/collections/{publicId}/movies/{moviePublicId}',
        summary: 'Add a movie in a personal collection',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Add a movie in a personal collection',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: PersonalMovieCollectionResource::class),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/movies/{moviePublicId}', name: 'add_movie', methods: ['PUT'])]
    public function addMovie(string $publicId, string $moviePublicId): JsonResponse
    {
        $view = $this->collections->addMovie(
            $this->owner(),
            $this->scope->current(),
            PublicId::fromString($publicId),
            PublicId::fromString($moviePublicId),
        );
        return $this->privateResponse($this->successResponse(PersonalMovieCollectionResource::from($view)));
    }

    #[OA\Operation\Delete(
        path: '/api/movies/collections/{publicId}/movies/{moviePublicId}',
        summary: 'Remove a movie in a personal collection',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Remove a movie in a personal collection',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: PersonalMovieCollectionResource::class),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/movies/{moviePublicId}', name: 'remove_movie', methods: ['DELETE'])]
    public function removeMovie(string $publicId, string $moviePublicId): JsonResponse
    {
        $view = $this->collections->removeMovie(
            $this->owner(),
            $this->scope->current(),
            PublicId::fromString($publicId),
            PublicId::fromString($moviePublicId),
        );
        return $this->privateResponse($this->successResponse(PersonalMovieCollectionResource::from($view)));
    }

    #[OA\Operation\Put(
        path: '/api/movies/collections/{publicId}/order',
        summary: 'Reorder visible movies in a personal collection',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: ReorderPersonalMovieCollectionRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Reorder visible movies in a personal collection',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: PersonalMovieCollectionResource::class),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(response: '409', description: 'Collection revision or visible membership has changed'),
        ],
    )]
    #[Route('/{publicId}/order', name: 'reorder', methods: ['PUT'])]
    public function reorder(string $publicId, #[MapRequestPayload] ReorderPersonalMovieCollectionRequest $input): JsonResponse
    {
        $view = $this->collections->reorder(
            $this->owner(),
            $this->scope->current(),
            PublicId::fromString($publicId),
            $input->revision,
            array_map(PublicId::fromString(...), $input->movieIds),
        );
        return $this->privateResponse($this->successResponse(PersonalMovieCollectionResource::from($view)));
    }

    private function privateResponse(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function owner(): Uuid
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            throw new AccessDeniedException();
        }
        return Uuid::fromString($user->getId());
    }
}

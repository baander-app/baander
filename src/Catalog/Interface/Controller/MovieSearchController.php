<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\MovieSearchReadInterface;
use App\Catalog\Application\Port\MoviePeopleReadInterface;
use App\Catalog\Interface\Resource\MovieSearchResource;
use App\Catalog\Interface\Resource\PersonResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Catalog', description: 'Album, artist, song, movie, and genre management endpoints')]
final readonly class MovieSearchController
{
    public function __construct(
        private MovieSearchReadInterface $search,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private MoviePeopleReadInterface $moviePeople,
    ) {}

    #[Route('/api/movies/search', name: 'movie_search', methods: ['GET'], priority: 1)]
    #[OA\Operation\Get(
        path: '/api/movies/search',
        operationId: 'movieSearch',
        summary: 'Search accessible movies, movie credits, franchises and personal movie collections',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Up to eight accessible results in each movie search group',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: ['data' => new OA\Schema(ref: MovieSearchResource::class)],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(response: '400', description: 'Invalid query parameter'),
            new OA\Response(response: '401', description: 'Authentication required'),
        ],
    )]
    public function search(Request $request): JsonResponse
    {
        $groups = $this->search->search(
            $this->member(),
            $this->scopes->current(),
            $request->query->getString('q'),
        );

        return new JsonResponse(
            ['data' => MovieSearchResource::from($groups)],
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }

    #[Route('/api/movies/search/people', name: 'movie_search_people', methods: ['GET'], priority: 2)]
    #[OA\Operation\Get(
        path: '/api/movies/search/people',
        operationId: 'movieSearchPeople',
        summary: 'Search people credited on accessible, available movies',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'People whose matching movie credits are visible to the member',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: [
                                    'data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PersonResource::class)),
                                ],
                                required: ['data'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(response: '400', description: 'Invalid query parameter'),
            new OA\Response(response: '401', description: 'Authentication required'),
        ],
    )]
    public function people(Request $request): JsonResponse
    {
        $this->member();
        $pagination = QueryParameters::page($request->query);
        $result = $this->moviePeople->searchMovies(
            SearchOptions::create($request->query->getString('q'), $pagination->limit, $pagination->offset),
            $this->scopes->current(),
        );
        $response = new PaginatedResponse(
            data: PersonResource::collection($result->getItems()),
            currentPage: $pagination->page,
            lastPage: $pagination->lastPage($result->getTotal()),
            perPage: $pagination->limit,
            total: $result->getTotal(),
        );

        return new JsonResponse($response->toArray(), headers: ['Cache-Control' => 'private, no-store']);
    }

    private function member(): Uuid
    {
        $principal = $this->security->getUser();
        if (!$principal instanceof AuthenticatedUserIdentityInterface) {
            throw new UnauthorizedHttpException('DPoP');
        }

        return Uuid::fromString($principal->getId());
    }
}

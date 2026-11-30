<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Catalog\Interface\Resource\MovieDiscoveryResource;
use App\Catalog\Interface\Resource\MovieFranchiseResource;
use App\Catalog\Interface\Resource\MovieGroupResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Catalog', description: 'Album, artist, song, movie, and genre management endpoints')]
#[Route('/api/movies', name: 'movie_discovery_', priority: 2)]
#[IsGranted('ROLE_USER')]
final class MovieDiscoveryController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly MovieDiscoveryReadInterface $movies,
        private readonly LibraryReadScopeProviderInterface $scope,
        private readonly Security $security,
    ) {}

    #[OA\Operation\Get(
        path: '/api/movies/discovery',
        summary: 'Browse movie discovery rows',
        responses: [new OA\Response(response: '200', description: 'Movie discovery', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: MovieDiscoveryResource::class)])))],
    )]
    #[Route('/discovery', name: 'home', methods: ['GET'])]
    public function discovery(): JsonResponse
    {
        return $this->privateResponse($this->successResponse(MovieDiscoveryResource::from($this->movies->discovery($this->scope->current(), $this->memberId()))));
    }

    #[OA\Operation\Get(
        path: '/api/movies/genres',
        summary: 'Browse genres with accessible movies',
        parameters: [new OA\Parameter(name: 'q', in: 'query', schema: new OA\Schema(type: 'string')), new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1)), new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100))],
        responses: [new OA\Response(response: '200', description: 'Paginated movie genres', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MovieGroupResource::class)), 'meta' => new OA\Schema(type: 'object')])))],
    )]
    #[Route('/genres', name: 'genres', methods: ['GET'])]
    public function genres(Request $request): JsonResponse
    {
        return $this->groups($request, false);
    }

    #[OA\Operation\Get(
        path: '/api/movies/franchises',
        summary: 'Browse franchises with accessible movies',
        parameters: [new OA\Parameter(name: 'q', in: 'query', schema: new OA\Schema(type: 'string')), new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1)), new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100))],
        responses: [new OA\Response(response: '200', description: 'Paginated franchises', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MovieGroupResource::class)), 'meta' => new OA\Schema(type: 'object')])))],
    )]
    #[Route('/franchises', name: 'franchises', methods: ['GET'])]
    public function franchises(Request $request): JsonResponse
    {
        return $this->groups($request, true);
    }

    #[OA\Operation\Get(
        path: '/api/movies/franchises/{collectionId}',
        summary: 'Browse accessible movies in franchise release order',
        parameters: [new OA\Parameter(name: 'collectionId', in: 'path', required: true, schema: new OA\Schema(type: 'integer', minimum: 1)), new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1)), new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100))],
        responses: [new OA\Response(response: '200', description: 'Franchise and movie page', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: MovieFranchiseResource::class), 'meta' => new OA\Schema(type: 'object')]))), new OA\Response(response: '404', description: 'Franchise not found')],
    )]
    #[Route('/franchises/{collectionId}', name: 'franchise', requirements: ['collectionId' => '[1-9][0-9]*'], methods: ['GET'])]
    public function franchise(int $collectionId, Request $request): JsonResponse
    {
        $page = QueryParameters::page($request->query);
        $result = $this->movies->franchise($collectionId, SearchOptions::create('', $page->limit, $page->offset), $this->scope->current(), $this->memberId());
        if ($result === null) {
            return $this->notFound();
        }
        $total = $result['movies']->getTotal();
        $meta = new PaginatedResponse([], $page->page, $page->lastPage($total), $page->limit, $total)->toArray()['meta'];

        return $this->privateResponse($this->json(['data' => MovieFranchiseResource::from($result), 'meta' => $meta]));
    }

    private function groups(Request $request, bool $franchises): JsonResponse
    {
        $page = QueryParameters::page($request->query);
        $options = SearchOptions::create((string) $request->query->get('q', ''), $page->limit, $page->offset);
        $scope = $this->scope->current();
        $result = $franchises ? $this->movies->franchises($options, $scope) : $this->movies->genres($options, $scope);

        return $this->privateResponse($this->paginatedResponse(new PaginatedResponse(MovieGroupResource::collection($result->getItems()), $page->page, $page->lastPage($result->getTotal()), $page->limit, $result->getTotal())));
    }

    private function memberId(): ?Uuid
    {
        $member = $this->security->getUser();

        return $member instanceof AuthenticatedUserIdentityInterface ? Uuid::fromString($member->getId()) : null;
    }

    private function privateResponse(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\MemberMovieHistoryReadInterface;
use App\Catalog\Interface\Resource\MovieResource;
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
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Catalog', description: 'Album, artist, song, movie, and genre management endpoints')]
final readonly class MemberMovieHistoryController
{
    use ApiResponsesTrait;

    public function __construct(
        private MemberMovieHistoryReadInterface $history,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
    ) {}

    #[Route('/api/user/movies/recent', name: 'member_movie_recent', methods: ['GET'])]
    #[OA\Operation\Get(
        operationId: 'getRecentMovies',
        summary: 'List the member’s available recently watched movies',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Recently watched movies', content: new OA\MediaType\Json(schema: new OA\Schema(allOf: [new OA\Schema(ref: PaginatedResponse::class), new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MovieResource::class))], required: ['data'])]))),
            new OA\Response(response: '400', description: 'Invalid page or limit'),
            new OA\Response(response: '401', description: 'Authentication required'),
        ],
    )]
    public function recent(Request $request): JsonResponse
    {
        $member = $this->security->getUser();
        if (!$member instanceof AuthenticatedUserIdentityInterface) {
            throw new UnauthorizedHttpException('Bearer');
        }
        $pagination = QueryParameters::page($request->query);
        $result = $this->history->recent(
            Uuid::fromString($member->getId()),
            $this->scopes->current(),
            SearchOptions::create('', $pagination->limit, $pagination->offset),
        );
        $response = $this->paginatedResponse(new PaginatedResponse(
            MovieResource::collection($result->getItems()),
            $pagination->page,
            $pagination->lastPage($result->getTotal()),
            $pagination->limit,
            $result->getTotal(),
        ));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}

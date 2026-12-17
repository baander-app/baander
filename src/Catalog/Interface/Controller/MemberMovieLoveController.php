<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Activity\Application\Exception\LoveMemberGoneException;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Interface\Resource\MovieResource;
use App\Catalog\Application\Port\MemberMovieLoveInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Catalog', description: 'Album, artist, song, movie, and genre management endpoints')]
final readonly class MemberMovieLoveController
{
    use ApiResponsesTrait;

    public function __construct(
        private MemberMovieLoveInterface $favorites,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
    ) {}

    #[Route('/api/user/movies/loved', name: 'member_movie_love_index', methods: ['GET'], priority: 10)]
    #[OA\Operation\Get(
        operationId: 'getLovedMovies',
        summary: 'List the member’s available favorite movies',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Favorite movies', content: new OA\MediaType\Json(schema: new OA\Schema(allOf: [new OA\Schema(ref: PaginatedResponse::class), new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MovieResource::class))], required: ['data'])]))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '400', description: 'Invalid page or limit'),
        ],
    )]
    public function index(Request $request): JsonResponse
    {
        $pagination = QueryParameters::page($request->query);
        $result = $this->favorites->movies(
            $this->member(),
            $this->scopes->current(),
            SearchOptions::create('', $pagination->limit, $pagination->offset),
        );

        return $this->privateResponse($this->paginatedResponse(new PaginatedResponse(
            MovieResource::collection($result->getItems()),
            $pagination->page,
            $pagination->lastPage($result->getTotal()),
            $pagination->limit,
            $result->getTotal(),
        )));
    }

    #[Route('/api/user/movies/loved/state', name: 'member_movie_love_state', methods: ['GET'], priority: 20)]
    #[OA\Operation\Get(
        operationId: 'getMovieLoveState',
        summary: 'Get favorite state for a page of available movies',
        parameters: [
            new OA\Parameter(
                name: 'movieIds',
                in: 'query',
                description: 'A comma-separated list of up to 100 movie public IDs.',
                schema: new OA\Schema(type: 'string', maxLength: 2199),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Movie public IDs mapped to favorite state', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', additionalProperties: new OA\Schema(type: 'boolean'))], required: ['data']))),
            new OA\Response(response: '400', description: 'Invalid movie public IDs'),
            new OA\Response(response: '401', description: 'Authentication required'),
        ],
    )]
    public function state(Request $request): JsonResponse
    {
        $member = $this->member();
        $raw = $request->query->all()['movieIds'] ?? '';
        if (!is_string($raw) || strlen($raw) > 2199) {
            throw new InvalidQueryParameter('movieIds', 'movieIds must contain at most 100 movie public IDs.');
        }
        $values = $raw === '' ? [] : explode(',', $raw);
        if (count($values) > 100) {
            throw new InvalidQueryParameter('movieIds', 'movieIds must contain at most 100 movie public IDs.');
        }
        $ids = [];
        foreach ($values as $value) {
            if (preg_match(PublicId::REGEX, $value) !== 1) {
                throw new InvalidQueryParameter('movieIds', 'movieIds must contain valid movie public IDs.');
            }
            $ids[$value] = PublicId::fromString($value);
        }
        $state = $this->favorites->state($member, $this->scopes->current(), array_values($ids));

        return $this->privateResponse(new JsonResponse(['data' => (object) $state]));
    }

    #[Route('/api/user/movies/loved/{publicId}', name: 'member_movie_love_set', requirements: ['publicId' => PublicId::PATTERN], methods: ['PUT'], priority: 10)]
    #[OA\Operation\Put(
        operationId: 'setMovieLove',
        summary: 'Favorite a movie',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Movie favorite saved', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', properties: ['moviePublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')], required: ['moviePublicId', 'favorited'])], required: ['data']))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '404', description: 'Movie unavailable'),
        ],
    )]
    public function set(string $publicId): JsonResponse
    {
        return $this->change($publicId, true);
    }

    #[Route('/api/user/movies/loved/{publicId}', name: 'member_movie_love_remove', requirements: ['publicId' => PublicId::PATTERN], methods: ['DELETE'], priority: 10)]
    #[OA\Operation\Delete(
        operationId: 'deleteMovieLove',
        summary: 'Remove a movie favorite',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Movie favorite removed', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', properties: ['moviePublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')], required: ['moviePublicId', 'favorited'])], required: ['data']))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '404', description: 'Movie unavailable'),
        ],
    )]
    public function remove(string $publicId): JsonResponse
    {
        return $this->change($publicId, false);
    }

    private function change(string $publicId, bool $favorited): JsonResponse
    {
        $movie = PublicId::fromString($publicId);
        try {
            $this->favorites->set($this->member(), $this->scopes->current(), $movie, $favorited);
        } catch (LoveMemberGoneException) {
            // The account was deleted after this request was authenticated.
            throw new UnauthorizedHttpException('Bearer');
        }

        return $this->privateResponse($this->successResponse(['moviePublicId' => $publicId, 'favorited' => $favorited]));
    }

    private function member(): Uuid
    {
        $member = $this->security->getUser();
        if (!$member instanceof AuthenticatedUserIdentityInterface) {
            throw new UnauthorizedHttpException('Bearer');
        }

        return Uuid::fromString($member->getId());
    }

    private function privateResponse(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}

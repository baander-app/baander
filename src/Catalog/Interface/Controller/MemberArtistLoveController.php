<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Activity\Application\Port\LoveKind;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Catalog\Interface\Resource\ArtistResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\DTO\PaginatedResponse;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Catalog', description: 'Album, artist, song, movie, and genre management endpoints')]
final readonly class MemberArtistLoveController
{
    use MemberLoveTrait;

    public function __construct(
        private MemberLoveInterface $loves,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
    ) {}

    #[Route('/api/user/artists/loved', name: 'member_artist_love_index', methods: ['GET'], priority: 10)]
    #[OA\Operation\Get(
        operationId: 'getLovedArtists',
        summary: 'List the member’s loved artists',
        description: 'The artists the member loves and can see, newest love first. Baander Web shows them as favorites.',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Loved artists', content: new OA\MediaType\Json(schema: new OA\Schema(allOf: [new OA\Schema(ref: PaginatedResponse::class), new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: ArtistResource::class))], required: ['data'])]))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '400', description: 'Invalid page or limit'),
        ],
    )]
    public function index(Request $request): JsonResponse
    {
        return $this->lovedPage($request, LoveKind::Artist, ArtistResource::collection(...));
    }

    #[Route('/api/user/artists/loved/state', name: 'member_artist_love_state', methods: ['GET'], priority: 20)]
    #[OA\Operation\Get(
        operationId: 'getArtistLoveState',
        summary: 'Tell which of up to 100 artists the member loves',
        parameters: [
            new OA\Parameter(
                name: 'artistIds',
                in: 'query',
                description: 'A comma-separated list of up to 100 artist public IDs.',
                schema: new OA\Schema(type: 'string', maxLength: self::STATE_ITEMS * (PublicId::LENGTH + 1) - 1),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Whether the member loves each artist they can see, by public ID; the others are absent', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', additionalProperties: new OA\Schema(type: 'boolean'))], required: ['data']))),
            new OA\Response(response: '400', description: 'Invalid artist public IDs'),
            new OA\Response(response: '401', description: 'Authentication required'),
        ],
    )]
    public function state(Request $request): JsonResponse
    {
        return $this->loveState($request, LoveKind::Artist);
    }

    #[Route('/api/user/artists/loved/{publicId}', name: 'member_artist_love_set', requirements: ['publicId' => PublicId::PATTERN], methods: ['PUT'], priority: 10)]
    #[OA\Operation\Put(
        operationId: 'setArtistLove',
        summary: 'Love an artist',
        description: 'Repeating it keeps the first love and its time.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Artist loved', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', properties: ['artistPublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')], required: ['artistPublicId', 'favorited'])], required: ['data']))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '404', description: 'Artist unavailable'),
        ],
    )]
    public function set(string $publicId): JsonResponse
    {
        return $this->changeLove(LoveKind::Artist, $publicId, true);
    }

    #[Route('/api/user/artists/loved/{publicId}', name: 'member_artist_love_remove', requirements: ['publicId' => PublicId::PATTERN], methods: ['DELETE'], priority: 10)]
    #[OA\Operation\Delete(
        operationId: 'deleteArtistLove',
        summary: 'Remove the member’s love of an artist',
        description: 'It answers alike whether or not the member loved the artist.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Artist not loved', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', properties: ['artistPublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')], required: ['artistPublicId', 'favorited'])], required: ['data']))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '404', description: 'Artist unavailable'),
        ],
    )]
    public function remove(string $publicId): JsonResponse
    {
        return $this->changeLove(LoveKind::Artist, $publicId, false);
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Activity\Application\Port\LoveKind;
use App\Catalog\Application\Dto\AlbumListEntry;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Catalog\Application\Service\AlbumListEntries;
use App\Catalog\Interface\Resource\AlbumResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Application\Http\PublicOrigins;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\DTO\PaginatedResponse;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Catalog', description: 'Album, artist, song, movie, and genre management endpoints')]
final readonly class MemberAlbumLoveController
{
    use MemberLoveTrait;

    public function __construct(
        private MemberLoveInterface $loves,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private AlbumListEntries $entries,
        private PublicOrigins $publicOrigins,
    ) {}

    #[Route('/api/user/albums/loved', name: 'member_album_love_index', methods: ['GET'], priority: 10)]
    #[OA\Operation\Get(
        operationId: 'getLovedAlbums',
        summary: 'List the member’s loved albums',
        description: 'The albums the member loves and can see, newest love first. Baander Web shows them as favorites.',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Loved albums', content: new OA\MediaType\Json(schema: new OA\Schema(allOf: [new OA\Schema(ref: PaginatedResponse::class), new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AlbumResource::class))], required: ['data'])]))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '400', description: 'Invalid page or limit'),
        ],
    )]
    public function index(Request $request): JsonResponse
    {
        return $this->lovedPage($request, LoveKind::Album, fn (array $albums): array => $this->resources($albums, $request));
    }

    #[Route('/api/user/albums/loved/state', name: 'member_album_love_state', methods: ['GET'], priority: 20)]
    #[OA\Operation\Get(
        operationId: 'getAlbumLoveState',
        summary: 'Tell which of up to 100 albums the member loves',
        parameters: [
            new OA\Parameter(
                name: 'albumIds',
                in: 'query',
                description: 'A comma-separated list of up to 100 album public IDs.',
                schema: new OA\Schema(type: 'string', maxLength: self::STATE_ITEMS * (PublicId::LENGTH + 1) - 1),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Whether the member loves each album they can see, by public ID; the others are absent', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', additionalProperties: new OA\Schema(type: 'boolean'))], required: ['data']))),
            new OA\Response(response: '400', description: 'Invalid album public IDs'),
            new OA\Response(response: '401', description: 'Authentication required'),
        ],
    )]
    public function state(Request $request): JsonResponse
    {
        return $this->loveState($request, LoveKind::Album);
    }

    #[Route('/api/user/albums/loved/{publicId}', name: 'member_album_love_set', requirements: ['publicId' => PublicId::PATTERN], methods: ['PUT'], priority: 10)]
    #[OA\Operation\Put(
        operationId: 'setAlbumLove',
        summary: 'Love an album',
        description: 'Repeating it keeps the first love and its time.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Album loved', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', properties: ['albumPublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')], required: ['albumPublicId', 'favorited'])], required: ['data']))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '404', description: 'Album unavailable'),
        ],
    )]
    public function set(string $publicId): JsonResponse
    {
        return $this->changeLove(LoveKind::Album, $publicId, true);
    }

    #[Route('/api/user/albums/loved/{publicId}', name: 'member_album_love_remove', requirements: ['publicId' => PublicId::PATTERN], methods: ['DELETE'], priority: 10)]
    #[OA\Operation\Delete(
        operationId: 'deleteAlbumLove',
        summary: 'Remove the member’s love of an album',
        description: 'It answers alike whether or not the member loved the album.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Album not loved', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', properties: ['albumPublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')], required: ['albumPublicId', 'favorited'])], required: ['data']))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '404', description: 'Album unavailable'),
        ],
    )]
    public function remove(string $publicId): JsonResponse
    {
        return $this->changeLove(LoveKind::Album, $publicId, false);
    }

    /**
     * The albums as the album list builds them, with their covers and credited artists.
     *
     * @param list<mixed> $albums
     *
     * @return list<array<string, mixed>>
     */
    private function resources(array $albums, Request $request): array
    {
        $baseUrl = $this->publicOrigins->forRequest($request);

        return array_map(
            static fn (AlbumListEntry $entry): array => AlbumResource::fromListEntry($entry, $baseUrl),
            $this->entries->forAlbums($albums),
        );
    }
}

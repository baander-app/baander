<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Activity\Application\Port\LoveKind;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Catalog\Application\Port\SongAvailabilityPortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Interface\Resource\SongResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\DTO\PaginatedResponse;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Catalog', description: 'Album, artist, song, movie, and genre management endpoints')]
final readonly class MemberSongLoveController
{
    use MemberLoveTrait;

    public function __construct(
        private MemberLoveInterface $loves,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private SongPortInterface $songs,
        private SongAvailabilityPortInterface $availability,
    ) {}

    #[Route('/api/user/songs/loved', name: 'member_song_love_index', methods: ['GET'], priority: 10)]
    #[OA\Operation\Get(
        operationId: 'getLovedSongs',
        summary: 'List the member’s loved songs',
        description: 'The songs the member loves and can see, newest love first. Baander Web shows them as favorites.',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Loved songs', content: new OA\MediaType\Json(schema: new OA\Schema(allOf: [new OA\Schema(ref: PaginatedResponse::class), new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: SongResource::class))], required: ['data'])]))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '400', description: 'Invalid page or limit'),
        ],
    )]
    public function index(Request $request): JsonResponse
    {
        return $this->lovedPage($request, LoveKind::Song, $this->resources(...));
    }

    #[Route('/api/user/songs/loved/state', name: 'member_song_love_state', methods: ['GET'], priority: 20)]
    #[OA\Operation\Get(
        operationId: 'getSongLoveState',
        summary: 'Tell which of up to 100 songs the member loves',
        parameters: [
            new OA\Parameter(
                name: 'songIds',
                in: 'query',
                description: 'A comma-separated list of up to 100 song public IDs.',
                schema: new OA\Schema(type: 'string', maxLength: self::STATE_ITEMS * (PublicId::LENGTH + 1) - 1),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Whether the member loves each song they can see, by public ID; the others are absent', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', additionalProperties: new OA\Schema(type: 'boolean'))], required: ['data']))),
            new OA\Response(response: '400', description: 'Invalid song public IDs'),
            new OA\Response(response: '401', description: 'Authentication required'),
        ],
    )]
    public function state(Request $request): JsonResponse
    {
        return $this->loveState($request, LoveKind::Song);
    }

    #[Route('/api/user/songs/loved/{publicId}', name: 'member_song_love_set', requirements: ['publicId' => PublicId::PATTERN], methods: ['PUT'], priority: 10)]
    #[OA\Operation\Put(
        operationId: 'setSongLove',
        summary: 'Love a song',
        description: 'Repeating it keeps the first love and its time.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Song loved', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', properties: ['songPublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')], required: ['songPublicId', 'favorited'])], required: ['data']))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '404', description: 'Song unavailable'),
        ],
    )]
    public function set(string $publicId): JsonResponse
    {
        return $this->changeLove(LoveKind::Song, $publicId, true);
    }

    #[Route('/api/user/songs/loved/{publicId}', name: 'member_song_love_remove', requirements: ['publicId' => PublicId::PATTERN], methods: ['DELETE'], priority: 10)]
    #[OA\Operation\Delete(
        operationId: 'deleteSongLove',
        summary: 'Remove the member’s love of a song',
        description: 'It answers alike whether or not the member loved the song.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Song not loved', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', properties: ['songPublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')], required: ['songPublicId', 'favorited'])], required: ['data']))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '404', description: 'Song unavailable'),
        ],
    )]
    public function remove(string $publicId): JsonResponse
    {
        return $this->changeLove(LoveKind::Song, $publicId, false);
    }

    /**
     * The songs as the song list builds them; a member reads them without their file paths.
     *
     * @param list<mixed> $songs
     *
     * @return list<array<string, mixed>>
     */
    private function resources(array $songs, LibraryReadScope $scope): array
    {
        [$songIds, $albumIds] = SongResource::lookupIds($songs);
        [$albumTitles, $albumLanguages] = SongResource::albumMaps($this->songs->getVisibleAlbumTitlesAndLanguagesByIds($albumIds, $scope));
        $resources = SongResource::collectionWithMeta(
            $songs,
            $this->songs->getVisibleArtistNamesForSongs($songIds, $scope),
            $albumTitles,
            $this->availability->forSongs($songs),
            $albumLanguages,
        );

        return $this->security->isGranted('ROLE_ADMIN') ? $resources : array_map(SongResource::forMember(...), $resources);
    }
}

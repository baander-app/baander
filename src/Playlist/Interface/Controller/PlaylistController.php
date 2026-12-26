<?php

declare(strict_types=1);

namespace App\Playlist\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\SongAvailabilityPortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Interface\Resource\SongResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Playlist\Application\Command\AddCollaboratorCommand;
use App\Playlist\Application\Command\AddSongCommand;
use App\Playlist\Application\Command\CreatePlaylistCommand;
use App\Playlist\Application\Command\RemoveCollaboratorCommand;
use App\Playlist\Application\Command\RemoveSongCommand;
use App\Playlist\Application\Command\ReorderSongsCommand;
use App\Playlist\Application\Command\UpdatePlaylistCommand;
use App\Playlist\Application\Port\PlaylistCollaboratorResolverInterface;
use App\Playlist\Application\Port\PlaylistPortInterface;
use App\Playlist\Application\Port\PlaylistSongVisibilityInterface;
use App\Playlist\Domain\Model\Playlist;
use App\Playlist\Domain\Model\PlaylistSong;
use App\Playlist\Domain\ReadModel\PlaylistReadView;
use App\Playlist\Interface\Request\AddSongRequest;
use App\Playlist\Interface\Request\CreatePlaylistRequest;
use App\Playlist\Interface\Request\ReorderSongsRequest;
use App\Playlist\Interface\Request\UpdatePlaylistRequest;
use App\Playlist\Interface\Resource\PlaylistCollaboratorResource;
use App\Playlist\Interface\Resource\PlaylistCoverResource;
use App\Playlist\Interface\Resource\PlaylistResource;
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
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[OA\Tag(name: 'Playlist', description: 'Playlist management endpoints')]
#[Route('/api/playlists', name: 'playlist_')]
final class PlaylistController
{
    use ApiResponsesTrait;

    /**
     * The message a refusal carries, by the voter attribute that decided it. A 403 on a
     * playlist route therefore names the rule that refused the actor.
     */
    public const array REFUSAL_MESSAGES = [
        'VIEW' => 'Only the owner, a collaborator or an administrator may view this playlist.',
        'EDIT_SONGS' => 'Only the owner, or a collaborator while the playlist is collaborative, may change its songs.',
        'EDIT' => 'Only the owner may update this playlist.',
        'DELETE' => 'Only the owner may delete this playlist.',
        'MANAGE_COLLABORATORS' => 'Only the owner may manage the collaborators of this playlist.',
        'LEAVE' => 'Only a collaborator may leave this playlist.',
    ];

    public function __construct(
        private readonly Security $security,
        private readonly PlaylistPortInterface $playlistService,
        private readonly SongPortInterface $songService,
        private readonly MessageBusInterface $commandBus,
        private readonly LibraryReadScopeProviderInterface $libraryScopes,
        private readonly PlaylistCollaboratorResolverInterface $collaborators,
        private readonly PlaylistSongVisibilityInterface $songLookup,
        private readonly SongAvailabilityPortInterface $availability,
        private readonly PublicOrigins $publicOrigins,
    ) {
    }

    /**
     * List the playlists the authenticated user owns or collaborates on.
     */
    #[OA\Operation\Get(
        path: '/api/playlists/',
        summary: 'List the playlists the authenticated user owns or collaborates on',
        description: 'A page of the playlists, ordered by name and then by id. Each playlist carries the owner\'s public id and the number of songs the caller can see.',
        parameters: [
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Maximum number of playlists to return',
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
                description: 'Number of playlists to skip',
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
                                items: new OA\Schema(ref: PlaylistResource::class),
                            ),
                            'meta' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'total' => new OA\Schema(description: 'Playlists the user owns or collaborates on', type: 'integer'),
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
                description: 'Invalid limit or offset',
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
    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $pagination = QueryParameters::pagination($request->query);
        $actorId = Uuid::fromString($user->getId());
        $playlists = $this->playlistService->findReadByUser(
            $actorId,
            $this->libraryScopes->current(),
            $pagination->limit,
            $pagination->offset,
        );

        return new JsonResponse([
            'data' => array_map(
                fn (PlaylistReadView $playlist): array => PlaylistResource::at($this->publicOrigins->forRequest($request), $playlist),
                $playlists,
            ),
            'meta' => [
                'total' => $this->playlistService->countReadByUser($actorId),
                'limit' => $pagination->limit,
                'offset' => $pagination->offset,
            ],
        ]);
    }

    /**
     * Create a new playlist.
     */
    #[OA\Operation\Post(
        path: '/api/playlists/',
        summary: 'Create a new playlist',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(ref: CreatePlaylistRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'Created',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: PlaylistResource::class),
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
                response: '409',
                description: 'The caller already owns the most playlists an owner may keep (reason playlist_limit)',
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
    #[Route('/', name: 'store', methods: ['POST'])]
    public function store(#[MapRequestPayload] CreatePlaylistRequest $payload, Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $envelope = $this->commandBus->dispatch(new CreatePlaylistCommand(
            name: $payload->name,
            userId: Uuid::fromString($user->getId()),
            description: $payload->description,
            isPublic: $payload->isPublic,
            isCollaborative: $payload->isCollaborative,
            isSmart: $payload->isSmart,
            smartRules: $payload->smartRules,
        ));

        $playlist = $this->handledPlaylist($envelope, 'creation');

        return $this->created($this->readResource($playlist, $request));
    }

    /**
     * Get a single playlist with its songs.
     */
    #[OA\Operation\Get(
        path: '/api/playlists/{publicId}',
        summary: 'Get a playlist and its accessible songs (owner, collaborators and administrators)',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Playlist public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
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
                                type: 'object',
                                properties: [
                                    'publicId' => new OA\Schema(
                                        type: 'string',
                                        minLength: PublicId::LENGTH,
                                        maxLength: PublicId::LENGTH,
                                        pattern: PublicId::SCHEMA_PATTERN,
                                        example: 'aB3dE5fG7hJ9kL1mN3pQr',
                                    ),
                                    'ownerPublicId' => new OA\Schema(
                                        type: 'string',
                                        minLength: PublicId::LENGTH,
                                        maxLength: PublicId::LENGTH,
                                        pattern: PublicId::SCHEMA_PATTERN,
                                        example: 'oWn3rPubL1cIdExampl_1',
                                    ),
                                    'collaboratorPublicIds' => new OA\Schema(
                                        type: 'array',
                                        items: new OA\Schema(
                                            type: 'string',
                                            minLength: PublicId::LENGTH,
                                            maxLength: PublicId::LENGTH,
                                            pattern: PublicId::SCHEMA_PATTERN,
                                        ),
                                    ),
                                    'collaborators' => new OA\Schema(
                                        type: 'array',
                                        items: new OA\Schema(ref: PlaylistCollaboratorResource::class),
                                    ),
                                    'name' => new OA\Schema(type: 'string', example: 'My Favorites'),
                                    'description' => new OA\Schema(
                                        type: 'string',
                                        nullable: true,
                                        example: 'A collection of my favorite songs',
                                    ),
                                    'isPublic' => new OA\Schema(type: 'boolean', example: true),
                                    'isCollaborative' => new OA\Schema(type: 'boolean', example: false),
                                    'isSmart' => new OA\Schema(type: 'boolean', example: false),
                                    'songCount' => new OA\Schema(
                                        description: 'Number of accessible songs returned in the songs array',
                                        type: 'integer',
                                        minimum: 0,
                                        example: 25,
                                    ),
                                    'coverImages' => new OA\Schema(
                                        description: 'The covers of the first different albums among the songs, in their order',
                                        type: 'array',
                                        items: new OA\Schema(ref: PlaylistCoverResource::class),
                                        maxItems: 4,
                                    ),
                                    'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
                                    'revision' => new OA\Schema(
                                        description: 'Revision of the snapshot used to return songs',
                                        type: 'string',
                                        minLength: 16,
                                        maxLength: 16,
                                        pattern: '^[a-f0-9]{16}$',
                                    ),
                                    'songs' => new OA\Schema(
                                        type: 'array',
                                        items: new OA\Schema(
                                            type: 'object',
                                            properties: [
                                                'publicId' => new OA\Schema(
                                                    type: 'string',
                                                    minLength: PublicId::LENGTH,
                                                    maxLength: PublicId::LENGTH,
                                                    pattern: PublicId::SCHEMA_PATTERN,
                                                ),
                                                'albumId' => new OA\Schema(
                                                    description: 'Album public identifier',
                                                    type: 'string',
                                                    minLength: PublicId::LENGTH,
                                                    maxLength: PublicId::LENGTH,
                                                    pattern: PublicId::SCHEMA_PATTERN,
                                                ),
                                                'position' => new OA\Schema(
                                                    description: 'Stored playlist position',
                                                    type: 'integer',
                                                    example: 0,
                                                ),
                                                'available' => new OA\Schema(
                                                    description: 'Whether the latest scan or ingestion observation marked the source available',
                                                    type: 'boolean',
                                                ),
                                                'title' => new OA\Schema(type: 'string'),
                                                'artistName' => new OA\Schema(type: 'string', nullable: true),
                                                'albumName' => new OA\Schema(type: 'string', nullable: true),
                                                'albumLanguage' => new OA\Schema(
                                                    description: 'Release language stored on the album, unchanged; usually a language code, but tag readers may store free text',
                                                    type: 'string',
                                                    nullable: true,
                                                ),
                                                'year' => new OA\Schema(type: 'integer', nullable: true),
                                                'length' => new OA\Schema(
                                                    description: 'Duration in seconds',
                                                    type: 'number',
                                                    nullable: true,
                                                ),
                                                'track' => new OA\Schema(type: 'integer', nullable: true),
                                                'disc' => new OA\Schema(type: 'integer', nullable: true),
                                                'bitrate' => new OA\Schema(type: 'integer', nullable: true),
                                                'explicit' => new OA\Schema(type: 'boolean'),
                                                'lockedFields' => new OA\Schema(
                                                    type: 'array',
                                                    items: new OA\Schema(type: 'string'),
                                                ),
                                                'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
                                            ],
                                            required: ['available'],
                                        ),
                                    ),
                                ],
                            ),
                        ],
                    ),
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
                response: '403',
                description: 'The actor is neither the owner, a collaborator nor an administrator; the public flag grants no read access',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'show', methods: ['GET'])]
    public function show(string $publicId, Request $request): JsonResponse
    {
        try {
            $resolvedPublicId = PublicId::fromString($publicId);
        } catch (\Throwable) {
            return $this->errorResponse($this->trans('errors.invalid_public_id'));
        }

        $playlist = $this->playlistService->findByPublicId($resolvedPublicId);

        if ($playlist === null) {
            return $this->notFound();
        }

        $this->authorize('VIEW', $playlist);

        $scope = $this->libraryScopes->current();
        $songIds = array_map(
            static fn(PlaylistSong $song) => $song->getSongId(),
            $playlist->getSongs(),
        );
        $songMap = $this->songService->findVisibleByUuids($songIds, $scope);
        $visibleSongIds = array_map(
            static fn(Song $song) => $song->getId(),
            array_values($songMap),
        );
        $artistNames = $this->songService->getVisibleArtistNamesForSongs($visibleSongIds, $scope);
        $albumIds = array_map(
            static fn(Song $song) => $song->getAlbumId(),
            array_values($songMap),
        );
        [$albumTitles, $albumLanguages] = SongResource::albumMaps($this->songService->getVisibleAlbumTitlesAndLanguagesByIds($albumIds, $scope));

        $availability = $this->availability->forSongs(array_values($songMap));
        $songs = [];
        foreach ($playlist->getSongs() as $playlistSong) {
            $song = $songMap[$playlistSong->getSongId()->toString()] ?? null;
            if ($song === null) {
                continue;
            }
            // A playlist names its songs without their file paths, for every viewer.
            $data = SongResource::fromWithMeta($song, $artistNames, $albumTitles, $availability, $albumLanguages)
                |> SongResource::forMember(...);
            $songs[] = array_merge(['position' => $playlistSong->getPosition()], $data);
        }

        return $this->successResponse(array_merge(
            $this->readResource($playlist, $request),
            ['songs' => $songs, 'songCount' => count($songs), 'revision' => $playlist->getRevision()],
        ));
    }

    /**
     * Update playlist metadata.
     */
    #[OA\Operation\Patch(
        path: '/api/playlists/{publicId}',
        summary: 'Update playlist metadata',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Playlist public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(ref: UpdatePlaylistRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Success',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: PlaylistResource::class),
                        ],
                    ),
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
                response: '403',
                description: 'Only the owner may update the playlist',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The playlist changed meanwhile, or the stored playlist holds a value over its size limit (reason member_input_bound)',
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
    #[Route('/{publicId}', name: 'update', methods: ['PATCH'])]
    public function update(string $publicId, #[MapRequestPayload] UpdatePlaylistRequest $payload, Request $request): JsonResponse
    {
        $playlist = $this->resolvePlaylist($publicId);
        if ($playlist === null) {
            return $this->notFound();
        }

        $this->authorize('EDIT', $playlist);

        $name = $payload->name ?? $playlist->getName();
        $description = $payload->description ?? $playlist->getDescription();
        $isPublic = $payload->isPublic ?? $playlist->isPublic();
        $isCollaborative = $payload->isCollaborative ?? $playlist->isCollaborative();

        if (trim($name) === '') {
            return $this->errorResponse('Playlist name cannot be empty.');
        }

        $envelope = $this->commandBus->dispatch(new UpdatePlaylistCommand(
            playlistId: $playlist->getId(),
            name: $name,
            description: $description,
            isPublic: $isPublic,
            isCollaborative: $isCollaborative,
        ));

        $updatedPlaylist = $this->handledPlaylist($envelope, 'update');

        return $this->successResponse($this->readResource($updatedPlaylist, $request));
    }

    /**
     * Delete a playlist.
     */
    #[OA\Operation\Delete(
        path: '/api/playlists/{publicId}',
        summary: 'Delete a playlist',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Playlist public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'Deleted'),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'Only the owner may delete the playlist',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'destroy', methods: ['DELETE'])]
    public function destroy(string $publicId): JsonResponse
    {
        $playlist = $this->resolvePlaylist($publicId);
        if ($playlist === null) {
            return $this->notFound();
        }

        $this->authorize('DELETE', $playlist);

        $this->playlistService->delete($playlist);

        return $this->noContent();
    }

    /**
     * Add a song to a playlist.
     */
    #[OA\Operation\Post(
        path: '/api/playlists/{publicId}/songs',
        summary: 'Add a song to a playlist',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Playlist public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        'songId' => new OA\Schema(
                            type: 'string',
                            minLength: PublicId::LENGTH,
                            maxLength: PublicId::LENGTH,
                            pattern: PublicId::SCHEMA_PATTERN,
                        ),
                    ],
                    required: ['songId'],
                ),
            ),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'Created',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'songId' => new OA\Schema(
                                type: 'string',
                                minLength: PublicId::LENGTH,
                                maxLength: PublicId::LENGTH,
                                pattern: PublicId::SCHEMA_PATTERN,
                                example: 'aB3dE5fG7hJ9kL1mN3pQr',
                            ),
                            'position' => new OA\Schema(type: 'integer', example: 0),
                        ],
                    ),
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
                response: '403',
                description: 'Only the owner, or a collaborator while the playlist is collaborative, may change its songs',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Playlist not found, or the song does not exist or is not visible to the caller',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The playlist changed meanwhile, or it already holds the most songs a playlist may hold (reason song_limit)',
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
    #[Route('/{publicId}/songs', name: 'add_song', methods: ['POST'])]
    public function addSong(string $publicId, #[MapRequestPayload] AddSongRequest $payload): JsonResponse
    {
        $playlist = $this->resolvePlaylist($publicId);
        if ($playlist === null) {
            return $this->notFound();
        }

        $this->authorize('EDIT_SONGS', $playlist);

        try {
            $songPublicId = PublicId::fromString($payload->songId);
        } catch (\Throwable) {
            return $this->errorResponse($this->trans('errors.invalid_song_id_format'));
        }

        $songId = $this->songLookup->findVisibleSongId($songPublicId, $this->libraryScopes->current());
        if ($songId === null) {
            return $this->notFound();
        }

        $actor = $this->security->getUser();
        if (!$actor instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        // The handler answers not-found for a song the actor cannot see, and a
        // duplicate add returns success rather than an error.
        $envelope = $this->commandBus->dispatch(new AddSongCommand(
            playlistId: $playlist->getId(),
            songId: $songId,
            actorUuid: Uuid::fromString($actor->getId()),
            scope: $this->libraryScopes->current(),
        ));

        $updatedPlaylist = $this->handledPlaylist($envelope, 'append');
        $membership = array_find($updatedPlaylist->getSongs(), static fn ($song): bool => $song->getSongId()->equals($songId));
        if ($membership === null) {
            throw new \LogicException('Playlist append did not return the requested song.');
        }

        return $this->created([
            'songId' => $songPublicId->toString(),
            'position' => $membership->getPosition(),
        ]);
    }

    /**
     * Remove a song from a playlist.
     */
    #[OA\Operation\Delete(
        path: '/api/playlists/{publicId}/songs/{songId}',
        summary: 'Remove a song from a playlist',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Playlist public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
            new OA\Parameter(
                name: 'songId',
                in: 'path',
                description: 'Song public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'Deleted'),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'Only the owner, or a collaborator while the playlist is collaborative, may change its songs',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/songs/{songId}', name: 'remove_song', methods: ['DELETE'])]
    public function removeSong(string $publicId, string $songId): JsonResponse
    {
        $playlist = $this->resolvePlaylist($publicId);
        if ($playlist === null) {
            return $this->notFound();
        }

        $this->authorize('EDIT_SONGS', $playlist);

        try {
            $songPublicId = PublicId::fromString($songId);
        } catch (\Throwable) {
            return $this->errorResponse($this->trans('errors.invalid_song_id'));
        }

        $resolvedSongId = $this->songLookup->findVisibleSongId($songPublicId, $this->libraryScopes->current());
        if ($resolvedSongId === null) {
            return $this->notFound();
        }

        $this->commandBus->dispatch(new RemoveSongCommand(
            playlistId: $playlist->getId(),
            songId: $resolvedSongId,
        ));

        return $this->noContent();
    }

    /**
     * Add a collaborator. Only the owner may; adding a user who already collaborates changes nothing.
     */
    #[OA\Operation\Put(
        path: '/api/playlists/{publicId}/collaborators/{userPublicId}',
        summary: 'Add a collaborator to a playlist',
        description: 'Only the owner may add collaborators. A collaborator may view the playlist, and may change its songs while the playlist is collaborative. Adding a user who already collaborates changes nothing.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Playlist public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
            new OA\Parameter(
                name: 'userPublicId',
                in: 'path',
                description: "The user's public id",
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The user is a collaborator'),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'Only the owner may manage the collaborators',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Playlist not found, the value is not a public id, or no user has it',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The playlist kept changing during the addition, or it already has the most collaborators a playlist may have (reason collaborator_limit)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'The owner named themself',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/collaborators/{userPublicId}', name: 'add_collaborator', requirements: ['userPublicId' => PublicId::PATTERN], methods: ['PUT'])]
    public function addCollaborator(string $publicId, string $userPublicId): JsonResponse
    {
        $playlist = $this->resolvePlaylist($publicId);
        if ($playlist === null) {
            return $this->notFound();
        }

        $this->authorize('MANAGE_COLLABORATORS', $playlist);

        $actor = $this->security->getUser();
        if (!$actor instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $this->commandBus->dispatch(new AddCollaboratorCommand(
            playlistId: $playlist->getId(),
            userPublicId: PublicId::fromString($userPublicId),
            actorUuid: Uuid::fromString($actor->getId()),
        ));

        return $this->noContent();
    }

    /**
     * Remove a collaborator. The owner may remove any, and removing a user who does not
     * collaborate changes nothing. Anyone else must be a collaborator, asked of the voter
     * before the named user is looked up, and may remove only their own row: leaving.
     */
    #[OA\Operation\Delete(
        path: '/api/playlists/{publicId}/collaborators/{userPublicId}',
        summary: 'Remove a collaborator from a playlist',
        description: 'The owner may remove any collaborator; a collaborator may remove their own row to leave. Removing a user who does not collaborate changes nothing.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Playlist public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
            new OA\Parameter(
                name: 'userPublicId',
                in: 'path',
                description: "The user's public id",
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The user is not a collaborator'),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'Only the owner may remove another user; only a collaborator may leave',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Playlist not found, the value is not a public id, or no user has it',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/collaborators/{userPublicId}', name: 'remove_collaborator', requirements: ['userPublicId' => PublicId::PATTERN], methods: ['DELETE'])]
    public function removeCollaborator(string $publicId, string $userPublicId): JsonResponse
    {
        $playlist = $this->resolvePlaylist($publicId);
        if ($playlist === null) {
            return $this->notFound();
        }

        $resolvedUserPublicId = PublicId::fromString($userPublicId);
        if (!$this->security->isGranted('MANAGE_COLLABORATORS', $playlist)) {
            // Not the owner: only a collaborator may leave, and only by naming their own row.
            $this->authorize('LEAVE', $playlist);
            $userId = $this->collaborators->userId($resolvedUserPublicId);
            $actor = $this->security->getUser();
            if (!$actor instanceof AuthenticatedUserIdentityInterface || !$userId->equals(Uuid::fromString($actor->getId()))) {
                throw new AccessDeniedException(self::REFUSAL_MESSAGES['MANAGE_COLLABORATORS']);
            }
        }

        $this->commandBus->dispatch(new RemoveCollaboratorCommand(
            playlistId: $playlist->getId(),
            userPublicId: $resolvedUserPublicId,
        ));

        return $this->noContent();
    }

    /**
     * Reorder songs in a playlist.
     */
    #[OA\Operation\Post(
        path: '/api/playlists/{publicId}/reorder',
        summary: 'Reorder songs in a playlist',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Playlist public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        'expectedRevision' => new OA\Schema(
                            description: 'Revision returned with the displayed playlist order',
                            type: 'string',
                            minLength: 16,
                            maxLength: 16,
                            pattern: '^[a-f0-9]{16}$',
                        ),
                        'songIds' => new OA\Schema(
                            description: 'Ordered array of song public IDs',
                            type: 'array',
                            items: new OA\Schema(
                                type: 'string',
                                minLength: PublicId::LENGTH,
                                maxLength: PublicId::LENGTH,
                                pattern: PublicId::SCHEMA_PATTERN,
                            ),
                        ),
                    ],
                    required: ['songIds', 'expectedRevision'],
                ),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Success',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'revision' => new OA\Schema(
                                        type: 'string',
                                        minLength: 16,
                                        maxLength: 16,
                                        pattern: '^[a-f0-9]{16}$',
                                    ),
                                    'message' => new OA\Schema(type: 'string', example: 'Songs reordered successfully.'),
                                ],
                            ),
                        ],
                    ),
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
                response: '403',
                description: 'Only the owner, or a collaborator while the playlist is collaborative, may change its songs',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The playlist changed; refresh it before reordering',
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
    #[Route('/{publicId}/reorder', name: 'reorder', methods: ['POST'])]
    public function reorder(string $publicId, #[MapRequestPayload] ReorderSongsRequest $payload): JsonResponse
    {
        $playlist = $this->resolvePlaylist($publicId);
        if ($playlist === null) {
            return $this->notFound();
        }

        $this->authorize('EDIT_SONGS', $playlist);

        try {
            $publicIds = array_map(static fn(string $id) => PublicId::fromString($id), $payload->songIds);
        } catch (\Throwable) {
            return $this->errorResponse($this->trans('errors.invalid_song_ids_format'));
        }

        $scope = $this->libraryScopes->current();
        $songIds = [];
        foreach ($publicIds as $songPublicId) {
            $songId = $this->songLookup->findVisibleSongId($songPublicId, $scope);
            if ($songId === null) {
                return $this->notFound();
            }
            $songIds[] = $songId;
        }

        $actor = $this->security->getUser();
        if (!$actor instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $envelope = $this->commandBus->dispatch(new ReorderSongsCommand(
            playlistId: $playlist->getId(),
            actorUuid: Uuid::fromString($actor->getId()),
            songIds: $songIds,
            expectedRevision: $payload->expectedRevision,
        ));
        $revision = $envelope->last(HandledStamp::class)?->getResult();
        if (!is_string($revision)) {
            throw new \LogicException('Playlist reorder did not return a revision.');
        }

        return $this->successResponse(['message' => $this->trans('success.reordered', domain: 'playlist'), 'revision' => $revision]);
    }

    private function handledPlaylist(Envelope $envelope, string $operation): Playlist
    {
        $playlist = $envelope->last(HandledStamp::class)?->getResult();
        if (!$playlist instanceof Playlist) {
            throw new \LogicException(sprintf('Playlist %s did not return a playlist.', $operation));
        }

        return $playlist;
    }

    /**
     * Resolve a playlist by its public ID and load its songs.
     */
    private function resolvePlaylist(string $publicId): ?Playlist
    {
        try {
            $resolvedPublicId = PublicId::fromString($publicId);
        } catch (\Throwable) {
            return null;
        }

        return $this->playlistService->findByPublicId($resolvedPublicId);
    }

    /**
     * The playlist as the caller reads it: public ids for the owner and collaborators,
     * and the caller's visible song count.
     *
     * @return array<string, mixed>
     */
    private function readResource(Playlist $playlist, Request $request): array
    {
        $view = $this->playlistService->findRead($playlist->getId(), $this->libraryScopes->current())
            ?? throw new \LogicException(sprintf('Playlist %s vanished while answering.', $playlist->getId()->toString()));

        return PlaylistResource::at($this->publicOrigins->forRequest($request), $view);
    }

    /**
     * Asks the playlist voter and refuses with the attribute's message.
     *
     * @param key-of<self::REFUSAL_MESSAGES> $attribute
     */
    private function authorize(string $attribute, Playlist $playlist): void
    {
        if (!$this->security->isGranted($attribute, $playlist)) {
            throw new AccessDeniedException(self::REFUSAL_MESSAGES[$attribute]);
        }
    }
}

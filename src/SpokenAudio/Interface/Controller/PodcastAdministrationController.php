<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Controller;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Interface\Attribute\CliCounterpart;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\DispatchesMessagesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\DTO\ValidationError;
use App\Shared\Interface\Request\QueryParameters;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Command\CorrectEpisodeCommand;
use App\SpokenAudio\Application\Command\CorrectShowCommand;
use App\SpokenAudio\Application\Command\SetShowCoverCommand;
use App\SpokenAudio\Application\Exception\InvalidCorrectionException;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Port\PodcastCatalogReadInterface;
use App\SpokenAudio\Interface\Request\CorrectPodcastEpisodeRequest;
use App\SpokenAudio\Interface\Request\CorrectPodcastShowRequest;
use App\SpokenAudio\Interface\Resource\AdministeredPodcastEpisodeResource;
use App\SpokenAudio\Interface\Resource\AdministeredPodcastShowResource;
use App\SpokenAudio\Interface\Resource\PodcastEpisodeReviewResource;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Admin - Podcasts', description: 'Corrections of podcast shows and episodes')]
#[Route('/api/admin/podcasts', name: 'admin_podcast_', requirements: ['publicId' => PublicId::PATTERN])]
#[IsGranted('ROLE_ADMIN')]
final readonly class PodcastAdministrationController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;

    public function __construct(
        private PodcastCatalogReadInterface $catalog,
        private MessageBusInterface $bus,
    ) {}

    #[OA\Operation\Get(
        path: '/api/admin/podcasts/shows/{publicId}',
        operationId: 'adminPodcastShowShow',
        summary: 'Show a podcast show with what was corrected',
        description: 'Also answers a show none of whose episodes is there.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Show public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The show',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredPodcastShowResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Show not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/shows/{publicId}', name: 'show_show', methods: ['GET'])]
    #[CliCounterpart('app:podcast:list')]
    public function show(string $publicId): JsonResponse
    {
        return PublicId::fromString($publicId) |> $this->showOf(...);
    }

    #[OA\Operation\Patch(
        path: '/api/admin/podcasts/shows/{publicId}',
        operationId: 'adminPodcastShowCorrect',
        summary: 'Correct what a podcast show is',
        description: 'Corrected fields survive a rescan, whatever tags, folders and other files say.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Show public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: CorrectPodcastShowRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The corrected show',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredPodcastShowResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Show not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'No field, an empty title, or a text that is too long',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/shows/{publicId}', name: 'show_correct', methods: ['PATCH'])]
    #[CliCounterpart('app:podcast:show:correct')]
    public function correctShow(#[MapRequestPayload] CorrectPodcastShowRequest $payload, Request $request, string $publicId): JsonResponse
    {
        $id = PublicId::fromString($publicId);
        $this->dispatch(new CorrectShowCommand($id, $payload->change($request)));

        return $this->showOf($id);
    }

    #[OA\Operation\Post(
        path: '/api/admin/podcasts/shows/{publicId}/cover',
        operationId: 'adminPodcastShowCoverSet',
        summary: 'Choose the cover of a podcast show',
        description: 'The picture survives a rescan, whatever pictures the folder and the episodes hold.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Show public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    type: 'object',
                    properties: ['cover' => new OA\Schema(description: 'Image file (jpeg, png, or webp, max 10 MB)', type: 'string', format: 'binary')],
                    required: ['cover'],
                ),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The show with its new cover',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredPodcastShowResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Show not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'No file, one that is too large, or no picture',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/shows/{publicId}/cover', name: 'show_cover_set', methods: ['POST'])]
    #[CliCounterpart('app:podcast:cover:set')]
    public function setCover(Request $request, string $publicId): JsonResponse
    {
        $id = PublicId::fromString($publicId);
        $file = $request->files->get('cover');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw InvalidCorrectionException::because('cover');
        }
        $this->dispatch(new SetShowCoverCommand($id, $file->getPathname()));

        return $this->showOf($id);
    }

    #[OA\Operation\Get(
        path: '/api/admin/podcasts/shows/{publicId}/episodes',
        operationId: 'adminPodcastShowEpisodes',
        summary: 'List all episodes of a podcast show, the newest first',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Show public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'q', in: 'query', description: 'Words of the title', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The episodes, also those that cannot be played or are gone',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AdministeredPodcastEpisodeResource::class))],
                                required: ['data'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid page or limit',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Show not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/shows/{publicId}/episodes', name: 'show_episodes', methods: ['GET'])]
    #[CliCounterpart('app:podcast:list')]
    public function episodesOf(Request $request, string $publicId): JsonResponse
    {
        $pagination = QueryParameters::page($request->query);
        $options = SearchOptions::create($request->query->getString('q'), $pagination->limit, $pagination->offset);
        $id = PublicId::fromString($publicId);

        return $this->page($request, $this->catalog->episodesOf($id, $options) ?? throw PodcastNotFoundException::show($id), AdministeredPodcastEpisodeResource::class);
    }

    #[OA\Operation\Get(
        path: '/api/admin/podcasts/episodes/{publicId}',
        operationId: 'adminPodcastEpisodeShow',
        summary: 'Show an episode with its file and what was corrected',
        description: 'Also answers an episode whose file is gone.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Episode public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The episode',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredPodcastEpisodeResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Episode not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/episodes/{publicId}', name: 'episode_show', methods: ['GET'])]
    #[CliCounterpart('app:podcast:list')]
    public function episode(string $publicId): JsonResponse
    {
        return PublicId::fromString($publicId) |> $this->episodeOf(...);
    }

    #[OA\Operation\Patch(
        path: '/api/admin/podcasts/episodes/{publicId}',
        operationId: 'adminPodcastEpisodeCorrect',
        summary: 'Correct what an episode is',
        description: 'Corrected fields survive a rescan, whatever tags, names and other files say.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Episode public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: CorrectPodcastEpisodeRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The corrected episode',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredPodcastEpisodeResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Episode not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'No field, an empty title, an impossible date or number, or a text that is too long',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/episodes/{publicId}', name: 'episode_correct', methods: ['PATCH'])]
    #[CliCounterpart('app:podcast:episode:correct')]
    public function correctEpisode(#[MapRequestPayload] CorrectPodcastEpisodeRequest $payload, Request $request, string $publicId): JsonResponse
    {
        $id = PublicId::fromString($publicId);
        $this->dispatch(new CorrectEpisodeCommand($id, $payload->change($request)));

        return $this->episodeOf($id);
    }

    #[OA\Operation\Get(
        path: '/api/admin/podcasts/review',
        operationId: 'adminPodcastReview',
        summary: 'List episodes that cannot be played, and those whose date only the time of their file tells',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'What to look at, by show',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PodcastEpisodeReviewResource::class))],
                                required: ['data'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid page or limit',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/review', name: 'review', methods: ['GET'])]
    #[CliCounterpart('app:podcast:review')]
    public function review(Request $request): JsonResponse
    {
        $pagination = QueryParameters::page($request->query);

        return $this->page($request, SearchOptions::create('', $pagination->limit, $pagination->offset) |> $this->catalog->reviews(...), PodcastEpisodeReviewResource::class);
    }

    private function showOf(PublicId $id): JsonResponse
    {
        $show = $this->catalog->show($id) ?? throw PodcastNotFoundException::show($id);

        return $this->answer(['data' => AdministeredPodcastShowResource::from($show)]);
    }

    private function episodeOf(PublicId $id): JsonResponse
    {
        $episode = $this->catalog->episode($id) ?? throw PodcastNotFoundException::episode($id);

        return $this->answer(['data' => AdministeredPodcastEpisodeResource::from($episode)]);
    }

    /** @param class-string<AbstractResource> $resource */
    private function page(Request $request, SearchResult $result, string $resource): JsonResponse
    {
        $pagination = QueryParameters::page($request->query);

        return $this->answer($resource::paginate(
            items: $result->getItems(),
            currentPage: $pagination->page,
            lastPage: $pagination->lastPage($result->getTotal()),
            perPage: $pagination->limit,
            total: $result->getTotal(),
        )->toArray());
    }

    /** @param array<string, mixed> $answer */
    private function answer(array $answer): JsonResponse
    {
        return $this->json($answer, headers: ['Cache-Control' => 'private, no-store']);
    }
}

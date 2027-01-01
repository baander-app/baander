<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\DispatchesMessagesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\DTO\ValidationError;
use App\Shared\Interface\Request\QueryParameters;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Command\ReportEpisodePositionCommand;
use App\SpokenAudio\Application\Command\SetEpisodeFinishedCommand;
use App\SpokenAudio\Application\Command\SetShowMessagesCommand;
use App\SpokenAudio\Application\Command\SetShowOrderCommand;
use App\SpokenAudio\Application\Command\SetShowSpeedCommand;
use App\SpokenAudio\Application\Port\MemberPodcastsInterface;
use App\SpokenAudio\Application\Query\ShowListing;
use App\SpokenAudio\Application\Query\ShowOrder;
use App\SpokenAudio\Interface\Request\ListeningPositionRequest;
use App\SpokenAudio\Interface\Request\SetPodcastEpisodeFinishedRequest;
use App\SpokenAudio\Interface\Request\SetPodcastShowMessagesRequest;
use App\SpokenAudio\Interface\Request\SetPodcastShowOrderRequest;
use App\SpokenAudio\Interface\Request\SetPodcastShowSpeedRequest;
use App\SpokenAudio\Interface\Resource\ContinuedPodcastEpisodeResource;
use App\SpokenAudio\Interface\Resource\ListeningStateResource;
use App\SpokenAudio\Interface\Resource\PodcastEpisodeDetailResource;
use App\SpokenAudio\Interface\Resource\PodcastEpisodeResource;
use App\SpokenAudio\Interface\Resource\PodcastShowChoiceResource;
use App\SpokenAudio\Interface\Resource\PodcastShowDetailResource;
use App\SpokenAudio\Interface\Resource\PodcastShowResource;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Podcasts', description: 'Podcast shows and episodes, and where the member stands in them')]
#[Route(requirements: ['publicId' => PublicId::PATTERN])]
final readonly class PodcastController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;

    public function __construct(
        private MemberPodcastsInterface $podcasts,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private MessageBusInterface $bus,
    ) {}

    #[OA\Operation\Get(
        path: '/api/podcasts/shows',
        operationId: 'podcastShowIndex',
        summary: 'List podcast shows',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Words of the title or the author', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'library', in: 'query', description: 'Library public ID', schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'sort', in: 'query', description: 'Without it by title', schema: new OA\Schema(type: 'string', enum: [ShowOrder::class])),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Shows of which an episode is there',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PodcastShowResource::class))],
                                required: ['data'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid page, limit, library or order',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/shows', name: 'podcast_show_index', methods: ['GET'])]
    public function shows(Request $request): JsonResponse
    {
        $sort = QueryParameters::optionalChoice($request->query, 'sort', array_column(ShowOrder::cases(), 'value'));

        return $this->page($request, $this->podcasts->shows(
            new ShowListing(
                self::options($request),
                $sort === null ? ShowOrder::Title : ShowOrder::from($sort),
                QueryParameters::optionalPublicId($request->query, 'library'),
            ),
            $this->scopes->current(),
        ), PodcastShowResource::class);
    }

    #[OA\Operation\Get(
        path: '/api/podcasts/shows/{publicId}',
        operationId: 'podcastShowShow',
        summary: 'Get a podcast show',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Show public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The show',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PodcastShowDetailResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Show not found, or no episode of it can be played',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/shows/{publicId}', name: 'podcast_show_show', methods: ['GET'])]
    public function show(string $publicId): JsonResponse
    {
        $show = $this->podcasts->show(PublicId::fromString($publicId), $this->scopes->current(), $this->member());

        return $show === null ? $this->notFound() : $this->answer(['data' => PodcastShowDetailResource::from($show)]);
    }

    #[OA\Operation\Get(
        path: '/api/podcasts/shows/{publicId}/episodes',
        operationId: 'podcastShowEpisodes',
        summary: 'List the episodes of a show',
        description: 'In the order that the member chose for the show, the newest first without a choice.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Show public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'q', in: 'query', description: 'Words of the title', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The episodes that can be played',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PodcastEpisodeResource::class))],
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
                response: '404',
                description: 'Show not found, or no episode of it can be played',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/shows/{publicId}/episodes', name: 'podcast_show_episodes', methods: ['GET'])]
    public function episodesOf(Request $request, string $publicId): JsonResponse
    {
        $episodes = $this->podcasts->episodesOf(PublicId::fromString($publicId), self::options($request), $this->scopes->current(), $this->member());

        return $episodes === null ? $this->notFound() : $this->page($request, $episodes, PodcastEpisodeResource::class);
    }

    #[OA\Operation\Put(
        path: '/api/podcasts/shows/{publicId}/order',
        operationId: 'podcastShowOrder',
        summary: 'Choose whether a show lists its oldest or its newest episode first',
        description: 'With the oldest first, Continue Listening offers the episode that follows the last finished one.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Show public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SetPodcastShowOrderRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'How the member hears the show',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PodcastShowChoiceResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Show not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid order',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/shows/{publicId}/order', name: 'podcast_show_order', methods: ['PUT'])]
    public function order(#[MapRequestPayload] SetPodcastShowOrderRequest $payload, string $publicId): JsonResponse
    {
        return $this->choice(new SetShowOrderCommand($this->member(), PublicId::fromString($publicId), $this->scopes->current(), $payload->oldestFirst));
    }

    #[OA\Operation\Put(
        path: '/api/podcasts/shows/{publicId}/speed',
        operationId: 'podcastShowSpeed',
        summary: 'Set how fast the episodes of a show play for the member',
        description: 'The default speed is the setting spoken_audio.speed_percent at /api/user/settings.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Show public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SetPodcastShowSpeedRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'How the member hears the show',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PodcastShowChoiceResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Show not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid speed',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/shows/{publicId}/speed', name: 'podcast_show_speed', methods: ['PUT'])]
    public function speed(#[MapRequestPayload] SetPodcastShowSpeedRequest $payload, string $publicId): JsonResponse
    {
        return $this->choice(new SetShowSpeedCommand($this->member(), PublicId::fromString($publicId), $this->scopes->current(), $payload->speed));
    }

    #[OA\Operation\Put(
        path: '/api/podcasts/shows/{publicId}/messages',
        operationId: 'podcastShowMessages',
        summary: 'Choose whether the member is told about new episodes of a show',
        description: 'Off at first. A message comes when an episode is filed that came out after all the show had.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Show public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SetPodcastShowMessagesRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'How the member hears the show',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PodcastShowChoiceResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Show not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid choice',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/shows/{publicId}/messages', name: 'podcast_show_messages', methods: ['PUT'])]
    public function messages(#[MapRequestPayload] SetPodcastShowMessagesRequest $payload, string $publicId): JsonResponse
    {
        return $this->choice(new SetShowMessagesCommand($this->member(), PublicId::fromString($publicId), $this->scopes->current(), $payload->notify));
    }

    #[OA\Operation\Get(
        path: '/api/podcasts/episodes',
        operationId: 'podcastEpisodeIndex',
        summary: 'List the episodes of all shows, the newest first',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Words of the title, or of the title or the author of the show', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'library', in: 'query', description: 'Library public ID', schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The episodes that can be played',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PodcastEpisodeResource::class))],
                                required: ['data'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid page, limit or library',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/episodes', name: 'podcast_episode_index', methods: ['GET'])]
    public function episodes(Request $request): JsonResponse
    {
        return $this->page($request, $this->podcasts->episodes(
            self::options($request),
            $this->scopes->current(),
            $this->member(),
            QueryParameters::optionalPublicId($request->query, 'library'),
        ), PodcastEpisodeResource::class);
    }

    #[OA\Operation\Get(
        path: '/api/podcasts/episodes/{publicId}',
        operationId: 'podcastEpisodeShow',
        summary: 'Get an episode with its description and chapters',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Episode public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The episode',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PodcastEpisodeDetailResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Episode not found, or it cannot be played',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/episodes/{publicId}', name: 'podcast_episode_show', methods: ['GET'])]
    public function episode(string $publicId): JsonResponse
    {
        $episode = $this->podcasts->episode(PublicId::fromString($publicId), $this->scopes->current(), $this->member());

        return $episode === null ? $this->notFound() : $this->answer(['data' => PodcastEpisodeDetailResource::from($episode)]);
    }

    #[OA\Operation\Get(
        path: '/api/user/continue-listening/episodes',
        operationId: 'getContinueListeningEpisodes',
        summary: 'List the podcast episodes to continue with, the last played first',
        description: 'These are the episodes that the member started and did not finish. A show with the oldest episode first of which none is started adds the one that follows the last finished one.',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Started episodes, and the next ones of shows with the oldest episode first',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: ContinuedPodcastEpisodeResource::class))],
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
        ],
    )]
    #[Route('/api/user/continue-listening/episodes', name: 'member_continue_listening_episodes', methods: ['GET'])]
    public function continueListening(Request $request): JsonResponse
    {
        return $this->page(
            $request,
            $this->podcasts->continueListening(self::options($request), $this->scopes->current(), $this->member()),
            ContinuedPodcastEpisodeResource::class,
        );
    }

    #[OA\Operation\Put(
        path: '/api/podcasts/episodes/{publicId}/position',
        operationId: 'podcastEpisodePosition',
        summary: 'Report where the member is in an episode',
        description: 'The file has the ID of the episode. The last minute finishes the episode, and the first 30 seconds of one that was not started store nothing.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Episode public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: ListeningPositionRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The stored state, which is that of a newer report if there is one',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: ListeningStateResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Episode not found, or the file is not its own',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid file, offset or time',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/episodes/{publicId}/position', name: 'podcast_episode_position', methods: ['PUT'])]
    public function position(#[MapRequestPayload] ListeningPositionRequest $payload, string $publicId): JsonResponse
    {
        return $this->state(new ReportEpisodePositionCommand(
            member: $this->member(),
            episode: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            file: PublicId::fromString($payload->file),
            offset: $payload->offsetMs,
            observedAt: $payload->observedTime(),
        ));
    }

    #[OA\Operation\Put(
        path: '/api/podcasts/episodes/{publicId}/finished',
        operationId: 'podcastEpisodeFinished',
        summary: 'Mark an episode as finished, or as not started',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Episode public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SetPodcastEpisodeFinishedRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The stored state',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: ListeningStateResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Episode not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid mark',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/episodes/{publicId}/finished', name: 'podcast_episode_finished', methods: ['PUT'])]
    public function finished(#[MapRequestPayload] SetPodcastEpisodeFinishedRequest $payload, string $publicId): JsonResponse
    {
        return $this->state(new SetEpisodeFinishedCommand($this->member(), PublicId::fromString($publicId), $this->scopes->current(), $payload->finished));
    }

    private function state(ReportEpisodePositionCommand|SetEpisodeFinishedCommand $command): JsonResponse
    {
        return $this->answer(['data' => ListeningStateResource::from($this->dispatch($command))]);
    }

    private function choice(SetShowOrderCommand|SetShowSpeedCommand|SetShowMessagesCommand $command): JsonResponse
    {
        return $this->answer(['data' => PodcastShowChoiceResource::from($this->dispatch($command))]);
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

    private static function options(Request $request): SearchOptions
    {
        $pagination = QueryParameters::page($request->query);

        return SearchOptions::create($request->query->getString('q'), $pagination->limit, $pagination->offset);
    }

    private function member(): Uuid
    {
        $member = $this->security->getUser();

        return $member instanceof AuthenticatedUserIdentityInterface
            ? Uuid::fromString($member->getId())
            : throw new UnauthorizedHttpException('Bearer');
    }

    /** @param array<string, mixed> $answer */
    private function answer(array $answer): JsonResponse
    {
        return $this->json($answer, headers: ['Cache-Control' => 'private, no-store']);
    }
}

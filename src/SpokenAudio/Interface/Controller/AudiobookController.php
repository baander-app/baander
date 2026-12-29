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
use App\SpokenAudio\Application\Command\ReportListeningPositionCommand;
use App\SpokenAudio\Application\Command\SetBookFinishedCommand;
use App\SpokenAudio\Application\Command\SetListeningSpeedCommand;
use App\SpokenAudio\Application\Port\MemberAudiobooksInterface;
use App\SpokenAudio\Application\Query\BookListing;
use App\SpokenAudio\Application\Query\BookOrder;
use App\SpokenAudio\Interface\Request\ListeningPositionRequest;
use App\SpokenAudio\Interface\Request\SetAudiobookFinishedRequest;
use App\SpokenAudio\Interface\Request\SetAudiobookSpeedRequest;
use App\SpokenAudio\Interface\Resource\AudiobookDetailResource;
use App\SpokenAudio\Interface\Resource\AudiobookGroupResource;
use App\SpokenAudio\Interface\Resource\AudiobookResource;
use App\SpokenAudio\Interface\Resource\ListeningStateResource;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Audiobooks', description: 'Audiobooks, and where the member stands in them')]
#[Route(requirements: ['publicId' => PublicId::PATTERN])]
final readonly class AudiobookController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;

    public function __construct(
        private MemberAudiobooksInterface $books,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private MessageBusInterface $bus,
    ) {}

    #[OA\Operation\Get(
        path: '/api/audiobooks',
        operationId: 'audiobookIndex',
        summary: 'List audiobooks',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Words of the title, the series, or the name of an author or a narrator', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'library', in: 'query', description: 'Library public ID', schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'author', in: 'query', description: 'Name of an author, in any spelling', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'series', in: 'query', description: 'Name of a series, in any spelling', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'sort', in: 'query', description: 'Without it by title, and the books of one series by their place in it', schema: new OA\Schema(type: 'string', enum: [BookOrder::class])),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Audiobooks with a file that is there',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AudiobookResource::class))],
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
    #[Route('/api/audiobooks', name: 'audiobook_index', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $query = $request->query;
        $series = $query->getString('series') ?: null;
        $sort = QueryParameters::optionalChoice($query, 'sort', array_column(BookOrder::cases(), 'value'));

        return $this->page($request, $this->books->books(
            new BookListing(
                self::options($request),
                $sort !== null ? BookOrder::from($sort) : ($series === null ? BookOrder::Title : BookOrder::Place),
                QueryParameters::optionalPublicId($query, 'library'),
                $query->getString('author') ?: null,
                $series,
            ),
            $this->scopes->current(),
            $this->member(),
        ), AudiobookResource::class);
    }

    #[OA\Operation\Get(
        path: '/api/audiobooks/authors',
        operationId: 'audiobookAuthorIndex',
        summary: 'List the authors of audiobooks by name',
        description: 'Spellings that differ in case, accents, spaces and dots are one author.',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Part of the name', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'library', in: 'query', description: 'Library public ID', schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Authors of books with a file that is there',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AudiobookGroupResource::class))],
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
    #[Route('/api/audiobooks/authors', name: 'audiobook_author_index', methods: ['GET'])]
    public function authors(Request $request): JsonResponse
    {
        return $this->page($request, $this->books->authors(
            self::options($request),
            $this->scopes->current(),
            QueryParameters::optionalPublicId($request->query, 'library'),
        ), AudiobookGroupResource::class);
    }

    #[OA\Operation\Get(
        path: '/api/audiobooks/series',
        operationId: 'audiobookSeriesIndex',
        summary: 'List the series of audiobooks by name',
        description: 'A series is known by its name alone.',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Part of the name', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'library', in: 'query', description: 'Library public ID', schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Series with a book of which a file is there',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AudiobookGroupResource::class))],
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
    #[Route('/api/audiobooks/series', name: 'audiobook_series_index', methods: ['GET'])]
    public function series(Request $request): JsonResponse
    {
        return $this->page($request, $this->books->series(
            self::options($request),
            $this->scopes->current(),
            QueryParameters::optionalPublicId($request->query, 'library'),
        ), AudiobookGroupResource::class);
    }

    #[OA\Operation\Get(
        path: '/api/audiobooks/{publicId}',
        operationId: 'audiobookShow',
        summary: 'Get an audiobook with its chapters and files',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Audiobook public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The audiobook',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AudiobookDetailResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Audiobook not found, or none of its files can be played',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/audiobooks/{publicId}', name: 'audiobook_show', methods: ['GET'])]
    public function show(string $publicId): JsonResponse
    {
        $book = $this->books->book(PublicId::fromString($publicId), $this->scopes->current(), $this->member());

        return $book === null ? $this->notFound() : $this->answer(['data' => AudiobookDetailResource::from($book)]);
    }

    #[OA\Operation\Get(
        path: '/api/user/continue-listening',
        operationId: 'getContinueListening',
        summary: 'List the audiobooks that the member started and did not finish, the last played first',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Started audiobooks',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AudiobookResource::class))],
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
    #[Route('/api/user/continue-listening', name: 'member_continue_listening', methods: ['GET'])]
    public function continueListening(Request $request): JsonResponse
    {
        return $this->page(
            $request,
            $this->books->continueListening(self::options($request), $this->scopes->current(), $this->member()),
            AudiobookResource::class,
        );
    }

    #[OA\Operation\Put(
        path: '/api/audiobooks/{publicId}/position',
        operationId: 'audiobookPosition',
        summary: 'Report where the member is in an audiobook',
        description: 'The last minute finishes the book, so that it opens at its beginning again. The first 30 seconds of a book that was not started store nothing.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Audiobook public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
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
                description: 'Audiobook not found, or it does not play this file',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid file, offset or time',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/audiobooks/{publicId}/position', name: 'audiobook_position', methods: ['PUT'])]
    public function position(#[MapRequestPayload] ListeningPositionRequest $payload, string $publicId): JsonResponse
    {
        return $this->state(new ReportListeningPositionCommand(
            member: $this->member(),
            book: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            file: PublicId::fromString($payload->file),
            offset: $payload->offsetMs,
            observedAt: $payload->observedTime(),
        ));
    }

    #[OA\Operation\Put(
        path: '/api/audiobooks/{publicId}/finished',
        operationId: 'audiobookFinished',
        summary: 'Mark an audiobook as finished, or as not started',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Audiobook public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SetAudiobookFinishedRequest::class)),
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
                description: 'Audiobook not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid mark',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/audiobooks/{publicId}/finished', name: 'audiobook_finished', methods: ['PUT'])]
    public function finished(#[MapRequestPayload] SetAudiobookFinishedRequest $payload, string $publicId): JsonResponse
    {
        return $this->state(new SetBookFinishedCommand(
            member: $this->member(),
            book: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            finished: $payload->finished,
        ));
    }

    #[OA\Operation\Put(
        path: '/api/audiobooks/{publicId}/speed',
        operationId: 'audiobookSpeed',
        summary: 'Set how fast an audiobook plays for the member',
        description: 'The default speed is the setting spoken_audio.speed_percent at /api/user/settings.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Audiobook public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SetAudiobookSpeedRequest::class)),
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
                description: 'Audiobook not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid speed',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/audiobooks/{publicId}/speed', name: 'audiobook_speed', methods: ['PUT'])]
    public function speed(#[MapRequestPayload] SetAudiobookSpeedRequest $payload, string $publicId): JsonResponse
    {
        return $this->state(new SetListeningSpeedCommand(
            member: $this->member(),
            book: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            speed: $payload->speed,
        ));
    }

    private function state(ReportListeningPositionCommand|SetBookFinishedCommand|SetListeningSpeedCommand $command): JsonResponse
    {
        return $this->answer(['data' => ListeningStateResource::from($this->dispatch($command))]);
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

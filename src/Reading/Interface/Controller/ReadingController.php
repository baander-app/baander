<?php

declare(strict_types=1);

namespace App\Reading\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Reading\Application\Command\ReportReadingPositionCommand;
use App\Reading\Application\Command\SetIssueReadCommand;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Application\Query\IssueOrder;
use App\Reading\Application\Query\PublicationOrder;
use App\Reading\Interface\Request\ReadingPositionRequest;
use App\Reading\Interface\Request\SetIssueReadRequest;
use App\Reading\Interface\Resource\IssueDetailResource;
use App\Reading\Interface\Resource\IssueSummaryResource;
use App\Reading\Interface\Resource\PublicationResource;
use App\Reading\Interface\Resource\ReadingStateResource;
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
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Reading', description: 'Magazines, newspapers and other publications, and where the member stands in them')]
#[Route(requirements: ['publicId' => PublicId::PATTERN])]
final readonly class ReadingController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;

    public function __construct(
        private ReadingCatalogReadInterface $catalog,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private MessageBusInterface $bus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/reading/publications',
        operationId: 'readingPublicationIndex',
        summary: 'List publications by title',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Part of the title', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'library', in: 'query', description: 'Library public ID', schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'sort', in: 'query', description: 'Without it by title; `loved_desc` puts the titles first that the member loves', schema: new OA\Schema(type: 'string', enum: [PublicationOrder::class])),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Publications with an issue whose file is there',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PublicationResource::class))],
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
    #[Route('/api/reading/publications', name: 'reading_publication_index', methods: ['GET'])]
    public function publications(Request $request): JsonResponse
    {
        $sort = QueryParameters::optionalChoice($request->query, 'sort', array_column(PublicationOrder::cases(), 'value'));

        return $this->page($request, $this->catalog->publications(
            self::options($request),
            $this->scopes->current(),
            $this->member(),
            QueryParameters::optionalPublicId($request->query, 'library'),
            $sort === null ? PublicationOrder::Title : PublicationOrder::from($sort),
        ), PublicationResource::class);
    }

    #[OA\Operation\Get(
        path: '/api/reading/publications/{publicId}',
        operationId: 'readingPublicationShow',
        summary: 'Get a publication',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Publication public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The publication',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PublicationResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Publication not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/publications/{publicId}', name: 'reading_publication_show', methods: ['GET'])]
    public function publication(string $publicId): JsonResponse
    {
        $publication = $this->catalog->publication(PublicId::fromString($publicId), $this->scopes->current(), $this->member());

        return $publication === null ? $this->notFound() : $this->answer(['data' => PublicationResource::from($publication)]);
    }

    #[OA\Operation\Get(
        path: '/api/reading/publications/{publicId}/issues',
        operationId: 'readingPublicationIssues',
        summary: 'List the issues of a publication',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Publication public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'sort', in: 'query', description: 'Without it the newest first; `date_asc` is the same order from its end', schema: new OA\Schema(type: 'string', enum: [IssueOrder::class])),
            new OA\Parameter(name: 'unread', in: 'query', description: 'True leaves out the issues that the member has read', schema: new OA\Schema(type: 'boolean', default: false)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Issues whose file is there',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: IssueSummaryResource::class))],
                                required: ['data'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid page, limit, order or filter',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Publication not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/publications/{publicId}/issues', name: 'reading_publication_issues', methods: ['GET'])]
    public function issues(string $publicId, Request $request): JsonResponse
    {
        $sort = QueryParameters::optionalChoice($request->query, 'sort', array_column(IssueOrder::cases(), 'value'));
        $issues = $this->catalog->issues(
            PublicId::fromString($publicId),
            self::options($request),
            $this->scopes->current(),
            $this->member(),
            $sort === null ? IssueOrder::Newest : IssueOrder::from($sort),
            unreadOnly: QueryParameters::optionalBoolean($request->query, 'unread') === true,
        );

        return $issues === null ? $this->notFound() : $this->page($request, $issues, IssueSummaryResource::class);
    }

    #[OA\Operation\Get(
        path: '/api/reading/issues/{publicId}',
        operationId: 'readingIssueShow',
        summary: 'Get an issue with the sizes of its pages',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The issue',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: IssueDetailResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Issue not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/issues/{publicId}', name: 'reading_issue_show', methods: ['GET'])]
    public function issue(string $publicId): JsonResponse
    {
        $issue = $this->catalog->issue(
            PublicId::fromString($publicId),
            $this->scopes->current(),
            $this->member(),
            administered: $this->security->isGranted('ROLE_ADMIN'),
        );

        return $issue === null ? $this->notFound() : $this->answer(['data' => IssueDetailResource::from($issue)]);
    }

    #[OA\Operation\Get(
        path: '/api/user/continue-reading',
        operationId: 'getContinueReading',
        summary: 'List the issues that the member has not finished, the last read first',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Unfinished issues',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: IssueSummaryResource::class))],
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
    #[Route('/api/user/continue-reading', name: 'member_continue_reading', methods: ['GET'])]
    public function continueReading(Request $request): JsonResponse
    {
        return $this->page(
            $request,
            $this->catalog->continueReading($this->member(), self::options($request), $this->scopes->current()),
            IssueSummaryResource::class,
        );
    }

    #[OA\Operation\Put(
        path: '/api/reading/issues/{publicId}/position',
        operationId: 'readingIssuePosition',
        summary: 'Report the page that the member is reading',
        description: 'The last page marks the issue as read, so that it opens at its first page again.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: ReadingPositionRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The stored state, which is that of a newer report if there is one',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: ReadingStateResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Issue not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '409',
                description: 'The pages of the issue cannot be read; the reason is its state',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid page or time',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/issues/{publicId}/position', name: 'reading_issue_position', methods: ['PUT'])]
    public function position(#[MapRequestPayload] ReadingPositionRequest $payload, string $publicId): JsonResponse
    {
        return $this->state(new ReportReadingPositionCommand(
            member: $this->member(),
            issue: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            page: $payload->page,
            observedAt: $payload->observedTime(),
        ));
    }

    #[OA\Operation\Put(
        path: '/api/reading/issues/{publicId}/read',
        operationId: 'readingIssueRead',
        summary: 'Mark an issue as read or unread',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SetIssueReadRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The stored state',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: ReadingStateResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Issue not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid mark',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/issues/{publicId}/read', name: 'reading_issue_read', methods: ['PUT'])]
    public function read(#[MapRequestPayload] SetIssueReadRequest $payload, string $publicId): JsonResponse
    {
        return $this->state(new SetIssueReadCommand(
            member: $this->member(),
            issue: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            read: $payload->read,
        ));
    }

    private function state(ReportReadingPositionCommand|SetIssueReadCommand $command): JsonResponse
    {
        return $this->answer(['data' => ReadingStateResource::from($this->dispatch($command))]);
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

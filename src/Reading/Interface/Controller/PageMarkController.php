<?php

declare(strict_types=1);

namespace App\Reading\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Reading\Application\Command\AddHighlightCommand;
use App\Reading\Application\Command\ChangeMarkCommand;
use App\Reading\Application\Command\RemoveBookmarkCommand;
use App\Reading\Application\Command\RemoveMarkCommand;
use App\Reading\Application\Command\SetBookmarkCommand;
use App\Reading\Application\Service\IssueTextSearch;
use App\Reading\Application\Service\MemberMarks;
use App\Reading\Interface\Request\BookmarkRequest;
use App\Reading\Interface\Request\ChangeMarkRequest;
use App\Reading\Interface\Request\HighlightRequest;
use App\Reading\Interface\Request\SearchQuery;
use App\Reading\Interface\Resource\MarkInIssueResource;
use App\Reading\Interface\Resource\PageMarkResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\DispatchesMessagesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\DTO\ValidationError;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/** The marks of the member who asks. An administrator sees no others either. */
#[OA\Tag(name: 'Reading', description: 'Magazines, newspapers and other publications, and where the member stands in them')]
#[Route(requirements: ['publicId' => PublicId::PATTERN, 'page' => '\d{1,6}'])]
final readonly class PageMarkController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;

    public function __construct(
        private MemberMarks $marks,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private MessageBusInterface $bus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/reading/issues/{publicId}/marks',
        operationId: 'readingIssueMarks',
        summary: 'List the member\'s marks in an issue, by page',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'All of the member\'s marks in the issue',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PageMarkResource::class))],
                        required: ['data'],
                    ),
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
    #[Route('/api/reading/issues/{publicId}/marks', name: 'reading_issue_marks', methods: ['GET'])]
    public function ofIssue(string $publicId): JsonResponse
    {
        $marks = $this->marks->inIssue(PublicId::fromString($publicId), $this->scopes->current(), $this->member());

        return $this->answer(['data' => PageMarkResource::collection($marks)]);
    }

    #[OA\Operation\Put(
        path: '/api/reading/issues/{publicId}/bookmarks/{page}',
        operationId: 'readingIssueBookmarkSet',
        summary: 'Bookmark a page, or change the note of its bookmark',
        description: 'Repeating a request changes nothing.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'page', in: 'path', description: 'Page number, from 1', required: true, schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: BookmarkRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The stored bookmark',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PageMarkResource::class)], required: ['data']),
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
                description: 'The member has 2,000 marks in the issue (reason `too_many_marks`), or its pages cannot be read and the reason is its state',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'The issue has no such page and no bookmark on it, or the note is too long',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/issues/{publicId}/bookmarks/{page}', name: 'reading_issue_bookmark_set', methods: ['PUT'])]
    public function setBookmark(#[MapRequestPayload] BookmarkRequest $payload, Request $request, string $publicId, int $page): JsonResponse
    {
        $mark = $this->dispatch(new SetBookmarkCommand(
            member: $this->member(),
            issue: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            page: $page,
            note: $payload->newNote($request),
        ));

        return $this->answer(['data' => PageMarkResource::from($mark)]);
    }

    #[OA\Operation\Delete(
        path: '/api/reading/issues/{publicId}/bookmarks/{page}',
        operationId: 'readingIssueBookmarkRemove',
        summary: 'Remove the bookmark of a page',
        description: 'Succeeds without a bookmark too, and for a page past the end, where a shorter file can leave one.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'page', in: 'path', description: 'Page number, from 1', required: true, schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The page has no bookmark'),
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
    #[Route('/api/reading/issues/{publicId}/bookmarks/{page}', name: 'reading_issue_bookmark_remove', methods: ['DELETE'])]
    public function removeBookmark(string $publicId, int $page): JsonResponse
    {
        $this->dispatch(new RemoveBookmarkCommand(
            member: $this->member(),
            issue: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            page: $page,
        ));

        return $this->noContent();
    }

    #[OA\Operation\Post(
        path: '/api/reading/issues/{publicId}/highlights',
        operationId: 'readingIssueHighlightAdd',
        summary: 'Highlight words of a page',
        description: 'Each request adds a highlight.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: HighlightRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'The stored highlight',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PageMarkResource::class)], required: ['data']),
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
                description: 'The member has 2,000 marks in the issue (reason `too_many_marks`), or its pages cannot be read and the reason is its state',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'The issue has no such page, or a field is out of its bounds',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/issues/{publicId}/highlights', name: 'reading_issue_highlight_add', methods: ['POST'])]
    public function addHighlight(#[MapRequestPayload] HighlightRequest $payload, string $publicId): JsonResponse
    {
        $mark = $this->dispatch(new AddHighlightCommand(
            member: $this->member(),
            issue: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            page: $payload->page,
            text: $payload->text,
            color: $payload->color,
            lines: $payload->lines,
            note: (string) $payload->note,
        ));

        return $this->json(['data' => PageMarkResource::from($mark)], JsonResponse::HTTP_CREATED, ['Cache-Control' => 'private, no-store']);
    }

    #[OA\Operation\Put(
        path: '/api/reading/marks/{publicId}',
        operationId: 'readingMarkChange',
        summary: 'Change the note of a mark, or the color of a highlight',
        description: 'Repeating a request changes nothing.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Mark public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: ChangeMarkRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The stored mark',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PageMarkResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'The member has no such mark, or cannot open its issue',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'The note is too long, the color unknown, or the mark a bookmark, which has no color',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/marks/{publicId}', name: 'reading_mark_change', methods: ['PUT'])]
    public function change(#[MapRequestPayload] ChangeMarkRequest $payload, Request $request, string $publicId): JsonResponse
    {
        $mark = $this->dispatch(new ChangeMarkCommand(
            member: $this->member(),
            mark: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            note: $payload->newNote($request),
            color: $payload->color,
        ));

        return $this->answer(['data' => PageMarkResource::from($mark)]);
    }

    #[OA\Operation\Delete(
        path: '/api/reading/marks/{publicId}',
        operationId: 'readingMarkRemove',
        summary: 'Remove a mark',
        description: 'Succeeds too when the member has no such mark.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Mark public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The member has no such mark any more'),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'The member cannot open the issue of the mark',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/marks/{publicId}', name: 'reading_mark_remove', methods: ['DELETE'])]
    public function remove(string $publicId): JsonResponse
    {
        $this->dispatch(new RemoveMarkCommand($this->member(), PublicId::fromString($publicId), $this->scopes->current()));

        return $this->noContent();
    }

    #[OA\Operation\Get(
        path: '/api/user/reading-marks',
        operationId: 'getReadingMarks',
        summary: 'List the member\'s marks in all issues, the last changed first',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Words that the note or the passage has to hold, in any order and case; those in quotation marks as they stand', schema: new OA\Schema(type: 'string', maxLength: IssueTextSearch::MAX_QUERY_LENGTH)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Marks in the issues that the member can open',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MarkInIssueResource::class))],
                                required: ['data'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid page or limit, or a query that is too long',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/user/reading-marks', name: 'member_reading_marks', methods: ['GET'])]
    public function everywhere(Request $request): JsonResponse
    {
        $pagination = QueryParameters::page($request->query);
        $marks = $this->marks->everywhere(
            $this->member(),
            SearchOptions::create(SearchQuery::of($request), $pagination->limit, $pagination->offset),
            $this->scopes->current(),
        );

        return $this->answer(MarkInIssueResource::paginate(
            items: $marks->getItems(),
            currentPage: $pagination->page,
            lastPage: $pagination->lastPage($marks->getTotal()),
            perPage: $pagination->limit,
            total: $marks->getTotal(),
        )->toArray());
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

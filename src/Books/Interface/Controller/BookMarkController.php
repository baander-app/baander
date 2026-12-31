<?php

declare(strict_types=1);

namespace App\Books\Interface\Controller;

use App\Books\Application\Command\AddHighlightCommand;
use App\Books\Application\Command\ChangeMarkCommand;
use App\Books\Application\Command\RemoveMarkCommand;
use App\Books\Application\Command\SetBookmarkCommand;
use App\Books\Application\Service\BookTextSearch;
use App\Books\Application\Service\MemberBooks;
use App\Books\Interface\Request\BookBookmarkRequest;
use App\Books\Interface\Request\BookHighlightRequest;
use App\Books\Interface\Request\ChangeBookMarkRequest;
use App\Books\Interface\Request\SearchQuery;
use App\Books\Interface\Resource\BookMarkResource;
use App\Books\Interface\Resource\MarkInBookResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Controller\DispatchesMessagesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\DTO\ValidationError;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/** The marks of the member who asks. An administrator sees no others either. */
#[OA\Tag(name: 'Books', description: 'EPUB books, and where the member stands in them')]
#[Route(requirements: ['publicId' => PublicId::PATTERN, 'section' => '\d{1,6}', 'character' => '\d{1,9}'])]
final readonly class BookMarkController
{
    use AnswersMembers;
    use DispatchesMessagesTrait;

    public function __construct(
        private MemberBooks $books,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private MessageBusInterface $bus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/books/{publicId}/marks',
        operationId: 'bookMarks',
        summary: 'List the member\'s marks in a book, in its order',
        description: 'When the text of the book changed, they stand at their words in the new one.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'All of the member\'s marks in the book',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: BookMarkResource::class))],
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
                description: 'Book not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/books/{publicId}/marks', name: 'book_marks', methods: ['GET'])]
    public function ofBook(string $publicId): JsonResponse
    {
        $marks = $this->books->marks(PublicId::fromString($publicId), $this->scopes->current(), $this->member());

        return $this->answer(['data' => BookMarkResource::collection($marks)]);
    }

    #[OA\Operation\Put(
        path: '/api/books/{publicId}/bookmarks/{section}/{character}',
        operationId: 'bookBookmarkSet',
        summary: 'Bookmark a place, or change the note of its bookmark',
        description: 'Repeating a request changes nothing.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'section', in: 'path', description: 'The number of the section', required: true, schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'character', in: 'path', description: 'The first character in sight, counted from 0 in the section', required: true, schema: new OA\Schema(type: 'integer', minimum: 0)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: BookBookmarkRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The stored bookmark',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: BookMarkResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Book not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '409',
                description: 'The member has 2,000 marks in the book (reason `too_many_marks`), the text has changed (reason `book_changed`), or the book cannot be opened and the reason is its state',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'The book has no such place, or the note is too long',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/books/{publicId}/bookmarks/{section}/{character}', name: 'book_bookmark_set', methods: ['PUT'])]
    public function setBookmark(#[MapRequestPayload] BookBookmarkRequest $payload, Request $request, string $publicId, int $section, int $character): JsonResponse
    {
        $mark = $this->dispatch(new SetBookmarkCommand(
            member: $this->member(),
            book: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            section: $section,
            character: $character,
            note: $payload->newNote($request),
            revision: $payload->revision,
        ));

        return $this->answer(['data' => BookMarkResource::from($mark)]);
    }

    #[OA\Operation\Post(
        path: '/api/books/{publicId}/highlights',
        operationId: 'bookHighlightAdd',
        summary: 'Highlight a passage of a book',
        description: 'Each request adds a highlight.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: BookHighlightRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'The stored highlight',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: BookMarkResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Book not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '409',
                description: 'The member has 2,000 marks in the book (reason `too_many_marks`), the text has changed (reason `book_changed`), or the book cannot be opened and the reason is its state',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'The book has no such passage, it holds nothing to read, or a field is out of its bounds',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/books/{publicId}/highlights', name: 'book_highlight_add', methods: ['POST'])]
    public function addHighlight(#[MapRequestPayload] BookHighlightRequest $payload, string $publicId): JsonResponse
    {
        $mark = $this->dispatch(new AddHighlightCommand(
            member: $this->member(),
            book: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            section: $payload->section,
            start: $payload->start,
            end: $payload->end,
            color: $payload->color,
            note: (string) $payload->note,
            revision: $payload->revision,
        ));

        return $this->answer(['data' => BookMarkResource::from($mark)], JsonResponse::HTTP_CREATED);
    }

    #[OA\Operation\Put(
        path: '/api/books/marks/{publicId}',
        operationId: 'bookMarkChange',
        summary: 'Change the note of a mark, or the color of a highlight',
        description: 'Repeating a request changes nothing.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Mark public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: ChangeBookMarkRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The stored mark',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: BookMarkResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'The member has no such mark, or cannot open its book',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'The note is too long, or a color was given for a bookmark',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/books/marks/{publicId}', name: 'book_mark_change', methods: ['PUT'])]
    public function change(#[MapRequestPayload] ChangeBookMarkRequest $payload, Request $request, string $publicId): JsonResponse
    {
        $mark = $this->dispatch(new ChangeMarkCommand(
            member: $this->member(),
            mark: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            note: $payload->newNote($request),
            color: $payload->color,
        ));

        return $this->answer(['data' => BookMarkResource::from($mark)]);
    }

    #[OA\Operation\Delete(
        path: '/api/books/marks/{publicId}',
        operationId: 'bookMarkRemove',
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
                description: 'The member cannot open the book of the mark',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/books/marks/{publicId}', name: 'book_mark_remove', methods: ['DELETE'])]
    public function remove(string $publicId): JsonResponse
    {
        $this->dispatch(new RemoveMarkCommand($this->member(), PublicId::fromString($publicId), $this->scopes->current()));

        return $this->noContent();
    }

    #[OA\Operation\Get(
        path: '/api/user/book-marks',
        operationId: 'getBookMarks',
        summary: 'List the member\'s marks in all books, the last changed first',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Words that the note or the passage has to hold, in any order and case; those in quotation marks as they stand', schema: new OA\Schema(type: 'string', maxLength: BookTextSearch::MAX_QUERY_LENGTH)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Marks in the books that the member can open',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MarkInBookResource::class))],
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
    #[Route('/api/user/book-marks', name: 'member_book_marks', methods: ['GET'])]
    public function everywhere(Request $request): JsonResponse
    {
        $options = SearchQuery::options($request);

        return $this->page($options, $this->books->allMarks($this->member(), $options, $this->scopes->current()), MarkInBookResource::class);
    }
}

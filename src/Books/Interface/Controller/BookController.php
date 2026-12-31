<?php

declare(strict_types=1);

namespace App\Books\Interface\Controller;

use App\Books\Application\Command\ReportBookPlaceCommand;
use App\Books\Application\Command\SetBookLoveCommand;
use App\Books\Application\Command\SetBookReadCommand;
use App\Books\Application\Port\BookCatalogReadInterface;
use App\Books\Application\Query\BookListing;
use App\Books\Application\Query\BookOrder;
use App\Books\Application\Service\BookTextSearch;
use App\Books\Application\Service\MemberBooks;
use App\Books\Interface\Request\ReportBookPlaceRequest;
use App\Books\Interface\Request\SearchQuery;
use App\Books\Interface\Request\SetBookReadRequest;
use App\Books\Interface\Resource\BookDetailResource;
use App\Books\Interface\Resource\BookGroupResource;
use App\Books\Interface\Resource\BookReadingResource;
use App\Books\Interface\Resource\BookResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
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
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Books', description: 'EPUB books, and where the member stands in them')]
#[Route(requirements: ['publicId' => PublicId::PATTERN])]
final readonly class BookController
{
    use AnswersMembers;
    use DispatchesMessagesTrait;

    public function __construct(
        private BookCatalogReadInterface $catalog,
        private MemberBooks $books,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private MessageBusInterface $bus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/books',
        operationId: 'bookIndex',
        summary: 'List books',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Words of the title, the series or the name of an author', schema: new OA\Schema(type: 'string', maxLength: BookTextSearch::MAX_QUERY_LENGTH)),
            new OA\Parameter(name: 'library', in: 'query', description: 'Library public ID', schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'author', in: 'query', description: 'Name of an author, in any spelling', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'series', in: 'query', description: 'Name of a series, in any spelling', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'loved', in: 'query', description: 'Only books that the member loves', schema: new OA\Schema(type: 'boolean', default: false)),
            new OA\Parameter(name: 'sort', in: 'query', description: 'Without it by title, and the books of one series by their number', schema: new OA\Schema(type: 'string', enum: [BookOrder::class])),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Books whose file is there',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: BookResource::class))],
                                required: ['data'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid page, limit, library, filter or order, or a query that is too long',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/books', name: 'book_index', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $query = $request->query;
        $options = SearchQuery::options($request);
        $series = $query->getString('series') ?: null;
        $sort = QueryParameters::optionalChoice($query, 'sort', array_column(BookOrder::cases(), 'value'));

        return $this->page($options, $this->catalog->books(
            new BookListing(
                $options,
                $sort !== null ? BookOrder::from($sort) : ($series === null ? BookOrder::Title : BookOrder::Number),
                QueryParameters::optionalPublicId($query, 'library'),
                $query->getString('author') ?: null,
                $series,
                QueryParameters::optionalBoolean($query, 'loved') ?? false,
            ),
            $this->scopes->current(),
            $this->member(),
        ), BookResource::class);
    }

    #[OA\Operation\Get(
        path: '/api/books/authors',
        operationId: 'bookAuthorIndex',
        summary: 'List the authors of books by name',
        description: 'Spellings that differ in case, accents, spaces and dots are one author.',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Part of the name', schema: new OA\Schema(type: 'string', maxLength: BookTextSearch::MAX_QUERY_LENGTH)),
            new OA\Parameter(name: 'library', in: 'query', description: 'Library public ID', schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Authors with a book whose file is there',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: BookGroupResource::class))],
                                required: ['data'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid page, limit or library, or a query that is too long',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/books/authors', name: 'book_author_index', methods: ['GET'])]
    public function authors(Request $request): JsonResponse
    {
        $options = SearchQuery::options($request);

        return $this->page(
            $options,
            $this->catalog->authors($options, $this->scopes->current(), QueryParameters::optionalPublicId($request->query, 'library')),
            BookGroupResource::class,
        );
    }

    #[OA\Operation\Get(
        path: '/api/books/series',
        operationId: 'bookSeriesIndex',
        summary: 'List the series of books by name',
        description: 'Spellings that differ in case, accents, spaces and dots are one series.',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Part of the name', schema: new OA\Schema(type: 'string', maxLength: BookTextSearch::MAX_QUERY_LENGTH)),
            new OA\Parameter(name: 'library', in: 'query', description: 'Library public ID', schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Series with a book whose file is there',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: BookGroupResource::class))],
                                required: ['data'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid page, limit or library, or a query that is too long',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/books/series', name: 'book_series_index', methods: ['GET'])]
    public function series(Request $request): JsonResponse
    {
        $options = SearchQuery::options($request);

        return $this->page(
            $options,
            $this->catalog->series($options, $this->scopes->current(), QueryParameters::optionalPublicId($request->query, 'library')),
            BookGroupResource::class,
        );
    }

    #[OA\Operation\Get(
        path: '/api/books/{publicId}',
        operationId: 'bookShow',
        summary: 'Get a book with its contents, its sections and the place of the member',
        description: 'Its text comes from the files at the address that `/api/books/{publicId}/files` gives.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The book',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: BookDetailResource::class)], required: ['data']),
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
    #[Route('/api/books/{publicId}', name: 'book_show', methods: ['GET'])]
    public function show(string $publicId): JsonResponse
    {
        $book = $this->books->book(PublicId::fromString($publicId), $this->scopes->current(), $this->member());

        return $this->answer(['data' => BookDetailResource::from($book)]);
    }

    #[OA\Operation\Get(
        path: '/api/user/continue-reading/books',
        operationId: 'getContinueReadingBooks',
        summary: 'List the books that the member has not finished, the last read first',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Unfinished books',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: BookResource::class))],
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
    #[Route('/api/user/continue-reading/books', name: 'member_continue_reading_books', methods: ['GET'])]
    public function continueReading(Request $request): JsonResponse
    {
        $options = SearchQuery::options($request);

        return $this->page($options, $this->catalog->continueReading($this->member(), $options, $this->scopes->current()), BookResource::class);
    }

    #[OA\Operation\Put(
        path: '/api/books/{publicId}/position',
        operationId: 'bookPosition',
        summary: 'Report where the member is in a book',
        description: 'Reaching the back matter, or in a book without one the last page, marks the book as read, so that it opens at its beginning again.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: ReportBookPlaceRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The stored state, which is that of a newer report if there is one',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: BookReadingResource::class)], required: ['data']),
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
                description: 'The text of the book has changed (reason `book_changed`), or the book cannot be opened and the reason is its state: `damaged`, `protected` or `unsupported`',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'The book has no such place, or the time is invalid',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/books/{publicId}/position', name: 'book_position', methods: ['PUT'])]
    public function position(#[MapRequestPayload] ReportBookPlaceRequest $payload, string $publicId): JsonResponse
    {
        $reading = $this->dispatch(new ReportBookPlaceCommand(
            member: $this->member(),
            book: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            section: $payload->section,
            character: $payload->character,
            endSection: $payload->end->section,
            endCharacter: $payload->end->character,
            observedAt: $payload->observedTime(),
            revision: $payload->revision,
        ));

        return $this->answer(['data' => BookReadingResource::from($reading)]);
    }

    #[OA\Operation\Put(
        path: '/api/books/{publicId}/read',
        operationId: 'bookRead',
        summary: 'Mark a book as read, or as not begun',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SetBookReadRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The stored state',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: BookReadingResource::class)], required: ['data']),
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
                response: '422',
                description: 'Invalid mark',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/books/{publicId}/read', name: 'book_read', methods: ['PUT'])]
    public function read(#[MapRequestPayload] SetBookReadRequest $payload, string $publicId): JsonResponse
    {
        $reading = $this->dispatch(new SetBookReadCommand($this->member(), PublicId::fromString($publicId), $this->scopes->current(), $payload->read));

        return $this->answer(['data' => BookReadingResource::from($reading)]);
    }

    #[OA\Operation\Put(
        path: '/api/user/books/loved/{publicId}',
        operationId: 'setBookLove',
        summary: 'Favorite a book',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Book favorite saved',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: ['bookPublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')],
                                required: ['bookPublicId', 'favorited'],
                            ),
                        ],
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
    #[Route('/api/user/books/loved/{publicId}', name: 'member_book_love_set', methods: ['PUT'])]
    public function love(string $publicId): JsonResponse
    {
        return $this->changeLove($publicId, true);
    }

    #[OA\Operation\Delete(
        path: '/api/user/books/loved/{publicId}',
        operationId: 'deleteBookLove',
        summary: 'Remove a book favorite',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Book favorite removed',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: ['bookPublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')],
                                required: ['bookPublicId', 'favorited'],
                            ),
                        ],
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
    #[Route('/api/user/books/loved/{publicId}', name: 'member_book_love_remove', methods: ['DELETE'])]
    public function unlove(string $publicId): JsonResponse
    {
        return $this->changeLove($publicId, false);
    }

    private function changeLove(string $publicId, bool $loved): JsonResponse
    {
        $this->dispatch(new SetBookLoveCommand($this->member(), PublicId::fromString($publicId), $this->scopes->current(), $loved));

        return $this->answer(['data' => ['bookPublicId' => $publicId, 'favorited' => $loved]]);
    }
}

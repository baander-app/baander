<?php

declare(strict_types=1);

namespace App\Books\Interface\Controller;

use App\Books\Application\Service\BookTextSearch;
use App\Books\Interface\Request\SearchQuery;
use App\Books\Interface\Resource\BookFindResource;
use App\Books\Interface\Resource\MatchingBookResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\PaginatedResponse;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Books', description: 'EPUB books, and where the member stands in them')]
final readonly class BookSearchController
{
    use AnswersMembers;

    /** Fewer than in other lists, because each book of the answer brings lines out of its text. */
    private const int DEFAULT_BOOKS = 20;
    private const int MAX_BOOKS = 50;

    public function __construct(
        private BookTextSearch $search,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/books/search',
        operationId: 'bookSearch',
        summary: 'Find words inside of all books',
        description: 'A passage of about a page has to hold every word. A word of three or more letters also finds the longer words that begin with it, and `ø` counts as `oe`, `å` as `aa` and so on. Words in quotation marks are whole and found only where they stand next to each other as they are written.',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'The words', schema: new OA\Schema(type: 'string', maxLength: BookTextSearch::MAX_QUERY_LENGTH)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: self::MAX_BOOKS, default: self::DEFAULT_BOOKS)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The books, those with the most passages first',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MatchingBookResource::class))],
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
            new OA\Response(
                response: '422',
                description: 'The words stand in more than 100,000 passages; the reason is `words_too_common`, and the message says it in the language of the request',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/books/search', name: 'book_search', methods: ['GET'])]
    public function books(Request $request): JsonResponse
    {
        $options = SearchQuery::options($request, self::DEFAULT_BOOKS, self::MAX_BOOKS);

        return $this->page($options, $this->search->inLibraries($options, $this->scopes->current(), $this->member()), MatchingBookResource::class);
    }

    #[OA\Operation\Get(
        path: '/api/books/{publicId}/search',
        operationId: 'bookTextSearch',
        summary: 'Find words inside of a book',
        description: 'Finds what the search in all books finds.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'q', in: 'query', description: 'The words', schema: new OA\Schema(type: 'string', maxLength: BookTextSearch::MAX_QUERY_LENGTH)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'What was found, in the order of the book',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: BookFindResource::class))],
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
            new OA\Response(
                response: '404',
                description: 'Book not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/books/{publicId}/search', name: 'book_text_search', requirements: ['publicId' => PublicId::PATTERN], methods: ['GET'])]
    public function finds(string $publicId, Request $request): JsonResponse
    {
        $options = SearchQuery::options($request);

        return $this->page($options, $this->search->inBook(PublicId::fromString($publicId), $options, $this->scopes->current()), BookFindResource::class);
    }
}

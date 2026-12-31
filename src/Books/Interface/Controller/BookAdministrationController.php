<?php

declare(strict_types=1);

namespace App\Books\Interface\Controller;

use App\Books\Application\Command\CorrectBookCommand;
use App\Books\Application\Command\JoinBooksCommand;
use App\Books\Application\Command\SeparateBookFileCommand;
use App\Books\Application\Exception\BooksNotFoundException;
use App\Books\Application\Port\BookCatalogReadInterface;
use App\Books\Interface\Request\CorrectBookRequest;
use App\Books\Interface\Request\JoinBooksRequest;
use App\Books\Interface\Request\SearchQuery;
use App\Books\Interface\Request\SeparateBookFileRequest;
use App\Books\Interface\Resource\AdministeredBookResource;
use App\Books\Interface\Resource\BookReviewResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Attribute\CliCounterpart;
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
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Admin - Books', description: 'Corrections of books and their files')]
#[Route('/api/admin/books', name: 'admin_book_', requirements: ['publicId' => PublicId::PATTERN])]
#[IsGranted('ROLE_ADMIN')]
final readonly class BookAdministrationController
{
    use AnswersMembers;
    use DispatchesMessagesTrait;

    public function __construct(
        private BookCatalogReadInterface $catalog,
        private Security $security,
        private MessageBusInterface $bus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/admin/books/{publicId}',
        operationId: 'adminBookShow',
        summary: 'Get a book with its files and what was corrected',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The book, also when none of its files is there',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredBookResource::class)], required: ['data']),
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
                description: 'Book not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'show', methods: ['GET'])]
    #[CliCounterpart('app:book:list')]
    public function show(string $publicId): JsonResponse
    {
        return $this->book(PublicId::fromString($publicId));
    }

    #[OA\Operation\Patch(
        path: '/api/admin/books/{publicId}',
        operationId: 'adminBookCorrect',
        summary: 'Correct the title, the authors or the series of a book',
        description: 'Corrections survive a rescan, whatever the files say.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: CorrectBookRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The corrected book',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredBookResource::class)], required: ['data']),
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
                description: 'Book not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Nothing to correct, an empty title, a number without a series, or a text that is too long',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'correct', methods: ['PATCH'])]
    #[CliCounterpart('app:book:correct')]
    public function correct(#[MapRequestPayload] CorrectBookRequest $payload, Request $request, string $publicId): JsonResponse
    {
        $id = PublicId::fromString($publicId);
        $this->dispatch(new CorrectBookCommand($id, $payload->change($request)));

        return $this->book($id);
    }

    #[OA\Operation\Post(
        path: '/api/admin/books/{publicId}/join',
        operationId: 'adminBookJoin',
        summary: 'Join another book into this one',
        description: 'The files, the places and the marks of the other book move, and that book is removed. No scan takes them apart again.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: JoinBooksRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The book with the files of both',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredBookResource::class)], required: ['data']),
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
                description: 'One of the books was not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'The same book twice, or a book of another library',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/{publicId}/join', name: 'join', methods: ['POST'])]
    #[CliCounterpart('app:book:join')]
    public function join(#[MapRequestPayload] JoinBooksRequest $payload, string $publicId): JsonResponse
    {
        $id = PublicId::fromString($publicId);
        $this->dispatch(new JoinBooksCommand($id, PublicId::fromString($payload->book)));

        return $this->book($id);
    }

    #[OA\Operation\Post(
        path: '/api/admin/books/{publicId}/separate',
        operationId: 'adminBookSeparate',
        summary: 'Make a file of a book a book of its own',
        description: 'The places and marks of members stay in the other book. No scan joins the two again.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SeparateBookFileRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The new book',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredBookResource::class)], required: ['data']),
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
                description: 'Book or file not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '409',
                description: 'The book has no other file (reason `last_file`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid file',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/{publicId}/separate', name: 'separate', methods: ['POST'])]
    #[CliCounterpart('app:book:separate')]
    public function separate(#[MapRequestPayload] SeparateBookFileRequest $payload, string $publicId): JsonResponse
    {
        $separated = $this->dispatch(new SeparateBookFileCommand(PublicId::fromString($publicId), PublicId::fromString($payload->file)));
        assert($separated instanceof PublicId);

        return $this->book($separated);
    }

    #[OA\Operation\Get(
        path: '/api/admin/books/review',
        operationId: 'adminBookReview',
        summary: 'List the books that need a look',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Files that cannot be opened, books without an author, and books of one edition with different texts, by title',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: BookReviewResource::class))],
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
    #[CliCounterpart('app:book:review')]
    public function review(Request $request): JsonResponse
    {
        $options = SearchQuery::options($request);

        return $this->page($options, $this->catalog->reviews($options), BookReviewResource::class);
    }

    private function book(PublicId $id): JsonResponse
    {
        $book = $this->catalog->administered($id) ?? throw BooksNotFoundException::book($id);

        return $this->answer(['data' => AdministeredBookResource::from($book)]);
    }
}

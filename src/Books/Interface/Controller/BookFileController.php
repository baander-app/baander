<?php

declare(strict_types=1);

namespace App\Books\Interface\Controller;

use App\Books\Application\Exception\BookNotPreparedException;
use App\Books\Application\Exception\BookNotReadyException;
use App\Books\Application\Port\BookDownloadPermissionInterface;
use App\Books\Application\Service\BookFiles;
use App\Books\Interface\Resource\BookFilesAddressResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\Http\LibraryFileResponse;
use OpenApi\Spec as OA;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Books', description: 'EPUB books, and where the member stands in them')]
#[Route(requirements: ['publicId' => PublicId::PATTERN], methods: ['GET'])]
final readonly class BookFileController
{
    use AnswersMembers;

    /** Holds the capability for the files of one book: a frame cannot send a token, and access logs print addresses. */
    private const string COOKIE = 'baander_book';

    /** A name in the prepared form: a section, a style sheet, or a picture or font. */
    private const string NAME = '\d{1,6}\.xhtml|s/\d{1,6}\.css|r/\d{1,6}\.[a-z0-9]{1,5}';

    /**
     * The second wall behind the rebuilding of the files: nothing in a book runs a script or loads from elsewhere.
     * The page around the frame has the same origin, reads the document and sets its styles.
     */
    private const string POLICY = "default-src 'none'; img-src 'self'; font-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'self'; sandbox allow-same-origin";

    public function __construct(
        private BookFiles $files,
        private BookDownloadPermissionInterface $permission,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private ClockInterface $clock,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/books/{publicId}/files',
        operationId: 'bookFiles',
        summary: 'Open a book: get the address of its prepared files',
        description: 'The first reader of a book waits while the server prepares it.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The address, with the cookie `baander_book` for the files of this book',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: BookFilesAddressResource::class)], required: ['data']),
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
                description: 'The book cannot be opened; the error details carry its state as the reason: `damaged`, `protected` or `unsupported`',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '502',
                description: 'The book could not be prepared (reason `book_not_prepared`); another request tries again',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '503',
                description: 'The book is not prepared yet (reason `book_not_ready`); it stays in the queue',
                headers: [
                    new OA\Header(header: 'Retry-After', description: 'Seconds to wait before retrying', schema: new OA\Schema(type: 'integer', example: BookNotReadyException::RETRY_AFTER_SECONDS)),
                ],
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/books/{publicId}/files', name: 'book_files')]
    public function address(string $publicId): JsonResponse
    {
        try {
            $address = $this->files->address(PublicId::fromString($publicId), $this->scopes->current());
        } catch (BookNotReadyException) {
            return $this->notReady();
        } catch (BookNotPreparedException) {
            return $this->notPrepared();
        }

        $answer = $this->answer(['data' => BookFilesAddressResource::from($address)]);
        // It reaches the files of this book alone. Without `secure` it follows the request, as the session cookie does.
        $answer->headers->setCookie(new Cookie(
            self::COOKIE,
            $address->capability,
            $address->expiresAt,
            BookFiles::PATH . $publicId . '/',
            sameSite: Cookie::SAMESITE_STRICT,
        ));

        return $answer;
    }

    #[OA\Operation\Get(
        path: '/api/books/files/{publicId}/{revision}/{name}',
        operationId: 'bookPreparedFile',
        summary: 'Get a prepared file of a book',
        description: 'Opens with the cookie that `/api/books/{publicId}/files` sets, which frames send, or with the token of a member who can read the book.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'revision', in: 'path', description: 'The current one of the book', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9a-f]{16}$')),
            new OA\Parameter(name: 'name', in: 'path', description: 'A section such as `3.xhtml`, a style sheet such as `s/1.css`, or a picture or font such as `r/12.jpg`', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The file',
                headers: [
                    new OA\Header(header: 'Cache-Control', description: 'Until the cookie expires; a changed book has another address', schema: new OA\Schema(type: 'string', example: 'private, max-age=43200, immutable')),
                    new OA\Header(header: 'Content-Security-Policy', description: 'No script runs, and nothing loads from elsewhere', schema: new OA\Schema(type: 'string')),
                ],
                content: [
                    new OA\MediaType(mediaType: 'application/xhtml+xml', schema: new OA\Schema(type: 'string')),
                    new OA\MediaType(mediaType: 'text/css', schema: new OA\Schema(type: 'string')),
                    new OA\MediaType(mediaType: 'image/*', schema: new OA\Schema(type: 'string', format: 'binary')),
                    new OA\MediaType(mediaType: 'font/*', schema: new OA\Schema(type: 'string', format: 'binary')),
                ],
            ),
            new OA\Response(
                response: '404',
                description: 'The book has no such file or another revision, the cookie expired, or the member cannot read the book',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '409',
                description: 'The book cannot be opened any more',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '502',
                description: 'The book could not be prepared (reason `book_not_prepared`); another request tries again',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '503',
                description: 'The book is not prepared yet (reason `book_not_ready`); it stays in the queue',
                headers: [
                    new OA\Header(header: 'Retry-After', description: 'Seconds to wait before retrying', schema: new OA\Schema(type: 'integer', example: BookNotReadyException::RETRY_AFTER_SECONDS)),
                ],
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/books/files/{publicId}/{revision}/{name}', name: 'book_prepared_file', requirements: ['revision' => '[0-9a-f]{16}', 'name' => self::NAME])]
    public function prepared(Request $request, string $publicId, string $revision, string $name): Response
    {
        try {
            $file = $this->files->prepared(
                PublicId::fromString($publicId),
                $revision,
                $name,
                $request->cookies->getString(self::COOKIE),
                $this->scopes->current(),
            );
            // Null when the file left the cache since.
            $answer = LibraryFileResponse::open($file->path) ?? throw new BookNotReadyException();
        } catch (BookNotReadyException) {
            return $this->notReady();
        } catch (BookNotPreparedException) {
            return $this->notPrepared();
        }
        $answer->headers->set('Content-Type', $file->mediaType);
        $left = $file->expiresAt->getTimestamp() - $this->clock->now()->getTimestamp();
        $answer->headers->set('Cache-Control', 'private, max-age=' . max(0, $left) . ', immutable');
        $answer->headers->set('Content-Security-Policy', self::POLICY);
        $answer->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $answer->headers->set('X-Content-Type-Options', 'nosniff');

        return $answer;
    }

    #[OA\Operation\Get(
        path: '/api/books/{publicId}/file',
        operationId: 'bookOriginalFile',
        summary: 'Save the original file of a book',
        description: 'Supports byte ranges. The attachment names no file; `canDownload` of the book says whether the member may save it.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Book public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The whole file',
                content: new OA\MediaType(mediaType: 'application/epub+zip', schema: new OA\Schema(type: 'string', format: 'binary')),
            ),
            new OA\Response(response: '206', description: 'The requested bytes'),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'The member is a guest or may not download',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Book not found, or its file is not available now',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/books/{publicId}/file', name: 'book_original_file')]
    public function original(string $publicId): Response
    {
        $path = $this->files->original(PublicId::fromString($publicId), $this->scopes->current());
        if (!$this->permission->allows($this->member())) {
            return $this->forbidden($this->trans('errors.download_not_allowed', domain: 'books'));
        }
        $file = LibraryFileResponse::open($path);
        if ($file === null) {
            return $this->notFound();
        }
        $file->headers->set('Content-Type', 'application/epub+zip');
        $file->headers->set('Cache-Control', 'private, no-store');
        // The disposition names no file because Symfony refuses a non-ASCII or `%` fallback name.
        $file->headers->set('Content-Disposition', ResponseHeaderBag::DISPOSITION_ATTACHMENT);
        $file->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $file;
    }

    private function notReady(): JsonResponse
    {
        $response = $this->errorResponse($this->trans('errors.book_not_ready', domain: 'books'), Response::HTTP_SERVICE_UNAVAILABLE, ['reason' => BookNotReadyException::REASON]);
        $response->headers->set('Retry-After', (string) BookNotReadyException::RETRY_AFTER_SECONDS);

        return $response;
    }

    private function notPrepared(): JsonResponse
    {
        return $this->errorResponse($this->trans('errors.book_not_prepared', domain: 'books'), Response::HTTP_BAD_GATEWAY, ['reason' => 'book_not_prepared']);
    }
}

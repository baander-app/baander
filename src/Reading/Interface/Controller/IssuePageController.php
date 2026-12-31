<?php

declare(strict_types=1);

namespace App\Reading\Interface\Controller;

use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Reading\Application\Exception\IssuePageNotDrawnException;
use App\Reading\Application\Exception\IssuePageNotReadyException;
use App\Reading\Application\Exception\PageWordsNotReadException;
use App\Reading\Application\Service\IssuePages;
use App\Reading\Application\Service\IssueTextSearch;
use App\Reading\Interface\Request\SearchQuery;
use App\Reading\Interface\Resource\PageWordsResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\Http\LibraryFileResponse;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Reading', description: 'Magazines, newspapers and other publications, and where the member stands in them')]
#[Route('/api/reading/issues/{publicId}/pages/{page}', requirements: ['publicId' => PublicId::PATTERN, 'page' => '\d{1,6}'], methods: ['GET'])]
final readonly class IssuePageController
{
    use ApiResponsesTrait;

    public function __construct(
        private IssuePages $pages,
        private LibraryReadScopeProviderInterface $scopes,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/reading/issues/{publicId}/pages/{page}',
        operationId: 'readingIssuePage',
        summary: 'Get a page of an issue as a picture',
        description: 'The first reader of a page waits while the server draws it and the pages after it. No answer is stored: a client keeps the pages around the current one itself.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'page', in: 'path', description: 'Page number, from 1', required: true, schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'width', in: 'query', description: 'Width of the picture in pixels; 240 is for an overview of all pages. The page of a comic is never made wider than it is', schema: new OA\Schema(type: 'integer', enum: [240, 1600, 2400], default: 1600)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The page',
                headers: [
                    new OA\Header(header: 'Cache-Control', description: 'Storage and caching prohibited', schema: new OA\Schema(type: 'string', example: 'private, no-store')),
                ],
                content: new OA\MediaType(mediaType: 'image/jpeg', schema: new OA\Schema(type: 'string', format: 'binary')),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Issue not found, or it has no such page',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '409',
                description: 'The issue cannot be read; the error details carry its state as the reason: `damaged`, `encrypted` or `unsupported`',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Pages are not drawn at this width',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '502',
                description: 'This page could not be drawn (reason `page_not_drawn`); another request tries again',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '503',
                description: 'The page is not drawn yet (reason `page_not_ready`); it stays in the queue',
                headers: [
                    new OA\Header(header: 'Retry-After', description: 'Seconds to wait before retrying', schema: new OA\Schema(type: 'integer', example: IssuePageNotReadyException::RETRY_AFTER_SECONDS)),
                ],
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route(name: 'reading_issue_page')]
    public function picture(Request $request, string $publicId, int $page): Response
    {
        $width = $request->query->getString('width', '1600');
        try {
            $path = $this->pages->picture(PublicId::fromString($publicId), $this->scopes->current(), $page, ctype_digit($width) ? (int) $width : 0);
            // Null when the picture left the cache since.
            $picture = LibraryFileResponse::open($path) ?? throw new IssuePageNotReadyException();
        } catch (IssuePageNotReadyException) {
            return $this->notReady();
        } catch (IssuePageNotDrawnException) {
            return $this->errorResponse($this->trans('errors.page_not_drawn', domain: 'reading'), Response::HTTP_BAD_GATEWAY, ['reason' => 'page_not_drawn']);
        }
        $picture->headers->set('Content-Type', 'image/jpeg');
        $picture->headers->set('Cache-Control', 'private, no-store');
        $picture->headers->set('X-Content-Type-Options', 'nosniff');
        $picture->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $picture;
    }

    #[OA\Operation\Get(
        path: '/api/reading/issues/{publicId}/pages/{page}/text',
        operationId: 'readingIssuePageText',
        summary: 'Get the text of a page',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'page', in: 'path', description: 'Page number, from 1', required: true, schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The text, empty for a page without words. Words of a page that is only a picture come once the server has recognized them',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'page' => new OA\Schema(type: 'integer'),
                                    'text' => new OA\Schema(type: 'string'),
                                ],
                                required: ['page', 'text'],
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
                description: 'Issue not found, or it has no such page',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '409',
                description: 'The issue cannot be read; the error details carry its state as the reason: `damaged`, `encrypted` or `unsupported`',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/text', name: 'reading_issue_page_text')]
    public function text(string $publicId, int $page): JsonResponse
    {
        $text = $this->pages->text(PublicId::fromString($publicId), $this->scopes->current(), $page);

        return $this->json(['data' => ['page' => $page, 'text' => $text]], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[OA\Operation\Get(
        path: '/api/reading/issues/{publicId}/pages/{page}/words',
        operationId: 'readingIssuePageWords',
        summary: 'Get the words of a page with their places',
        description: 'The first reader of a page waits while the server reads the words of the pages around it. A page that is only a picture has the words that the server recognized on it, and none before. When the page does not hold everything that is searched, nothing on it is a find.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'page', in: 'path', description: 'Page number, from 1', required: true, schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'q', in: 'query', description: 'Marks what a search in the issue finds with this query', schema: new OA\Schema(type: 'string', maxLength: IssueTextSearch::MAX_QUERY_LENGTH)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The words',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PageWordsResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'The query is too long',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Issue not found, or it has no such page',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '409',
                description: 'The issue cannot be read; the error details carry its state as the reason: `damaged`, `encrypted` or `unsupported`',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '502',
                description: 'The words could not be read (reason `words_not_read`); another request tries again',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '503',
                description: 'The words are not read yet (reason `page_not_ready`); the page stays in the queue',
                headers: [
                    new OA\Header(header: 'Retry-After', description: 'Seconds to wait before retrying', schema: new OA\Schema(type: 'integer', example: IssuePageNotReadyException::RETRY_AFTER_SECONDS)),
                ],
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/words', name: 'reading_issue_page_words')]
    public function words(Request $request, string $publicId, int $page): JsonResponse
    {
        try {
            $words = $this->pages->words(PublicId::fromString($publicId), $this->scopes->current(), $page, SearchQuery::of($request));
        } catch (IssuePageNotReadyException) {
            return $this->notReady();
        } catch (PageWordsNotReadException) {
            return $this->errorResponse($this->trans('errors.words_not_read', domain: 'reading'), Response::HTTP_BAD_GATEWAY, ['reason' => 'words_not_read']);
        }

        return $this->json(['data' => PageWordsResource::from($words)], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function notReady(): JsonResponse
    {
        $response = $this->errorResponse($this->trans('errors.page_not_ready', domain: 'reading'), Response::HTTP_SERVICE_UNAVAILABLE, ['reason' => 'page_not_ready']);
        $response->headers->set('Retry-After', (string) IssuePageNotReadyException::RETRY_AFTER_SECONDS);

        return $response;
    }
}

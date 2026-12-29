<?php

declare(strict_types=1);

namespace App\Reading\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Application\Service\IssueTextSearch;
use App\Reading\Interface\Resource\IssueSummaryResource;
use App\Reading\Interface\Resource\MatchingIssueResource;
use App\Reading\Interface\Resource\MatchingPageResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Reading', description: 'Magazines, newspapers and other publications, and where the member stands in them')]
final readonly class ReadingSearchController
{
    use ApiResponsesTrait;

    public function __construct(
        private ReadingCatalogReadInterface $catalog,
        private IssueTextSearch $texts,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/reading/issues',
        operationId: 'readingIssueIndex',
        summary: 'Find issues by title and date, week or number, newest first',
        description: 'Every word has to be part of the title or name the issue, and at least one has to name the issue: a year, a day, a month in Danish, English, German, Norwegian or Swedish, a week or a number, as in `sample weekly week 52` or `sample 17 december 2026`. A title alone finds no issue; search `/api/reading/publications` for it.',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'Words of the title, and what names the issue', schema: new OA\Schema(type: 'string', maxLength: IssueTextSearch::MAX_QUERY_LENGTH)),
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
    #[Route('/api/reading/issues', name: 'reading_issue_index', methods: ['GET'])]
    public function issues(Request $request): JsonResponse
    {
        $pagination = QueryParameters::page($request->query);
        $issues = $this->catalog->issuesNamed(
            SearchOptions::create(self::query($request), $pagination->limit, $pagination->offset),
            $this->scopes->current(),
            $this->member(),
        );

        return $this->answer(IssueSummaryResource::paginate(
            items: $issues->getItems(),
            currentPage: $pagination->page,
            lastPage: $pagination->lastPage($issues->getTotal()),
            perPage: $pagination->limit,
            total: $issues->getTotal(),
        )->toArray());
    }

    #[OA\Operation\Get(
        path: '/api/reading/search',
        operationId: 'readingSearch',
        summary: 'Find words on the pages of all issues',
        description: 'A page has to hold every word. A word of three or more letters also finds the longer words that begin with it, and `ø` counts as `oe`, `å` as `aa` and so on. Issues without a text layer are never found.',
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', description: 'The words', schema: new OA\Schema(type: 'string', maxLength: IssueTextSearch::MAX_QUERY_LENGTH)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The 50 best pages at most, under their issues; the issue with the best page is the first',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'total' => new OA\Schema(type: 'integer', minimum: 0, description: 'How many pages hold the words, those that are not answered included'),
                                    'issues' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MatchingIssueResource::class)),
                                ],
                                required: ['total', 'issues'],
                            ),
                        ],
                        required: ['data'],
                    ),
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
        ],
    )]
    #[Route('/api/reading/search', name: 'reading_search', methods: ['GET'])]
    public function pages(Request $request): JsonResponse
    {
        $found = $this->texts->inLibraries(self::query($request), $this->scopes->current(), $this->member());

        return $this->answer(['data' => ['total' => $found['total'], 'issues' => MatchingIssueResource::collection($found['issues'])]]);
    }

    #[OA\Operation\Get(
        path: '/api/reading/issues/{publicId}/search',
        operationId: 'readingIssueSearch',
        summary: 'Find words on the pages of an issue',
        description: 'Finds what the search in all issues finds. The issue\'s `hasText` says whether it has any text to search.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
            new OA\Parameter(name: 'q', in: 'query', description: 'The words', schema: new OA\Schema(type: 'string', maxLength: IssueTextSearch::MAX_QUERY_LENGTH)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The 50 best pages at most, in the order of the issue',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'total' => new OA\Schema(type: 'integer', minimum: 0, description: 'How many pages hold the words, those that are not answered included'),
                                    'pages' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MatchingPageResource::class)),
                                ],
                                required: ['total', 'pages'],
                            ),
                        ],
                        required: ['data'],
                    ),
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
                description: 'Issue not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/issues/{publicId}/search', name: 'reading_issue_search', requirements: ['publicId' => PublicId::PATTERN], methods: ['GET'])]
    public function pagesOfIssue(string $publicId, Request $request): JsonResponse
    {
        $found = $this->texts->inIssue(PublicId::fromString($publicId), self::query($request), $this->scopes->current());

        return $this->answer(['data' => ['total' => $found['total'], 'pages' => MatchingPageResource::collection($found['pages'])]]);
    }

    private static function query(Request $request): string
    {
        $query = $request->query->getString('q');

        return mb_strlen($query) <= IssueTextSearch::MAX_QUERY_LENGTH
            ? $query
            : throw new InvalidQueryParameter('q', sprintf('q must have at most %d characters.', IssueTextSearch::MAX_QUERY_LENGTH));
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

<?php

declare(strict_types=1);

namespace App\Reading\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Reading\Application\Command\CorrectIssueCommand;
use App\Reading\Application\Command\JoinIssuesCommand;
use App\Reading\Application\Command\RenamePublicationCommand;
use App\Reading\Application\Command\SeparateIssueCopyCommand;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Interface\Request\CorrectIssueRequest;
use App\Reading\Interface\Request\JoinIssuesRequest;
use App\Reading\Interface\Request\RenamePublicationRequest;
use App\Reading\Interface\Request\SeparateIssueCopyRequest;
use App\Reading\Interface\Resource\IssueDetailResource;
use App\Reading\Interface\Resource\IssueReviewResource;
use App\Reading\Interface\Resource\PublicationResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Attribute\CliCounterpart;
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
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Admin - Reading', description: 'Corrections of publications and their issues')]
#[Route('/api/admin/reading', name: 'admin_reading_', requirements: ['publicId' => PublicId::PATTERN])]
#[IsGranted('ROLE_ADMIN')]
final readonly class ReadingAdministrationController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;

    public function __construct(
        private ReadingCatalogReadInterface $catalog,
        private Security $security,
        private MessageBusInterface $bus,
    ) {
    }

    #[OA\Operation\Patch(
        path: '/api/admin/reading/publications/{publicId}',
        operationId: 'adminReadingPublicationRename',
        summary: 'Rename a publication, or set the direction it is read in or its language',
        description: 'What is set survives a rescan, and files that carry the old name still belong to the publication. An empty language gives it back to the server, which looks for it in the background.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Publication public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: RenamePublicationRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The corrected publication',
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
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Publication not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Empty title, unknown language, or nothing to correct',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/publications/{publicId}', name: 'publication_rename', methods: ['PATCH'])]
    #[CliCounterpart('app:reading:publication:rename')]
    public function rename(#[MapRequestPayload] RenamePublicationRequest $payload, string $publicId): JsonResponse
    {
        $id = PublicId::fromString($publicId);
        $this->dispatch(new RenamePublicationCommand($id, $payload->title, $payload->rightToLeft, $payload->language));
        $publication = $this->catalog->publication($id, LibraryReadScope::unrestricted(), $this->administrator(), administered: true)
            ?? throw ReadingNotFoundException::publication($id);

        return $this->answer(['data' => PublicationResource::from($publication)]);
    }

    #[OA\Operation\Patch(
        path: '/api/admin/reading/issues/{publicId}',
        operationId: 'adminReadingIssueCorrect',
        summary: 'Correct what names an issue, or move it to another title of its library',
        description: 'Corrections survive a rescan, whatever the file names say.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: CorrectIssueRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The corrected issue',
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
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Issue or publication not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'An impossible date or week, an empty name, or a publication of another library',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/issues/{publicId}', name: 'issue_correct', methods: ['PATCH'])]
    #[CliCounterpart('app:reading:issue:correct')]
    public function correct(#[MapRequestPayload] CorrectIssueRequest $payload, Request $request, string $publicId): JsonResponse
    {
        $id = PublicId::fromString($publicId);
        $this->dispatch(new CorrectIssueCommand(
            issue: $id,
            designation: $payload->designation($request),
            publication: $payload->publication === null ? null : PublicId::fromString($payload->publication),
            newPublicationTitle: $payload->newPublicationTitle,
        ));

        return $this->issue($id);
    }

    #[OA\Operation\Post(
        path: '/api/admin/reading/issues/{publicId}/join',
        operationId: 'adminReadingIssueJoin',
        summary: 'Join another issue into this one',
        description: 'The copies, the reading positions and the bookmarks of the other issue move, and that issue is removed.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: JoinIssuesRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The issue with the copies of both',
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
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Issue not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'The same issue, one of another library, or a comic and a magazine',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/issues/{publicId}/join', name: 'issue_join', methods: ['POST'])]
    #[CliCounterpart('app:reading:issue:join')]
    public function join(#[MapRequestPayload] JoinIssuesRequest $payload, string $publicId): JsonResponse
    {
        $id = PublicId::fromString($publicId);
        $this->dispatch(new JoinIssuesCommand($id, PublicId::fromString($payload->issue)));

        return $this->issue($id);
    }

    #[OA\Operation\Post(
        path: '/api/admin/reading/issues/{publicId}/separate',
        operationId: 'adminReadingIssueSeparate',
        summary: 'Make a copy of this issue an issue of its own',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Issue public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SeparateIssueCopyRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The new issue',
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
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Issue not found, or it has no such copy',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '409',
                description: 'The issue has no other copy',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid copy ID',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/issues/{publicId}/separate', name: 'issue_separate', methods: ['POST'])]
    #[CliCounterpart('app:reading:issue:separate')]
    public function separate(#[MapRequestPayload] SeparateIssueCopyRequest $payload, string $publicId): JsonResponse
    {
        $separated = $this->dispatch(new SeparateIssueCopyCommand(PublicId::fromString($publicId), PublicId::fromString($payload->copy)));
        assert($separated instanceof PublicId);

        return $this->issue($separated);
    }

    #[OA\Operation\Get(
        path: '/api/admin/reading/review',
        operationId: 'adminReadingReview',
        summary: 'List files that cannot be read, or whose name does not say which issue they hold',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Files to look at, by title',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: IssueReviewResource::class))],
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
    #[CliCounterpart('app:reading:review')]
    public function review(Request $request): JsonResponse
    {
        $pagination = QueryParameters::page($request->query);
        $reviews = $this->catalog->reviews(SearchOptions::create('', $pagination->limit, $pagination->offset), $this->administrator());

        return $this->answer(IssueReviewResource::paginate(
            items: $reviews->getItems(),
            currentPage: $pagination->page,
            lastPage: $pagination->lastPage($reviews->getTotal()),
            perPage: $pagination->limit,
            total: $reviews->getTotal(),
        )->toArray());
    }

    private function issue(PublicId $id): JsonResponse
    {
        $issue = $this->catalog->issue($id, LibraryReadScope::unrestricted(), $this->administrator(), administered: true)
            ?? throw ReadingNotFoundException::issue($id);

        return $this->answer(['data' => IssueDetailResource::from($issue)]);
    }

    /** Whose reading state the answers carry. */
    private function administrator(): ?Uuid
    {
        $administrator = $this->security->getUser();

        return $administrator instanceof AuthenticatedUserIdentityInterface ? Uuid::fromString($administrator->getId()) : null;
    }

    /** @param array<string, mixed> $answer */
    private function answer(array $answer): JsonResponse
    {
        return $this->json($answer, headers: ['Cache-Control' => 'private, no-store']);
    }
}

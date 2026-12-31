<?php

declare(strict_types=1);

namespace App\Reading\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Reading\Application\Command\MarkPublicationReadCommand;
use App\Reading\Application\Command\SetPublicationLoveCommand;
use App\Reading\Application\Command\UndoPublicationReadCommand;
use App\Reading\Interface\Request\UndoPublicationReadRequest;
use App\Reading\Interface\Resource\PublicationReadResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\DispatchesMessagesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/** What a member marks a whole title with. */
#[OA\Tag(name: 'Reading', description: 'Magazines, newspapers and other publications, and where the member stands in them')]
#[Route(requirements: ['publicId' => PublicId::PATTERN])]
final readonly class PublicationMarkController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;

    public function __construct(
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private MessageBusInterface $bus,
    ) {
    }

    #[OA\Operation\Put(
        path: '/api/reading/publications/{publicId}/read',
        operationId: 'readingPublicationRead',
        summary: 'Mark all issues of a publication as read',
        description: 'Issues that are read already stay as they are. The answer is what undoes it.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Publication public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'What was marked',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PublicationReadResource::class)], required: ['data']),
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
    #[Route('/api/reading/publications/{publicId}/read', name: 'reading_publication_read', methods: ['PUT'])]
    public function read(string $publicId): JsonResponse
    {
        $read = $this->dispatch(new MarkPublicationReadCommand($this->member(), PublicId::fromString($publicId), $this->scopes->current()));

        return $this->answer(PublicationReadResource::from($read));
    }

    #[OA\Operation\Post(
        path: '/api/reading/publications/{publicId}/read/undo',
        operationId: 'readingPublicationReadUndo',
        summary: 'Undo marking all issues of a publication as read',
        description: 'The issues that were marked together are unread again and open at their pages. An issue that the member opened or marked since keeps its newer state.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Publication public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: UndoPublicationReadRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'How many issues are unread again',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: ['issues' => new OA\Schema(type: 'integer', minimum: 0)],
                                required: ['issues'],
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
                description: 'Publication not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid time or place',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/api/reading/publications/{publicId}/read/undo', name: 'reading_publication_read_undo', methods: ['POST'])]
    public function undo(#[MapRequestPayload] UndoPublicationReadRequest $payload, string $publicId): JsonResponse
    {
        $issues = $this->dispatch(new UndoPublicationReadCommand(
            member: $this->member(),
            publication: PublicId::fromString($publicId),
            scope: $this->scopes->current(),
            readAt: $payload->readTime(),
            places: $payload->pages(),
        ));

        return $this->answer(['issues' => $issues]);
    }

    #[OA\Operation\Put(
        path: '/api/user/publications/loved/{publicId}',
        operationId: 'setPublicationLove',
        summary: 'Favorite a publication',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Publication public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Publication favorite saved',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: ['publicationPublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')],
                                required: ['publicationPublicId', 'favorited'],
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
                description: 'Publication not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/user/publications/loved/{publicId}', name: 'member_publication_love_set', methods: ['PUT'])]
    public function love(string $publicId): JsonResponse
    {
        return $this->changeLove($publicId, true);
    }

    #[OA\Operation\Delete(
        path: '/api/user/publications/loved/{publicId}',
        operationId: 'deletePublicationLove',
        summary: 'Remove a publication favorite',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Publication public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Publication favorite removed',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: ['publicationPublicId' => new OA\Schema(type: 'string'), 'favorited' => new OA\Schema(type: 'boolean')],
                                required: ['publicationPublicId', 'favorited'],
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
                description: 'Publication not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/user/publications/loved/{publicId}', name: 'member_publication_love_remove', methods: ['DELETE'])]
    public function unlove(string $publicId): JsonResponse
    {
        return $this->changeLove($publicId, false);
    }

    private function changeLove(string $publicId, bool $loved): JsonResponse
    {
        $this->dispatch(new SetPublicationLoveCommand($this->member(), PublicId::fromString($publicId), $this->scopes->current(), $loved));

        return $this->answer(['publicationPublicId' => $publicId, 'favorited' => $loved]);
    }

    private function member(): Uuid
    {
        $member = $this->security->getUser();

        return $member instanceof AuthenticatedUserIdentityInterface
            ? Uuid::fromString($member->getId())
            : throw new UnauthorizedHttpException('Bearer');
    }

    /** @param array<string, mixed> $data */
    private function answer(array $data): JsonResponse
    {
        return $this->json(['data' => $data], headers: ['Cache-Control' => 'private, no-store']);
    }
}

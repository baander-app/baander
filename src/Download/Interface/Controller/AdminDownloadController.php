<?php

declare(strict_types=1);

namespace App\Download\Interface\Controller;

use App\Download\Application\Command\DiscardDownloadCommand;
use App\Download\Application\DTO\AdminDownloadView;
use App\Download\Application\Service\AdminDownloadListing;
use App\Download\Interface\Resource\AdminDownloadResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Attribute\CliCounterpart;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Administrators see who holds download storage and in which states, and discard a download to
 * cancel its work or release the server's copy of its file. Files already on devices stay there.
 * The app:download:* console commands read and discard through the same services.
 */
#[OA\Tag(name: 'Admin / Downloads', description: 'Offline download administration')]
#[Route('/api/admin/downloads', name: 'admin_downloads_')]
#[IsGranted('ROLE_ADMIN')]
final readonly class AdminDownloadController
{
    use ApiResponsesTrait;

    public function __construct(
        private AdminDownloadListing $listing,
        private MessageBusInterface $commandBus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/admin/downloads',
        summary: 'List every member\'s downloads and the storage they use',
        description: 'Every download, newest first, with its holder, video title, device, state, reason, size and age. `meta` carries the cursor of the next page and the storage all downloads account for against the `download.storage_limit_gb` limit. Files already on devices stay on them.',
        parameters: [
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Downloads per page',
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: AdminDownloadListing::MAXIMUM_LIMIT, default: AdminDownloadListing::DEFAULT_LIMIT),
            ),
            new OA\Parameter(
                name: 'cursor',
                in: 'query',
                description: 'The `nextCursor` of the page before: the public ID of its last download',
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'A page of the downloads, and the storage use of all of them',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(ref: AdminDownloadResource::class),
                            ),
                            'meta' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'nextCursor' => new OA\Schema(
                                        description: 'Continues the list; null on the last page',
                                        type: 'string',
                                        nullable: true,
                                        minLength: PublicId::LENGTH,
                                        maxLength: PublicId::LENGTH,
                                        pattern: PublicId::SCHEMA_PATTERN,
                                    ),
                                    'storageInUseBytes' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0),
                                    'storageLimitBytes' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0),
                                ],
                                required: ['nextCursor', 'storageInUseBytes', 'storageLimitBytes'],
                            ),
                        ],
                        required: ['data', 'meta'],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: '`limit` is out of range or `cursor` is not a public ID',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'The caller is not an administrator',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: '`cursor` names no download; its member may have forgotten the device since',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('', name: 'list', methods: ['GET'])]
    #[CliCounterpart('app:download:list')]
    public function list(Request $request): JsonResponse
    {
        $overview = $this->listing->overview(
            QueryParameters::integer($request->query, 'limit', AdminDownloadListing::DEFAULT_LIMIT, 1, AdminDownloadListing::MAXIMUM_LIMIT),
            QueryParameters::optionalPublicId($request->query, 'cursor'),
        );

        return $this->json([
            'data' => AdminDownloadResource::collection($overview->downloads),
            'meta' => [
                'nextCursor' => $overview->nextCursor?->toString(),
                'storageInUseBytes' => $overview->storageInUseBytes,
                'storageLimitBytes' => $overview->storageLimitBytes,
            ],
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[OA\Operation\Delete(
        path: '/api/admin/downloads/{download}',
        summary: 'Discard one of any member\'s downloads',
        description: 'Cancels a queued, preparing or paused download with reason `admin`, or releases a ready or fetched one, and frees the storage it held so downloads waiting for storage can start. A download that had already ended is answered as it stands. Files already on devices stay on them.',
        parameters: [
            new OA\Parameter(
                name: 'download',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The download as it stands after the discard',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: ['data' => new OA\Schema(ref: AdminDownloadResource::class)],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The caller is not an administrator',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'No download has the public ID',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/{download}', name: 'discard', requirements: ['download' => PublicId::PATTERN], methods: ['DELETE'])]
    #[CliCounterpart('app:download:discard')]
    public function discard(string $download): JsonResponse
    {
        $view = $this->commandBus->dispatch(new DiscardDownloadCommand(PublicId::fromString($download)))
            ->last(HandledStamp::class)?->getResult();
        if (!$view instanceof AdminDownloadView) {
            throw new \LogicException('Discarding a download answers its administrator view.');
        }

        return $this->successResponse(AdminDownloadResource::from($view));
    }
}

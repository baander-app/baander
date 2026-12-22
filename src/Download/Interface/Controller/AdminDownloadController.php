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
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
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
        description: 'Every download, newest first, with its holder, video title, device, state, reason, size and age. `meta` carries the storage the downloads account for against the `download.storage_limit_gb` limit. Files already on devices stay on them.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'The downloads and their storage use',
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
                                    'storageInUseBytes' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0),
                                    'storageLimitBytes' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0),
                                ],
                                required: ['storageInUseBytes', 'storageLimitBytes'],
                            ),
                        ],
                        required: ['data', 'meta'],
                    ),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The caller is not an administrator',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('', name: 'list', methods: ['GET'])]
    #[CliCounterpart('app:download:list')]
    public function list(): JsonResponse
    {
        $overview = $this->listing->overview();

        return $this->json([
            'data' => AdminDownloadResource::collection($overview->downloads),
            'meta' => [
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

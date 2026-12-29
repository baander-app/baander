<?php

declare(strict_types=1);

namespace App\Media\Interface\Controller;

use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\SpokenItemsInterface;
use App\Media\Interface\Resource\SpokenItemResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Media', description: 'Media file and streaming endpoints')]
#[IsGranted('ROLE_USER')]
final readonly class SpokenItemController
{
    use ApiResponsesTrait;

    public function __construct(
        private SpokenItemsInterface $items,
        private MediaReadScopeProviderInterface $scopes,
    ) {}

    #[OA\Operation\Get(
        path: '/api/spoken-items/{publicId}',
        summary: 'What a player needs of a book or a podcast episode',
        description: 'The item that the playback media of the kind `spoken` names: its files with their places in the whole item, and its chapters. The position of a playback session is a time in the whole item.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The item',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: ['data' => new OA\Schema(ref: SpokenItemResource::class)],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'No such item in a library that the caller can open, or none of its files can play',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '401', description: 'Authentication required'),
        ],
    )]
    #[Route('/api/spoken-items/{publicId}', name: 'spoken_item_show', requirements: ['publicId' => PublicId::PATTERN], methods: ['GET'])]
    public function show(string $publicId): JsonResponse
    {
        $item = $this->items->item(PublicId::fromString($publicId));

        return $item === null || !$this->scopes->current()->getLibraries()->allows($item->libraryId)
            ? $this->notFound('Playback media is unavailable.')
            : $this->successResponse(SpokenItemResource::from($item));
    }
}

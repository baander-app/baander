<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Catalog\Application\Command\MovieArtwork\MovieArtworkKind;
use App\Catalog\Application\Command\MovieArtwork\RemoveMovieArtworkCommand;
use App\Catalog\Application\Command\MovieArtwork\SetMovieArtworkCommand;
use App\Catalog\Interface\Resource\CoverImageResource;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Attribute\CliCounterpart;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\DispatchesMessagesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Movie Artwork')]
#[IsGranted('ROLE_ADMIN')]
#[Route('/api/movies/{publicId}/artwork', name: 'movie_artwork_')]
final class MovieArtworkController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;

    public function __construct(
        private readonly MessageBusInterface $bus,
    ) {
    }

    #[OA\Operation\Post(
        path: '/api/movies/{publicId}/artwork/{kind}',
        summary: 'Upload a poster or backdrop image for a movie',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Movie public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
            new OA\Parameter(
                name: 'kind',
                in: 'path',
                description: 'Artwork slot',
                required: true,
                schema: new OA\Schema(type: 'string', enum: ['poster', 'backdrop']),
            ),
        ],
        requestBody: new OA\RequestBody(
            description: 'Artwork image file (multipart form upload with field name "image")',
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        'image' => new OA\Schema(
                            description: 'Image file (jpeg, png, or webp, max 10 MB)',
                            type: 'string',
                            format: 'binary',
                        ),
                    ],
                    required: ['image'],
                ),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Artwork uploaded successfully',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'publicId' => new OA\Schema(
                                type: 'string',
                                minLength: PublicId::LENGTH,
                                maxLength: PublicId::LENGTH,
                                pattern: PublicId::SCHEMA_PATTERN,
                            ),
                            'url' => new OA\Schema(type: 'string'),
                            'size' => new OA\Schema(type: 'integer'),
                            'width' => new OA\Schema(type: 'integer'),
                            'height' => new OA\Schema(type: 'integer'),
                        ],
                    ),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '403', description: 'Forbidden', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'Movie not found', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'Validation error (invalid public ID, missing file, oversized file, or unsupported type)', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/{kind}', name: 'set', methods: ['POST'])]
    #[CliCounterpart('app:movie:artwork:set')]
    public function set(string $publicId, string $kind, Request $request): JsonResponse
    {
        $file = $request->files->get('image');
        if (!$file instanceof UploadedFile) {
            throw new InvalidInputException('No file uploaded.');
        }

        $artwork = $this->dispatch(new SetMovieArtworkCommand(
            publicId: $publicId,
            kind: MovieArtworkKind::fromInput($kind),
            path: $file->getPathname(),
        ));

        return $this->successResponse(CoverImageResource::from($artwork));
    }

    #[OA\Operation\Delete(
        path: '/api/movies/{publicId}/artwork/{kind}',
        summary: 'Remove a poster or backdrop image from a movie',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Movie public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
            new OA\Parameter(
                name: 'kind',
                in: 'path',
                description: 'Artwork slot',
                required: true,
                schema: new OA\Schema(type: 'string', enum: ['poster', 'backdrop']),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'Artwork removed successfully'),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '403', description: 'Forbidden', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'Movie or artwork not found', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'Invalid public ID or artwork kind', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/{kind}', name: 'remove', methods: ['DELETE'])]
    #[CliCounterpart('app:movie:artwork:remove')]
    public function remove(string $publicId, string $kind): JsonResponse
    {
        $this->dispatch(new RemoveMovieArtworkCommand(
            publicId: $publicId,
            kind: MovieArtworkKind::fromInput($kind),
        ));

        return $this->noContent();
    }
}

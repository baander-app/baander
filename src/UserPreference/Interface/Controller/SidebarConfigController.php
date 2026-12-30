<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Controller;

use App\Auth\Infrastructure\Security\SecurityUser;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use App\UserPreference\Application\Port\SidebarConfigPortInterface;
use App\UserPreference\Interface\Request\UpdateSidebarSectionsRequest;
use App\UserPreference\Interface\Resource\SidebarConfigResource;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[OA\Tag(name: 'User Preferences', description: 'User preference management endpoints')]
#[Route('/api/user/sidebar-config', name: 'sidebar_config_')]
final class SidebarConfigController
{
    use ApiResponsesTrait;

    private const VALID_MEDIA_TYPES = ['music', 'movies', 'tv', 'podcasts', 'concerts', 'ebooks', 'audiobooks'];

    public function __construct(
        private readonly SidebarConfigPortInterface $sidebarConfigPort,
        private readonly Security $security,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/user/sidebar-config/{mediaType}',
        summary: 'Get sidebar configuration for a media type',
        description: 'Returns the sidebar configuration for the authenticated user and given media type. Returns defaults if no custom config exists.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Sidebar configuration',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: SidebarConfigResource::class),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid media type',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('/{mediaType}', name: 'get', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function getConfig(string $mediaType): JsonResponse
    {
        $error = $this->validateMediaType($mediaType);
        if ($error !== null) {
            return $error;
        }

        /** @var SecurityUser $user */
        $user = $this->security->getUser();
        $userId = Uuid::fromString($user->getId());

        $config = $this->sidebarConfigPort->getConfigOrDefault($userId, $mediaType);

        return $this->successResponse(SidebarConfigResource::from($config));
    }

    #[OA\Operation\Put(
        path: '/api/user/sidebar-config/{mediaType}',
        summary: 'Update sidebar configuration for a media type',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(ref: UpdateSidebarSectionsRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Configuration updated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: SidebarConfigResource::class),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'The body is not a JSON object',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid input',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('/{mediaType}', name: 'update', methods: ['PUT'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function update(string $mediaType, #[MapRequestPayload] UpdateSidebarSectionsRequest $dto): JsonResponse
    {
        $error = $this->validateMediaType($mediaType);
        if ($error !== null) {
            return $error;
        }

        /** @var SecurityUser $user */
        $user = $this->security->getUser();
        $userId = Uuid::fromString($user->getId());

        $config = $this->sidebarConfigPort->updateConfig($userId, $mediaType, $dto->sections);

        return $this->successResponse(SidebarConfigResource::from($config));
    }

    #[OA\Operation\Delete(
        path: '/api/user/sidebar-config/{mediaType}',
        summary: 'Reset sidebar configuration to defaults for a media type',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Configuration reset; the answer holds the defaults',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: SidebarConfigResource::class),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'Invalid media type',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('/{mediaType}', name: 'delete', methods: ['DELETE'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function reset(string $mediaType): JsonResponse
    {
        $error = $this->validateMediaType($mediaType);
        if ($error !== null) {
            return $error;
        }

        /** @var SecurityUser $user */
        $user = $this->security->getUser();
        $userId = Uuid::fromString($user->getId());

        $this->sidebarConfigPort->deleteConfig($userId, $mediaType);

        // Return fresh defaults after reset
        $config = $this->sidebarConfigPort->getConfigOrDefault($userId, $mediaType);

        return $this->successResponse(SidebarConfigResource::from($config));
    }

    private function validateMediaType(string $mediaType): ?JsonResponse
    {
        if (!in_array($mediaType, self::VALID_MEDIA_TYPES, true)) {
            $validTypes = implode(', ', self::VALID_MEDIA_TYPES);

            return $this->errorResponse(
                sprintf('Invalid media type "%s". Must be one of: %s', $mediaType, $validTypes),
                422,
            );
        }

        return null;
    }
}

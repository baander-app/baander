<?php

declare(strict_types=1);

namespace App\Notification\Interface\Controller;

use App\Auth\Infrastructure\Security\SecurityUser;
use App\Notification\Application\Service\OfferedChoices;
use App\Notification\Domain\Model\NotificationPreference;
use App\Notification\Domain\Repository\NotificationPreferenceRepositoryInterface;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Domain\ValueObject\NotificationChannel;
use App\Notification\Interface\Request\UpdatePreferenceRequest;
use App\Notification\Interface\Resource\NotificationPreferenceResource;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[OA\Tag(
    name: 'Notification Preferences',
    description: 'User notification preference management',
)]
#[Route('/api/notifications/preferences', name: 'notification_preference_')]
final class PreferenceController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly NotificationPreferenceRepositoryInterface $preferenceRepository,
        private readonly OfferedChoices $offeredChoices,
        private readonly Security $security,
    ) {
    }

    /**
     * Get all notification preferences for the authenticated user.
     */
    #[OA\Operation\Get(
        path: '/api/notifications/preferences/',
        summary: 'Get notification preferences',
        description: 'Returns all category × channel preference combinations for the authenticated user.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'List of preferences',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(
                                    type: 'object',
                                    properties: [
                                        'category' => new OA\Schema(type: 'string', enum: ['security', 'background_jobs', 'media_changes', 'admin_operations', 'party', 'podcasts']),
                                        'channel' => new OA\Schema(type: 'string', enum: ['in_app', 'email', 'push', 'webhook']),
                                        'enabled' => new OA\Schema(type: 'boolean'),
                                        'updatedAt' => new OA\Schema(type: ['string', 'null'], format: 'date-time'),
                                        'isOffered' => new OA\Schema(
                                            description: 'Whether the choice changes anything for this user. An app shows only those.',
                                            type: 'boolean',
                                        ),
                                    ],
                                    required: ['category', 'channel', 'enabled', 'updatedAt', 'isOffered'],
                                ),
                            ),
                        ],
                    ),
                ),
            ),
        ],
    )]
    #[Route('/', name: 'index', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function index(): JsonResponse
    {
        /** @var SecurityUser $user */
        $user = $this->security->getUser();
        $userId = Uuid::fromString($user->getId());

        $existing = $this->preferenceRepository->findByUserId($userId);
        $existingMap = $this->buildPreferenceMap($existing);

        $isOffered = $this->offeredChoices->of($userId);
        $allPreferences = [];
        foreach (NotificationCategory::cases() as $category) {
            foreach (NotificationChannel::cases() as $channel) {
                $key = $category->value . ':' . $channel->value;
                $enabled = $existingMap[$key] ?? $category->enabledByDefault($channel);

                $allPreferences[] = [
                    'category'  => $category->value,
                    'channel'   => $channel->value,
                    'enabled'   => $enabled,
                    'updatedAt' => null,
                    'isOffered' => $isOffered($category, $channel),
                ];
            }
        }

        // Merge existing updatedAt values
        foreach ($existing as $pref) {
            $key = $pref->getCategory()->value . ':' . $pref->getChannel()->value;
            foreach ($allPreferences as $i => $p) {
                if ($p['category'] . ':' . $p['channel'] === $key) {
                    $allPreferences[$i]['updatedAt'] = $pref->getUpdatedAt()->format(\DateTimeInterface::ATOM);
                }
            }
        }

        return $this->successResponse($allPreferences);
    }

    /**
     * Batch update notification preferences.
     */
    #[OA\Operation\Put(
        path: '/api/notifications/preferences/',
        summary: 'Update notification preferences',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(ref: UpdatePreferenceRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Preferences updated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'updated' => new OA\Schema(type: 'boolean'),
                                ],
                                required: ['updated'],
                            ),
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
                response: '422',
                description: 'Invalid input',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('/', name: 'update', methods: ['PUT'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function update(#[MapRequestPayload] UpdatePreferenceRequest $dto): JsonResponse
    {
        /** @var SecurityUser $user */
        $user = $this->security->getUser();
        $userId = Uuid::fromString($user->getId());

        foreach ($dto->preferences as $item) {
            $category = NotificationCategory::from($item['category']);
            $channel = NotificationChannel::from($item['channel']);

            $existing = $this->preferenceRepository->findByUserAndCategoryAndChannel(
                $userId,
                $category,
                $channel,
            );

            if ($existing !== null) {
                if ($item['enabled']) {
                    $existing->enable();
                } else {
                    $existing->disable();
                }
                $this->preferenceRepository->save($existing);
            } else {
                $preference = NotificationPreference::create(
                    userId: $userId,
                    category: $category,
                    channel: $channel,
                    enabled: $item['enabled'],
                );
                $this->preferenceRepository->save($preference);
            }
        }

        return $this->successResponse(['updated' => true]);
    }

    /**
     * @param list<NotificationPreference> $preferences
     * @return array<string, bool>
     */
    private function buildPreferenceMap(array $preferences): array
    {
        $map = [];
        foreach ($preferences as $pref) {
            $key = $pref->getCategory()->value . ':' . $pref->getChannel()->value;
            $map[$key] = $pref->isEnabled();
        }

        return $map;
    }
}

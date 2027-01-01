<?php

declare(strict_types=1);

namespace App\Notification\Interface\Controller;

use App\Auth\Infrastructure\Security\SecurityUser;
use App\Notification\Domain\Model\Notification;
use App\Notification\Domain\Repository\NotificationRepositoryInterface;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Interface\Resource\NotificationResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\TranslatorTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[OA\Tag(name: 'Notifications', description: 'Notification management endpoints')]
#[Route('/api/notifications', name: 'notification_')]
final class NotificationController
{
    use ApiResponsesTrait;
    use TranslatorTrait;

    public function __construct(
        private readonly NotificationRepositoryInterface $notificationRepository,
        private readonly Security $security,
    ) {
    }

    /**
     * List authenticated user's notifications.
     */
    #[OA\Operation\Get(
        path: '/api/notifications/',
        summary: 'List notifications',
        parameters: [
            new OA\Parameter(
                name: 'category',
                in: 'query',
                description: 'Filter by category',
                schema: new OA\Schema(
                    type: 'string',
                    enum: ['security', 'background_jobs', 'media_changes', 'admin_operations', 'party', 'podcasts'],
                ),
            ),
            new OA\Parameter(
                name: 'unread',
                in: 'query',
                description: 'Filter unread only',
                schema: new OA\Schema(type: 'boolean'),
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Items per page',
                schema: new OA\Schema(
                    type: 'integer',
                    minimum: 1,
                    maximum: 100,
                    default: 50,
                ),
            ),
            new OA\Parameter(
                name: 'cursor',
                in: 'query',
                description: 'Notification public ID for pagination',
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
            new OA\Parameter(
                name: 'since',
                in: 'query',
                description: 'Exclusive creation timestamp with timezone (RFC 3339, up to six fractional digits)',
                schema: new OA\Schema(type: 'string', format: 'date-time'),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'List of notifications',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(ref: NotificationResource::class),
                            ),
                            'nextCursor' => new OA\Schema(
                                description: 'Cursor for the next page, or null when exhausted',
                                type: 'string',
                                nullable: true,
                                minLength: PublicId::LENGTH,
                                maxLength: PublicId::LENGTH,
                                pattern: PublicId::SCHEMA_PATTERN,
                            ),
                        ],
                        required: ['data', 'nextCursor'],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid query parameters',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/', name: 'index', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function index(Request $request): JsonResponse
    {
        /** @var SecurityUser $user */
        $user = $this->security->getUser();
        $userId = Uuid::fromString($user->getId());

        $categoryParam = QueryParameters::optionalChoice($request->query, 'category', array_column(NotificationCategory::cases(), 'value'));
        $category = $categoryParam === null ? null : NotificationCategory::from($categoryParam);
        $unreadOnly = QueryParameters::optionalBoolean($request->query, 'unread');
        $limit = QueryParameters::integer($request->query, 'limit', 50, 1, 100);
        $cursor = QueryParameters::optionalPublicId($request->query, 'cursor');
        $since = QueryParameters::optionalDateTime($request->query, 'since');

        $notifications = $this->notificationRepository->findByUserId(
            $userId,
            $category,
            $unreadOnly ?: null,
            $limit + 1,
            $cursor?->toString(),
            since: $since,
        );

        $hasMore = count($notifications) > $limit;
        $notifications = array_slice($notifications, 0, $limit);
        $nextCursor = $hasMore ? $notifications[count($notifications) - 1]->getPublicId()->toString() : null;
        $items = NotificationResource::collection($notifications);

        foreach ($items as $i => $item) {
            if ($item['parameters'] !== null) {
                $items[$i]['title'] = $this->trans(
                    sprintf('%s.title', $item['eventType']),
                    $item['parameters']['title'] ?? [],
                    'notification',
                );
                $items[$i]['body'] = $this->trans(
                    sprintf('%s.body', $item['eventType']),
                    $item['parameters']['body'] ?? [],
                    'notification',
                );
            }
        }

        return $this->json(['data' => $items, 'nextCursor' => $nextCursor]);
    }

    /**
     * Get unread notification count.
     */
    #[OA\Operation\Get(
        path: '/api/notifications/unread-count',
        summary: 'Get unread notification count',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Unread count',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'count' => new OA\Schema(type: 'integer'),
                                ],
                                required: ['count'],
                            ),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
        ],
    )]
    #[Route('/unread-count', name: 'unread_count', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function unreadCount(): JsonResponse
    {
        /** @var SecurityUser $user */
        $user = $this->security->getUser();
        $userId = Uuid::fromString($user->getId());

        $count = $this->notificationRepository->countUnread($userId);

        return $this->successResponse(['count' => $count]);
    }

    /**
     * Mark a single notification as read.
     */
    #[OA\Operation\Patch(
        path: '/api/notifications/{publicId}/read',
        summary: 'Mark notification as read',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Notification public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Notification marked as read',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'publicId' => new OA\Schema(
                                        type: 'string',
                                        minLength: PublicId::LENGTH,
                                        maxLength: PublicId::LENGTH,
                                        pattern: PublicId::SCHEMA_PATTERN,
                                    ),
                                    'isRead' => new OA\Schema(type: 'boolean'),
                                ],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'Forbidden',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/read', name: 'mark_read', methods: ['PATCH'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function markRead(string $publicId): JsonResponse
    {
        $notification = $this->findNotification($publicId);
        if ($notification === null) {
            return $this->notFound();
        }

        $user = $this->security->getUser();
        if (!$user instanceof SecurityUser || !$notification->getUserId()->equals(Uuid::fromString($user->getId()))) {
            return $this->forbidden();
        }

        if (!$notification->isRead()) {
            $this->notificationRepository->markAsRead($notification->getId());
            $notification->markAsRead();
        }

        $item = NotificationResource::from($notification);

        if ($item['parameters'] !== null) {
            $item['title'] = $this->trans(
                sprintf('%s.title', $item['eventType']),
                $item['parameters']['title'] ?? [],
                'notification',
            );
            $item['body'] = $this->trans(
                sprintf('%s.body', $item['eventType']),
                $item['parameters']['body'] ?? [],
                'notification',
            );
        }

        return $this->successResponse($item);
    }

    /**
     * Mark all notifications as read.
     */
    #[OA\Operation\Patch(
        path: '/api/notifications/read-all',
        summary: 'Mark all notifications as read',
        responses: [
            new OA\Response(
                response: '200',
                description: 'All notifications marked as read',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'marked' => new OA\Schema(type: 'boolean'),
                                ],
                                required: ['marked'],
                            ),
                        ],
                        required: ['data'],
                    ),
                ),
            ),
        ],
    )]
    #[Route('/read-all', name: 'mark_all_read', methods: ['PATCH'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function markAllRead(): JsonResponse
    {
        /** @var SecurityUser $user */
        $user = $this->security->getUser();
        $userId = Uuid::fromString($user->getId());

        $this->notificationRepository->markAllAsRead($userId);

        return $this->successResponse(['marked' => true]);
    }

    /**
     * Delete a notification.
     */
    #[OA\Operation\Delete(
        path: '/api/notifications/{publicId}',
        summary: 'Delete a notification',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Notification public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'Deleted'),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'Forbidden',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'delete', methods: ['DELETE'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function delete(string $publicId): JsonResponse
    {
        $notification = $this->findNotification($publicId);
        if ($notification === null) {
            return $this->notFound();
        }

        $user = $this->security->getUser();
        if (!$user instanceof SecurityUser || !$notification->getUserId()->equals(Uuid::fromString($user->getId()))) {
            return $this->forbidden();
        }

        $this->notificationRepository->delete($notification);

        return $this->noContent();
    }

    private function findNotification(string $publicId): ?Notification
    {
        try {
            PublicId::fromString($publicId);
        } catch (\Throwable) {
            return null;
        }

        return $this->notificationRepository->findByPublicId($publicId);
    }
}

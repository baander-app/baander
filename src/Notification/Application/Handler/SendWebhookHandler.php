<?php

declare(strict_types=1);

namespace App\Notification\Application\Handler;

use App\Notification\Application\DTO\SendWebhookCommand;
use App\Notification\Domain\Repository\NotificationPreferenceRepositoryInterface;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Domain\ValueObject\NotificationChannel;
use App\Notification\Infrastructure\Webhook\WebhookDeliveryService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final class SendWebhookHandler
{
    public function __construct(
        private readonly WebhookDeliveryService $deliveryService,
        private readonly NotificationPreferenceRepositoryInterface $preferences,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[AsMessageHandler(sign: true)]
    public function __invoke(SendWebhookCommand $command): void
    {
        // A webhook without a filter gets what it got before this category: the titles can be those of a library that is closed to others.
        if ($command->category === NotificationCategory::Podcasts && !$this->preferences->isEnabled($command->userId, $command->category, NotificationChannel::Webhook)) {
            return;
        }

        try {
            $this->deliveryService->deliverAll(
                title: $command->title,
                body: $command->body,
                category: $command->category,
                notificationId: $command->notificationPublicId,
                userId: $command->userId,
            );
        } catch (\Throwable $e) {
            $this->logger->error('Webhook dispatch failed.', [
                'channel' => 'notification.webhook',
                'notification_id' => $command->notificationPublicId,
                'exception' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}

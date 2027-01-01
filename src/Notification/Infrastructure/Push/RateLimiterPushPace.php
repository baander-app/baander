<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Push;

use App\Notification\Application\Port\PushPaceInterface;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

#[AsAlias(PushPaceInterface::class)]
final readonly class RateLimiterPushPace implements PushPaceInterface
{
    public function __construct(
        #[Autowire(service: 'limiter.notification_push_user')]
        private RateLimiterFactoryInterface $limiter,
    ) {}

    public function allows(Uuid $userId, NotificationCategory $category): bool
    {
        return $category === NotificationCategory::Security
            || $this->limiter->create("{$userId->toString()}.{$category->value}")->consume()->isAccepted();
    }
}

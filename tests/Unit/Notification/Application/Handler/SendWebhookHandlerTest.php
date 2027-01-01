<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification\Application\Handler;

use App\Notification\Application\DTO\SendWebhookCommand;
use App\Notification\Application\Handler\SendWebhookHandler;
use App\Notification\Domain\Repository\NotificationPreferenceRepositoryInterface;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Domain\ValueObject\NotificationChannel;
use App\Notification\Infrastructure\Webhook\HmacSigner;
use App\Notification\Infrastructure\Webhook\WebhookDeliveryService;
use App\Notification\Infrastructure\Webhook\WebhookDestinationPolicy;
use App\Notification\Infrastructure\Webhook\WebhookSecretCodec;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;

final class SendWebhookHandlerTest extends TestCase
{
    /** A webhook without a filter takes every category, so the handler decides before it looks for one. */
    #[TestWith([NotificationCategory::Podcasts, false, 0])]
    #[TestWith([NotificationCategory::Podcasts, true, 1])]
    #[TestWith([NotificationCategory::MediaChanges, false, 1])]
    public function testOnlyTitlesOfPodcastsNeedTheMembersConsent(NotificationCategory $category, bool $isEnabled, int $expected): void
    {
        $member = Uuid::generate();
        $preferences = $this->createStub(NotificationPreferenceRepositoryInterface::class);
        $preferences->method('isEnabled')->willReturnMap([[$member, $category, NotificationChannel::Webhook, $isEnabled]]);
        $webhooks = $this->createMock(EntityRepository::class);
        $webhooks->expects($this->exactly($expected))->method('findAll')->willReturn([]);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($webhooks);
        $delivery = new WebhookDeliveryService($manager, new MockHttpClient(), new HmacSigner(), new NullLogger(), new WebhookDestinationPolicy(), new WebhookSecretCodec('test-app-secret'));

        new SendWebhookHandler($delivery, $preferences, new NullLogger())(new SendWebhookCommand($member, $category, 'Havnesnak', 'Molen', 'notification-1'));
    }
}

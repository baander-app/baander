<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Push;

use App\Auth\Application\Port\SignInSessionsInterface;
use App\Notification\Application\DTO\PushSendReport;
use App\Notification\Application\DTO\PushServerKeys;
use App\Notification\Application\Port\PushDeliveryPortInterface;
use App\Notification\Application\Port\PushServerKeysInterface;
use App\Notification\Infrastructure\Doctrine\Entity\PushSubscriptionEntity;
use App\Shared\Domain\Model\Uuid;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The WebPush client gets the key pair with each message, because the pair can change while a worker runs. */
final readonly class WebPushDelivery implements PushDeliveryPortInterface
{
    /** How long a push service keeps a message for a browser that is off. After that hand-over an ended sign-in no longer stops it. */
    private const int HOLD_SECONDS = 86_400;

    public function __construct(
        private PushSubscriptionRepositoryInterface $subscriptions,
        #[Autowire(lazy: true)]
        private WebPush $webPush,
        private PushServerKeysInterface $serverKeys,
        private SignInSessionsInterface $signIns,
        /** Whom a push service can turn to, as the VAPID token names it. */
        private string $contact,
    ) {
    }

    public function subscriptionsOf(Uuid $userId): array
    {
        return array_map(
            static fn (PushSubscriptionEntity $subscription): Uuid => $subscription->getId(),
            $this->subscriptions->findByUser($userId),
        );
    }

    public function send(Uuid $subscriptionId, Uuid $userId, string $payload): ?PushSendReport
    {
        $subscription = $this->subscriptions->find($subscriptionId);
        if ($subscription === null || !$subscription->getUserId()->equals($userId)) {
            return null;
        }
        $keys = $this->serverKeys->current();
        if (!$this->isServed($subscription, $keys)) {
            $this->subscriptions->removeUnlessRenewed($subscription);

            return null;
        }

        try {
            $report = $this->webPush->sendOneNotification(
                self::target($subscription),
                $payload,
                ['TTL' => self::HOLD_SECONDS],
                ['VAPID' => ['subject' => $this->contact, 'publicKey' => $keys->publicKey, 'privateKey' => $keys->privateKey]],
            );
        } catch (\Throwable) {
            // The error can name the endpoint, a capability URL.
            return new PushSendReport(false, null);
        }

        return new PushSendReport($report->isSuccess(), $report->getResponse()?->getStatusCode());
    }

    public function remove(Uuid $subscriptionId): void
    {
        $subscription = $this->subscriptions->find($subscriptionId);
        if ($subscription !== null) {
            $this->subscriptions->remove($subscription);
        }
    }

    private function isServed(PushSubscriptionEntity $subscription, PushServerKeys $keys): bool
    {
        $chain = $subscription->getChainId();

        return ($subscription->getServerKey() ?? $keys->publicKey) === $keys->publicKey
            && ($chain === null || $this->signIns->isLive($chain, $subscription->getUserId()));
    }

    private static function target(PushSubscriptionEntity $subscription): Subscription
    {
        return Subscription::create([
            'endpoint' => $subscription->getEndpoint(),
            'keys' => [
                'p256dh' => $subscription->getPublicKey(),
                'auth' => $subscription->getAuthKey(),
            ],
            'contentEncoding' => $subscription->getContentEncoding(),
        ]);
    }
}

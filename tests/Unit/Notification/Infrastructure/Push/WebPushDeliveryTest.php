<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification\Infrastructure\Push;

use App\Auth\Application\Port\SignInSessionsInterface;
use App\Notification\Application\DTO\PushSendReport;
use App\Notification\Application\DTO\PushServerKeys;
use App\Notification\Application\Port\PushServerKeysInterface;
use App\Notification\Infrastructure\Doctrine\Entity\PushSubscriptionEntity;
use App\Notification\Infrastructure\Push\PushSubscriptionRepositoryInterface;
use App\Notification\Infrastructure\Push\WebPushDelivery;
use App\Shared\Domain\Model\Uuid;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\SubscriptionInterface;
use Minishlink\WebPush\WebPush;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebPushDeliveryTest extends TestCase
{
    public function testTheStoredKeysEncryptThePayloadAndTheAnswerIsReported(): void
    {
        $subscription = new PushSubscriptionEntity(Uuid::generate(), 'https://push.baander.app/device', 'public-key', 'auth-key', 'aesgcm');
        $webPush = $this->createMock(WebPush::class);
        $webPush->expects(self::once())->method('sendOneNotification')->willReturnCallback(
            static function (SubscriptionInterface $target, string $payload): MessageSentReport {
                self::assertSame('https://push.baander.app/device', $target->getEndpoint());
                self::assertSame('public-key', $target->getPublicKey());
                self::assertSame('auth-key', $target->getAuthToken());
                self::assertSame('aesgcm', $target->getContentEncoding());
                self::assertSame('{"title":"Title"}', $payload);

                return new MessageSentReport(new Request('POST', $target->getEndpoint()), new Response(429), false, 'Slow down');
            },
        );

        self::assertEquals(
            new PushSendReport(false, 429),
            $this->delivery($subscription, $webPush)->send($subscription->getId(), $subscription->getUserId(), '{"title":"Title"}'),
        );
    }

    public function testATransportFailureIsAReportWithoutStatusAndKeepsTheEndpointInside(): void
    {
        $subscription = new PushSubscriptionEntity(Uuid::generate(), 'https://push.baander.app/capability-secret', 'key', 'auth', 'aes128gcm');
        $webPush = $this->createStub(WebPush::class);
        $webPush->method('sendOneNotification')->willThrowException(new \RuntimeException('Failed request to ' . $subscription->getEndpoint()));

        self::assertEquals(
            new PushSendReport(false, null),
            $this->delivery($subscription, $webPush)->send($subscription->getId(), $subscription->getUserId(), '{}'),
        );
    }

    public function testAMissingOrForeignSubscriptionIsNotSent(): void
    {
        $subscription = new PushSubscriptionEntity(Uuid::generate(), 'https://push.baander.app/device', 'key', 'auth', 'aes128gcm');
        $webPush = $this->createMock(WebPush::class);
        $webPush->expects(self::never())->method('sendOneNotification');
        $delivery = $this->delivery($subscription, $webPush);

        self::assertNull($delivery->send(Uuid::generate(), $subscription->getUserId(), '{}'));
        self::assertNull($delivery->send($subscription->getId(), Uuid::generate(), '{}'));
    }

    public function testSubscriptionsAreListedAndRemovedById(): void
    {
        $subscription = new PushSubscriptionEntity(Uuid::generate(), 'https://push.baander.app/device', 'key', 'auth', 'aes128gcm');
        $repository = $this->createMock(PushSubscriptionRepositoryInterface::class);
        $repository->method('find')->willReturnCallback(
            static fn (Uuid $id): ?PushSubscriptionEntity => $id->equals($subscription->getId()) ? $subscription : null,
        );
        $repository->expects(self::once())->method('findByUser')->with($subscription->getUserId())->willReturn([$subscription]);
        $repository->expects(self::once())->method('remove')->with($subscription);
        $delivery = $this->over($repository, $this->createStub(WebPush::class));

        self::assertEquals([$subscription->getId()], $delivery->subscriptionsOf($subscription->getUserId()));
        $delivery->remove($subscription->getId());
        $delivery->remove(Uuid::generate());
    }

    /** @return iterable<string, array{?string, ?string, bool}> */
    public static function signIns(): iterable
    {
        $chain = '01a2d011-8117-7c3a-9023-3d143c720c71';
        yield 'a live sign-in' => [$chain, 'public', true];
        yield 'an ended sign-in' => ['01a2d011-8117-7c3a-9023-3d143c720c72', 'public', false];
        yield 'an earlier key of the server' => [$chain, 'earlier', false];
        yield 'a client without a sign-in' => [null, 'public', true];
        yield 'a registration without a key' => [$chain, null, true];
    }

    #[DataProvider('signIns')]
    public function testASubscriptionEndsWithItsSignInAndWithTheKeyOfTheServer(?string $chain, ?string $serverKey, bool $isServed): void
    {
        $subscription = new PushSubscriptionEntity(Uuid::generate(), 'https://push.baander.app/device', 'key', 'auth', 'aes128gcm', chainId: $chain, serverKey: $serverKey);
        $webPush = $this->createMock(WebPush::class);
        $webPush->expects($isServed ? self::once() : self::never())->method('sendOneNotification')
            ->willReturn(new MessageSentReport(new Request('POST', $subscription->getEndpoint()), new Response(201)));
        $repository = $this->createMock(PushSubscriptionRepositoryInterface::class);
        $repository->method('find')->willReturn($subscription);
        $repository->expects($isServed ? self::never() : self::once())->method('removeUnlessRenewed')->with($subscription);

        $report = $this->over($repository, $webPush)->send($subscription->getId(), $subscription->getUserId(), '{}');

        self::assertEquals($isServed ? new PushSendReport(true, 201) : null, $report);
    }

    public function testThePushServiceGetsTheKeyOfTheServerAndHoldsAMessageForADay(): void
    {
        $subscription = new PushSubscriptionEntity(Uuid::generate(), 'https://push.baander.app/device', 'key', 'auth', 'aes128gcm');
        $webPush = $this->createMock(WebPush::class);
        $webPush->expects(self::once())->method('sendOneNotification')
            ->with(self::anything(), '{}', ['TTL' => 86_400], ['VAPID' => ['subject' => 'mailto:push@baander.app', 'publicKey' => 'public', 'privateKey' => 'private']])
            ->willReturn(new MessageSentReport(new Request('POST', $subscription->getEndpoint()), new Response(201)));

        $this->delivery($subscription, $webPush)->send($subscription->getId(), $subscription->getUserId(), '{}');
    }

    private function delivery(PushSubscriptionEntity $subscription, WebPush $webPush): WebPushDelivery
    {
        $repository = $this->createStub(PushSubscriptionRepositoryInterface::class);
        $repository->method('find')->willReturnCallback(
            static fn (Uuid $id): ?PushSubscriptionEntity => $id->equals($subscription->getId()) ? $subscription : null,
        );

        return $this->over($repository, $webPush);
    }

    private function over(PushSubscriptionRepositoryInterface $repository, WebPush $webPush): WebPushDelivery
    {
        $keys = $this->createStub(PushServerKeysInterface::class);
        $keys->method('current')->willReturn(new PushServerKeys('public', 'private'));
        $signIns = $this->createStub(SignInSessionsInterface::class);
        $signIns->method('isLive')->willReturnCallback(static fn (string $chain): bool => $chain === '01a2d011-8117-7c3a-9023-3d143c720c71');

        return new WebPushDelivery($repository, $webPush, $keys, $signIns, 'mailto:push@baander.app');
    }
}

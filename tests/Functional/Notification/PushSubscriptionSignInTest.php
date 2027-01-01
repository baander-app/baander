<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Auth\Application\Command\OAuth\IssueTokenCommand;
use App\Auth\Application\DTO\TokenResponseDTO;
use App\Auth\Application\Http\AccessTokenAttributes;
use App\Auth\Application\Port\SignInSessionsInterface;
use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Notification\Application\Port\PushServerKeysInterface;
use App\Notification\Application\Settings\NotificationSettingDefinitions;
use App\Notification\Infrastructure\Push\PushSubscriptionRepositoryInterface;
use App\Notification\Infrastructure\Push\WebPushDelivery;
use App\Shared\Application\Command\UpdateSystemSettingsCommand;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\WebPush;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response as PushServiceResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/** A browser gets push messages while the sign-in lives in which it subscribed, and no longer. */
final class PushSubscriptionSignInTest extends TestCase
{
    private const string ENDPOINT = 'https://push.baander.app/browser';

    public function testASubscriptionIsServedUntilTheSignInEnds(): void
    {
        $member = $this->createTestUser(name: 'Ghita Nørby');
        $signIn = $this->signIn($member);
        $this->subscribe($member, $signIn, 201);
        $subscription = $this->subscriptionOf($member);

        self::assertTrue($this->send($subscription, $member));
        $this->requestIn($signIn, 'POST', '/api/auth/logout', $member);

        self::assertFalse($this->send($subscription, $member));
        self::assertNull($this->storedEndpoint());
    }

    public function testASubscriptionThatIsRegisteredAgainFollowsTheNewSignIn(): void
    {
        $member = $this->createTestUser(name: 'Ove Sprogøe');
        $first = $this->signIn($member);
        $this->subscribe($member, $first, 201);
        $second = $this->signIn($member);
        $this->subscribe($member, $second, 200);
        $subscription = $this->subscriptionOf($member);

        $this->requestIn($first, 'POST', '/api/auth/logout', $member);

        self::assertTrue($this->send($subscription, $member));
    }

    /** The delivery has read the row before the browser registers again under a new sign-in. */
    public function testARegistrationMadeWhileAnEndedOneIsRemovedStays(): void
    {
        $member = $this->createTestUser(name: 'Ove Sprogøe');
        $first = $this->signIn($member);
        $this->subscribe($member, $first, 201);
        $repository = static::getContainer()->get(PushSubscriptionRepositoryInterface::class);
        $read = $repository->findByUser($member->getId())[0];
        $this->entityManager->detach($read);
        $this->subscribe($member, $this->signIn($member), 200);

        $repository->removeUnlessRenewed($read);
        self::assertSame(self::ENDPOINT, $this->storedEndpoint());

        $repository->removeUnlessRenewed($repository->findByUser($member->getId())[0]);
        self::assertNull($this->storedEndpoint());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheKeyIsThatOfTheServerWhilePushIsOn(bool $isPushOn): void
    {
        $member = $this->createTestUser();
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new UpdateSystemSettingsCommand([NotificationSettingDefinitions::PUSH_ENABLED => $isPushOn]));

        $answer = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/push/key', $member), 200, 'data')['data'];

        self::assertSame(['publicKey' => $isPushOn ? static::getContainer()->get(PushServerKeysInterface::class)->current()->publicKey : null], $answer);
    }

    public function testABrowserThatSubscribedWithAnotherKeyHasToSubscribeAgain(): void
    {
        $member = $this->createTestUser();
        $subscription = ['endpoint' => self::ENDPOINT, 'keys' => ['p256dh' => 'key', 'auth' => 'auth'], 'contentEncoding' => 'aes128gcm'];
        $present = static::getContainer()->get(PushServerKeysInterface::class)->current()->publicKey;

        self::assertSame(409, $this->authenticatedRequest('POST', '/api/push/subscribe', $member, [...$subscription, 'applicationServerKey' => 'an-earlier-key'])->getStatusCode());
        self::assertNull($this->storedEndpoint());
        self::assertSame(201, $this->authenticatedRequest('POST', '/api/push/subscribe', $member, [...$subscription, 'applicationServerKey' => $present])->getStatusCode());
    }

    public function testTheKeyNeedsASignIn(): void
    {
        $this->assertJsonResponse($this->anonymousRequest('GET', '/api/push/key'), 401);
    }

    private function subscribe(User $member, string $signIn, int $status): void
    {
        $response = $this->requestIn($signIn, 'POST', '/api/push/subscribe', $member, [
            'endpoint' => self::ENDPOINT,
            'keys' => ['p256dh' => 'key', 'auth' => 'auth'],
            'contentEncoding' => 'aes128gcm',
        ]);
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    }

    private function subscriptionOf(User $member): Uuid
    {
        return static::getContainer()->get(PushSubscriptionRepositoryInterface::class)->findByUser($member->getId())[0]->getId();
    }

    private function send(Uuid $subscription, User $member): bool
    {
        $this->entityManager->clear();
        $webPush = $this->createStub(WebPush::class);
        $webPush->method('sendOneNotification')->willReturn(new MessageSentReport(new Request('POST', self::ENDPOINT), new PushServiceResponse(201)));
        $delivery = new WebPushDelivery(
            static::getContainer()->get(PushSubscriptionRepositoryInterface::class),
            $webPush,
            static::getContainer()->get(PushServerKeysInterface::class),
            static::getContainer()->get(SignInSessionsInterface::class),
            'mailto:push@baander.app',
        );

        return $delivery->send($subscription, $member->getId(), '{}') !== null;
    }

    private function storedEndpoint(): ?string
    {
        $endpoint = $this->entityManager->getConnection()->fetchOne('SELECT endpoint FROM push_subscriptions');

        return $endpoint === false ? null : $endpoint;
    }

    /** @return string the ID of the access token */
    private function signIn(User $member): string
    {
        $client = Client::create('Push test player', ['https://player.baander.app/callback']);
        static::getContainer()->get(ClientRepositoryInterface::class)->saveClient($client);
        $tokens = static::getContainer()->get(MessageBusInterface::class)
            ->dispatch(new IssueTokenCommand($client->getId(), $member->getId(), str_repeat('a', 43), 0, SignInGrant::AuthorizationCode))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(TokenResponseDTO::class, $tokens);
        $claims = json_decode((string) base64_decode(strtr(explode('.', $tokens->getAccessToken())[1], '-_', '+/'), true), true, flags: \JSON_THROW_ON_ERROR);

        return $claims['jti'];
    }

    /** @param array<string, mixed> $body */
    private function requestIn(string $signIn, string $method, string $address, User $member, array $body = []): Response
    {
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $listener = static fn (RequestEvent $event) => $event->getRequest()->attributes->set(AccessTokenAttributes::TOKEN_ID, $signIn);
        $dispatcher->addListener(KernelEvents::REQUEST, $listener, 1024);
        try {
            return $this->authenticatedRequest($method, $address, $member, $body);
        } finally {
            $dispatcher->removeListener(KernelEvents::REQUEST, $listener);
        }
    }
}

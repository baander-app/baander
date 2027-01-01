<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification\Infrastructure\Push;

use App\Notification\Infrastructure\Push\PushTransport;
use Baander\HttpClient\PublicDestinationPolicy;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\FulfilledPromise;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** The hosts that the browsers' makers name for their push services, and those that only look like them. */
final class KnownPushServicesTest extends TestCase
{
    #[TestWith(['https://fcm.googleapis.com/fcm/send/id'])]
    #[TestWith(['https://jmt17.google.com/fcm/send/id'])]
    #[TestWith(['https://updates.push.services.mozilla.com/wpush/v2/id'])]
    #[TestWith(['https://web.push.apple.com/id'])]
    #[TestWith(['https://wns2-par02p.notify.windows.com/w/?token=id'])]
    public function testAKnownServiceIsReached(string $endpoint): void
    {
        self::assertSame(201, $this->transport()(new Request('POST', $endpoint), [])->wait()->getStatusCode());
    }

    #[TestWith(['https://notpush.apple.com/id'])]
    #[TestWith(['https://push.apple.com.baander.app/id'])]
    #[TestWith(['https://google.com/id'])]
    #[TestWith(['https://windows.com/id'])]
    #[TestWith(['http://web.push.apple.com/id'])]
    public function testAnotherHostIsNotReached(string $endpoint): void
    {
        $this->expectException(RequestException::class);

        $this->transport()(new Request('POST', $endpoint), [])->wait();
    }

    private function transport(): PushTransport
    {
        $services = Yaml::parseFile(dirname(__DIR__, 5) . '/config/services.yaml', Yaml::PARSE_CUSTOM_TAGS);

        return new PushTransport(
            new PublicDestinationPolicy(static fn (): array => ['1.1.1.1']),
            $services['parameters']['notification.push.allowed_domains'],
            static fn (): FulfilledPromise => new FulfilledPromise(new Response(201)),
        );
    }
}

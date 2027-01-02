<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification\Infrastructure\Webhook;

use App\Notification\Application\Service\WebhookInput;
use App\Notification\Infrastructure\Webhook\WebhookDestinationPolicy;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Infrastructure\Http\DnsLookupUnavailable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhookDestinationPolicyTest extends TestCase
{
    public function testDnsAnswersAreAllValidatedAndResolvedAfresh(): void
    {
        $lookups = 0;
        $policy = new WebhookDestinationPolicy(dnsResolver: static function (string $host) use (&$lookups): array {
            self::assertSame('hooks.baander.app', $host);
            return ++$lookups === 1 ? ['93.184.216.34', '2606:4700:4700::1111'] : ['93.184.216.34', '::ffff:127.0.0.1'];
        });
        self::assertSame(['host' => 'hooks.baander.app', 'ips' => ['93.184.216.34', '2606:4700:4700::1111']], $policy->resolve('https://hooks.baander.app/hook'));
        self::assertNull($policy->resolve('https://hooks.baander.app/hook'));
        self::assertSame(2, $lookups);
    }

    public function testDnsFailureRejectsDestination(): void
    {
        $policy = new WebhookDestinationPolicy(dnsResolver: static fn (string $host): array => []);
        self::assertNull($policy->resolve('https://missing.baander.app/hook'));

        $policy = new WebhookDestinationPolicy(dnsResolver: static fn (string $host): never => throw new \RuntimeException('DNS lookup failed.'));
        self::assertNull($policy->resolve('https://missing.baander.app/hook'));
    }

    public function testALookupThatDidNotTakePlaceIsNoVerdictOnTheAddress(): void
    {
        $policy = new WebhookDestinationPolicy(dnsResolver: static fn (string $host): never => throw new DnsLookupUnavailable('DNS lookup capacity exhausted.'));

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('The address of the webhook could not be checked at the moment. Try again.');
        new WebhookInput($policy)->url('https://hooks.baander.app/hook', 'The webhook needs an address.');
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeUrls(): iterable
    {
        foreach ([
            'http://169.254.169.254/hook', 'http://169.254.0.1/hook',
            'http://127.0.0.1/hook', 'http://0.0.0.0/hook', 'http://224.0.0.1/hook',
            'http://[::1]/hook', 'http://[::]/hook', 'http://[fe80::1]/hook',
            'http://[::ffff:127.0.0.1]/hook', 'http://[::FFFF:7f00:1]/hook',
            'http://192.168.1.2/hook', 'http://[fd00::1]/hook',
            'https://user:secret@1.1.1.1/hook', 'ftp://1.1.1.1/hook',
            'https://1.1.1.1/hook#fragment', 'not-a-url',
            // IPv6 forms that carry a private IPv4 address, and site-local addresses.
            'http://[64:ff9b::a00:5]:8080/', 'http://[::7f00:1]:9200/', 'http://[fec0::1]/', 'http://[2002:a00:5::1]/',
            'http://[::a00:5]/hook', 'http://[::ffff:0:a00:5]/hook', 'http://[64:ff9b:1::a00:5]/hook',
            'http://[2001:0:4136:e378:8000:63bf:f5ff:fffa]/hook',
        ] as $url) {
            yield $url => [$url];
        }
    }

    public function testAnAaaaRecordCarryingAPrivateIpv4AddressOrASiteLocalAddressIsRefused(): void
    {
        foreach (['::a00:5', 'fec0::1', '64:ff9b::7f00:1'] as $answer) {
            $policy = new WebhookDestinationPolicy(dnsResolver: static fn (string $host): array => ['93.184.216.34', $answer]);
            self::assertNull($policy->resolve('https://hooks.baander.app/hook'), $answer);
        }
    }

    public function testANat64AddressOfAPublicIpv4AddressIsAcceptedAndPinned(): void
    {
        self::assertSame(
            ['host' => '64:ff9b::5db8:d822', 'ips' => ['64:ff9b::5db8:d822']],
            new WebhookDestinationPolicy()->resolve('https://[64:ff9b::5db8:d822]/hook'),
        );
    }

    public function testTheLanAllowlistJudgesTheEmbeddedIpv4Address(): void
    {
        self::assertNotNull(new WebhookDestinationPolicy(['10.0.0.0/8'])->resolve('http://[64:ff9b::a00:5]:8080/'));
        self::assertNull(new WebhookDestinationPolicy(['64:ff9b::/96'])->resolve('http://[64:ff9b::a00:5]:8080/'));
    }

    #[DataProvider('unsafeUrls')]
    public function testUnsafeDestinationsAreRejected(string $url): void
    {
        self::assertNull(new WebhookDestinationPolicy()->resolve($url));
    }

    public function testPublicLiteralIsPinnedWithoutDnsLookup(): void
    {
        self::assertSame(['host' => '1.1.1.1', 'ips' => ['1.1.1.1']], new WebhookDestinationPolicy()->resolve('https://1.1.1.1/hook'));
    }

    public function testOnlyExplicitlyAllowedLanAddressesAreAccepted(): void
    {
        $policy = new WebhookDestinationPolicy(['192.168.1.2', 'fd00:1::/64']);
        self::assertNotNull($policy->resolve('http://192.168.1.2/hook'));
        self::assertNotNull($policy->resolve('http://[fd00:1::2]/hook'));
        self::assertNull($policy->resolve('http://192.168.1.3/hook'));
        self::assertNull($policy->resolve('http://[fd00:2::2]/hook'));
    }

    public function testAllowlistCannotEnableLoopbackOrMetadataEndpoints(): void
    {
        $policy = new WebhookDestinationPolicy(['0.0.0.0/0', '::/0']);
        self::assertNull($policy->resolve('http://169.254.169.254/hook'));
        self::assertNull($policy->resolve('http://127.0.0.1/hook'));
        self::assertNull($policy->resolve('http://[::1]/hook'));
        self::assertNull($policy->resolve('http://[64:ff9b::a9fe:a9fe]/hook'));
        self::assertNull($policy->resolve('http://[::7f00:1]:9200/'));
        self::assertNull($policy->resolve('http://[fec0::1]/hook'));
    }
}

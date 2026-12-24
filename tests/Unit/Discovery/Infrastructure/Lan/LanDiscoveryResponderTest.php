<?php

declare(strict_types=1);

namespace App\Tests\Unit\Discovery\Infrastructure\Lan;

use App\Catalog\Interface\Controller\Subsonic\SubsonicResponse;
use App\Discovery\Infrastructure\Lan\LanDiscoveryResponder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LanDiscoveryResponderTest extends TestCase
{
    private const string CLIENT = '192.168.1.20:50000';

    public function testASearchGetsTheFieldsTheClientsRequire(): void
    {
        $answer = $this->responder()->answer(LanDiscoveryResponder::REQUEST, self::CLIENT, 10.0);

        self::assertIsString($answer);
        $fields = json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['name', 'url', 'version', 'api_version', 'timestamp'], array_keys($fields));
        self::assertSame(['Stue – Bånder', 'https://baander.app'], [$fields['name'], $fields['url']]);
        self::assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $fields['timestamp']);
    }

    public function testTheVersionsAreThoseTheServerStatesElsewhere(): void
    {
        $api = json_decode((string) file_get_contents(dirname(__DIR__, 5) . '/openapi.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($api['info']['version'], LanDiscoveryResponder::API_VERSION);
        self::assertSame(SubsonicResponse::SERVER_VERSION, LanDiscoveryResponder::SERVER_VERSION);
    }

    /** @return iterable<string, array{string}> */
    public static function otherDatagrams(): iterable
    {
        yield 'empty' => [''];
        yield 'another case' => ['baander_discover'];
        yield 'a line end' => ["BAANDER_DISCOVER\n"];
        yield 'an answer of another server' => ['{"name":"Other","url":"https://other.baander.app"}'];
    }

    #[DataProvider('otherDatagrams')]
    public function testAnyOtherDatagramGetsNoAnswer(string $datagram): void
    {
        self::assertNull($this->responder()->answer($datagram, self::CLIENT, 10.0));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function senders(): iterable
    {
        yield '10/8, first' => ['10.0.0.0:1', true];
        yield '10/8, last' => ['10.255.255.255:1', true];
        yield 'below 172.16/12' => ['172.15.255.255:1', false];
        yield '172.16/12, last' => ['172.31.255.255:1', true];
        yield 'above 172.16/12' => ['172.32.0.0:1', false];
        yield '192.168/16' => ['192.168.255.255:1', true];
        yield 'above 192.168/16' => ['192.169.0.0:1', false];
        yield 'link-local' => ['169.254.7.7:1', true];
        yield 'loopback' => ['127.0.0.1:1', true];
        yield 'public' => ['203.0.113.7:1', false];
        yield 'IPv6' => ['[fd00::1]:1', false];
        yield 'no address' => ['', false];
    }

    #[DataProvider('senders')]
    public function testOnlySendersOnLocalNetworksGetAnAnswer(string $sender, bool $answered): void
    {
        self::assertSame($answered, $this->responder()->answer(LanDiscoveryResponder::REQUEST, $sender, 10.0) !== null);
    }

    public function testASenderIsAnsweredOncePerInterval(): void
    {
        $responder = $this->responder();
        $asked = static fn(float $now): bool => $responder->answer(LanDiscoveryResponder::REQUEST, self::CLIENT, $now) !== null;

        self::assertSame([true, false, false, true], array_map($asked, [10.0, 10.0, 10.49, 10.5]));
    }

    public function testAllSendersTogetherAreAnsweredABoundedNumberOfTimesPerSecond(): void
    {
        $responder = $this->responder();
        $ask = static fn(int $sender, float $now): bool => $responder->answer(LanDiscoveryResponder::REQUEST, '10.0.0.' . $sender . ':1', $now) !== null;
        $senders = range(1, LanDiscoveryResponder::ANSWERS_PER_SECOND + 5);

        self::assertCount(LanDiscoveryResponder::ANSWERS_PER_SECOND, array_filter($senders, static fn(int $sender): bool => $ask($sender, 10.0)));
        self::assertFalse($ask(200, 10.99));
        self::assertTrue($ask(200, 11.0));
    }

    private function responder(): LanDiscoveryResponder
    {
        return new LanDiscoveryResponder('Stue – Bånder', 'https://baander.app');
    }
}

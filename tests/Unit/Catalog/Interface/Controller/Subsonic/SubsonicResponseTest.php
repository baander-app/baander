<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Controller\Subsonic;

use App\Catalog\Interface\Controller\Subsonic\SubsonicResponse;
use PHPUnit\Framework\TestCase;

final class SubsonicResponseTest extends TestCase
{
    public function testJsonKeepsTheProtocolEnvelopeAndRepeatedElements(): void
    {
        $response = SubsonicResponse::ok(['artists' => ['index' => [['name' => 'A', 'artist' => [['id' => 'one', 'name' => 'A & B']]]]]], 'json');
        self::assertSame('application/json; charset=utf-8', $response->headers->get('Content-Type'));
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ok', $body['subsonic-response']['status']);
        self::assertSame('1.16.1', $body['subsonic-response']['version']);
        self::assertSame('baander', $body['subsonic-response']['type']);
        self::assertSame('A & B', $body['subsonic-response']['artists']['index'][0]['artist'][0]['name']);
    }

    public function testXmlSerializesAttributesChildrenAndEscaping(): void
    {
        $response = SubsonicResponse::ok(['artists' => ['index' => [['name' => 'A', 'artist' => [['id' => 'one', 'name' => 'A & B']]]]]], 'xml');
        self::assertSame('text/xml; charset=utf-8', $response->headers->get('Content-Type'));
        $xml = (string) $response->getContent();
        self::assertStringContainsString('<subsonic-response xmlns="http://subsonic.org/restapi" status="ok" version="1.16.1" type="baander"', $xml);
        self::assertStringContainsString('<index><name>A</name><artist><id>one</id><name>A &amp; B</name></artist></index>', $xml);
        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
    }

    public function testErrorsUseTheProtocolErrorObjectInBothFormats(): void
    {
        $json = json_decode((string) SubsonicResponse::error(40, 'Wrong username or password.', 'json')->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('failed', $json['subsonic-response']['status']);
        self::assertSame(['code' => 40, 'message' => 'Wrong username or password.'], $json['subsonic-response']['error']);

        $xml = (string) SubsonicResponse::error(70, 'A < B', 'xml')->getContent();
        self::assertStringContainsString('status="failed"', $xml);
        self::assertStringContainsString('<error code="70" message="A &lt; B"/>', $xml);
    }
}

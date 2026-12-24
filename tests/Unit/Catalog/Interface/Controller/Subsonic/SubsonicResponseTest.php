<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Controller\Subsonic;

use App\Catalog\Interface\Controller\Subsonic\SubsonicResponse;
use PHPUnit\Framework\TestCase;

final class SubsonicResponseTest extends TestCase
{
    public function testTheEnvelopeNamesTheServerInBothFormats(): void
    {
        $json = SubsonicResponse::ok(['license' => ['valid' => true]], 'json');
        self::assertSame('application/json; charset=utf-8', $json->headers->get('Content-Type'));
        self::assertSame(
            '{"subsonic-response":{"status":"ok","version":"1.16.1","type":"baander","serverVersion":"1.0","openSubsonic":true,"license":{"valid":true}}}',
            $json->getContent(),
        );

        $xml = SubsonicResponse::ok(['license' => ['valid' => true]], 'xml');
        self::assertSame('text/xml; charset=utf-8', $xml->headers->get('Content-Type'));
        self::assertSame(
            '<?xml version="1.0" encoding="UTF-8"?><subsonic-response xmlns="http://subsonic.org/restapi" status="ok" version="1.16.1"'
            . ' type="baander" serverVersion="1.0" openSubsonic="true"><license valid="true"/></subsonic-response>',
            $xml->getContent(),
        );
    }

    public function testXmlWritesScalarsAsAttributesAndListsAsRepeatedElements(): void
    {
        self::assertSame(
            '<artists ignoredArticles="The"><index name="A"><artist id="1" name="ABBA" albumCount="2"/><artist id="2" name="A &amp; B" albumCount="0"/></index></artists>',
            self::xml(['artists' => ['ignoredArticles' => 'The', 'index' => [['name' => 'A', 'artist' => [
                ['id' => '1', 'name' => 'ABBA', 'albumCount' => 2],
                ['id' => '2', 'name' => 'A & B', 'albumCount' => 0],
            ]]]]]),
        );
        self::assertSame('<albumList2/>', self::xml(['albumList2' => ['album' => []]]));
        self::assertSame(
            '<openSubsonicExtensions name="formPost"><versions>1</versions><versions>2</versions></openSubsonicExtensions>',
            self::xml(['openSubsonicExtensions' => [['name' => 'formPost', 'versions' => [1, 2]]]]),
        );
    }

    public function testXmlWritesAValueAsTheTextOfItsElement(): void
    {
        self::assertSame(
            '<genres><genre songCount="3" albumCount="1">Rock</genre></genres>',
            self::xml(['genres' => ['genre' => [['value' => 'Rock', 'songCount' => 3, 'albumCount' => 1]]]]),
        );
        self::assertSame("<lyrics artist=\"ABBA\">One\nTwo</lyrics>", self::xml(['lyrics' => ['artist' => 'ABBA', 'value' => "One\nTwo"]]));
    }

    /** A file's tags can hold characters that XML does not allow, and line ends that an attribute loses. */
    public function testXmlStaysWellFormedWhateverATitleHolds(): void
    {
        $title = "One\x01 <\"Two\">\n'Three'\t& ";
        $document = new \SimpleXMLElement((string) SubsonicResponse::ok(['song' => ['title' => $title]], 'xml')->getContent());

        self::assertSame("One\u{FFFD} <\"Two\">\n'Three'\t& ", (string) $document->song['title']);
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

    /** @param array<string, mixed> $data */
    private static function xml(array $data): string
    {
        $document = (string) SubsonicResponse::ok($data, 'xml')->getContent();
        self::assertSame(1, preg_match('#openSubsonic="true">(.*)</subsonic-response>\z#s', $document, $match));

        return $match[1];
    }
}

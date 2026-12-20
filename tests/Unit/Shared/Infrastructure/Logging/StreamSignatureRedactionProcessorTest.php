<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Logging;

use App\Shared\Infrastructure\Logging\StreamSignatureRedactionProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class StreamSignatureRedactionProcessorTest extends TestCase
{
    private const string SIGNATURE = 'e27974ef93f1f0dc56a648fc46182d6a8eb375510270fbae47a326ee0b3da172';

    public function testTheSignatureIsRemovedFromTheMessageContextAndExtra(): void
    {
        $url = '/api/transcode/job/segment?index=0&sig=' . self::SIGNATURE . '&exp=1792065607';
        $record = new LogRecord(
            new \DateTimeImmutable(),
            'swoole.access_log',
            Level::Info,
            '127.0.0.1 - - "GET ' . $url . ' HTTP/1.1" 200 13',
            ['request' => ['uri' => 'https://baander.app' . $url], 'plain' => 'no signature here'],
            ['url' => $url, 'ip' => '127.0.0.1'],
        );

        $redacted = (new StreamSignatureRedactionProcessor())($record);

        $expected = '/api/transcode/job/segment?index=0&sig=[redacted]&exp=1792065607';
        self::assertSame('127.0.0.1 - - "GET ' . $expected . ' HTTP/1.1" 200 13', $redacted->message);
        self::assertSame(['request' => ['uri' => 'https://baander.app' . $expected], 'plain' => 'no signature here'], $redacted->context);
        self::assertSame(['url' => $expected, 'ip' => '127.0.0.1'], $redacted->extra);
        self::assertStringNotContainsString(self::SIGNATURE, json_encode($redacted->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testASignatureAsTheOnlyParameterIsRemovedAndOtherRecordsAreUntouched(): void
    {
        $processor = new StreamSignatureRedactionProcessor();
        $only = $processor(new LogRecord(new \DateTimeImmutable(), 'app', Level::Debug, 'GET /api/transcode/v/master.m3u8?sig=' . self::SIGNATURE));
        $other = $processor(new LogRecord(new \DateTimeImmutable(), 'app', Level::Debug, 'GET /api/catalog?design=modern&page=2', ['exp' => 42]));

        self::assertSame('GET /api/transcode/v/master.m3u8?sig=[redacted]', $only->message);
        self::assertSame('GET /api/catalog?design=modern&page=2', $other->message);
        self::assertSame(['exp' => 42], $other->context);
    }

    public function testADownloadTransferTokenIsRemovedFromTheAccessLogLineAndTheUrlFieldAndItsChainIsKept(): void
    {
        $chain = '0194c1f2-5b7e-7d3a-9c41-2f6e8a1b3c5d';
        $url = '/api/downloads/V1StGXR8_Z5jdHi6B-myT/file?chain=' . $chain . '&token=' . self::SIGNATURE;
        $record = new LogRecord(
            new \DateTimeImmutable(),
            'swoole.access_log',
            Level::Info,
            '127.0.0.1 - - "GET ' . $url . ' HTTP/1.1" 206 1048576',
            [],
            ['url' => $url],
        );

        $redacted = (new StreamSignatureRedactionProcessor())($record);

        $expected = '/api/downloads/V1StGXR8_Z5jdHi6B-myT/file?chain=' . $chain . '&token=[redacted]';
        self::assertSame('127.0.0.1 - - "GET ' . $expected . ' HTTP/1.1" 206 1048576', $redacted->message);
        self::assertSame(['url' => $expected], $redacted->extra);
    }

    public function testWebSocketQueryTokensAreRemovedFromAccessLogsAndNestedRequestUrls(): void
    {
        $token = 'signed.websocket.access-token';
        $url = '/api/ws?token=' . $token . '&channel=notifications&token=' . $token;
        $record = new LogRecord(
            new \DateTimeImmutable(),
            'swoole.access_log',
            Level::Info,
            '"GET ' . $url . ' HTTP/1.1" 101',
            ['request' => ['uri' => 'https://baander.app' . $url]],
            ['url' => $url],
        );

        $redacted = (new StreamSignatureRedactionProcessor())($record);

        $expected = '/api/ws?token=[redacted]&channel=notifications&token=[redacted]';
        self::assertSame('"GET ' . $expected . ' HTTP/1.1" 101', $redacted->message);
        self::assertSame(['request' => ['uri' => 'https://baander.app' . $expected]], $redacted->context);
        self::assertSame(['url' => $expected], $redacted->extra);
        self::assertStringNotContainsString($token, json_encode($redacted->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testWebSocketTicketsAreRemovedFromMessagesAndNestedRequestData(): void
    {
        $ticket = 'opaque-websocket-handshake-ticket';
        $url = '/api/ws?ticket=' . $ticket . '&channel=notifications&ticket=' . $ticket;
        $record = new LogRecord(
            new \DateTimeImmutable(),
            'swoole.access_log',
            Level::Info,
            '"GET ' . $url . ' HTTP/1.1" 101',
            ['request' => ['uri' => 'https://baander.app' . $url]],
            ['url' => $url],
        );

        $redacted = (new StreamSignatureRedactionProcessor())($record);

        $expected = '/api/ws?ticket=[redacted]&channel=notifications&ticket=[redacted]';
        self::assertSame('"GET ' . $expected . ' HTTP/1.1" 101', $redacted->message);
        self::assertSame(['request' => ['uri' => 'https://baander.app' . $expected]], $redacted->context);
        self::assertSame(['url' => $expected], $redacted->extra);
        self::assertStringNotContainsString($ticket, json_encode($redacted->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testPercentEncodedCredentialNamesAreRedactedWithoutChangingOtherQueryParameters(): void
    {
        $record = new LogRecord(
            new \DateTimeImmutable(),
            'swoole.access_log',
            Level::Info,
            'GET /api/ws?%74o%6ben=secret%2Ejwt&Token=display&token_hint=visible&%73ig=signature&ticket=opaque-ticket&%74ick%65t=encoded-ticket&Ticket=display&ticket_hint=visible&exp=42',
        );

        $redacted = (new StreamSignatureRedactionProcessor())($record);

        self::assertSame('GET /api/ws?%74o%6ben=[redacted]&Token=display&token_hint=visible&%73ig=[redacted]&ticket=[redacted]&%74ick%65t=[redacted]&Ticket=display&ticket_hint=visible&exp=42', $redacted->message);
    }
}

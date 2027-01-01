<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification\Application\Service;

use App\Notification\Application\Service\PushPayload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class PushPayloadTest extends TestCase
{
    private const string URL = 'https://baander.app/notifications/V1StGXR8_Z5jdHi6B-myT';

    /** @return iterable<string, array{string, string}> */
    public static function longTexts(): iterable
    {
        yield 'letters' => [str_repeat('a', 5_000), str_repeat('b', 20_000)];
        yield 'letters of three bytes' => [str_repeat('ภ', 5_000), str_repeat('ภ', 20_000)];
        yield 'characters that JSON doubles' => [str_repeat('"', 5_000), str_repeat('\\', 20_000)];
        yield 'control characters' => [str_repeat("\x01a", 5_000), str_repeat("\u{85}b", 20_000)];
        yield 'bytes that are no text' => [str_repeat("\xff", 5_000), str_repeat("\xc3", 20_000)];
    }

    #[DataProvider('longTexts')]
    public function testALongMessageFitsWhatAPushServiceTakes(string $title, string $body): void
    {
        $payload = new PushPayload(new JsonEncoder())->encode($title, $body, self::URL);

        self::assertLessThanOrEqual(3_993, strlen($payload));
        $message = json_decode($payload, true, flags: \JSON_THROW_ON_ERROR);
        self::assertNotSame('', $message['title']);
        self::assertStringEndsWith('…', $message['title']);
        self::assertSame([$message['title'], $message['body'], self::URL], [$message['notification']['title'], $message['notification']['body'], $message['notification']['navigate']]);
    }

    public function testAnOrdinaryMessageStaysAsItIs(): void
    {
        $message = json_decode(new PushPayload(new JsonEncoder())->encode('Te med Ghita Nørby', "Ove Sprogøe\nog de andre", self::URL), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(['Te med Ghita Nørby', 'Ove Sprogøe og de andre'], [$message['title'], $message['body']]);
    }
}

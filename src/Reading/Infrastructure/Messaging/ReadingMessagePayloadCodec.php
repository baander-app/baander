<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Messaging;

use App\Reading\Application\Message\RecognizePagesMessage;
use App\Shared\Application\Messaging\MessagePayloadCodecInterface;
use InvalidArgumentException;

final readonly class ReadingMessagePayloadCodec implements MessagePayloadCodecInterface
{
    private const string RECOGNIZE_PAGES = 'reading.recognize_pages';

    public static function types(): array
    {
        return [self::RECOGNIZE_PAGES => RecognizePagesMessage::class];
    }

    public function fields(string $type): array
    {
        return $type === self::RECOGNIZE_PAGES
            ? ['automatic', 'round', 'copy', 'failures']
            : throw new InvalidArgumentException('Unsupported message type.');
    }

    public function encode(object $message): array
    {
        return $message instanceof RecognizePagesMessage
            ? [$message->automatic, $message->round, $message->copy, $message->failures]
            : throw new InvalidArgumentException('Unsupported message type.');
    }

    public function decode(string $type, array $payload): object
    {
        return $type === self::RECOGNIZE_PAGES
            ? new RecognizePagesMessage($payload['automatic'], $payload['round'], $payload['copy'], $payload['failures'])
            : throw new InvalidArgumentException('Unsupported message type.');
    }
}

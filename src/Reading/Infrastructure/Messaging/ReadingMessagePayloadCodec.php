<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Messaging;

use App\Reading\Application\Message\FindLanguagesMessage;
use App\Reading\Application\Message\RecognizePagesMessage;
use App\Shared\Application\Messaging\MessagePayloadCodecInterface;
use InvalidArgumentException;

final readonly class ReadingMessagePayloadCodec implements MessagePayloadCodecInterface
{
    private const string RECOGNIZE_PAGES = 'reading.recognize_pages';
    private const string FIND_LANGUAGES = 'reading.find_languages';

    public static function types(): array
    {
        return [self::RECOGNIZE_PAGES => RecognizePagesMessage::class, self::FIND_LANGUAGES => FindLanguagesMessage::class];
    }

    public function fields(string $type): array
    {
        return match ($type) {
            self::RECOGNIZE_PAGES => ['automatic', 'round', 'copy', 'failures'],
            self::FIND_LANGUAGES => ['round'],
            default => throw new InvalidArgumentException('Unsupported message type.'),
        };
    }

    public function encode(object $message): array
    {
        return match (true) {
            $message instanceof RecognizePagesMessage => [$message->automatic, $message->round, $message->copy, $message->failures],
            $message instanceof FindLanguagesMessage => [$message->round],
            default => throw new InvalidArgumentException('Unsupported message type.'),
        };
    }

    public function decode(string $type, array $payload): object
    {
        return match ($type) {
            self::RECOGNIZE_PAGES => new RecognizePagesMessage($payload['automatic'], $payload['round'], $payload['copy'], $payload['failures']),
            self::FIND_LANGUAGES => new FindLanguagesMessage($payload['round']),
            default => throw new InvalidArgumentException('Unsupported message type.'),
        };
    }
}

<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Messaging;

use App\Shared\Application\Messaging\MessagePayloadCodecInterface;
use App\SpokenAudio\Application\Message\FetchEpisodesMessage;
use App\SpokenAudio\Application\Message\ReadPodcastFeedMessage;
use InvalidArgumentException;

/** No message holds the address of a feed, because failed ones are kept and shown. */
final readonly class SpokenAudioMessagePayloadCodec implements MessagePayloadCodecInterface
{
    private const string READ_FEED = 'spoken_audio.read_podcast_feed';
    private const string FETCH_EPISODES = 'spoken_audio.fetch_episodes';

    public static function types(): array
    {
        return [self::READ_FEED => ReadPodcastFeedMessage::class, self::FETCH_EPISODES => FetchEpisodesMessage::class];
    }

    public function fields(string $type): array
    {
        return match ($type) {
            self::READ_FEED => ['show'],
            self::FETCH_EPISODES => ['round'],
            default => throw new InvalidArgumentException('Unsupported message type.'),
        };
    }

    public function encode(object $message): array
    {
        return match (true) {
            $message instanceof ReadPodcastFeedMessage => [$message->show],
            $message instanceof FetchEpisodesMessage => [$message->round],
            default => throw new InvalidArgumentException('Unsupported message type.'),
        };
    }

    public function decode(string $type, array $payload): object
    {
        return match ($type) {
            self::READ_FEED => new ReadPodcastFeedMessage($payload['show']),
            self::FETCH_EPISODES => new FetchEpisodesMessage($payload['round']),
            default => throw new InvalidArgumentException('Unsupported message type.'),
        };
    }
}

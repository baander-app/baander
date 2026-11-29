<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Messaging;

use App\Shared\Application\Messaging\MessagePayloadCodecInterface;
use App\Transcode\Application\Command\PrepareSubtitleAsset;

final readonly class SubtitleAssetMessagePayloadCodec implements MessagePayloadCodecInterface
{
    public static function types(): array
    {
        return ['transcode.prepare_subtitle_asset' => PrepareSubtitleAsset::class];
    }

    public function fields(string $type): array
    {
        if ($type !== 'transcode.prepare_subtitle_asset') {
            throw new \InvalidArgumentException('Unsupported message type.');
        }
        return ['payload'];
    }

    public function encode(object $message): array
    {
        if (!$message instanceof PrepareSubtitleAsset) {
            throw new \InvalidArgumentException('Unsupported message type.');
        }
        return [$message->payload];
    }

    public function decode(string $type, array $p): object
    {
        $this->fields($type);
        return new PrepareSubtitleAsset($p['payload']);
    }
}

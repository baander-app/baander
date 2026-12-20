<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Messaging;

use App\Download\Application\Message\ComputeOriginalChecksum;
use App\Shared\Application\Messaging\MessagePayloadCodecInterface;
use App\Shared\Domain\Model\Uuid;

final readonly class DownloadMessagePayloadCodec implements MessagePayloadCodecInterface
{
    private const string CHECKSUM = 'download.compute_original_checksum';

    public static function types(): array
    {
        return [self::CHECKSUM => ComputeOriginalChecksum::class];
    }

    public function fields(string $type): array
    {
        if ($type !== self::CHECKSUM) {
            throw new \InvalidArgumentException('Unsupported message type.');
        }

        return ['download'];
    }

    public function encode(object $message): array
    {
        if (!$message instanceof ComputeOriginalChecksum) {
            throw new \InvalidArgumentException('Unsupported message type.');
        }

        return [$message->download->toString()];
    }

    public function decode(string $type, array $p): object
    {
        $this->fields($type);

        return new ComputeOriginalChecksum(Uuid::fromString($p['download']));
    }
}

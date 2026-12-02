<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Transcode\Infrastructure\FFmpeg\HardwareEncoderUnavailable;
use App\Transcode\Infrastructure\FFmpeg\SoftwareEncoderUnavailable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Names why media control failed, for the structured report it writes to stderr. */
#[Exclude]
final class MediaWorkerFailure
{
    /**
     * The report otherwise carries only the failure's class and location, because messages can
     * carry credentials. An encoder qualification failure names its reason, the encoder, a hardware
     * encoder's device and the test encode's output, which hold none.
     *
     * @return array<string, string>
     */
    public static function reason(\Throwable $error): array
    {
        return match (true) {
            $error instanceof HardwareEncoderUnavailable => [
                'reason' => HardwareEncoderUnavailable::REASON, 'encoder' => $error->encoder, 'device' => $error->device, 'detail' => $error->getMessage(),
            ],
            $error instanceof SoftwareEncoderUnavailable => [
                'reason' => SoftwareEncoderUnavailable::REASON, 'encoder' => $error->encoder, 'detail' => $error->getMessage(),
            ],
            default => [],
        };
    }
}

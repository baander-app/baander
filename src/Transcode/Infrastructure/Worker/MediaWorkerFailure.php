<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Transcode\Infrastructure\FFmpeg\HardwareEncoderUnavailable;
use App\Transcode\Infrastructure\FFmpeg\InvalidBitrateMultiplier;
use App\Transcode\Infrastructure\FFmpeg\SoftwareEncoderUnavailable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Names why media control failed, for the structured report it writes to stderr. */
#[Exclude]
final class MediaWorkerFailure
{
    public const string INVALID_ENVIRONMENT_VARIABLE = 'invalid_environment_variable';

    /** Symfony's env var processor's int and float casts; their message names the variable, never its value. */
    private const string NUMERIC_ENV_CAST = '/\ANon-numeric env var "[A-Z][A-Z0-9_]*" cannot be cast to (?:int|float)\.\z/';

    /**
     * The report otherwise carries only the failure's class and location, because messages can
     * carry credentials. An encoder qualification failure names its reason, the encoder, a hardware
     * encoder's device and the test encode's output, which hold none. A refused bitrate multiplier
     * names the variable and its value; a numeric variable that does not parse names the variable.
     * Silent queues say for how long they were.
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
            $error instanceof InvalidBitrateMultiplier => ['reason' => InvalidBitrateMultiplier::REASON, 'detail' => $error->getMessage()],
            $error instanceof MediaQueuesSilent => ['reason' => MediaQueuesSilent::REASON, 'detail' => $error->getMessage()],
            self::isNumericEnvCast($error) => ['reason' => self::INVALID_ENVIRONMENT_VARIABLE, 'detail' => $error->getMessage()],
            default => [],
        };
    }

    private static function isNumericEnvCast(\Throwable $error): bool
    {
        return $error instanceof \RuntimeException && preg_match(self::NUMERIC_ENV_CAST, $error->getMessage()) === 1;
    }
}

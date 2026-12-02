<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

/**
 * No encoder of the configured accelerator qualified at startup: each failed its test encode, or its
 * test clip did not decode back to the clip's frames. Media control stops instead of encoding in
 * software, so the worker deployment does not become ready.
 */
final class HardwareEncoderUnavailable extends \RuntimeException
{
    public const string REASON = 'hardware_encoder_unavailable';

    /**
     * @param string $encoder the first encoder tried
     * @param string $diagnostic each tried encoder with the reason it failed
     */
    public function __construct(public readonly string $encoder, public readonly string $device, public readonly string $diagnostic)
    {
        parent::__construct(sprintf(
            'The configured hardware encoder %s%s did not qualify%s',
            $encoder,
            $device === '' ? '' : ' on ' . $device,
            $diagnostic === '' ? '.' : ': ' . $diagnostic,
        ));
    }
}

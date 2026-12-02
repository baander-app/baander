<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

/**
 * The software encoder media control would use failed qualification at startup: its test clip did not
 * encode the way a stream encode runs, or did not decode back to the clip's frames. Media control
 * stops, so the worker deployment does not become ready instead of failing every encode.
 */
final class SoftwareEncoderUnavailable extends \RuntimeException
{
    public const string REASON = 'software_encoder_unavailable';

    /** @param string $diagnostic why the encoder failed */
    public function __construct(public readonly string $encoder, public readonly string $diagnostic)
    {
        parent::__construct(sprintf(
            'The software encoder %s did not qualify%s',
            $encoder,
            $diagnostic === '' ? '.' : ': ' . $diagnostic,
        ));
    }
}

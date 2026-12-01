<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use RuntimeException;

final class LocalProcessTimeoutException extends RuntimeException
{
}

<?php

declare(strict_types=1);

namespace App\Transcode\Application\Exception;

use RuntimeException;

/** FFprobe reached its time limit, on a slow disk for example. That says nothing of the file, and a later attempt can succeed. */
final class MediaProbeTimeoutException extends RuntimeException {}
